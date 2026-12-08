(() => {
    const container = document.querySelector('[data-guardian-calls]');
    if (!container) return;
    const staff = container.dataset.guardianCalls === 'staff';
    const portalAccess = staff ? document.getElementById('gpPortalAccess') : null;
    let openPortalAccess;
    if (portalAccess) {
        const content = document.getElementById('gpPortalAccessContent');
        const status = document.getElementById('gpPortalAccessStatus');
        const closeButtons = portalAccess.querySelectorAll('form[method="dialog"] button');
        let state = null;

        async function loadAccess(guardian, formData) {
            if (state.saving) return;
            const current = state;
            current.controller?.abort();
            const controller = new AbortController();
            current.controller = controller;
            const url = new URL(portalAccess.dataset.endpoint, location.href);
            url.searchParams.set('student_id', current.student);
            if (guardian) url.searchParams.set('guardian_id', guardian);
            current.saving = Boolean(formData);
            status.textContent = formData ? 'Saving changes…' : 'Loading Guardian account…';
            status.classList.remove('gp-error');
            status.hidden = false;
            content.inert = true;
            if (formData) closeButtons.forEach(button => { button.disabled = true; });
            try {
                const result = await fetch(url, {
                    method: formData ? 'POST' : 'GET', body: formData, signal: controller.signal,
                    cache: 'no-store', redirect: 'error', headers: {'X-Requested-With': 'XMLHttpRequest'},
                });
                if (!result.ok || result.headers.get('X-Guardian-Access') !== 'fragment') throw new Error();
                const markup = await result.text();
                if (state !== current || controller.signal.aborted || !portalAccess.open) return;
                content.innerHTML = markup;
                content.inert = false;
                status.hidden = true;
                if (formData) {
                    const resultMessage = content.querySelector('[role="alert"], [role="status"]');
                    if (resultMessage) {
                        resultMessage.tabIndex = -1;
                        resultMessage.focus();
                    }
                } else if (current.restorePicker) {
                    content.querySelector('[data-gp-access-guardian]')?.focus();
                }
            } catch {
                if (controller.signal.aborted || state !== current) return;
                status.textContent = formData ? 'The update could not be confirmed. Reopen Guardian account to check the current status.' : 'Guardian access could not be loaded. Close the dialog and try again.';
                status.classList.add('gp-error');
                if (!formData) content.replaceChildren();
            } finally {
                if (state === current && !controller.signal.aborted) {
                    current.saving = false;
                    current.restorePicker = false;
                    content.inert = false;
                    closeButtons.forEach(button => { button.disabled = false; });
                }
            }
        }

        openPortalAccess = ({student, name, guardian, trigger}) => {
            if (!student || portalAccess.open) return;
            state = {student, trigger};
            content.replaceChildren();
            document.getElementById('gpPortalStudent').textContent = name;
            portalAccess.showModal();
            loadAccess(guardian);
        };
        document.addEventListener('click', event => {
            const trigger = event.target.closest('[data-gp-open-access]');
            if (trigger && (container.contains(trigger) || trigger.closest('#manageModal[open]'))) {
                openPortalAccess({student: trigger.dataset.student, name: trigger.dataset.studentName, trigger});
            }
        });
        portalAccess.addEventListener('cancel', event => {
            if (state?.saving) event.preventDefault();
        });
        portalAccess.addEventListener('close', () => {
            state?.controller?.abort();
            state?.trigger?.focus();
            state = null;
            content.replaceChildren();
        });
        content.addEventListener('change', event => {
            if (!event.target.matches('[data-gp-access-guardian]')) return;
            state.restorePicker = true;
            loadAccess(event.target.value);
        });
        content.addEventListener('submit', event => {
            event.preventDefault();
            loadAccess(null, new FormData(event.target, event.submitter));
        });
        const legacyStudent = new URL(location.href).searchParams.get('portal_student');
        if (legacyStudent) {
            const trigger = Array.from(container.querySelectorAll('[data-manage-contacts]'))
                .find(button => button.dataset.student === legacyStudent);
            if (trigger) {
                trigger.click();
                document.getElementById('mgGuardianAccount')?.click();
            }
        }
    }
    const endpoint = new URL(container.dataset.endpoint, location.href);
    const csrf = document.querySelector('meta[name="csrf-token"]').content;
    const dialog = document.getElementById('gpCall');
    const portrait = container.querySelector('[data-guardian-portrait]');
    if (portrait) {
        const hideMissingPortrait = () => { portrait.hidden = true; };
        portrait.addEventListener('error', hideMissingPortrait, {once: true});
        if (portrait.complete && !portrait.naturalWidth) hideMissingPortrait();
    }
    const title = document.getElementById('gpCallTitle');
    const status = document.getElementById('gpCallStatus');
    const localVideo = document.getElementById('gpLocalVideo');
    const remoteVideo = document.getElementById('gpRemoteVideo');
    const media = dialog.querySelector('.gp-video');
    const videoOptions = dialog.querySelector('.gp-video-options');
    const fit = document.getElementById('gpVideoFit');
    const selfView = document.getElementById('gpSelfView');
    const flip = document.getElementById('gpSwitchCamera');
    const minimize = document.getElementById('gpMinimize');
    const speaker = document.getElementById('gpSpeaker');
    const feedback = document.getElementById('gpCallFeedback');
    const tray = document.getElementById('gpCallTray');
    const restore = document.getElementById('gpRestoreCall');
    const trayEnd = document.getElementById('gpTrayEnd');
    const trayType = document.getElementById('gpTrayType');
    const trayIcon = document.getElementById('gpTrayIcon');
    const trayStatus = document.getElementById('gpTrayStatus');
    const trayNotice = document.getElementById('gpTrayNotice');
    const duration = document.getElementById('gpCallDuration');
    const historyJump = document.getElementById('gpCallHistoryJump');
    const setButtonLabel = (button, label) => { button.querySelector('span').textContent = label; };
    const answer = document.getElementById('gpAnswer');
    const decline = document.getElementById('gpDecline');
    const mute = document.getElementById('gpMute');
    const camera = document.getElementById('gpCamera');
    const hangUp = document.getElementById('gpHangUp');
    const availability = document.getElementById('gpAvailability');
    const terminal = {declined: 'Call declined.', missed: 'No answer.', ended: 'Call ended.', failed: 'Call could not connect.'};
    let call, local, peer, remoteStream, iceServers = [], candidates = [];
    let cursor = 0, timer, requestInProgress = false, actionPending = false, offerSent = false, stopping = false;
    let disconnectTimer, requestedAnswer, activeStudent;
    let connectedSince, durationTimer;
    let minimized = false, nativeAudio = false, nativeSpeaker = false, audioTimeout;
    let hasAlternateCamera = false;
    const canChooseOutput = Boolean(navigator.mediaDevices?.selectAudioOutput && remoteVideo.setSinkId);
    // Recent call invitations consumed on this device cannot be accepted twice.
    const acted = new Set();

    async function request(action, fields = {}, keepalive = false) {
        const url = new URL(endpoint);
        const get = action === 'poll' || action === 'contacts';
        const payload = {action, ...fields};
        if (get) for (const [key, value] of Object.entries(payload)) url.searchParams.set(key, value);
        const response = await fetch(url, get ? {cache: 'no-store'} : {
            method: 'POST', headers: {'Content-Type': 'application/json', 'X-CSRF-Token': csrf},
            body: JSON.stringify(payload), keepalive
        });
        const result = await response.json();
        if (!response.ok || !result.success) {
            const error = new Error(result.message || 'Call service unavailable.');
            error.status = response.status;
            throw error;
        }
        return result;
    }

    function updateDuration() {
        const seconds = Math.max(0, Math.floor((Date.now() - connectedSince) / 1000));
        const minutes = String(Math.floor(seconds / 60)).padStart(2, '0');
        duration.textContent = minutes + ':' + String(seconds % 60).padStart(2, '0');
        duration.dateTime = 'PT' + seconds + 'S';
        if (minimized) trayStatus.textContent = duration.textContent;
    }

    function showCallFeedback(message) {
        feedback.textContent = message;
        feedback.hidden = !message;
        if (minimized) {
            trayNotice.textContent = message;
            trayNotice.hidden = !message;
        }
    }

    function updateSpeakerButton() {
        speaker.hidden = staff || dialog.dataset.callState !== 'connected' || !(nativeAudio || canChooseOutput);
        setButtonLabel(speaker, nativeAudio ? 'Speaker' : 'Audio output');
        if (nativeAudio) speaker.setAttribute('aria-pressed', String(nativeSpeaker));
        else speaker.removeAttribute('aria-pressed');
    }

    speaker.addEventListener('click', async () => {
        if (!call || speaker.disabled) return;
        speaker.disabled = true;
        showCallFeedback('');
        if (nativeAudio) {
            audioTimeout = window.setTimeout(() => {
                speaker.disabled = false;
                showCallFeedback('Android did not confirm the audio change.');
            }, 3000);
            window.GuardianAndroid.postMessage(nativeSpeaker ? 'audio-private' : 'audio-speaker');
            return;
        }
        const currentCall = call.id;
        try {
            const device = await navigator.mediaDevices.selectAudioOutput();
            if (call?.id === currentCall) await remoteVideo.setSinkId(device.deviceId);
        } catch (error) {
            if (call?.id === currentCall && error.name !== 'NotAllowedError') showCallFeedback('Audio output could not be changed.');
        } finally {
            speaker.disabled = false;
        }
    });

    async function updateCameraOptions(stream, connection) {
        try {
            const devices = await navigator.mediaDevices.enumerateDevices();
            if (local !== stream || peer !== connection) return;
            hasAlternateCamera = devices.filter(d => d.kind === 'videoinput' && d.deviceId).length > 1;
            flip.hidden = !hasAlternateCamera;
        } catch {
            // Keep the current camera when device enumeration is unavailable.
        }
    }

    flip.addEventListener('click', async () => {
        const stream = local;
        const oldTrack = stream?.getVideoTracks()[0];
        const connection = peer;
        const sender = connection?.getSenders().find(item => item.track === oldTrack);
        if (!oldTrack || !sender || flip.disabled) return;

        flip.disabled = camera.disabled = true;
        showCallFeedback('');
        const settings = oldTrack.getSettings();
        const enabled = oldTrack.enabled;
        let replacement;
        const acquire = async constraint => {
            const captured = await navigator.mediaDevices.getUserMedia({video:constraint});
            return captured.getVideoTracks()[0];
        };
        const replace = async track => {
            if (!track || local !== stream || peer !== connection) return;
            track.enabled = enabled;
            await sender.replaceTrack(track);
            if (local !== stream || peer !== connection) return;
            stream.removeTrack(oldTrack);
            stream.addTrack(track);
            oldTrack.stop();
            replacement = null;
        };
        try {
            const devices = await navigator.mediaDevices.enumerateDevices();
            if (local !== stream || peer !== connection) return;
            const other = devices.find(d => d.kind === 'videoinput' && d.deviceId && d.deviceId !== settings.deviceId);
            if (!other) throw new Error('No other camera');
            const target = settings.facingMode
                ? {facingMode:{exact:settings.facingMode === 'environment' ? 'user' : 'environment'}}
                : {deviceId:{exact:other.deviceId}};
            try {
                replacement = await acquire(target);
            } catch (error) {
                if (error.name === 'NotReadableError' && local === stream && peer === connection) {
                    oldTrack.stop();
                    replacement = await acquire(target);
                } else if (error.name === 'OverconstrainedError' && settings.facingMode && local === stream && peer === connection) {
                    replacement = await acquire({deviceId:{exact:other.deviceId}});
                } else {
                    throw error;
                }
            }
            await replace(replacement);
        } catch {
            if (local !== stream || peer !== connection) return;
            replacement?.stop();
            replacement = null;
            if (oldTrack.readyState === 'ended') {
                try {
                    replacement = await acquire(settings.deviceId ? {deviceId:{exact:settings.deviceId}} : true);
                    await replace(replacement);
                } catch {
                    showCallFeedback('Camera unavailable. You can continue with audio.');
                    return;
                }
            }
            showCallFeedback('Could not switch cameras.');
        } finally {
            replacement?.stop();
            flip.disabled = camera.disabled = false;
        }
    });

    function minimizeCall() {
        if (!tray || !dialog.classList.contains('gp-call-fullscreen')) return;
        minimized = true;
        tray.hidden = false;
        trayNotice.hidden = true;
        trayType.textContent = title.textContent;
        trayIcon.className = call?.mode === 'video' ? 'fas fa-video' : 'fas fa-phone';
        trayStatus.textContent = status.textContent;
        if (durationTimer) updateDuration();
        dialog.close();
        restore.focus();
    }

    minimize.addEventListener('click', minimizeCall);
    restore?.addEventListener('click', () => {
        if (!call || !minimized) return;
        minimized = false;
        tray.hidden = true;
        dialog.showModal();
        minimize.focus();
    });
    trayEnd?.addEventListener('click', () => { if (minimized) void terminate('end'); });
    if (tray) container.querySelector('.gp-links')?.addEventListener('click', event => {
        if (minimized && event.target.closest('a')) {
            event.preventDefault();
            trayNotice.textContent = 'End the call before switching students.';
            trayNotice.hidden = false;
            restore.focus();
        }
    });

    fit.addEventListener('click', () => {
        const fill = media.classList.toggle('gp-video-fill');
        setButtonLabel(fit, fill ? 'Fit video' : 'Fill screen');
    });
    selfView.addEventListener('click', () => {
        localVideo.hidden = !localVideo.hidden;
        setButtonLabel(selfView, localVideo.hidden ? 'Show self-view' : 'Hide self-view');
    });

    function display(state, message) {
        const video = call?.mode === 'video';
        const incoming = !staff && state === 'ringing';
        const fullscreen = !staff && (state === 'connecting' || state === 'connected');
        const enteringFullscreen = fullscreen && !dialog.classList.contains('gp-call-fullscreen');
        const leavingFullscreen = !fullscreen && dialog.classList.contains('gp-call-fullscreen');
        dialog.classList.toggle('gp-incoming', incoming);
        dialog.classList.toggle('gp-call-fullscreen', fullscreen);
        dialog.classList.toggle('gp-call-fullscreen-voice', fullscreen && !video);
        dialog.dataset.callState = state;
        title.textContent = incoming ? 'Incoming call from the Registrar' : (video ? 'Video call' : 'Voice call');
        status.textContent = message || terminal[state] || ({ringing: staff ? 'Calling guardian…' : (video ? 'Video call' : 'Voice call'),
            connecting: 'Connecting…', connected: 'Connected'})[state] || '';
        answer.hidden = decline.hidden = staff || state !== 'ringing';
        mute.hidden = !local || !['connecting','connected'].includes(state);
        camera.hidden = mute.hidden || !video;
        minimize.hidden = !fullscreen;
        const showMedia = Boolean(peer);
        media.hidden = !showMedia;
        media.classList.toggle('gp-video-voice', !video);
        videoOptions.hidden = !fullscreen || !video || !showMedia;
        flip.hidden = videoOptions.hidden || !hasAlternateCamera;
        updateSpeakerButton();
        if (fullscreen && state === 'connected' && !durationTimer) {
            connectedSince = Date.now();
            updateDuration();
            durationTimer = window.setInterval(updateDuration, 1000);
            if (nativeAudio) window.GuardianAndroid.postMessage('audio-state');
        }
        duration.hidden = !fullscreen || !durationTimer;
        hangUp.hidden = !staff && state === 'ringing';
        setButtonLabel(hangUp, call && !terminal[state] ? 'End call' : 'Close');
        historyJump.hidden = staff || !terminal[state] || !document.querySelector('[data-history-url]');
        if (!dialog.open && !minimized) dialog.showModal();
        if (minimized) return;
        if (enteringFullscreen) title.focus();
        if (leavingFullscreen) hangUp.focus();
    }

    function stopMedia() {
        window.clearTimeout(disconnectTimer);
        window.clearInterval(durationTimer);
        durationTimer = null;
        window.clearTimeout(audioTimeout);
        speaker.disabled = camera.disabled = flip.disabled = false;
        hasAlternateCamera = false;
        if (nativeAudio) window.GuardianAndroid.postMessage('audio-reset');
        if (remoteVideo.sinkId) remoteVideo.setSinkId('').catch(() => {});
        showCallFeedback('');
        duration.hidden = true;
        media.classList.remove('gp-video-fill');
        localVideo.hidden = false;
        setButtonLabel(fit, 'Fill screen');
        setButtonLabel(selfView, 'Hide self-view');
        if (peer) {
            peer.onconnectionstatechange = null;
            peer.onicecandidate = null;
            peer.close();
        }
        local?.getTracks().forEach(track => track.stop());
        localVideo.srcObject = remoteVideo.srcObject = null;
        peer = local = remoteStream = null;
        candidates = [];
        setButtonLabel(mute, 'Mute');
        setButtonLabel(camera, 'Camera off');
        mute.setAttribute('aria-pressed','false');
        camera.setAttribute('aria-pressed','false');
    }

    let historyRequest = 0;
    let historyFilter = 'all';
    async function refreshHistory() {
        const history = document.querySelector('[data-history-url]');
        if (!history) return;
        try {
            const request = ++historyRequest;
            const url = new URL(history.dataset.historyUrl, location.href);
            if (historyFilter === 'missed') url.searchParams.set('calls', 'missed');
            const response = await fetch(url, {cache:'no-store'});
            if (!response.ok) return;
            const doc = new DOMParser().parseFromString(await response.text(), 'text/html');
            const updated = doc.querySelector('[data-history-url]');
            if (updated && request === historyRequest) {
                const restoreFocus = history.contains(document.activeElement);
                history.replaceChildren(...updated.childNodes);
                if (restoreFocus) history.querySelector('[data-call-filter][aria-pressed=true]')?.focus();
            }
        } catch {
            // Keep the current history visible if a refresh fails.
        }
    }

    historyJump.addEventListener('click', () => dialog.close());
    if (!staff) {
        container.querySelector('[data-history-url]')?.addEventListener('click', event => {
            const filter = event.target.closest('[data-call-filter]');
            if (!filter) return;
            historyFilter = filter.dataset.callFilter;
            refreshHistory();
        });
        const shell = container.closest('.gp-shell');
        shell?.querySelectorAll('.gp-nav a[href="#call-history"], .gp-app-tabs a[href="#call-history"], .gp-history-link').forEach(link => {
            link.addEventListener('click', refreshHistory);
        });
    }

    function finish(message) {
        const completedStudent = staff && call ? activeStudent : null;
        if (minimized) {
            minimized = false;
            tray.hidden = true;
            (container.querySelector('.gp-history-link') || container.closest('.gp-shell')?.querySelector('.gp-app-tabs a[href="#call-history"]'))?.focus();
        }
        if (call && !staff) {
            acted.add(call.id);
            if (acted.size > 20) acted.delete(acted.values().next().value);
            void refreshHistory();
        }
        stopMedia();
        call = null;
        activeStudent = null;
        cursor = 0;
        offerSent = false;
        if (dialog.open) display('ended', message);
        if (completedStudent) document.dispatchEvent(new CustomEvent('guardian-call-finished', {detail: {student: completedStudent}}));
    }

    async function acquireMedia(mode) {
        if (!navigator.mediaDevices?.getUserMedia || !window.RTCPeerConnection) {
            throw new Error('Calls require a supported browser and a secure HTTPS connection.');
        }
        const video = mode === 'video';
        const devices = video ? ['microphone', 'camera'] : ['microphone'];
        const policy = document.permissionsPolicy || document.featurePolicy;
        const blocked = devices.filter(device => policy?.allowsFeature?.(device) === false);
        if (blocked.length) {
            throw new Error('This page’s permissions policy blocks the ' + blocked.join(' and ') + '. Open the Registrar site directly. If this persists, contact the administrator.');
        }
        try {
            return await navigator.mediaDevices.getUserMedia({audio: true, video: video ? {facingMode: 'user'} : false});
        } catch (error) {
            const deviceNames = devices.join(' and ');
            switch (error.name) {
                case 'NotAllowedError':
                case 'SecurityError':
                    throw new Error(window.GuardianAndroid
                        ? 'Open Android Settings → Apps → BCP Guardian → Permissions and allow the ' + deviceNames + '. Then try again.'
                        : 'Open the site controls beside the address bar and allow the ' + deviceNames + '. If access is already allowed there, check the device’s privacy settings for your browser. Then try again.');
                case 'NotFoundError':
                case 'OverconstrainedError':
                    throw new Error(video ? 'A microphone or camera is unavailable. Check your devices or try a voice call.' : 'No microphone was found. Connect or enable a microphone and try again.');
                case 'NotReadableError':
                case 'AbortError':
                    throw new Error('The ' + deviceNames + ' could not start. Check the device connection and close other apps using it, then try again.');
                default:
                    throw new Error('The call could not access the ' + deviceNames + '. Try again.');
            }
        }
    }

    async function connect() {
        if (peer || !local) return;
        const id = call.id;
        peer = new RTCPeerConnection({iceServers});
        remoteStream = new MediaStream();
        remoteVideo.srcObject = remoteStream;
        localVideo.srcObject = local;
        const connection = peer;
        local.getTracks().forEach(track => peer.addTrack(track, local));
        if (!staff && call.mode === 'video') void updateCameraOptions(local, connection);
        peer.ontrack = event => {
            remoteStream.addTrack(event.track);
            remoteVideo.play().catch(error => {
                if (call?.id !== id || peer !== connection || error.name === 'AbortError') return;
                remoteVideo.controls = true;
                status.textContent = 'Connected. Tap Play if audio does not start.';
            });
        };
        peer.onicecandidate = event => {
            if (event.candidate && call?.id === id) {
                request('signal', {call: id, kind: 'ice', payload: event.candidate.toJSON()}).catch(() => {});
            }
        };
        peer.onconnectionstatechange = () => {
            if (call?.id !== id) return;
            window.clearTimeout(disconnectTimer);
            if (connection.connectionState === 'connected') {
                display('connected');
                request('connected', {call: id}).catch(() => {});
            } else if (connection.connectionState === 'failed') {
                terminate('failed');
            } else if (connection.connectionState === 'disconnected') {
                dialog.dataset.callState = 'reconnecting';
                status.textContent = 'Reconnecting…';
                if (minimized) trayStatus.textContent = 'Reconnecting…';
                disconnectTimer = window.setTimeout(() => terminate('failed'), 12000);
            }
        };
    }

    async function signals(list) {
        if (!peer) return;
        const connection = peer;
        const callId = call.id;
        for (const item of list) {
            if (peer !== connection || call?.id !== callId) return;
            if (Number(item.id) <= cursor) continue;
            const body = JSON.parse(item.payload);
            if (item.kind === 'ice') {
                if (connection.remoteDescription) await connection.addIceCandidate(body);
                else candidates.push(body);
            } else {
                await connection.setRemoteDescription(body);
                for (const candidate of candidates) await connection.addIceCandidate(candidate);
                candidates = [];
                if (item.kind === 'offer') {
                    await connection.setLocalDescription(await connection.createAnswer());
                    if (peer !== connection || call?.id !== callId) return;
                    await request('signal', {call: callId, kind: 'answer', payload: connection.localDescription.toJSON()});
                }
            }
            cursor = Number(item.id);
        }
    }

    function schedule(delay) {
        window.clearTimeout(timer);
        timer = window.setTimeout(poll, delay);
    }

    async function poll() {
        if (stopping) return;
        if (requestInProgress || actionPending) {
            schedule(600);
            return;
        }
        if (staff && !call) return;
        requestInProgress = true;
        try {
            const result = await request('poll', {call: call?.id || '', after: cursor});
            const updated = result.call;
            if (!updated || acted.has(updated.id)) return;
            if (terminal[updated.state]) {
                if (call?.id === updated.id) finish(terminal[updated.state]);
                return;
            }
            if (!call) {
                if (updated.state !== 'ringing') return;
                iceServers = result.iceServers || [];
                call = updated;
                display('ringing');
                if (requestedAnswer === call.id) {
                    requestedAnswer = null;
                    answer.click();
                }
                return;
            }
            if (updated.state !== call.state) {
                call.state = updated.state;
                display(updated.state);
            }
            if (updated.state === 'connecting' || updated.state === 'connected') {
                await connect();
                if (staff && peer && !offerSent) {
                    offerSent = true;
                    await peer.setLocalDescription(await peer.createOffer());
                    await request('signal', {call: call.id, kind: 'offer', payload: peer.localDescription.toJSON()});
                    display(updated.state);
                }
                await signals(result.signals || []);
            }
        } catch (error) {
            if ([401,403,404].includes(error.status)) {
                finish(error.message);
                if (!staff && error.status === 401) stopping = true;
            } else if (call && !error.status && error.name !== 'TypeError') {
                await terminate('failed');
            } else if (dialog.open) {
                status.textContent = 'Connection interrupted. Retrying…';
            }
        } finally {
            requestInProgress = false;
            if (!stopping && (!staff || call)) schedule(call ? 850 : 2300);
        }
    }

    async function terminate(action) {
        if (!call || actionPending) return;
        actionPending = true;
        try {
            const result = await request(action, {call: call.id});
            finish(terminal[result.state]);
        } catch (error) {
            finish(error.status === 409 ? 'The call has already ended.' : error.message);
        } finally {
            actionPending = false;
        }
    }

    if (staff) {
        const confirmation = document.getElementById('gpCallConfirm');
        const form = document.getElementById('gpConfirmForm');
        const recipient = document.getElementById('gpConfirmGuardian');
        const modes = document.getElementById('gpConfirmModes');
        const mode = document.getElementById('gpConfirmMode') || form.elements.gpConfirmMode;
        const modeControl = modes || mode;
        const journal = document.getElementById('gpConfirmJournal');
        const studentName = document.getElementById('gpConfirmStudent');
        const feedback = document.getElementById('gpConfirmStatus');
        const start = document.getElementById('gpConfirmStart');
        let selection = null;

        function updateConfirmation() {
            start.textContent = mode.value === 'video' ? 'Start video call' : 'Start voice call';
            start.disabled = actionPending || recipient.disabled || !recipient.value;
        }

        document.addEventListener('click', async event => {
            const opener = event.target.closest('[data-call-picker]');
            if (!opener || (!container.contains(opener) && !opener.closest('#contactLogModal.active'))) return;
            if (event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
            event.preventDefault();
            if (call || actionPending || confirmation.open) return;
            const current = {student: opener.dataset.student, name: opener.dataset.studentName, guardian: opener.dataset.guardian, trigger: opener};
            selection = current;
            studentName.textContent = opener.dataset.studentName;
            mode.value = opener.dataset.callMode || 'voice';
            if (journal && opener instanceof HTMLAnchorElement) {
                journal.href = opener.href;
                journal.hidden = false;
            }
            recipient.disabled = true;
            recipient.replaceChildren(new Option('Loading guardians…', ''));
            feedback.textContent = 'Checking activated guardian accounts…';
            updateConfirmation();
            confirmation.showModal();
            try {
                const {contacts} = await request('contacts', current);
                if (!confirmation.open || selection !== current) return;
                recipient.replaceChildren(new Option(contacts.length ? 'Choose a guardian' : 'No active guardian accounts', ''));
                for (const contact of contacts) {
                    recipient.add(new Option(contact.full_name + (Number(contact.is_primary) ? ' (Primary)' : ''), contact.id));
                }
                if (contacts.some(contact => String(contact.id) === opener.dataset.guardian)) recipient.value = opener.dataset.guardian;
                recipient.disabled = !contacts.length;
                feedback.textContent = contacts.length ? 'The guardian will be notified when you start the call.' : 'Use Guardian account in Manage contacts to send setup instructions. The guardian must finish setup before receiving a call.';
                updateConfirmation();
            } catch (error) {
                if (!confirmation.open || selection !== current) return;
                recipient.replaceChildren(new Option('Guardians unavailable', ''));
                feedback.textContent = error.message;
            }
        });

        document.getElementById('gpConfirmCancel').addEventListener('click', () => confirmation.close());
        confirmation.addEventListener('close', () => { selection = null; });
        recipient.addEventListener('change', updateConfirmation);
        modeControl.addEventListener('change', updateConfirmation);
        document.getElementById('gpConfirmClose')?.addEventListener('click', () => confirmation.close());
        form.addEventListener('submit', async event => {
            event.preventDefault();
            if (!confirmation.open || !selection || start.disabled || call || actionPending) return;
            const current = selection;
            const details = {mode: mode.value, guardian: recipient.value, student: current.student};
            actionPending = true;
            updateConfirmation();
            recipient.disabled = modeControl.disabled = true;
            feedback.textContent = details.mode === 'video' ? 'Checking microphone and camera access…' : 'Checking microphone access…';
            try {
                const stream = await acquireMedia(details.mode);
                if (!confirmation.open || selection !== current) {
                    stream.getTracks().forEach(track => track.stop());
                    return;
                }
                local = stream;
                confirmation.close();
                display('connecting', 'Starting ' + details.mode + ' call…');
                hangUp.disabled = true;
                const result = await request('start', details);
                call = result.call;
                activeStudent = details.student;
                iceServers = result.iceServers;
                display(call.state);
                schedule(0);
            } catch (error) {
                if (confirmation.open && selection === current) feedback.textContent = error.message;
                else if (local) finish(error.message);
            } finally {
                hangUp.disabled = actionPending = false;
                if (selection === current) recipient.disabled = false;
                modeControl.disabled = false;
                updateConfirmation();
            }
        });
    }

    answer.addEventListener('click', async () => {
        if (!call || actionPending) return;
        actionPending = answer.disabled = decline.disabled = true;
        try {
            local = await acquireMedia(call.mode);
            await request('accept', {call: call.id});
            call.state = 'connecting';
            await connect();
            display(call.state);
            schedule(0);
        } catch (error) {
            stopMedia();
            if (error.status === 409) finish('This call is no longer available.');
            else status.textContent = error.message;
        } finally {
            actionPending = answer.disabled = decline.disabled = false;
        }
    });
    decline.addEventListener('click', () => terminate('decline'));
    hangUp.addEventListener('click', () => { if (call) terminate('end'); else dialog.close(); });
    dialog.addEventListener('cancel', event => {
        if (!call && !actionPending) return;
        event.preventDefault();
        if (!staff && dialog.classList.contains('gp-call-fullscreen')) minimizeCall();
        else if (call) terminate('end');
    });
    for (const [button, kind, off, on] of [[mute,'audio','Mute','Unmute'],[camera,'video','Camera off','Camera on']]) {
        button.addEventListener('click', () => {
            const tracks = local?.getTracks().filter(track => track.kind === kind) || [];
            if (!tracks.length) return;
            const enable = !tracks[0].enabled;
            tracks.forEach(track => { track.enabled = enable; });
            setButtonLabel(button, enable ? off : on);
            button.setAttribute('aria-pressed', String(!enable));
        });
    }
    window.addEventListener('pagehide', () => {
        if (call) request('end', {call: call.id}, true).catch(() => {});
        stopping = true;
        window.clearTimeout(timer);
        stopMedia();
    });
    window.addEventListener('pageshow', event => {
        if (event.persisted) location.reload();
    });
    if (!staff) {
        schedule(0);
        // Android injects only this origin-scoped WebMessage bridge.
        if (window.GuardianAndroid) {
            window.GuardianAndroid.onmessage = async event => {
                let message;
                try { message = JSON.parse(event.data); } catch { return; }
                if (message.notificationSettings === true) {
                    document.dispatchEvent(new CustomEvent('guardian-notification-settings', {detail:message}));
                    return;
                }
                if (message.audioControl === true) {
                    const pending = speaker.disabled;
                    nativeAudio = true;
                    nativeSpeaker = Boolean(message.speaker);
                    window.clearTimeout(audioTimeout);
                    speaker.disabled = false;
                    updateSpeakerButton();
                    if (pending && call && message.ok === false) showCallFeedback('This audio route is unavailable.');
                    return;
                }
                if (message.token) {
                    try {
                        await request('device', {token: message.token});
                        availability.textContent = 'This phone is registered for incoming-call alerts.';
                    } catch {
                        availability.textContent = 'Phone alerts are unavailable. Keep the portal open to receive calls.';
                    }
                }
                if (message.call && message.decline) {
                    request('decline', {call: message.call}).then(() => {
                        if (call?.id === message.call) finish('Call declined.');
                    }).catch(() => {});
                }
                if (message.call && message.answer) {
                    if (call?.id === message.call && call.state === 'ringing') answer.click();
                    else requestedAnswer = message.call;
                }
                schedule(0);
            };
            window.GuardianAndroid.postMessage('ready');
        }
    }
})();
