(() => {
    const tabs = document.querySelectorAll('.gp-app-tabs a');
    function updateTabs() {
        const section = location.hash;
        const current = ['#call-history','#student-updates'].includes(section) ? section
            : ['#academics','#events','#activity'].includes(section) ? '#academics'
            : ['', '#overview'].includes(section) ? '#overview' : '#app-more';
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
            dashboard?.animate([{opacity:.72, transform:'translateY(4px)'},{opacity:1, transform:'none'}],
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
        empty.textContent = select.value === 'all' ? 'Student updates will appear here.' : 'No updates match this filter.';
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
