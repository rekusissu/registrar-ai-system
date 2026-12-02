(() => {
    const dialog = document.getElementById('healthEntryDialog');
    const form = document.getElementById('healthEntryForm');
    const opener = document.querySelector('.hl-workspace .uw-add');
    const autoOpen = dialog.dataset.autoOpen === '1';
    if (!autoOpen && opener) {
        opener.setAttribute('aria-haspopup', 'dialog');
        opener.addEventListener('click', event => {
            if (event.defaultPrevented || event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
            event.preventDefault();
            dialog.showModal();
        });
        for (const link of dialog.querySelectorAll('[data-dismiss-entry]')) {
            link.addEventListener('click', event => {
                event.preventDefault();
                dialog.close();
            });
        }
        dialog.addEventListener('close', () => opener.focus());
    }
    dialog.addEventListener('cancel', event => {
        if (!autoOpen) return;
        event.preventDefault();
        location.assign(dialog.dataset.closeUrl);
    });
    if (autoOpen) dialog.showModal();
    const notice = document.getElementById('hlSaveNotice');
    if (notice) {
        if (typeof notice.showPopover === 'function') {
            notice.setAttribute('popover', 'manual');
            notice.showPopover();
        }
        notice.querySelector('button').addEventListener('click', () => {
            if (notice.matches(':popover-open')) notice.hidePopover();
            notice.hidden = true;
        });
    }
    if (!form) return;
    const status = document.getElementById('hlEntryStatus');
    const due = document.getElementById('hlDueDate');
    const outcome = document.getElementById('hlOutcome');
    const verified = document.getElementById('hlVerifiedDate');
    const nextAction = document.getElementById('hlNextAction');
    const entryDate = form.elements.entry_date;
    const updateFields = () => {
        const closed = status.value === 'closed';
        due.disabled = nextAction.disabled = closed;
        due.required = nextAction.required = status.value === 'follow_up';
        form.classList.toggle('hl-follow-up-required', due.required);
        verified.disabled = !outcome.value || outcome.value === 'clearance_pending';
        verified.required = closed && !verified.disabled;
        verified.closest('label').classList.toggle('hl-verified-required', verified.required);
        due.min = verified.min = entryDate.value;
    };
    for (const field of [status, outcome, entryDate]) field.addEventListener('change', updateFields);
    updateFields();

    const picker = document.getElementById('hlStudentPicker');
    if (!picker) return;
    const input = document.getElementById('hlFindStudent');
    const selected = form.elements.selected_student;
    const browse = document.getElementById('hlBrowseStudents');
    const clear = document.getElementById('hlClearStudent');
    const results = document.getElementById('hlStudentOptions');
    const message = picker.querySelector('[role="status"]');
    const save = dialog.querySelector('button[form="healthEntryForm"]');
    let controller;
    let timer;
    let active = -1;

    function closeResults() {
        window.clearTimeout(timer);
        controller?.abort();
        results.hidden = message.hidden = true;
        input.setAttribute('aria-expanded', 'false');
        browse.setAttribute('aria-expanded', 'false');
        input.removeAttribute('aria-activedescendant');
        active = -1;
    }

    function choose(option) {
        selected.value = option.dataset.studentId;
        input.value = option.textContent;
        save.disabled = clear.hidden = false;
        closeResults();
        input.focus();
    }

    async function search(term) {
        closeResults();
        controller = new AbortController();
        const signal = controller.signal;
        message.textContent = 'Searching students…';
        message.hidden = false;
        const url = new URL(picker.dataset.url, location.href);
        url.searchParams.set('find', term);
        try {
            const response = await fetch(url, {signal, headers: {Accept: 'application/json'}});
            if (!response.ok) throw new Error('Student search unavailable');
            const matches = await response.json();
            if (signal.aborted) return;
            results.replaceChildren(...matches.map((student, index) => {
                const option = document.createElement('li');
                option.id = 'hlStudentOption' + index;
                option.dataset.studentId = student.id;
                option.setAttribute('role', 'option');
                option.setAttribute('aria-selected', 'false');
                option.textContent = student.name + ' (' + (student.student_number || 'No student ID') + ')';
                return option;
            }));
            results.hidden = matches.length === 0;
            message.hidden = matches.length > 0;
            message.textContent = 'No matching students.';
            input.setAttribute('aria-expanded', String(!results.hidden));
            browse.setAttribute('aria-expanded', String(!results.hidden));
        } catch {
            if (!signal.aborted) message.textContent = 'Student search failed. Try again.';
        }
    }

    input.addEventListener('input', () => {
        selected.value = '';
        save.disabled = true;
        clear.hidden = !input.value;
        closeResults();
        const term = input.value.trim();
        if (term) timer = window.setTimeout(() => search(term), 200);
    });
    browse.addEventListener('click', () => {
        if (!results.hidden || !message.hidden) {
            closeResults();
        } else {
            input.focus();
            search(selected.value ? '' : input.value.trim());
        }
    });
    clear.addEventListener('click', () => {
        input.value = '';
        input.dispatchEvent(new Event('input'));
        input.focus();
    });
    results.addEventListener('pointerdown', event => event.preventDefault());
    results.addEventListener('click', event => {
        const option = event.target.closest('[role="option"]');
        if (option) choose(option);
    });
    input.addEventListener('keydown', event => {
        const options = results.children;
        if (event.key === 'Escape' && (!results.hidden || !message.hidden)) {
            event.preventDefault();
            closeResults();
        } else if (event.key === 'Tab') {
            closeResults();
        } else if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
            event.preventDefault();
            if (results.hidden || !options.length) {
                search(selected.value ? '' : input.value.trim());
                return;
            }
            if (active >= 0) options[active].setAttribute('aria-selected', 'false');
            active = event.key === 'ArrowDown' ? (active + 1) % options.length : (active > 0 ? active - 1 : options.length - 1);
            options[active].setAttribute('aria-selected', 'true');
            input.setAttribute('aria-activedescendant', options[active].id);
            options[active].scrollIntoView({block: 'nearest'});
        } else if (event.key === 'Enter') {
            event.preventDefault();
            if (!results.hidden && options.length) choose(options[Math.max(active, 0)]);
            else if (!selected.value) search(input.value.trim());
        }
    });
    dialog.addEventListener('pointerdown', event => {
        if (!picker.contains(event.target)) closeResults();
    });
    dialog.addEventListener('close', () => {
        closeResults();
        form.reset();
        save.disabled = clear.hidden = !selected.value;
        updateFields();
    });
})();
