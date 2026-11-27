(() => {
    'use strict';
    const get = id => document.getElementById(id);
    const filters = get('auditFilters');
    if (!filters) return;
    const url = document.body.dataset.apiBase.replace(/\/?$/, '/') + 'audit-logs.php';
    const tableBody = get('logBody');
    const count = get('auditCount');
    const message = get('auditMessage');
    const dialog = get('detailModal');
    const detailStatus = get('auditDetailStatus');
    const detailMeta = get('detailMeta');
    const note = get('auditRecordedNote');
    const changes = get('auditChanges');
    let activeList, activeDetail, opener;
    let page = 1, pages = 1;
    let applied = new URLSearchParams();

    function node(tag, label, cssClass) {
        const element = document.createElement(tag);
        if (label !== undefined) element.textContent = label;
        if (cssClass) element.className = cssClass;
        return element;
    }

    async function request(params, signal) {
        const response = await fetch(url + '?' + params, {signal, cache: 'no-store'});
        const result = await response.json();
        if (!result.success) throw new Error(result.message || 'The audit log is unavailable.');
        return result;
    }

    function actor(event) {
        if (event.user_name) return event.user_name;
        if (event.user_email) return event.user_email;
        if (event.user_id) return 'Account #' + event.user_id;
        return event.action === 'login_failed' ? 'Unauthenticated' : 'No signed-in actor';
    }
    const date = new Intl.DateTimeFormat('en-PH', {dateStyle:'medium', timeZone:'UTC'});
    const time = new Intl.DateTimeFormat('en-PH', {timeStyle:'medium', timeZone:'UTC'});
    function when(value) {
        const d = new Date(String(value).replace(' ', 'T').replace(/Z$/, '') + 'Z');
        return Number.isNaN(d.getTime()) ? [value || '—', ''] : [date.format(d), time.format(d)];
    }
    function tone(action) {
        if (/failed|disable|delete|revoke|denied/.test(action)) return 'warn';
        if (/created?|approved?|enabled?|success/.test(action)) return 'good';
        if (/^login|^logout|^otp|password|privacy/.test(action)) return 'secure';
        return 'info';
    }
    function row(event) {
        const tr = node('tr');
        const heading = node('th');
        heading.scope = 'row';
        heading.append(node('span', event.action_label, 'audit-event tone-' + tone(event.action)), node('small', 'Event #' + event.id));
        tr.append(heading);
        const account = node('td', actor(event));
        if (event.user_email && event.user_email !== event.user_name) account.append(node('small', event.user_email));
        const target = node('td', event.target_name || (event.table_name ? event.table_name.replaceAll('_', ' ') : '—'));
        if (event.record_id !== null) target.append(node('small', 'Record #' + event.record_id));
        const [day, clock] = when(event.created_at);
        const timestamp = node('td', day);
        if (clock) timestamp.append(node('small', clock));
        const details = node('td');
        const button = node('button', 'View details', 'uw-reset audit-view');
        button.type = 'button';
        button.setAttribute('aria-label', 'View details for event ' + event.id);
        button.addEventListener('click', () => openDetail(event, button));
        details.append(button);
        tr.append(account,target,timestamp,details);
        return tr;
    }

    async function loadList(requestedPage) {
        activeList?.abort();
        const task = new AbortController();
        activeList = task;
        const params = new URLSearchParams(applied);
        params.set('page', requestedPage);
        count.textContent = 'Loading events…';
        tableBody.replaceChildren();
        message.hidden = false;
        message.textContent = 'Loading events…';
        get('auditPrevious').disabled = get('auditNext').disabled = true;
        get('auditPage').textContent = '';
        try {
            const {data, meta} = await request(params, task.signal);
            if (task.signal.aborted) return;
            page = meta.page;
            pages = meta.pages;
            tableBody.replaceChildren(...data.map(row));
            message.hidden = data.length > 0;
            if (!data.length) message.textContent = 'No events match these filters.';
            const from = (page - 1) * meta.limit + 1;
            count.textContent = data.length ? from.toLocaleString() + '–' + (from + data.length - 1).toLocaleString()
                + ' of ' + meta.total.toLocaleString() + ' events' : '0 matching events';
            get('auditPage').textContent = 'Page ' + page.toLocaleString() + ' of ' + pages.toLocaleString();
            get('auditPrevious').disabled = page <= 1;
            get('auditNext').disabled = page >= pages;
        } catch (error) {
            if (task.signal.aborted) return;
            count.textContent = 'Results unavailable';
            message.textContent = error.message || 'Could not load events. Use Refresh to try again.';
        }
    }

    async function loadFilters() {
        try {
            const {data} = await request(new URLSearchParams({meta:'1'}));
            const users = get('userFilter');
            const actions = get('actionFilter');
            while (users.options.length > 2) users.remove(2);
            while (actions.options.length > 1) actions.remove(1);
            for (const user of data.users) users.add(new Option(user.full_name || 'Account #' + user.user_id, user.user_id));
            for (const action of data.actions) actions.add(new Option(action.label, action.action));
            users.value = applied.get('user') || '';
            actions.value = applied.get('action') || '';
            get('auditMetaNotice').hidden = true;
        } catch {
            get('auditMetaNotice').textContent = 'Account and action options could not load. Refresh to retry.';
            get('auditMetaNotice').hidden = false;
        }
    }

    function valueText(value) {
        if (value === null) return 'None';
        if (typeof value === 'boolean') return value ? 'Yes' : 'No';
        if (typeof value === 'object') return JSON.stringify(value, null, 2);
        return String(value);
    }
    function renderChanges(event) {
        function fields(value) {
            if (value === null || value === undefined) return {};
            return typeof value === 'object' && !Array.isArray(value) ? value : {'Value':value};
        }
        const before = fields(event.old_values);
        const after = fields(event.new_values);
        const keys = [...new Set([...Object.keys(before), ...Object.keys(after)])];
        const host = get('detailValues');
        host.replaceChildren();
        changes.hidden = false;
        if (!keys.length) {
            host.append(node('p', 'No before or after values were recorded for this event.', 'audit-no-values'));
            return;
        }
        for (const key of keys) {
            const group = node('section',undefined,'audit-change');
            group.append(node('h4', key.replaceAll('_',' ')));
            for (const [label, values] of [['Before', before], ['After', after]]) {
                const column = node('div',undefined,'audit-value');
                column.append(node('strong',label),node('pre',Object.hasOwn(values,key) ? valueText(values[key]) : 'Not recorded'));
                group.append(column);
            }
            host.append(group);
        }
    }
    async function openDetail(event, button) {
        opener = button;
        get('auditEventNumber').textContent = 'AUDIT EVENT #' + event.id;
        get('auditDetailTitle').textContent = event.action_label;
        detailMeta.hidden = note.hidden = changes.hidden = true;
        detailStatus.textContent = 'Loading event details…';
        get('auditDetailBody').scrollTop = 0;
        if (!dialog.open) dialog.showModal();
        activeDetail?.abort();
        const task = new AbortController();
        activeDetail = task;
        try {
            const {data} = await request(new URLSearchParams({id:event.id}), task.signal);
            if (task.signal.aborted) return;
            const [day, clock] = when(data.created_at);
            const facts = {
                'Actor': actor(data),
                'Target': [data.target_name || data.table_name?.replaceAll('_',' '), data.record_id !== null ? 'Record #' + data.record_id : ''].filter(Boolean).join(' · ') || '—',
                'Recorded at': [day,clock].filter(Boolean).join(' · '),
                'IP address': data.ip_address || '—'
            };
            detailMeta.replaceChildren(...Object.entries(facts).map(([label, value]) => {
                const cell = node('div'); cell.append(node('dt',label),node('dd',value)); return cell;
            }));
            detailMeta.hidden = false;
            if (data.details !== null) {
                note.querySelector('div').replaceChildren(node('pre',valueText(data.details)));
                note.hidden = false;
            }
            renderChanges(data);
            detailStatus.textContent = '';
        } catch (error) {
            if (!task.signal.aborted) detailStatus.textContent = error.message || 'Could not load this event.';
        }
    }

    dialog.addEventListener('close', () => {
        activeDetail?.abort();
        if (opener?.isConnected) opener.focus();
    });
    filters.addEventListener('submit', event => {
        event.preventDefault();
        applied = new URLSearchParams();
        for (const [key,value] of new FormData(filters)) if (value.trim()) applied.set(key,value.trim());
        loadList(1);
    });
    get('auditReset').addEventListener('click', () => {
        filters.reset();
        applied = new URLSearchParams();
        loadList(1);
        get('logSearch').focus();
    });
    get('auditRefresh').addEventListener('click', () => { loadList(1); loadFilters(); });
    get('auditPrevious').addEventListener('click', () => loadList(page - 1));
    get('auditNext').addEventListener('click', () => loadList(page + 1));
    loadFilters();
    loadList(1);
})();
