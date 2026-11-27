(() => {
    'use strict';
    const dialog = document.getElementById('rfidDistributionModal');
    if (!dialog) return;
    const find = selector => dialog.querySelector(selector);
    const pages = Object.fromEntries([...dialog.querySelectorAll('[data-rd-page]')].map(page => [page.dataset.rdPage, page]));
    const primary = find('#applyRfidDistributionBtn');
    const back = find('[data-rd-back]');
    const cancel = find('[data-rd-cancel]');
    const close = find('.rd-close');
    const body = find('.rd-body');
    const notice = find('[data-rd-notice]');
    const summaryState = find('[data-rd-state]');
    const search = find('#rdPairSearch');
    const selectShown = find('[data-rd-all]');
    const pairs = find('[data-rd-pairs]');
    const selected = new Set();
    const endpoint = new URL('../api/rfid.php', location.href);
    let assignments = [];
    let shown = [];
    let previewRequest;
    let saving = false;
    let needsPageReload = false;
    let stage = 'loading';
    let launcher;

    function node(tag, content, className) {
        const element = document.createElement(tag);
        if (content !== undefined) element.textContent = content;
        if (className) element.className = className;
        return element;
    }

    function icon(name) {
        const element = node('i', undefined, 'fas fa-' + name);
        element.setAttribute('aria-hidden', 'true');
        return element;
    }

    function number(value) {
        return (Number(value) || 0).toLocaleString();
    }

    function setNotice(message) {
        notice.textContent = message;
        notice.hidden = !message;
    }

    function updateFooter() {
        const count = selected.size;
        find('[data-rd-count]').textContent = number(count) + ' selected';
        find('[data-rd-hint]').textContent = stage === 'review'
            ? 'These pairs will be applied together.'
            : 'Cards are assigned only when you confirm.';
        back.hidden = stage !== 'review';
        back.disabled = saving;
        cancel.hidden = stage === 'result';
        cancel.disabled = close.disabled = saving;
        primary.hidden = !['select', 'review', 'result'].includes(stage);
        primary.disabled = stage !== 'result' && (!count || saving);
        if (stage === 'select') primary.replaceChildren('Review selected ', icon('arrow-right'));
        if (stage === 'review') {
            primary.replaceChildren(icon(saving ? 'spinner fa-spin' : 'check'),
                saving ? ' Applying…' : ' Confirm ' + number(count) + (count === 1 ? ' assignment' : ' assignments'));
        }
        if (stage === 'result') {
            primary.textContent = 'Done';
            find('[data-rd-count]').textContent = 'Distribution complete';
            find('[data-rd-hint]').textContent = 'The RFID list will refresh when you close.';
        }
    }

    function go(next) {
        stage = next;
        for (const [id, panel] of Object.entries(pages)) panel.hidden = id !== stage;
        summaryState.hidden = stage in pages;
        find('[data-rd-layout]').hidden = !(stage in pages);
        for (const step of dialog.querySelectorAll('[data-rd-step]')) {
            if (step.dataset.rdStep === stage) step.setAttribute('aria-current', 'step');
            else step.removeAttribute('aria-current');
        }
        body.scrollTop = 0;
        setNotice('');
        updateFooter();
    }

    function displayState(next, title, description, symbol, retry = false) {
        go(next);
        summaryState.dataset.tone = next;
        summaryState.querySelector('.rd-state-icon').replaceChildren(icon(symbol));
        const heading = summaryState.querySelector('h3');
        heading.textContent = title;
        heading.tabIndex = -1;
        summaryState.querySelector('p').textContent = description;
        summaryState.querySelector('button').hidden = !retry;
        if (next === 'result') heading.focus();
    }

    function card(row) {
        const element = node('span', undefined, 'rd-card');
        element.append(icon('microchip'), node('span', row.card_uid || 'Unknown UID', 'rd-uid'));
        return element;
    }

    function student(row) {
        const element = node('span', undefined, 'rd-student');
        const level = Number(row.year_level);
        const year = level >= 11 ? 'Grade ' + level : level > 0 ? 'Year ' + level : '';
        element.append(node('strong', row.student_name || 'Unnamed student'));
        const info = [row.student_number, row.course, year].filter(Boolean).join(' · ');
        if (info) element.append(node('small', info));
        return element;
    }

    function updateShownSelection() {
        const count = shown.filter(row => selected.has(row.card_id)).length;
        selectShown.disabled = !shown.length;
        selectShown.checked = shown.length > 0 && shown.length === count;
        selectShown.indeterminate = count > 0 && count < shown.length;
        updateFooter();
    }

    function renderPairs() {
        const query = search.value.trim().toLowerCase();
        shown = assignments.filter(row =>
            [row.card_uid, row.student_name, row.student_number, row.course]
                .some(value => String(value ?? '').toLowerCase().includes(query)));
        find('[data-rd-visible]').textContent = number(shown.length) + ' of ' + number(assignments.length) + ' pairs shown';
        const content = document.createDocumentFragment();
        for (const row of shown) {
            const item = node('label', undefined, 'rd-pair');
            const checkbox = node('input');
            checkbox.type = 'checkbox';
            checkbox.checked = selected.has(row.card_id);
            checkbox.setAttribute('aria-label', 'Select card ' + row.card_uid + ' for ' + row.student_name);
            checkbox.addEventListener('change', () => {
                if (checkbox.checked) selected.add(row.card_id);
                else selected.delete(row.card_id);
                updateShownSelection();
            });
            item.append(checkbox, student(row), card(row));
            content.append(item);
        }
        pairs.replaceChildren(content);
        const empty = find('[data-rd-empty]');
        empty.hidden = shown.length > 0;
        empty.textContent = assignments.length ? 'No pairs match this search.' : 'No available cards and eligible students could be paired.';
        updateShownSelection();
    }

    async function loadPlan() {
        if (saving) return;
        previewRequest?.abort();
        const request = new AbortController();
        previewRequest = request;
        assignments = [];
        shown = [];
        selected.clear();
        search.value = '';
        displayState('loading', 'Preparing the distribution plan', 'Checking available cards and eligible student records.', 'spinner fa-spin');
        try {
            endpoint.searchParams.set('action', 'distribution-preview');
            const response = await fetch(endpoint, {signal: request.signal, cache: 'no-store'});
            const payload = await response.json();
            if (request.signal.aborted) return;
            if (!payload.success || !payload.data) throw new Error(payload.message || 'The plan could not be loaded.');
            const data = payload.data;
            assignments = data.assignments || [];
            for (const row of assignments) selected.add(row.card_id);
            for (const metric of dialog.querySelectorAll('[data-rd-metric]')) {
                metric.textContent = number(data[metric.dataset.rdMetric]);
            }
            const skipped = data.skipped || [];
            const manual = find('[data-rd-manual]');
            manual.open = false;
            manual.hidden = skipped.length === 0;
            find('[data-rd-manual-count]').textContent = ' · ' + number(skipped.length);
            find('[data-rd-skipped]').replaceChildren(...skipped.map(row =>
                node('li', (row.student_name || row.student_number || 'Unnamed student') + ' — ' + row.reason)));
            const notes = find('[data-rd-summary]');
            notes.open = false;
            notes.hidden = !data.ai_summary && !data.summary;
            notes.querySelector('p').textContent = data.ai_summary || data.summary || '';
            go('select');
            renderPairs();
        } catch (error) {
            if (!request.signal.aborted) displayState('error', 'Could not prepare distribution', error.message, 'triangle-exclamation', true);
        }
    }

    function review() {
        const rows = assignments.filter(row => selected.has(row.card_id));
        if (!rows.length) return;
        find('[data-rd-reviewed]').replaceChildren(...rows.map(row => {
            const line = node('div', undefined, 'rd-review-row');
            line.append(student(row), card(row));
            return line;
        }));
        go('review');
        find('#rdReviewTitle').focus({preventScroll:true});
    }

    async function submit() {
        if (saving || stage !== 'review' || !selected.size) return;
        const payload = assignments.filter(row => selected.has(row.card_id)).map(row => ({
            card_id: row.card_id,
            student_id: row.student_id,
            expected_card_uid: row.card_uid,
            expected_student_number: row.student_number
        }));
        saving = true;
        setNotice('');
        updateFooter();
        try {
            endpoint.searchParams.set('action', 'distribution-apply');
            const response = await fetch(endpoint, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-Token': document.querySelector('meta[name="csrf-token"]')?.content || ''
                },
                body: JSON.stringify({assignments: payload})
            });
            const result = await response.json();
            if (!result.success) {
                setNotice(result.message || 'The selected assignments could not be applied.');
                body.scrollTop = 0;
                return;
            }
            needsPageReload = true;
            const applied = result.data?.applied?.length ?? payload.length;
            displayState('result', number(applied) + (applied === 1 ? ' card assigned' : ' cards assigned'),
                'The confirmed cards are linked to their student records.', 'circle-check');
        } catch {
            needsPageReload = true;
            displayState('uncertain', 'Assignment status unavailable',
                'The request may have reached the server. Close the assistant to refresh the card list before trying again.',
                'triangle-exclamation');
        } finally {
            saving = false;
            updateFooter();
        }
    }

    for (const button of document.querySelectorAll('[data-rd-open]')) button.addEventListener('click', () => {
        if (dialog.open) return;
        launcher = button;
        needsPageReload = false;
        dialog.showModal();
        loadPlan();
    });
    search.addEventListener('input', renderPairs);
    selectShown.addEventListener('change', () => {
        for (const row of shown) {
            if (selectShown.checked) selected.add(row.card_id);
            else selected.delete(row.card_id);
        }
        renderPairs();
    });
    for (const button of dialog.querySelectorAll('[data-rd-refresh]')) button.addEventListener('click', loadPlan);
    back.addEventListener('click', () => {
        go('select');
        renderPairs();
        primary.focus();
    });
    primary.addEventListener('click', event => {
        if (event.detail > 1) return;
        if (stage === 'select') review();
        else if (stage === 'review') submit();
        else if (stage === 'result') dialog.close();
    });
    for (const button of dialog.querySelectorAll('[data-rd-close], [data-rd-cancel]')) {
        button.addEventListener('click', () => { if (!saving) dialog.close(); });
    }
    dialog.addEventListener('cancel', event => { if (saving) event.preventDefault(); });
    dialog.addEventListener('close', () => {
        previewRequest?.abort();
        if (needsPageReload) location.reload();
        else launcher?.focus();
    });
})();
