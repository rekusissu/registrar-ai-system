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
    window.addEventListener('hashchange', updateTabs);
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
        section.querySelector('[data-gp-filter-empty]').hidden = count !== 0;
    }

    document.querySelectorAll('[data-gp-list-filter]').forEach(select => {
        select.addEventListener('change', () => applyFilter(select));
        applyFilter(select);
    });

    const refresh = document.getElementById('gpRefreshUpdates');
    refresh?.addEventListener('click', async () => {
        const updates = refresh.closest('[data-gp-updates-url]');
        const status = document.getElementById('gpRefreshStatus');
        refresh.disabled = true;
        status.hidden = false;
        status.textContent = 'Refreshing…';
        try {
            const response = await fetch(updates.dataset.gpUpdatesUrl, {cache:'no-store'});
            if (!response.ok || response.redirected) throw new Error('Updates unavailable');
            const result = new DOMParser().parseFromString(await response.text(), 'text/html')
                .querySelector('[data-gp-update-results]');
            if (!result) throw new Error('Updates unavailable');
            updates.querySelector('[data-gp-update-results]').replaceChildren(...result.childNodes);
            applyFilter(updates.querySelector('[data-gp-list-filter]'));
            status.textContent = 'Updates refreshed.';
        } catch {
            status.textContent = 'Could not refresh updates. Try again.';
        } finally {
            refresh.disabled = false;
        }
    });

    const settings = document.getElementById('gpNotificationSettings');
    const notificationStatus = document.getElementById('gpNotificationSettingsStatus');
    function displayNotificationSettings(message) {
        settings.hidden = false;
        notificationStatus.textContent = message.opened === false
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
