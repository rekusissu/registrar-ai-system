(() => {
    const tabs = document.querySelectorAll('.gp-app-tabs a');
    function updateTabs() {
        const section = location.hash;
        const current = ['#call-history','#student-updates'].includes(section) ? section
            : ['#academics','#document-progress','#activity'].includes(section) ? '#academics'
            : ['', '#overview', '#student-details', '#shared-records'].includes(section) ? '#overview' : '#app-more';
        document.querySelectorAll('.gp-records-heading a').forEach(link => {
            if (link.hash === section) link.setAttribute('aria-current', 'page');
            else link.removeAttribute('aria-current');
        });
        tabs.forEach(tab => {
            if (tab.hash === current) tab.setAttribute('aria-current', 'page');
            else tab.removeAttribute('aria-current');
        });
    }
    window.addEventListener('hashchange', () => {
        updateTabs();
        window.scrollTo(0, 0);
        if (!matchMedia('(prefers-reduced-motion: reduce)').matches) {
            const dashboard = document.querySelector('.gp-dashboard');
            dashboard?.getAnimations().forEach(animation => animation.cancel());
            dashboard?.animate([{opacity:.74},{opacity:1}],
                {duration:175, easing:'ease-out'});
        }
    });
    updateTabs();

    function applyFilter(select) {
        const section = select.closest('.gp-sheet');
        let count = 0;
        section.querySelectorAll('[data-gp-filter-type]').forEach(row => {
            row.hidden = select.value !== 'all' && row.dataset.gpFilterType !== select.value;
            if (!row.hidden) count++;
        });
        section.querySelectorAll('[data-gp-filter-group]').forEach(group => {
            group.hidden = !group.querySelector('[data-gp-filter-type]:not([hidden])');
        });
        section.querySelector('[data-gp-filter-count]').textContent = count + (count === 1 ? ' result' : ' results');
        const empty = section.querySelector('[data-gp-filter-empty]');
        empty.hidden = count !== 0;
        if (select.id === 'gpUpdateFilter') {
            empty.textContent = select.value === 'all' ? 'Student updates will appear here.' : 'No updates match this filter.';
        }
    }

    document.querySelectorAll('[data-gp-list-filter]').forEach(select => {
        select.addEventListener('change', () => applyFilter(select));
        applyFilter(select);
    });

    const refresh = document.getElementById('gpRefreshUpdates');
    refresh?.addEventListener('click', async () => {
        const updates = refresh.closest('[data-gp-updates-url]');
        const status = document.getElementById('gpRefreshStatus');
        const results = updates.querySelector('[data-gp-update-results]');
        const empty = updates.querySelector('[data-gp-filter-empty]');
        const skeleton = updates.querySelector('.gp-refresh-skeleton');
        const filter = updates.querySelector('[data-gp-list-filter]');
        if (!navigator.onLine) {
            status.hidden = false;
            status.textContent = 'You’re offline. Reconnect to refresh updates.';
            return;
        }
        const controller = new AbortController();
        const timeout = window.setTimeout(() => controller.abort(), 12000);
        refresh.disabled = true;
        filter.disabled = true;
        results.setAttribute('aria-busy', 'true');
        status.hidden = false;
        status.textContent = 'Refreshing…';
        const loading = window.setTimeout(() => {
            skeleton.hidden = false;
            results.hidden = true;
            empty.hidden = true;
        }, 180);
        try {
            const response = await fetch(updates.dataset.gpUpdatesUrl, {cache:'no-store', signal:controller.signal});
            if (!response.ok || response.redirected) throw new Error('Updates unavailable');
            const result = new DOMParser().parseFromString(await response.text(), 'text/html')
                .querySelector('[data-gp-update-results]');
            if (!result) throw new Error('Updates unavailable');
            results.replaceChildren(...result.childNodes);
            status.textContent = 'Updates refreshed.';
        } catch {
            status.textContent = navigator.onLine ? 'Could not refresh updates. Try again.' : 'You’re offline. Reconnect to refresh updates.';
        } finally {
            window.clearTimeout(timeout);
            window.clearTimeout(loading);
            skeleton.hidden = true;
            results.hidden = false;
            results.removeAttribute('aria-busy');
            applyFilter(filter);
            filter.disabled = false;
            refresh.disabled = false;
        }
    });

    const offline = document.querySelector('.gp-offline');
    function updateConnection() {
        offline.hidden = navigator.userAgent.includes('BCPGuardianShell/') || navigator.onLine;
    }
    window.addEventListener('offline', updateConnection);
    window.addEventListener('online', updateConnection);
    updateConnection();

    let touchStart;
    document.addEventListener('touchstart', event => {
        touchStart = event.touches.length === 1 && window.scrollY === 0 &&
            !event.target.closest('input, select, textarea, dialog, .gp-app-tabs')
            ? event.touches[0] : null;
    }, {passive:true});
    document.addEventListener('touchcancel', () => { touchStart = null; }, {passive:true});
    document.addEventListener('touchend', event => {
        const start = touchStart;
        touchStart = null;
        const end = event.changedTouches[0];
        if (!start || !end || window.scrollY > 0 || !navigator.onLine ||
            end.clientY - start.clientY < 100 || Math.abs(start.clientX - end.clientX) > 55 ||
            document.querySelector('#gpCall[open], #gpCallTray:not([hidden])')) return;
        if (location.hash === '#student-updates') refresh?.click();
        else {
            document.querySelector('.gp-refresh-banner').hidden = false;
            window.setTimeout(() => location.reload(), 150);
        }
    }, {passive:true});

    const preferences = document.querySelectorAll('[data-pref-tab]');
    preferences.forEach(button => button.addEventListener('click', () => {
        preferences.forEach(tab => {
            tab.setAttribute('aria-pressed', String(tab === button));
            document.getElementById(tab.getAttribute('aria-controls')).hidden = tab !== button;
        });
    }));
    for (const [id, key] of [['gpTheme', 'guardianTheme'], ['gpHomeDensity', 'homeDensity'], ['gpTextSize', 'textSize']]) {
        const select = document.getElementById(id);
        const storageKey = 'bcp-guardian-' + key;
        try {
            const saved = localStorage.getItem(storageKey);
            if (Array.from(select.options).some(option => option.value === saved)) select.value = saved;
        } catch {
            // The preferences remain usable for this visit.
        }
        document.documentElement.dataset[key] = select.value;
        select.addEventListener('change', () => {
            document.documentElement.dataset[key] = select.value;
            const status = document.getElementById('gpPreferencesStatus');
            try {
                localStorage.setItem(storageKey, select.value);
                status.textContent = 'Saved on this device.';
            } catch {
                status.textContent = 'Applied for this visit.';
            }
        });
    }

    const settings = document.getElementById('gpNotificationSettings');
    const notificationStatus = document.getElementById('gpNotificationSettingsStatus');
    function displayNotificationSettings(message) {
        settings.hidden = message.supported === false;
        notificationStatus.textContent = message.supported === false
            ? 'Background call alerts are unavailable in this app build.'
            : message.opened === false
            ? 'Open Settings → Apps → BCP Guardian → Notifications on your phone.'
            : message.enabled ? 'Android call notifications are allowed.' : 'Android call notifications are turned off.';
    }
    document.addEventListener('guardian-notification-settings', event => displayNotificationSettings(event.detail));
    settings.addEventListener('click', () => window.GuardianAndroid?.postMessage('notification-settings'));
    if (window.GuardianAndroid && !document.querySelector('[data-guardian-calls]')) {
        window.GuardianAndroid.onmessage = event => {
            try {
                const message = JSON.parse(event.data);
                if (message.notificationSettings) displayNotificationSettings(message);
            } catch {
                // Ignore messages unrelated to this app's settings.
            }
        };
        window.GuardianAndroid.postMessage('ready');
    }

    const signOutDialog = document.getElementById('gpSignOutConfirm');
    let pendingSignOut;
    let signOutConfirmed = false;
    document.querySelectorAll('[data-gp-sign-out]').forEach(form => {
        form.addEventListener('submit', event => {
            if (signOutConfirmed) return;
            event.preventDefault();
            event.stopImmediatePropagation();
            pendingSignOut = {form, button: event.submitter || form.querySelector('button')};
            signOutDialog.querySelector('p').textContent = form.dataset.gpSignOut === 'other'
                ? 'Your other sessions will end. This device will stay signed in.'
                : 'You’ll need to sign in again to see student records and receive calls here.';
            signOutDialog.returnValue = 'cancel';
            signOutDialog.showModal();
        });
    });
    signOutDialog.addEventListener('close', () => {
        if (signOutDialog.returnValue === 'confirm' && pendingSignOut) {
            signOutConfirmed = true;
            pendingSignOut.form.requestSubmit(pendingSignOut.button);
            signOutConfirmed = false;
        }
        pendingSignOut = null;
    });

    const otherDevices = document.querySelector('[data-gp-other-devices]');
    const deviceStatus = document.getElementById('gpOtherDevicesStatus');
    otherDevices.addEventListener('submit', async event => {
        event.preventDefault();
        const button = event.submitter || otherDevices.querySelector('button');
        if (button.disabled) return;
        button.disabled = true;
        deviceStatus.textContent = '';
        try {
            const data = new FormData(otherDevices);
            data.set('action', button.value);
            const result = await fetch(otherDevices.getAttribute('action'), {
                method:'POST', headers:{Accept:'application/json'}, body:data,
            });
            if (!result.ok || result.redirected) throw new Error('Session unavailable');
            const payload = await result.json();
            deviceStatus.textContent = payload.message;
        } catch {
            deviceStatus.textContent = 'Could not sign out other devices. Try again or sign in again.';
        } finally {
            button.disabled = false;
        }
    });
})();
