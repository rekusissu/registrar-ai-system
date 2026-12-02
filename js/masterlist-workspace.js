(() => {
    const get = id => document.getElementById(id);
    const root = get('termMasterlist');
    if (!root) return;
    const api = '../api/masterlist.php';
    const admin = root.dataset.manage === '1';
    const token = document.querySelector('meta[name="csrf-token"]')?.content;
    const pageSize = 25;
    const campuses = {'quezon-city': 'Quezon City', bulacan: 'Bulacan'};
    const terms = {'1st': 'First semester', '2nd': 'Second semester', summer: 'Summer'};
    const filters = ['tmProgram', 'tmLevel', 'tmSection'];
    const state = {period: null, data: null, view: 'enrolled', page: 0, request: 0};

    async function request(task, data, write = false) {
        const params = new URLSearchParams({task, ...(!write && data)});
        const options = write ? {method: 'POST', headers: {'Content-Type': 'application/json', 'X-CSRF-Token': token},
            body: JSON.stringify(data)} : {};
        const response = await fetch(api + '?' + params, options);
        const result = await response.json();
        if (!response.ok || !result.success) throw new Error(result.message || 'The roster request could not be completed.');
        return result;
    }

    function feedback(message) {
        const node = get('tmFeedback');
        node.textContent = message;
        node.hidden = !message;
    }

    function periodName(period) {
        return [campuses[period.campus], period.school_year, terms[period.term]].join(' · ');
    }

    function selectOptions(id, values, firstLabel, labelFor = value => value) {
        const select = get(id);
        const previous = select.value;
        select.replaceChildren(new Option(firstLabel, ''), ...values.map(value => new Option(labelFor(value), value)));
        select.value = values.map(String).includes(previous) ? previous : '';
    }

    function tableCell(row, text) {
        const cell = row.insertCell();
        cell.textContent = text;
        return cell;
    }

    function studentCell(row, student) {
        const cell = row.insertCell();
        if (student.student_name) {
            const name = document.createElement('strong');
            const number = document.createElement('small');
            name.textContent = student.student_name;
            number.textContent = student.student_number;
            cell.append(name, number);
        } else {
            cell.textContent = student.student_number;
        }
    }

    function renderRoster() {
        const data = state.data;
        if (!data) return;
        const q = get('tmSearch').value.trim().toLocaleLowerCase();
        const [program, level, section] = filters.map(id => get(id).value);
        const enrolled = data.rows.filter(row => row.enrollment_status === 'enrolled');
        const awaiting = enrolled.filter(row => !row.section);
        const movements = data.rows.filter(row => row.enrollment_status !== 'enrolled');
        const views = {enrolled, awaiting, movements, issues: data.issues};
        get('tmEnrolledCount').textContent = enrolled.length;
        get('tmAwaitingCount').textContent = awaiting.length;
        get('tmMovementCount').textContent = movements.length;
        get('tmIssueCount').textContent = data.issues.length;
        const isIssue = state.view === 'issues';
        const visible = views[state.view].filter(row =>
            (!program || row.program_code === program) && (!level || row.year_level === level)
            && (!section || row.section === section)
            && (!q || [row.student_name, row.student_number].some(value => value?.toLocaleLowerCase().includes(q))));
        const headers = isIssue ? ['Student','Program / strand','Department','Discrepancy','Effect']
            : ['Student','Program / strand','Level','Section','Enrollment'];
        get('tmTableHead').rows[0].replaceChildren(...headers.map(label => {
            const cell = document.createElement('th');
            cell.scope = 'col';
            cell.textContent = label;
            return cell;
        }));
        const body = get('tmRows');
        body.replaceChildren();
        const first = state.page * pageSize;
        if (!visible.length) {
            const cell = tableCell(body.insertRow(), data.feeds.enrollment
                ? (isIssue ? 'No discrepancies match this view.' : 'No students match this view.')
                : 'Waiting for the confirmed enrollment roster from Enrollment.');
            cell.colSpan = 5;
            cell.className = 'tm-empty';
        }
        for (const entry of visible.slice(first, first + pageSize)) {
            const row = body.insertRow();
            studentCell(row, entry);
            tableCell(row, entry.program_code);
            if (isIssue) {
                tableCell(row, entry.owner);
                tableCell(row, entry.message);
                tableCell(row, entry.blocking ? 'Review required' : 'Can publish');
            } else {
                tableCell(row, Number(entry.year_level) >= 11 ? 'Grade ' + entry.year_level : 'Year ' + entry.year_level);
                const cell = tableCell(row, entry.section || (entry.enrollment_status === 'enrolled' ? 'Awaiting section' : '—'));
                if (entry.section) cell.className = 'tm-mono';
                tableCell(row, {enrolled: 'Enrolled', withdrawn: 'Withdrawn', transferred: 'Transferred'}[entry.enrollment_status]);
            }
        }
        get('tmRowCount').textContent = visible.length ? (first + 1) + '–' + Math.min(first + pageSize, visible.length) + ' of ' + visible.length : '0 records';
        get('tmPrev').disabled = state.page === 0;
        get('tmNext').disabled = first + pageSize >= visible.length;
        get('tmExports').hidden = !data.version || !visible.length || state.view === 'issues' || state.view === 'movements';
        if (!get('tmExports').hidden) {
            const report = {task: 'report', ...state.period, version: data.version, program, level, section, q,
                awaiting: state.view === 'awaiting' ? '1' : '0'};
            get('tmCsv').href = api + '?' + new URLSearchParams({...report, format: 'csv'});
            get('tmPrint').href = api + '?' + new URLSearchParams({...report, format: 'print'});
        }
        if (admin) get('tmPublishOpen').disabled = !!data.version || !data.feeds.enrollment
            || !enrolled.length || data.issues.some(issue => issue.blocking);
    }

    function setView(view) {
        state.view = view;
        state.page = 0;
        document.querySelectorAll('[data-tm-view]').forEach(button =>
            button.setAttribute('aria-pressed', String(button.dataset.tmView === view)));
        renderRoster();
    }

    function resetRoster() {
        state.data = null;
        get('tmExports').hidden = true;
        ['tmEnrolledCount','tmAwaitingCount','tmMovementCount','tmIssueCount'].forEach(id => { get(id).textContent = '0'; });
        ['tmEnrollment','tmScheduling'].forEach(id => { get(id).textContent = 'Loading department feed…'; });
        get('tmPublication').textContent = '';
        get('tmRosterTitle').textContent = 'Working roster';
        get('tmRosterMeta').textContent = '';
        get('tmRowCount').textContent = '';
        get('tmPrev').disabled = get('tmNext').disabled = true;
        const body = get('tmRows');
        body.replaceChildren();
        const cell = tableCell(body.insertRow(), 'Loading roster…');
        cell.colSpan = 5;
        cell.className = 'tm-empty';
        get('tmRefresh').disabled = true;
        if (admin) get('tmPublishOpen').disabled = true;
    }

    async function load(period, version = '', invalidateFilters = false) {
        const sequence = ++state.request;
        resetRoster();
        feedback('');
        try {
            const data = await request('roster', {...period, version});
            if (sequence !== state.request) return;
            state.period = period;
            state.data = data;
            state.page = 0;
            if (invalidateFilters) ['tmSearch', ...filters].forEach(id => { get(id).value = ''; });
            const allRows = [...data.rows, ...data.issues];
            const unique = (key, rows = allRows) => [...new Set(rows.map(row => row[key]).filter(Boolean))].sort((a,b) => a.localeCompare(b, undefined, {numeric: true}));
            selectOptions('tmProgram', unique('program_code'), 'All programs');
            selectOptions('tmLevel', unique('year_level'), 'All levels', value => (Number(value) >= 11 ? 'Grade ' : 'Year ') + value);
            selectOptions('tmSection', unique('section', data.rows), 'All sections');
            selectOptions('tmVersion', data.versions.map(row => row.version), 'Current working roster', value => 'Published v' + value);
            get('tmVersion').value = data.version || '';
            get('tmPublication').textContent = data.versions.length
                ? 'Latest v' + data.versions[0].version + ' · ' + data.versions[0].published_at
                : 'Nothing published for this period';
            for (const [source, id] of [['enrollment','tmEnrollment'], ['scheduling','tmScheduling']]) {
                const feed = data.feeds[source];
                get(id).textContent = feed
                    ? 'Last received ' + feed.imported_at + ' · Revision ' + feed.revision
                        + (feed.row_count === undefined ? '' : ' · ' + feed.row_count + ' records')
                    : data.connections[source] ? 'Waiting for the first sync' : 'Connection not configured';
            }
            get('tmRosterTitle').textContent = data.version ? 'Published masterlist v' + data.version : 'Working roster';
            get('tmRosterMeta').textContent = periodName(period);
            get('tmRefresh').disabled = false;
            setView('enrolled');
            history.replaceState(null, '', '?' + new URLSearchParams({...period, ...(version ? {version} : {})}));
        } catch (error) {
            if (sequence === state.request) {
                feedback(error.message);
                get('tmRows').rows[0].cells[0].textContent = 'Roster unavailable.';
                get('tmEnrollment').textContent = get('tmScheduling').textContent = 'Feed status unavailable';
                get('tmRefresh').disabled = false;
            }
        }
    }

    const selectedPeriod = () => ({campus: get('tmCampus').value, school_year: get('tmYear').value.trim(), term: get('tmTerm').value});
    get('tmPeriod').addEventListener('submit', event => {
        event.preventDefault();
        load(selectedPeriod(), '', true);
    });
    get('tmRefresh').addEventListener('click', () => load(state.period || selectedPeriod(), get('tmVersion').value));
    get('tmVersion').addEventListener('change', () => {
        if (state.period) load(state.period, get('tmVersion').value);
    });
    root.querySelectorAll('[data-tm-view]').forEach(button => button.addEventListener('click', () => setView(button.dataset.tmView)));
    ['tmSearch', ...filters].forEach(id => get(id).addEventListener(id === 'tmSearch' ? 'input' : 'change', () => {
        state.page = 0;
        renderRoster();
    }));
    get('tmPrev').addEventListener('click', () => { state.page--; renderRoster(); });
    get('tmNext').addEventListener('click', () => { state.page++; renderRoster(); });

    if (admin) {
        const publishDialog = get('tmPublish');
        publishDialog.querySelector('[data-tm-close]').addEventListener('click', () => publishDialog.close());
        get('tmPublishOpen').addEventListener('click', () => {
            get('tmPublishPeriod').textContent = periodName(state.period);
            get('tmPublishError').textContent = '';
            const enrolled = state.data.rows.filter(row => row.enrollment_status === 'enrolled');
            const awaiting = enrolled.filter(row => !row.section).length;
            get('tmPublishSummary').textContent = enrolled.length + ' enrolled students · ' + awaiting + ' awaiting final section';
            publishDialog.showModal();
        });
        get('tmPublishButton').addEventListener('click', async event => {
            event.currentTarget.disabled = true;
            const button = event.currentTarget;
            const period = state.period;
            const feeds = state.data.feeds;
            try {
                const result = await request('publish', {...period, feed_ids: [Number(feeds.enrollment?.id || 0),
                    Number(feeds.scheduling?.id || 0)]}, true);
                publishDialog.close();
                await load(period, result.version);
                feedback(result.message);
            } catch (error) {
                get('tmPublishError').textContent = error.message;
            } finally {
                button.disabled = false;
            }
        });
    }

    const query = new URLSearchParams(location.search);
    const now = new Date();
    const startYear = now.getMonth() >= 5 ? now.getFullYear() : now.getFullYear() - 1;
    const fallback = {campus: 'quezon-city', school_year: startYear + '-' + (startYear + 1), term: '1st'};
    request('periods').then(({periods}) => {
        get('tmYears').replaceChildren(...[...new Set(periods.map(row => row.school_year))].map(year => new Option(year)));
        return periods[0] || fallback;
    }).catch(() => fallback).then(period => {
        get('tmCampus').value = campuses[query.get('campus')] ? query.get('campus') : period.campus;
        get('tmYear').value = query.get('school_year') || period.school_year;
        get('tmTerm').value = terms[query.get('term')] ? query.get('term') : period.term;
        if (!state.request) load(selectedPeriod(), query.get('version') || '');
    });
})();
