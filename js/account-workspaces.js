(() => {
    'use strict';
    const byId = id => document.getElementById(id);
    const api = document.body.dataset.apiBase.replace(/\/?$/, '/') ;
    function el(tag, text, className) {
        const element = document.createElement(tag);
        if (text !== undefined) element.textContent = text;
        if (className) element.className = className;
        return element;
    }
    const human = value => String(value ?? '').replaceAll('_', ' ');
    const roleLabel = value => human(value).replace(/\b\w/g, char => char.toUpperCase());

    function exportHistory() {
        const data = JSON.parse(byId('exData').textContent);
        const body = byId('exRows');
        const dialog = byId('exDialog');
        const detail = byId('exDetail');
        const query = byId('exSearch');
        const statusFilter = byId('exStatus');
        const formatFilter = byId('exFormat');
        const cards = [...document.querySelectorAll('[data-export-status]')];
        let trigger;
        const descriptions = {
            authorized: ['Password verified', 'The account password was verified for this export.'],
            initiated: ['Request initiated', 'The export or print action started. This event does not confirm that a file was saved.'],
            denied: ['Confirmation denied', 'The password check did not authorize this request.']
        };

        function showDialog(title, button, content) {
            trigger = button;
            byId('exDialogTitle').textContent = title;
            detail.replaceChildren(...content);
            detail.scrollTop = 0;
            dialog.showModal();
        }

        function statusChip(eventStatus) {
            const tone = {authorized: 'secure', initiated: 'good', denied: 'warn'}[eventStatus] || 'info';
            return el('span', descriptions[eventStatus]?.[0] || human(eventStatus), 'audit-event tone-' + tone);
        }

        function showEvent(entry, button) {
            const list = el('dl', undefined, 'audit-facts');
            const facts = [
                ['Report', entry.report_name], ['Requested by', entry.actor_name],
                ['Role', roleLabel(entry.actor_role)], ['Format', entry.format],
                ['Recorded at', entry.created_at], ['Initiated at', entry.initiated_at],
                ['IP address', entry.ip_address], ['Resource', entry.resource]
            ];
            for (const [label, value] of facts) {
                const item = el('div');
                item.append(el('dt', label), el('dd', value || 'Not recorded'));
                list.append(item);
            }
            showDialog('Export event', button, [
                statusChip(entry.status),
                el('p', descriptions[entry.status]?.[1] || 'Recorded export event.', 'ac-detail-note'),
                list
            ]);
        }

        function render() {
            const q = query.value.trim().toLowerCase();
            const results = data.filter(entry => (
                !q || [entry.report_name, entry.actor_name, entry.resource].some(value => String(value ?? '').toLowerCase().includes(q))
            ) && (!statusFilter.value || entry.status === statusFilter.value) &&
                (!formatFilter.value || entry.format === formatFilter.value));
            cards.forEach(card => card.setAttribute('aria-pressed', String(card.dataset.exportStatus === statusFilter.value)));
            byId('exCount').textContent = results.length + ' of ' + data.length + ' events shown';
            byId('exEmpty').hidden = results.length > 0;
            const rows = results.map(entry => {
                const row = el('tr');
                const title = el('th');
                title.scope = 'row';
                title.append(el('strong', entry.report_name || 'Untitled report'), el('small', entry.format));
                const person = el('td', entry.actor_name || '—');
                person.append(el('small', roleLabel(entry.actor_role)));
                const outcome = el('td');
                outcome.append(statusChip(entry.status));
                const stamp = String(entry.created_at || '').split(' ');
                const when = el('td', stamp[0] || '—');
                if (stamp[1]) when.append(el('small', stamp[1]));
                const action = el('td');
                const button = el('button', 'View details', 'uw-reset audit-view');
                button.type = 'button';
                button.setAttribute('aria-label', 'View export details for ' + entry.report_name);
                button.addEventListener('click', () => showEvent(entry, button));
                action.append(button);
                row.append(title, person, outcome, when, action);
                return row;
            });
            body.replaceChildren(...rows);
        }
        for (const card of cards) card.addEventListener('click', () => {
            statusFilter.value = card.dataset.exportStatus;
            statusFilter.dispatchEvent(new Event('change', {bubbles:true}));
        });
        query.addEventListener('input', render);
        statusFilter.addEventListener('change', render);
        formatFilter.addEventListener('change', render);
        byId('exReset').addEventListener('click', () => {
            query.value = '';
            for (const filter of [statusFilter, formatFilter]) {
                filter.value = '';
                filter.dispatchEvent(new Event('change', {bubbles:true}));
            }
            query.focus();
        });
        byId('exHelp').addEventListener('click', event => {
            showDialog('Export status guide', event.currentTarget, Object.entries(descriptions).map(([key, [, description]]) => {
                const section = el('section', undefined, 'audit-note');
                section.append(statusChip(key), el('p', description, 'ac-detail-note'));
                return section;
            }));
        });
        dialog.addEventListener('close', () => trigger?.focus());
        render();
    }

    async function programAssignments() {
        const form = byId('paForm');
        const accountSelect = byId('paUser');
        const search = byId('paSearch');
        const list = byId('paPrograms');
        const message = byId('paMessage');
        const categories = [...form.querySelectorAll('[data-pa-filter]')];
        const save = byId('paSave');
        const reset = byId('paReset');
        let accounts = [], programs = [];
        let account, selected = new Set(), category = 'all', saving = false;

        async function fetchAssignments(options) {
            const response = await fetch(api + 'program-assignments.php', options);
            const result = await response.json();
            if (!result.success) throw new Error(result.message || 'Program access is unavailable.');
            return result;
        }

        function difference() {
            const before = new Set(account?.programs || []);
            return {
                added: [...selected].filter(code => !before.has(code)).length,
                removed: [...before].filter(code => !selected.has(code)).length
            };
        }

        function updateActions() {
            const {added,removed} = difference();
            const pending = added + removed;
            byId('paCount').textContent = selected.size + ' selected';
            byId('paChangeCount').textContent = pending
                ? [added && added + ' to add', removed && removed + ' to remove'].filter(Boolean).join(' · ')
                : 'No unsaved changes';
            save.disabled = !account || saving || !pending;
            reset.disabled = !account || saving || !pending;
        }

        function renderPrograms() {
            const q = search.value.trim().toLowerCase();
            const items = programs.filter(([code,label]) => (
                (code + ' ' + label).toLowerCase().includes(q)
                && (category === 'all' || (category === 'shs' && /SHS/i.test(code))
                    || (category === 'college' && !/SHS/i.test(code))
                    || (category === 'selected' && selected.has(code)))
            ));
            list.replaceChildren();
            if (!account || !items.length) {
                list.append(el('p', account ? 'No programs match this view.' : 'Choose an account to view programs.', 'uw-empty'));
                return;
            }
            for (const [code,label] of items) {
                const option = el('label', undefined, 'ac-program-option');
                const checkbox = el('input');
                checkbox.type = 'checkbox';
                checkbox.value = code;
                checkbox.checked = selected.has(code);
                checkbox.disabled = saving;
                option.append(checkbox, el('span', code, 'ac-program-code'), el('span', label, 'ac-program-name'));
                list.append(option);
            }
        }

        function chooseAccount(next) {
            account = next;
            selected = new Set(account?.programs || []);
            const identity = byId('paIdentity');
            identity.hidden = !account;
            if (account) {
                const name = account.full_name || 'Account #' + account.id;
                const initials = Array.from(name.split(/\s+/).slice(0,2), part => part[0]).join('').toUpperCase();
                const text = el('div');
                text.append(el('strong', name), el('small', [account.username, roleLabel(account.role)].filter(Boolean).join(' · ')));
                identity.replaceChildren(el('span', initials, 'uw-avatar'), text);
            }
            message.textContent = '';
            updateActions();
            renderPrograms();
        }
        accountSelect.addEventListener('change', () => {
            const {added,removed} = difference();
            if (added + removed && !confirm('Discard the unsaved program changes for this account?')) {
                accountSelect.value = String(account.id);
                accountSelect.dispatchEvent(new Event('input', {bubbles:true}));
                return;
            }
            chooseAccount(accounts.find(entry => String(entry.id) === accountSelect.value));
        });
        search.addEventListener('input', renderPrograms);
        categories.forEach(button => button.addEventListener('click', () => {
            category = button.dataset.paFilter;
            categories.forEach(item => item.setAttribute('aria-pressed', String(item === button)));
            renderPrograms();
        }));
        list.addEventListener('change', event => {
            const checkbox = event.target;
            if (!checkbox.matches('input[type="checkbox"]')) return;
            if (checkbox.checked) selected.add(checkbox.value);
            else selected.delete(checkbox.value);
            message.textContent = '';
            updateActions();
            if (category === 'selected' && !checkbox.checked) {
                renderPrograms();
                list.querySelector('input')?.focus();
            }
        });
        reset.addEventListener('click', () => chooseAccount(account));
        form.addEventListener('submit', async event => {
            event.preventDefault();
            if (save.disabled) return;
            saving = true;
            accountSelect.disabled = true;
            updateActions();
            list.querySelectorAll('input').forEach(input => input.disabled = true);
            message.textContent = 'Saving program access…';
            try {
                const codes = [...selected];
                await fetchAssignments({
                    method: 'POST',
                    headers: {'Content-Type':'application/json','X-CSRF-Token':document.querySelector('meta[name=csrf-token]').content},
                    body: JSON.stringify({user_id:Number(account.id),programs:codes})
                });
                account.programs = codes;
                message.textContent = 'Program access saved.';
            } catch (error) {
                message.textContent = error.message;
            } finally {
                saving = false;
                accountSelect.disabled = false;
                updateActions();
                list.querySelectorAll('input').forEach(input => input.disabled = false);
            }
        });

        try {
            const data = await fetchAssignments();
            accounts = data.users;
            programs = Object.entries(data.programs || {});
            accountSelect.replaceChildren(...accounts.map(entry => new Option(entry.full_name, entry.id)));
            if (!accounts.length) {
                accountSelect.append(new Option('No accounts available', ''));
                list.replaceChildren(el('p','No accounts are available for assignment.','uw-empty'));
                return;
            }
            accountSelect.disabled = search.disabled = false;
            categories.forEach(button => button.disabled = false);
            chooseAccount(accounts[0]);
        } catch (error) {
            accountSelect.replaceChildren(new Option('Accounts unavailable',''));
            list.replaceChildren(el('p', error.message + ' Refresh the page to try again.', 'uw-empty'));
        }
    }

    if (byId('exportWorkspace')) exportHistory();
    if (byId('programWorkspace')) programAssignments();
})();
