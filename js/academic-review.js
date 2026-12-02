'use strict';

let apStudent = null;
let apPreviousFocus = null;
const apModal = document.getElementById('printModal');
const apYear = document.getElementById('apYear');
const apPeriod = document.getElementById('apSemester');
const apAll = () => document.querySelector('[name="apDocument"]:checked').value === 'all';
function apTerms() {
    return apAll() ? apStudent.career : apStudent.career.filter(term => String(term.record_id) === apPeriod.value);
}
function apSummary() {
    const all = apAll();
    const terms = apTerms();
    const subjects = terms.flatMap(term => awSubjects(apStudent, term));
    const units = terms.reduce((sum, term) => sum + Number(term.units_live || 0), 0);
    const demo = terms.some(term => term.source_system === 'demo');
    const hasShs = subjects.some(subject => subject.grading_scale === 'shs');
    apYear.disabled = all;
    apPeriod.disabled = all;
    document.getElementById('apScope').textContent = all ? 'Includes all periods on file.' : 'Includes only the selected term record.';
    const details = [
        ['Student', apStudent.name], ['Scope', all ? 'Complete history' : 'One term'],
        ['Terms', terms.length], ['Subjects', subjects.length],
    ];
    if (!hasShs) details.push(['Included units', awNumber(units)], [all ? 'Cumulative GWA' : 'Term GWA', awNumber(all ? apStudent.careerGwa : terms[0]?.gwa_live)]);
    document.getElementById('apSummary').innerHTML = details.map(([label,value]) => `<div><dt>${esc(label)}</dt><dd>${esc(value)}</dd></div>`).join('');
    document.getElementById('apWarning').textContent = demo
        ? 'Includes demo data. The preview is marked as a demo record.'
        : (hasShs ? 'Includes SHS grades. Use the permanent record workflow for official release.' : 'Internal academic record preview.');
    document.getElementById('apPrint').disabled = !subjects.length;
}
function apPeriods(preferred) {
    apPeriod.replaceChildren(...apStudent.career.filter(term => (term.school_year || '') === apYear.value).map(term => {
        const [label] = awPeriod(term);
        return new Option([label, term.school_name].filter(Boolean).join(' · '), term.record_id);
    }));
    if ([...apPeriod.options].some(option => option.value === String(preferred))) apPeriod.value = preferred;
    apSummary();
}

openPrintMenu = function(studentId) {
    apStudent = rowById(Number(studentId));
    if (!apStudent) return;
    apPreviousFocus = document.activeElement;
    document.getElementById('apIdentity').innerHTML = `<div class="aw-person"><span class="aw-avatar" aria-hidden="true">${esc(AH.initials[apStudent.id] || '?')}</span><div><strong>${esc(apStudent.name)}</strong><small>${esc(apStudent.number)}</small></div></div><p>${esc(apStudent.program)}</p>`;
    document.querySelector('[name="apDocument"][value="term"]').checked = true;
    apYear.replaceChildren(...[...new Set(apStudent.career.map(term => term.school_year || ''))].map(year => new Option(year || 'Year not recorded', year)));
    const selected = (awStudent?.id === apStudent.id && awTerm?.record_id ? awTerm : null)
        || apStudent.career.find(term => term.school_year === AH.sy && term.semester === AH.sem) || apStudent.career[0];
    if (selected) apYear.value = selected.school_year || '';
    apPeriods(selected?.record_id);
    apModal.hidden = false;
    apModal.classList.add('active');
    document.body.classList.add('aw-modal-open');
    document.getElementById('printModalTitle').focus();
};
closePrintMenu = function() {
    apModal.hidden = true;
    apModal.classList.remove('active');
    if (document.getElementById('recordSheet').hidden) document.body.classList.remove('aw-modal-open');
    apPreviousFocus?.focus();
};
apYear.addEventListener('change', () => apPeriods());
apPeriod.addEventListener('change', apSummary);
document.querySelectorAll('[name="apDocument"]').forEach(input => input.addEventListener('change', apSummary));
apModal.addEventListener('click', event => {
    if (event.target.closest('[data-ap-close]') || event.target === apModal) closePrintMenu();
});
document.getElementById('apPrint').addEventListener('click', () => {
    const terms = apTerms();
    if (terms.length) printOfficial(apStudent.id, apAll() ? 'all' : 'record:' + terms[0].record_id);
});
apModal.addEventListener('keydown', event => {
    if (event.key !== 'Tab') return;
    const controls = [...apModal.querySelectorAll('button:not([disabled]), input:not([disabled]), select:not([disabled])')].filter(control => control.getClientRects().length && control.tabIndex >= 0);
    const first = controls[0], last = controls[controls.length - 1];
    if (event.shiftKey && (document.activeElement === first || document.activeElement.id === 'printModalTitle')) { event.preventDefault(); last?.focus(); }
    else if (!event.shiftKey && document.activeElement === last) { event.preventDefault(); first?.focus(); }
});

let awCorrectionPending = false;
const awCorrectionPanel = document.getElementById('awCorrections');
awCorrectionPanel.addEventListener('aw:load-corrections', async () => {
    if (awCorrectionPending) return;
    awCorrectionPending = true;
    const state = document.getElementById('awCorrectionState');
    try {
        const response = await fetch('../api/academic-validations.php');
        const data = await response.json();
        if (!response.ok || !data.success) throw new Error('Corrections could not be loaded.');
        const labels = {needs_correction:'Needs correction', incomplete:'Incomplete'};
        const rows = data.records.filter(record => Object.hasOwn(labels, record.review_status)
            && record.school_year === AH.sy && record.semester === AH.sem);
        document.getElementById('awCorrectionRows').innerHTML = rows.map(record =>
            `<tr><td><strong>${esc(record.first_name + ' ' + record.last_name)}</strong><small>${esc(record.student_number)}</small></td><td><span class="aw-badge amber">${labels[record.review_status]}</span></td><td>${esc(record.remarks || '—')}</td><td>${esc(record.reviewer || '—')}<small>${esc(record.reviewed_at || '')}</small></td></tr>`).join('');
        state.textContent = rows.length ? rows.length + (rows.length === 1 ? ' open correction' : ' open corrections') : 'No open corrections for this period.';
    } catch {
        state.textContent = 'Corrections could not be loaded. Select the Corrections tab to retry.';
    } finally {
        awCorrectionPending = false;
    }
});
awShowView(new URLSearchParams(location.search).get('view'), false);
