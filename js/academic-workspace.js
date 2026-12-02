'use strict';

let awStudent = null;
let awTerm = null;
let awPreviousFocus = null;
const awNumber = value => value == null || value === '' ? '—' : Number(value).toFixed(2);
const awLevel = level => /^(?:grade\s*)?(11|12)$/i.test(String(level).trim())
    ? 'Grade ' + String(level).trim().match(/\d+$/)[0]
    : (/^\d+$/.test(level) ? 'Year ' + level : level || 'Level not recorded');
const awPeriod = term => [term.semester ? (/^(summer|midterm)$/i.test(term.semester) ? term.semester : term.semester + ' Semester') : 'Term not specified', term.school_year || 'Year not recorded'];
const awSubjects = (record, term) => record.careerSubjects[term.record_id] || [];

function awRenderTerm(index) {
    const r = awStudent;
    awTerm = r.career[index] || {school_year: AH.sy, semester: AH.sem};
    const subjects = awSubjects(r, awTerm);
    const demo = awTerm.source_system === 'demo';
    const isShs = subjects.some(subject => subject.grading_scale === 'shs')
        || /^(?:grade\s*)?(11|12)$/i.test(String(awTerm.grade_level || '').trim());
    const status = demo ? 'Demo record' : (awTerm.accepted_at ? 'Previously accepted' : (subjects.length ? 'Grades on file' : 'Awaiting source records'));
    const [period, year] = awPeriod(awTerm);
    document.getElementById('awDemoNote').hidden = !demo;
    document.querySelectorAll('[data-aw-term]').forEach(button => {
        const active = Number(button.dataset.awTerm) === index;
        button.classList.toggle('is-active', active);
        button.setAttribute('aria-pressed', String(active));
    });
    const statistics = isShs
        ? [['Subjects on file', subjects.length], ['Grade scale', 'Percentage']]
        : [['Subjects on file', subjects.length], ['Units included in GWA', awNumber(awTerm.units_live)], ['Term GWA' + (awTerm.accepted_at && !demo ? '' : ' · provisional'), awNumber(awTerm.gwa_live)]];
    const mismatch = !isShs && awTerm.gwa_reported != null && awTerm.gwa_live != null
        && Math.abs(Number(awTerm.gwa_reported) - Number(awTerm.gwa_live)) > .01;
    document.getElementById('awGrades').innerHTML = `
        <header class="aw-term-heading"><div><p>${esc(year)}</p><h3>${esc(period)}</h3><small>${esc([awTerm.school_name, awTerm.grade_level].filter(Boolean).join(' · '))}</small></div><span class="aw-badge ${demo ? 'amber' : (awTerm.accepted_at ? 'green' : '')}">${status}</span></header>
        ${subjects.length ? `<div class="aw-totals">${statistics.map(([label,value]) => `<div><small>${esc(label)}</small><strong>${esc(value)}</strong></div>`).join('')}</div>
        <div class="aw-table-scroll" tabindex="0" role="region" aria-label="Subject results">
            <table class="aw-table"><thead><tr><th scope="col">Subject</th>${isShs ? '' : '<th scope="col">Units</th>'}<th scope="col">Final grade</th><th scope="col">Recorded result</th></tr></thead><tbody>
            ${subjects.map(subject => `<tr><td><strong>${esc(subject.subject)}</strong><small>${esc(subject.subject_code || 'No subject code')}</small></td>${isShs ? '' : `<td>${awNumber(subject.units)}</td>`}<td><strong>${esc(subject.final_rating != null && subject.final_rating !== '' ? awNumber(subject.final_rating) : (subject.grade || '—'))}</strong></td><td>${esc(subject.grade_status || 'Not recorded')}</td></tr>`).join('')}
            </tbody></table>
        </div>` : '<div class="aw-empty aw-record-empty"><i class="fas fa-inbox" aria-hidden="true"></i><strong>No subject grades received</strong><p>Received grades for this academic period will appear here.</p></div>'}
        ${mismatch ? `<div class="aw-calculation">Reported GWA ${awNumber(awTerm.gwa_reported)} differs from the computed GWA of ${awNumber(awTerm.gwa_live)}.</div>` : ''}
        ${awTerm.record_id ? `<details class="aw-record-source"><summary>Source and review details</summary>
            <dl><div><dt>Source</dt><dd>${esc(awTerm.source_system || 'Not recorded')}</dd></div><div><dt>Last received</dt><dd>${esc(awTerm.received_at || 'Not recorded')}</dd></div><div><dt>Accepted on</dt><dd>${esc(!demo && awTerm.accepted_at || 'Not recorded')}</dd></div></dl>
        </details>` : ''}`;
    document.getElementById('awPreview').disabled = !subjects.length;
}

openRecord = function(studentId, selectedPeriodOnly = false) {
    const r = rowById(Number(studentId));
    if (!r) return;
    awStudent = r;
    awPreviousFocus = document.activeElement;
    document.getElementById('awIdentity').innerHTML = `<div class="aw-person"><span class="aw-avatar" aria-hidden="true">${esc(AH.initials[r.id] || '?')}</span><div><strong>${esc(r.name)}</strong><small>${esc(r.number || 'No student number')}</small></div></div><p>${esc(r.program || 'Program not recorded')}<small>Current placement · ${esc(awLevel(r.level))}</small></p>`;
    document.getElementById('awPeriods').innerHTML = '<h3>Academic periods</h3>' +
        (r.career.length ? r.career.map((term, index) => {
            const [period, year] = awPeriod(term);
            return `<button type="button" data-aw-term="${index}" aria-pressed="false"><strong>${esc(period)}</strong><small>${esc(year)}${term.school_name ? ' · ' + esc(term.school_name) : ''}</small></button>`;
        }).join('') : '<p>No historical terms on file.</p>');
    const initial = r.career.findLastIndex(t => t.school_year === AH.sy && t.semester === AH.sem);
    awRenderTerm(initial >= 0 || selectedPeriodOnly ? initial : r.career.length - 1);
    document.getElementById('awAllRecords').disabled = !r.career.some(term => awSubjects(r, term).length);
    document.getElementById('recordSheet').hidden = false;
    document.body.classList.add('aw-modal-open');
    document.getElementById('sheetTitle').focus();
};

closeRecord = function() {
    document.getElementById('recordSheet').hidden = true;
    document.body.classList.remove('aw-modal-open');
    if (awPreviousFocus?.isConnected) awPreviousFocus.focus();
};

function awBindFilter({search, filter, attribute, rows, empty, count, label}) {
    const searchInput = document.getElementById(search);
    const select = document.getElementById(filter);
    const update = () => {
        const query = searchInput.value.trim().toLowerCase();
        let visible = 0;
        document.querySelectorAll(rows).forEach(row => {
            row.hidden = !(row.dataset.search.toLowerCase().includes(query) && (!select.value || row.dataset[attribute] === select.value));
            if (!row.hidden) visible++;
        });
        document.getElementById(empty).hidden = visible > 0;
        document.getElementById(count).textContent = visible + ' ' + label + (visible === 1 ? '' : 's');
    };
    searchInput.addEventListener('input', update);
    select.addEventListener('change', update);
}
awBindFilter({search:'awSearch',filter:'awProgram',attribute:'program',rows:'[data-aw-student]',empty:'awEmpty',count:'awCount',label:'student record'});
awBindFilter({search:'awReceiptSearch',filter:'awReceiptCampus',attribute:'campus',rows:'[data-aw-receipt]',empty:'awReceiptEmpty',count:'awReceiptCount',label:'record'});

const awViews = {students:'awStudents', review:'awReview', corrections:'awCorrections'};
function awShowView(view, updateUrl = true) {
    const selected = Object.hasOwn(awViews, view) ? view : 'students';
    for (const [key,id] of Object.entries(awViews)) document.getElementById(id).hidden = key !== selected;
    document.querySelectorAll('[data-workspace-tab]').forEach(button => {
        const active = button.dataset.workspaceTab === selected;
        button.classList.toggle('is-active', active);
        button.setAttribute('aria-pressed', String(active));
    });
    document.getElementById('awView').value = selected;
    if (updateUrl) {
        const url = new URL(location.href);
        url.searchParams.set('view', selected);
        history.replaceState(history.state, '', url);
    }
    if (selected === 'corrections') document.getElementById('awCorrections').dispatchEvent(new Event('aw:load-corrections'));
}

document.addEventListener('click', event => {
    const tab = event.target.closest('[data-workspace-tab]');
    if (tab) awShowView(tab.dataset.workspaceTab);
    const term = event.target.closest('[data-aw-term]');
    if (term) awRenderTerm(Number(term.dataset.awTerm));
    if (event.target.id === 'recordSheet') closeRecord();
});
document.getElementById('awPreview').addEventListener('click', () => printOfficial(awStudent.id, 'record:' + awTerm.record_id));
document.getElementById('awAllRecords').addEventListener('click', () => openPrintMenu(awStudent.id));
document.getElementById('recordSheet').addEventListener('keydown', event => {
    if (event.key !== 'Tab' || !document.getElementById('printModal').hidden) return;
    const controls = [...event.currentTarget.querySelectorAll('button:not([disabled]), summary, [href]')].filter(el => el.getClientRects().length);
    const first = controls[0], last = controls[controls.length - 1];
    if (event.shiftKey && (document.activeElement === first || document.activeElement.id === 'sheetTitle')) { event.preventDefault(); last?.focus(); }
    else if (!event.shiftKey && document.activeElement === last) { event.preventDefault(); first?.focus(); }
});
