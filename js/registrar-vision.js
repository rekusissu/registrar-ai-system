(() => {
    'use strict';
    if (window.registrarVisionLoaded) return;
    window.registrarVisionLoaded = true;
    const api = document.body.dataset.apiBase.replace(/\/?$/, '/');
    const csrf = document.querySelector('meta[name="csrf-token"]')?.content || String();

    async function call(action, payload) {
        const response = await fetch(api + 'registrar-vision.php?action=' + action, {
            method: 'POST',
            headers: {'Content-Type': 'application/json', 'X-CSRF-Token': csrf},
            body: JSON.stringify(payload),
            signal: AbortSignal.timeout(8000)
        });
        return response.json();
    }

    function fileData(file) {
        if (!file || !['image/jpeg', 'image/png'].includes(file.type) || file.size > 1500000) {
            return Promise.reject(new Error('Choose a JPEG or PNG under 1.5 MB.'));
        }
        return new Promise((resolve, reject) => {
            const reader = new FileReader();
            reader.onload = () => resolve(reader.result.split(',')[1]);
            reader.onerror = () => reject(new Error('This file could not be read.'));
            reader.readAsDataURL(file);
        });
    }

    document.querySelectorAll('[data-vision-upload]').forEach(group => {
        const input = group.querySelector('input[type="file"]');
        const confirmation = group.querySelector('input[type="checkbox"]');
        const status = group.querySelector('output');
        const preview = group.querySelector('img');
        const clear = group.querySelector('[data-photo-clear]');
        const idleStatus = status.textContent;
        let generation = 0;

        function setState(state, message) {
            group.dataset.photoState = state;
            status.textContent = message;
        }
        function reset() {
            generation++;
            input.setCustomValidity('');
            confirmation.checked = false;
            confirmation.disabled = true;
            confirmation.required = false;
            setState('empty', idleStatus);
            preview.hidden = true;
            preview.removeAttribute('src');
            if (clear) clear.hidden = true;
        }
        function showError(message) {
            setState('error', message || 'The photo could not be checked.');
        }
        group.formPhoto = async () => input.files.length ? await fileData(input.files[0]) : null;
        group.showPhotoError = showError;
        input.form.addEventListener('reset', reset);
        clear?.addEventListener('click', () => {
            input.value = '';
            reset();
            input.focus();
        });
        input.addEventListener('change', async () => {
            reset();
            const file = input.files[0];
            if (!file) return;
            const attempt = generation;
            if (clear) clear.hidden = false;
            setState('checking', 'Checking your photo…');
            input.setCustomValidity('Wait for the photo check to finish.');
            try {
                const encoded = await fileData(file);
                if (attempt !== generation) return;
                preview.src = 'data:' + file.type + ';base64,' + encoded;
                preview.hidden = false;
                const data = await call('quality', {photo: encoded});
                if (attempt !== generation) return;
                if (data.ok) {
                    setState('passed', data.message || 'Photo passed the quality check.');
                    input.setCustomValidity('');
                    confirmation.disabled = false;
                    confirmation.required = true;
                } else {
                    showError(data.message);
                    input.setCustomValidity(status.textContent);
                }
            } catch (error) {
                if (attempt !== generation) return;
                showError(error.message);
                input.setCustomValidity(status.textContent);
            }
        });
        reset();
    });

    function frame(video) {
        if (!video.videoWidth || video.readyState < 2) throw new Error('Wait for the camera preview.');
        const canvas = document.createElement('canvas');
        const scale = Math.min(1, 800 / Math.max(video.videoWidth, video.videoHeight));
        canvas.width = Math.round(video.videoWidth * scale);
        canvas.height = Math.round(video.videoHeight * scale);
        canvas.getContext('2d').drawImage(video, 0, 0, canvas.width, canvas.height);
        return canvas.toDataURL('image/jpeg', .82).split(',')[1];
    }

    async function startCamera(video) {
        if (!navigator.mediaDevices?.getUserMedia) throw new Error('Camera access requires HTTPS or localhost.');
        const stream = await navigator.mediaDevices.getUserMedia({video: {width: {ideal: 800}}, audio: false});
        video.srcObject = stream;
        try {
            await video.play();
            return stream;
        } catch (error) {
            stream.getTracks().forEach(track => track.stop());
            throw error;
        }
    }

    const kiosk = document.getElementById('visionKiosk');
    const parent = document.getElementById('visionParent');
    if (parent) {
        window.confirmKioskParent = () => new Promise(resolve => {
            parent.addEventListener('close', () => resolve(parent.returnValue === 'continue'), {once: true});
            parent.returnValue = '';
            parent.showModal();
        });
    }
    if (kiosk) {
        window.verifyKioskFace = uid => new Promise(resolve => {
            const video = kiosk.querySelector('video');
            const status = kiosk.querySelector('[role="status"]');
            const button = kiosk.querySelector('[data-step]');
            const manual = kiosk.querySelector('[data-vision-manual]');
            let stream, front, challenge, closed = false, manualSelected = false, timer;
            kiosk.addEventListener('close', () => {
                closed = true;
                clearTimeout(timer);
                stream?.getTracks().forEach(track => track.stop());
                video.srcObject = null;
                button.onclick = null;
                manual.onclick = null;
                resolve(kiosk.returnValue === 'verified');
            }, {once: true});
            kiosk.returnValue = '';
            kiosk.showModal();
            video.hidden = true;
            button.disabled = false;
            button.textContent = 'Start camera';
            status.textContent = 'Face the camera to verify the card belongs to you.';
            manual.onclick = () => {
                manualSelected = true;
                video.hidden = true;
                button.disabled = true;
                stream?.getTracks().forEach(track => track.stop());
                status.textContent = 'Please present your student ID at the registrar desk for manual verification.';
                clearTimeout(timer);
                timer = setTimeout(() => kiosk.close('cancel'), 12000);
            };
            button.onclick = async () => {
                try {
                    button.disabled = true;
                    if (!stream) {
                        stream = await startCamera(video);
                        if (closed || manualSelected || !kiosk.open) {
                            stream.getTracks().forEach(track => track.stop());
                            return;
                        }
                        challenge = await call('kiosk_start', {uid});
                        if (closed || manualSelected) return;
                        if (!challenge.ok) throw new Error(challenge.message);
                        video.hidden = false;
                        timer = setTimeout(() => kiosk.close('cancel'), 35000);
                        status.textContent = 'Look straight at the camera.';
                        button.textContent = 'Capture front view';
                    } else if (!front) {
                        front = frame(video);
                        const turn = challenge.direction === 'left' ? 'your right' : 'your left';
                        status.textContent = 'Turn slightly to ' + turn + ', then capture.';
                        button.textContent = 'Capture turned view';
                    } else {
                        const turn = frame(video);
                        stream.getTracks().forEach(track => track.stop());
                        video.hidden = true;
                        status.textContent = 'Checking your ID photo…';
                        const result = await call('kiosk_verify', {uid, front, turn});
                        if (closed || manualSelected) return;
                        if (result.ok) { kiosk.close('verified'); return; }
                        throw new Error(result.message);
                    }
                    button.disabled = false;
                } catch (error) {
                    if (closed || manualSelected) return;
                    stream?.getTracks().forEach(track => track.stop());
                    stream = null;
                    front = null;
                    clearTimeout(timer);
                    video.hidden = true;
                    status.textContent = error.name === 'NotAllowedError'
                        ? 'Camera access was blocked. Please see the registrar.' : error.message;
                    button.textContent = 'Retry face check';
                    button.disabled = false;
                }
            };
        });
    }

    document.addEventListener('click', async event => {
        const approve = event.target.closest('[data-vision-approve]');
        const review = event.target.closest('[data-vision-review]');
        if (!approve && !review) return;
        const button = approve || review;
        if (approve && !confirm('Have you checked that this 2×2 ID photo belongs to this student?')) return;
        button.disabled = true;
        try {
            const result = approve
                ? await call('approve_reference', {document_id: Number(approve.dataset.visionApprove), identity_confirmed: true})
                : await call('review', {id: Number(review.dataset.id), decision: review.dataset.visionReview});
            if (review && result.ok) { location.reload(); return; }
            alert(result.message || 'The action could not be completed.');
        } catch {
            alert('The verification service could not be reached.');
        } finally {
            button.disabled = false;
        }
    });

    const guard = document.getElementById('visionGuard');
    if (!guard) return;
    const cover = document.getElementById('visionCover');
    const video = document.createElement('video');
    video.muted = true;
    video.playsInline = true;
    const toggle = guard.querySelector('button');
    const status = guard.querySelector('[role="status"]');
    let stream, timer, generation = 0;
    function stop(message) {
        generation++;
        clearTimeout(timer);
        stream?.getTracks().forEach(track => track.stop());
        stream = null;
        video.srcObject = null;
        status.textContent = message;
        toggle.textContent = 'Start screen guard';
    }
    function hideRecords() {
        if (cover.open) return;
        document.body.setAttribute('data-vision-locked', '');
        cover.showModal();
        cover.querySelector('button').focus();
    }
    if (document.body.hasAttribute('data-vision-locked')) hideRecords();
    cover.addEventListener('cancel', event => event.preventDefault());
    const unlock = cover.querySelector('form');
    unlock.addEventListener('submit', async event => {
        event.preventDefault();
        const button = unlock.querySelector('button');
        const message = unlock.querySelector('[role="status"]');
        const password = unlock.querySelector('input');
        button.disabled = true;
        try {
            const result = await call('unlock', {password: password.value});
            if (!result.ok) { message.textContent = result.message || 'Unlock failed.'; return; }
            message.textContent = '';
            document.body.removeAttribute('data-vision-locked');
            cover.close();
        } catch {
            message.textContent = 'Unable to reach the unlock service.';
        } finally {
            password.value = '';
            button.disabled = false;
        }
    });
    async function scan(run) {
        if (!stream || run !== generation) return;
        if (!document.hidden && !cover.open) {
            try {
                const result = await call('phone', {frame: frame(video)});
                if (run !== generation) return;
                if (!result.ok) throw new Error(result.message || 'The detector is unavailable.');
                if (result.cover) hideRecords();
            } catch {
                if (run === generation) stop('Screen guard unavailable.');
                return;
            }
        }
        timer = setTimeout(() => scan(run), 550);
    }
    toggle.addEventListener('click', async () => {
        if (stream) { stop('Screen guard off.'); return; }
        toggle.disabled = true;
        try {
            stream = await startCamera(video);
            stream.getVideoTracks()[0].addEventListener('ended', () => stop('Camera disconnected.'));
            status.textContent = 'Screen guard active.';
            toggle.textContent = 'Stop screen guard';
            scan(++generation);
        } catch {
            stop('Camera access is unavailable.');
        } finally {
            toggle.disabled = false;
        }
    });
    window.addEventListener('pagehide', () => stop('Screen guard off.'));
})();
