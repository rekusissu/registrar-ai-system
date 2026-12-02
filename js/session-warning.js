(() => {
    const timeout = Number(window.BcpSessionTimeout);
    if (!Number.isFinite(timeout) || timeout <= 0) return;
    const root = window.BcpAppRoot || './';
    const warningAt = Math.min(180, Math.max(1, Math.floor(timeout / 2)));
    const activityInterval = Math.min(30, Math.max(1, Math.floor(timeout / 4))) * 1000;
    let deadline = Date.now() + (window.BcpSessionRemaining ?? timeout) * 1000;
    let lastRefresh = Date.now();
    let pending = false;
    let dialog;

    function buildWarning() {
        const element = document.createElement('dialog');
        element.id = 'sessionWarningModal';
        element.className = 'session-warning';
        element.setAttribute('aria-labelledby', 'sessionWarningTitle');
        element.setAttribute('aria-describedby', 'sessionWarningDescription');
        element.innerHTML = `
            <header><span class="session-warning-icon"><i class="fas fa-clock" aria-hidden="true"></i></span>
                <div><small>Session security</small><h2 id="sessionWarningTitle">Your session is about to expire</h2></div>
            </header>
            <div class="session-warning-body">
                <p id="sessionWarningDescription">Stay signed in to keep working.</p>
                <div class="session-warning-clock">
                    <div><strong data-session-minutes>00</strong><span>Minutes</span></div>
                    <span class="session-warning-separator" aria-hidden="true">:</span>
                    <div><strong data-session-seconds>00</strong><span>Seconds</span></div>
                </div>
                <p data-session-status role="status"></p>
            </div>
            <footer><a class="btn btn-secondary" data-session-logout>Log out now</a>
                <button type="button" class="btn btn-primary" data-session-stay autofocus>Stay signed in</button></footer>`;
        element.querySelector('[data-session-logout]').href = root + 'logout.php';
        element.querySelector('[data-session-stay]').addEventListener('click', () => refresh(true));
        element.addEventListener('cancel', event => event.preventDefault());
        document.body.append(element);
        return element;
    }

    function tick() {
        const remaining = Math.max(0, Math.ceil((deadline - Date.now()) / 1000));
        if (remaining === 0) {
            clearInterval(timer);
            window.location.replace(root + 'login.php?timeout=1');
            return;
        }
        if (remaining > warningAt) return;
        dialog ??= buildWarning();
        dialog.querySelector('[data-session-minutes]').textContent = String(Math.floor(remaining / 60)).padStart(2, '0');
        dialog.querySelector('[data-session-seconds]').textContent = String(remaining % 60).padStart(2, '0');
        if (!dialog.open) dialog.showModal();
    }

    async function refresh(explicit = false) {
        if (pending || (!explicit && (dialog?.open || Date.now() - lastRefresh < activityInterval))) return;
        pending = true;
        lastRefresh = Date.now();
        const button = explicit ? dialog.querySelector('[data-session-stay]') : null;
        const feedback = explicit ? dialog.querySelector('[data-session-status]') : null;
        if (button) {
            button.disabled = true;
            feedback.textContent = 'Checking your session…';
        }
        try {
            const response = await fetch(root + 'api/keepalive.php', {cache: 'no-store', signal: AbortSignal.timeout(8000)});
            if (response.status === 401) {
                window.location.replace(root + 'login.php?timeout=1');
                return;
            }
            if (!response.ok || !(await response.json()).success) throw new Error('Could not refresh');
            deadline = lastRefresh + timeout * 1000;
            if (dialog?.open) dialog.close();
            if (feedback) feedback.textContent = '';
        } catch {
            if (feedback) feedback.textContent = 'Could not reach the server. Try again before the timer ends.';
        } finally {
            pending = false;
            if (button) button.disabled = false;
        }
    }

    for (const event of ['pointerdown', 'pointermove', 'keydown', 'scroll']) {
        document.addEventListener(event, () => refresh(), {passive: true, capture: true});
    }
    const timer = setInterval(tick, 1000);
    document.addEventListener('visibilitychange', () => { if (!document.hidden) tick(); });
    tick();
})();
