(() => {
    const root = document.getElementById('cameraPreview');
    const video = root.querySelector('video');
    const overlay = root.querySelector('canvas');
    const placeholder = root.querySelector('[data-camera-placeholder]');
    const status = root.querySelector('[data-camera-status]');
    const empty = root.querySelector('[data-camera-empty]');
    const objects = root.querySelector('[data-camera-objects]');
    const start = root.querySelector('[data-camera-start]');
    const stop = root.querySelector('[data-camera-stop]');
    const csrf = document.querySelector('meta[name="csrf-token"]').content;
    const frame = document.createElement('canvas');
    const input = frame.getContext('2d');
    const output = overlay.getContext('2d');
    let stream;
    let active;
    let timer;

    function setStatus(text, live = false) {
        status.textContent = text;
        status.toggleAttribute('data-live', live);
    }

    function showDetections(detections, message = 'No supported objects detected.') {
        overlay.width = frame.width;
        overlay.height = frame.height;
        const rows = detections.map(({ label, score, box }) => {
            const [x, y, width, height] = box.map((value, axis) =>
                value * (axis % 2 === 0 ? frame.width : frame.height));
            const percent = Math.round(score * 100) + '%';
            output.strokeStyle = '#38f1d0';
            output.lineWidth = 3;
            output.strokeRect(x, y, width, height);
            output.font = 'bold 15px sans-serif';
            const text = label + ' ' + percent;
            const top = Math.max(0, y - 22);
            output.fillStyle = '#072137';
            output.fillRect(x, top, output.measureText(text).width + 12, 22);
            output.fillStyle = '#fff';
            output.fillText(text, x + 6, top + 16);

            const row = document.createElement('li');
            const name = document.createElement('span');
            const confidence = document.createElement('span');
            name.textContent = label;
            confidence.textContent = percent;
            row.append(name, confidence);
            return row;
        });
        objects.replaceChildren(...rows);
        objects.hidden = rows.length === 0;
        empty.hidden = rows.length !== 0;
        empty.textContent = message;
    }

    function showDetectorError(message) {
        showDetections([], message);
        setStatus('Camera on', true);
    }

    function stopCamera(message = 'Camera off') {
        active?.abort();
        active = undefined;
        clearTimeout(timer);
        stream?.getTracks().forEach(track => track.stop());
        stream = undefined;
        video.srcObject = null;
        video.hidden = overlay.hidden = true;
        placeholder.hidden = false;
        start.disabled = false;
        stop.disabled = true;
        showDetections([], 'Waiting for the camera.');
        setStatus(message);
    }

    async function analyze(run) {
        if (active !== run) return;
        if (video.readyState >= HTMLMediaElement.HAVE_CURRENT_DATA) {
            try {
                const scale = Math.min(1, 640 / Math.max(video.videoWidth, video.videoHeight));
                frame.width = Math.round(video.videoWidth * scale);
                frame.height = Math.round(video.videoHeight * scale);
                input.drawImage(video, 0, 0, frame.width, frame.height);
                const response = await fetch('../api/registrar-vision.php?action=camera_preview', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrf },
                    body: JSON.stringify({ image: frame.toDataURL('image/jpeg', 0.75).split(',')[1] }),
                    signal: run.signal
                });
                if (active !== run) return;
                if (response.status === 429) {
                    timer = setTimeout(() => analyze(run), 1000);
                    return;
                }
                const result = await response.json();
                if (active !== run) return;
                if (!response.ok || !result.ok) {
                    showDetectorError(result.message || 'Object detection is unavailable.');
                    return;
                }
                showDetections(result.detections);
                setStatus('Detection live', true);
            } catch {
                if (active === run) showDetectorError('Object detection is unavailable.');
                return;
            }
        }
        timer = setTimeout(() => analyze(run), 550);
    }

    start.addEventListener('click', async () => {
        if (!navigator.mediaDevices?.getUserMedia) {
            setStatus('Camera requires HTTPS or localhost.');
            return;
        }
        const run = new AbortController();
        active = run;
        start.disabled = true;
        stop.disabled = false;
        setStatus('Waiting for camera permission…');
        try {
            const capture = await navigator.mediaDevices.getUserMedia({
                video: { width: { ideal: 960 }, height: { ideal: 720 } },
                audio: false
            });
            if (active !== run) {
                capture.getTracks().forEach(track => track.stop());
                return;
            }
            stream = capture;
            stream.getVideoTracks().forEach(track => track.addEventListener('ended', () => {
                if (active === run) stopCamera('Camera disconnected.');
            }));
            video.srcObject = stream;
            await video.play();
            if (active !== run) return;
            placeholder.hidden = true;
            video.hidden = overlay.hidden = false;
            setStatus('Camera on', true);
            showDetections([], 'Connecting to the object detector…');
            analyze(run);
        } catch (error) {
            if (active !== run) return;
            stopCamera(error.name === 'NotAllowedError' ? 'Camera permission denied.' : 'Camera unavailable.');
        }
    });
    stop.addEventListener('click', () => stopCamera());
    window.addEventListener('pagehide', () => stopCamera());
})();
