<?php
// ============================================================
//  REGISTRAR/GUARDIANS.PHP
//  Registrar-authoritative contact management — the single place
//  the Registrar manages a student's guardians, emergency contacts,
//  AND email recipients, plus the queue of student change requests.
//
//  * Guardians + emergency contacts   → guardians / emergency_contacts
//  * Email recipients (verified + perms, Test Email, snapshot,
//    transcript)                      → contact_recipients
//  * Student "Request a Change" queue → contact_change_requests
//    (approve APPLIES the change to the real table)
//  * Auto-fill from enrollment        → pulls father/mother names
//    off the students record (api/contacts.php pull_enrollment)
//  Built on the shared registrar.css + registrar-premium.css system.
// ============================================================

define('GUARDIAN_CALL_MEDIA', true);
require_once __DIR__ . '/../shared/security_headers.php';
require_once __DIR__ . '/../shared/session_config.php';
if (empty($_SESSION['user_id'])) { header('Location: ../login.php'); exit; }
requireRole('staff');
require_once __DIR__ . '/../shared/database.php';

$db = Database::getInstance();
$canManagePortal = in_array(getCurrentUserRole(), ['super_admin', 'registrar_admin'], true);

require_once __DIR__ . '/../shared/guardian_portal.php';

$rows = $db->fetchAll("
    SELECT s.id AS student_id, s.student_number, CONCAT(s.first_name,' ',s.last_name) AS student_name,
           g.id AS guardian_id, g.full_name, g.relationship, g.contact_number, g.email, g.is_primary, g.is_emergency
    FROM students s
    LEFT JOIN guardians g ON g.student_id = s.id
    WHERE s.status != 'archived'
    ORDER BY s.last_name, s.first_name, g.is_primary DESC, g.id
");
$byStudent = [];
foreach ($rows as $r) {
    if (!isset($byStudent[$r['student_id']])) {
        $byStudent[$r['student_id']] = [
            'student_id' => $r['student_id'],
            'student_number' => $r['student_number'],
            'student_name' => $r['student_name'],
            'guardians' => [],
        ];
    }
    if ($r['guardian_id']) $byStudent[$r['student_id']]['guardians'][] = $r;
}

// Emergency contacts, grouped by student (names shown inline in the table).
$emgByStudent = [];
foreach ($db->fetchAll("SELECT student_id, full_name, relationship, contact_number FROM emergency_contacts ORDER BY is_primary DESC, full_name") as $e) {
    $emgByStudent[$e['student_id']][] = $e;
}

// Email recipients (contact_recipients), grouped by student.
$contactByStudent = [];
try {
    foreach ($db->fetchAll("SELECT * FROM contact_recipients ORDER BY verified DESC, id DESC") as $c) {
        $contactByStudent[(int) $c['student_id']][] = $c;
    }
} catch (Throwable $e) {
    error_log('[guardians] contact_recipients query failed: ' . $e->getMessage());
    $contactByStudent = [];
}

$portalStudents = [];
if (guardianPortalReady()) {
    $activeLink = guardianActiveLinkSql();
    $portalRows = $db->fetchAll("SELECT DISTINCT g.student_id FROM guardian_portal_links l
        JOIN guardian_portal_accounts a ON a.id=l.account_id JOIN guardians g ON g.id=l.guardian_id
        JOIN students s ON s.id=g.student_id WHERE a.password_hash IS NOT NULL AND $activeLink");
    $portalStudents = array_intersect_key(array_fill_keys(array_column($portalRows, 'student_id'), true), $byStudent);
}

$metrics = [
    ['all', count($byStudent), 'Students on file', 'blue'],
    ['ready', count($portalStudents), 'Portal active', 'green'],
    ['emergency', count(array_filter($byStudent, fn($s) => empty($emgByStudent[$s['student_id']]))), 'Missing emergency contact', 'amber'],
    ['guardian', count(array_filter($byStudent, fn($s) => empty($s['guardians']))), 'Missing guardian', 'violet'],
];

/** Two-letter initials from a name, for the student avatar tile. */
function gdn_initials(string $name): string {
    $parts = preg_split('/\s+/', trim($name), -1, PREG_SPLIT_NO_EMPTY);
    if (!$parts) return '?';
    $sub = fn($s) => function_exists('mb_substr') ? mb_substr($s, 0, 1, 'UTF-8') : substr($s, 0, 1);
    $up  = fn($s) => function_exists('mb_strtoupper') ? mb_strtoupper($s, 'UTF-8') : strtoupper($s);
    $init = $up($sub($parts[0]));
    if (count($parts) > 1) $init .= $up($sub(end($parts)));
    return $init;
}

/** HTML-escape, tolerant of null. */
function gdn_esc(?string $s): string {
    return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
}

/** The outline icons used by the approved directory. */
function gdn_icon(string $name): string {
    $paths = [
        'contacts' => 'M7 3h13v18H7zM4 7h5M4 12h5M4 17h5M12 15a3 3 0 0 1 5 0m-2-5a1.5 1.5 0 1 0-3 0 1.5 1.5 0 0 0 3 0z',
        'shield' => 'M12 3 4 6v5c0 5 3 8 8 10 5-2 8-5 8-10V6zM8 12l3 3 5-6',
        'search' => 'M15.5 15.5 21 21m-4-10a6 6 0 1 1-12 0 6 6 0 0 1 12 0z',
        'phone' => 'M20 16v3a2 2 0 0 1-2 2A17 17 0 0 1 3 6a2 2 0 0 1 2-2h3l2 5-2 2a12 12 0 0 0 5 5l2-2z',
        'video' => 'M3 6h13v12H3zM16 10l5-3v10l-5-3',
        'close' => 'M6 6l12 12M18 6 6 18',
    ];
    return '<svg class="gdn-icon" aria-hidden="true" viewBox="0 0 24 24" width="19" height="19" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="' . $paths[$name] . '"/></svg>';
}

$page_title = 'Guardians & Contacts';
$APP_ROOT = '../';
$ACTIVE_NAV = 'guardians';
$body_page = 'guardians';
$extra_css = ['guardian-portal.css', 'registrar-metric-strip.css', 'registrar-guardians.css'];
include '../includes/header.php';
include '../includes/sidebar.php';
?>

<main class="dashboard-main">
    <div class="dashboard-container gdn-page" data-guardian-directory data-guardian-calls="staff" data-endpoint="../api/guardian-calls.php?side=staff">
        <?php
$header_title = 'Guardians & Contacts';
$header_subtitle = 'Contact records';
$header_description = 'Manage student contacts, Guardian accounts, and calls.';
$header_icon = 'fa-address-book';
require __DIR__ . '/../includes/page-header.php';
?>

        <section class="stu-strip gdn-metrics" aria-label="Contact coverage">
            <?php foreach ($metrics as [$filter, $count, $label, $tone]):
                $percentage = $byStudent ? (int) round($count / count($byStudent) * 100) : 0;
            ?>
                <div class="stu-metric tone-<?= $tone ?> gdn-metric">
                    <span class="stu-metric-label"><?= $label ?></span>
                    <span class="stu-metric-value"><?= $count ?></span>
                    <span class="stu-metric-foot">
                        <?php if ($filter === 'all'): ?>
                            <span>All student records</span>
                        <?php else: ?>
                            <span><?= $percentage ?>% of students</span>
                            <span class="stu-meter" aria-hidden="true"><i style="width:<?= $percentage ?>%"></i></span>
                        <?php endif; ?>
                    </span>
                </div>
            <?php endforeach; ?>
        </section>

        <section class="gdn-directory" aria-labelledby="gdnDirectoryTitle">
            <header class="gdn-directory-header">
                <div><h2 id="gdnDirectoryTitle">Student directory</h2><p>Find a student to review their contacts.</p></div>
                <div class="gdn-toolbar">
                    <label class="gdn-search"><?= gdn_icon('search') ?><input type="search" id="guardSearch" aria-label="Search students" placeholder="Search by name or student ID"></label>
                    <div class="gdn-coverage-filter">
                        <select id="guardFilter" class="form-control" aria-label="Filter students">
                            <?php foreach ($metrics as [$filter, , $label]): ?><option value="<?= $filter ?>"><?= $filter === 'all' ? 'All students' : $label ?></option><?php endforeach; ?>
                        </select>
                    </div>
                </div>
            </header>
            <table class="gdn-table">
                <thead><tr><th scope="col">Student</th><th scope="col">Guardian</th><th scope="col">Emergency contact</th><th scope="col">Email recipients</th><th scope="col">Actions</th></tr></thead>
                <tbody id="guardBody">
                <?php foreach ($byStudent as $s):
                    $id = (int) $s['student_id'];
                    $guardian = $s['guardians'][0] ?? null;
                    $emergency = $emgByStudent[$id][0] ?? null;
                    $recipients = $contactByStudent[$id] ?? [];
                    $verified = count(array_filter($recipients, static fn($row) => (int) $row['verified'] === 1));
                ?>
                    <tr data-student-row data-portal="<?= isset($portalStudents[$id]) ? 'yes' : 'no' ?>" data-emergency="<?= $emergency ? 'yes' : 'no' ?>" data-guardian="<?= $guardian ? 'yes' : 'no' ?>">
                        <td><div class="gdn-student"><span class="gdn-avatar" aria-hidden="true"><?= gdn_esc(gdn_initials($s['student_name'])) ?></span><span class="gdn-stack"><strong><?= gdn_esc($s['student_name']) ?></strong><small><?= gdn_esc($s['student_number']) ?></small></span></div></td>
                        <td data-label="Guardian">
                            <?php if ($guardian): ?>
                                <span class="gdn-stack"><strong><?= gdn_esc($guardian['full_name']) ?></strong><small><?= gdn_esc(implode(' · ', array_filter([ucfirst((string) $guardian['relationship']), count($s['guardians']) . ' on file']))) ?></small></span>
                            <?php else: ?><span class="gdn-tag gdn-tag-warn">Missing guardian</span><?php endif; ?>
                        </td>
                        <td data-label="Emergency contact">
                            <?php if ($emergency): ?>
                                <span class="gdn-stack"><strong><?= gdn_esc($emergency['full_name']) ?></strong><small><?= gdn_esc(implode(' · ', array_filter([$emergency['relationship'], $emergency['contact_number']]))) ?></small></span>
                            <?php else: ?><span class="gdn-tag gdn-tag-missing">Missing contact</span><?php endif; ?>
                        </td>
                        <td data-label="Email recipients">
                            <?php if ($recipients): ?><span class="gdn-stack"><strong><?= count($recipients) ?> on file</strong><small><?= $verified ?> verified</small></span>
                            <?php else: ?><span class="gdn-tag">None on file</span><?php endif; ?>
                        </td>
                        <td><div class="gdn-actions">
                            <button type="button" class="gdn-btn gdn-primary" data-manage-contacts data-student="<?= $id ?>" data-student-name="<?= gdn_esc($s['student_name']) ?>" data-student-number="<?= gdn_esc($s['student_number']) ?>" data-initials="<?= gdn_esc(gdn_initials($s['student_name'])) ?>" aria-haspopup="dialog">Manage contacts</button>
                            <a class="gdn-btn" href="contact-log.php?student_id=<?= $id ?>" data-call-picker data-student="<?= $id ?>" data-student-name="<?= gdn_esc($s['student_name']) ?>" aria-haspopup="dialog"><?= gdn_icon('phone') ?> Call</a>
                        </div></td>
                    </tr>
                <?php endforeach; ?>
                    <tr id="guardEmpty"<?= $byStudent ? ' hidden' : '' ?>><td colspan="5"><?= $byStudent ? 'No students match these filters.' : 'No students on file.' ?></td></tr>
                </tbody>
            </table>
            <footer class="gdn-directory-footer" role="status">Showing <strong id="shownCount"><?= count($byStudent) ?></strong> of <?= count($byStudent) ?> students</footer>
        </section>
    </div>
</main>

<?php if ($canManagePortal): ?>
<dialog id="gpPortalAccess" class="gp-dialog gp-access" aria-labelledby="gpPortalAccessTitle" data-endpoint="guardian-calls.php">
    <header class="gp-access-header">
        <span class="gp-confirm-icon" aria-hidden="true"><i class="fas fa-user-shield"></i></span>
        <div><h2 id="gpPortalAccessTitle">Guardian account</h2><p id="gpPortalStudent"></p></div>
        <form method="dialog"><button type="submit" aria-label="Close guardian account" autofocus><?= gdn_icon('close') ?></button></form>
    </header>
    <div class="gp-access-body">
        <p id="gpPortalAccessStatus" class="gp-notice" role="status" hidden></p>
        <div id="gpPortalAccessContent"></div>
    </div>
    <footer class="gp-access-footer"><form method="dialog"><button type="submit">Close</button></form></footer>
</dialog>
<?php endif; ?>
<?php $guardianCallDirectory = true; require __DIR__ . '/../includes/guardian-call-confirm.php'; ?>
<?php require __DIR__ . '/../includes/guardian-call-dialog.php'; ?>
<script defer src="../js/guardian-calls.js?v=<?= filemtime(__DIR__ . '/../js/guardian-calls.js') ?>"></script>

<dialog id="manageModal" class="gdn-contacts" aria-labelledby="mgTitle">
    <header class="gdn-modal-header">
        <span class="gdn-mark gdn-mark-primary" aria-hidden="true"><?= gdn_icon('contacts') ?></span>
        <div><h2 id="mgTitle">Manage contacts</h2><p>Review and update the student’s contact information.</p></div>
        <button type="button" data-close-contacts class="gdn-btn gdn-close" aria-label="Close contacts" autofocus><?= gdn_icon('close') ?></button>
    </header>
    <div class="gdn-modal-grid">
        <aside class="gdn-rail">
            <div class="gdn-student"><span class="gdn-avatar" id="mgAvatar" aria-hidden="true"></span><span class="gdn-stack"><strong id="mgName"></strong><small id="mgNumber"></small></span></div>
            <nav aria-label="Contact sections">
                <button type="button" class="mg-tab" data-tab="tab-guardians" aria-controls="tab-guardians" aria-pressed="true">Guardians <span id="mgGCount">0</span></button>
                <button type="button" class="mg-tab" data-tab="tab-emergency" aria-controls="tab-emergency" aria-pressed="false">Emergency <span id="mgECount">0</span></button>
                <button type="button" class="mg-tab" data-tab="tab-email" aria-controls="tab-email" aria-pressed="false">Email recipients <span id="mgCCount">0</span></button>
            </nav>
            <?php if ($canManagePortal): ?>
                <button type="button" class="gdn-btn gdn-account-button" data-gp-open-access id="mgGuardianAccount" aria-haspopup="dialog" aria-controls="gpPortalAccess"><?= gdn_icon('shield') ?> Guardian account</button>
            <?php endif; ?>
        </aside>
        <div class="gdn-contact-body">
            <section id="tab-guardians" class="mg-tabpane" aria-labelledby="mgGuardiansTitle">
                <div class="gdn-pane-header"><div><h3 id="mgGuardiansTitle">Guardians</h3><p>Keep the primary guardian and contact details up to date.</p></div>
                    <div class="gdn-actions"><button type="button" class="gdn-btn" id="mgAutofill" onclick="pullEnrollment()">Auto-fill from enrollment</button><button type="button" class="gdn-btn" onclick="addGuardianRow()">Add guardian</button></div>
                </div>
                <div id="mgGuardians"></div>
            </section>
            <section id="tab-emergency" class="mg-tabpane" aria-labelledby="mgEmergencyTitle" hidden>
                <div class="gdn-pane-header"><div><h3 id="mgEmergencyTitle">Emergency contacts</h3><p>Record who to reach in an emergency.</p></div><button type="button" class="gdn-btn" onclick="addEmergencyRow()">Add emergency contact</button></div>
                <div id="mgEmergency"></div>
            </section>
            <section id="tab-email" class="mg-tabpane" aria-labelledby="mgEmailTitle" hidden>
                <div class="gdn-pane-header"><div><h3 id="mgEmailTitle">Email recipients</h3><p>Review recipients and the information they can receive.</p></div><button type="button" class="gdn-btn" onclick="addEmailRow()">Add email recipient</button></div>
                <div id="mgEmail"></div>
            </section>
        </div>
    </div>
    <footer class="gdn-modal-footer">
        <span id="mgStatus" role="status"></span>
        <button type="button" class="gdn-btn" data-close-contacts>Cancel</button>
        <button type="button" class="gdn-btn gdn-primary" id="mgSave" onclick="saveAll()">Save contacts</button>
    </footer>
</dialog>

<script>
const contactsDialog = document.getElementById('manageModal');
const saveContactsButton = document.getElementById('mgSave');
const contactStatus = document.getElementById('mgStatus');
const guardSearch = document.getElementById('guardSearch');
const guardFilter = document.getElementById('guardFilter');
const guardRows = [...document.querySelectorAll('[data-student-row]')];
function filterStudents() {
    const query = guardSearch.value.trim().toLowerCase();
    const filter = guardFilter.value;
    let shown = 0;
    guardRows.forEach(row => {
        const matches = filter === 'all' || (filter === 'ready' ? row.dataset.portal === 'yes' : row.dataset[filter] === 'no');
        row.hidden = !(matches && row.cells[0].textContent.toLowerCase().includes(query));
        if (!row.hidden) shown++;
    });
    document.getElementById('shownCount').textContent = shown;
    document.getElementById('guardEmpty').hidden = shown !== 0;
}
guardSearch.addEventListener('input', filterStudents);
guardFilter.addEventListener('change', filterStudents);

// ─── HELPERS ────────────────────────────────────────────────
function esc(s){ return String(s==null?'':s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;'); }
function relOptions(sel){
    const rels=['father','mother','guardian','spouse','sibling'];
    return '<option value="">Relationship</option>'+rels.map(r=>'<option value="'+r+'"'+(r===sel?' selected':'')+'>'+r.charAt(0).toUpperCase()+r.slice(1)+'</option>').join('');
}
function refreshCounts() {
    const set = (id, n) => { const el = document.getElementById(id); if (el) el.textContent = n; };
    set('mgGCount', document.querySelectorAll('#mgGuardians .g-row').length);
    set('mgECount', document.querySelectorAll('#mgEmergency .e-row').length);
    set('mgCCount', document.querySelectorAll('#mgEmail .c-row').length);
}
function switchTab(tabId) {
    contactsDialog.querySelectorAll('.mg-tab').forEach(button => {
        button.setAttribute('aria-pressed', String(button.dataset.tab === tabId));
    });
    contactsDialog.querySelectorAll('.mg-tabpane').forEach(pane => { pane.hidden = pane.id !== tabId; });
}
contactsDialog.querySelectorAll('.mg-tab').forEach(button => button.addEventListener('click', () => switchTab(button.dataset.tab)));

let currentStudentId = null;
let contactLoad;
let savingContacts = false;
let contactReload = false;
const contactSources = [
    {id:'mgGuardians', empty:'No guardians recorded.', emptyId:'mgG-empty', path:'guardians', render: guardianRow},
    {id:'mgEmergency', empty:'No emergency contacts.', emptyId:'mgE-empty', path:'emergency', render: emergencyRow},
    {id:'mgEmail', empty:'No email recipients on file.', emptyId:'mgC-empty', render: emailRow},
];

function contactsRequest(id, source, signal) {
    return source.path
        ? fetch('../api/students.php?action=' + source.path + '&student_id=' + id, {signal})
        : fetch('../api/contacts.php', {
            method:'POST', headers:{'Content-Type':'application/json'}, signal,
            body:JSON.stringify({action:'list', student_id:id}),
        });
}

function displayContactList(source, list) {
    document.getElementById(source.id).innerHTML = list.length ? list.map(source.render).join('')
        : '<p id="' + source.emptyId + '" class="mg-empty">' + source.empty + '</p>';
}

async function openManage(trigger) {
    if (contactsDialog.open) return;
    currentStudentId = Number(trigger.dataset.student);
    const accountButton = document.getElementById('mgGuardianAccount');
    if (accountButton) {
        accountButton.dataset.student = String(currentStudentId);
        accountButton.dataset.studentName = trigger.dataset.studentName;
    }
    document.getElementById('mgName').textContent = trigger.dataset.studentName;
    document.getElementById('mgNumber').textContent = trigger.dataset.studentNumber;
    document.getElementById('mgAvatar').textContent = trigger.dataset.initials;
    switchTab('tab-guardians');
    const controller = new AbortController();
    contactLoad = controller;
    contactStatus.textContent = 'Loading contacts…';
    saveContactsButton.disabled = true;
    contactSources.forEach(source => document.getElementById(source.id).replaceChildren());
    refreshCounts();
    const body = contactsDialog.querySelector('.gdn-contact-body');
    body.inert = true;
    contactsDialog.showModal();
    try {
        const lists = await Promise.all(contactSources.map(async source => {
            const response = await contactsRequest(currentStudentId, source, controller.signal);
            const result = await response.json();
            if (!response.ok || !result.success) throw new Error();
            return source.path ? (result.data || []) : (result.data?.contacts || []);
        }));
        if (controller.signal.aborted) return;
        contactSources.forEach((source, index) => displayContactList(source, lists[index]));
        refreshCounts();
        body.inert = false;
        saveContactsButton.disabled = false;
        contactStatus.textContent = '';
    } catch {
        if (!controller.signal.aborted) contactStatus.textContent = 'Could not load contacts. Close this dialog and try again.';
    }
}

document.querySelectorAll('[data-manage-contacts]').forEach(trigger => trigger.addEventListener('click', () => openManage(trigger)));
contactsDialog.querySelectorAll('[data-close-contacts]').forEach(button => button.addEventListener('click', () => {
    if (!savingContacts) contactsDialog.close();
}));
contactsDialog.addEventListener('cancel', event => { if (savingContacts) event.preventDefault(); });
contactsDialog.addEventListener('close', () => {
    contactLoad?.abort();
    currentStudentId = null;
    if (contactReload) window.location.reload();
});

// ─── ROW BUILDERS ───────────────────────────────────────────
function contactField(label, control) {
    return '<label class="gdn-field"><span>' + label + '</span>' + control + '</label>';
}

function contactTitle(name, fallback) {
    return '<div class="gdn-entry-title">' + esc(name || fallback) + '</div>';
}
function guardianRow(g) {
    const gid = Number(g.id) || 0;
    return '<div class="g-row mg-row" data-gid="' + gid + '">' + contactTitle(g.full_name, 'New guardian')
        + '<input type="hidden" class="gi-address" value="' + esc(g.address) + '"><div class="mg-row-grid">'
        + contactField('Full name', '<input class="form-control gi-name" placeholder="Full name *" value="' + esc(g.full_name) + '">')
        + contactField('Relationship', '<select class="form-control gi-rel">' + relOptions(g.relationship) + '</select>')
        + contactField('Mobile number', '<input type="tel" class="form-control gi-contact" placeholder="Contact no. *" value="' + esc(g.contact_number) + '" required pattern="09[0-9]{9}" title="11-digit mobile number (e.g. 09171234567)">')

        + contactField('Email address', '<input type="email" class="form-control gi-email" value="' + esc(g.email) + '">') + '</div>'
        + '<div class="mg-toggles">'
        + '<label class="mg-toggle"><input type="checkbox" class="gi-primary" ' + (Number(g.is_primary) === 1 ? 'checked' : '') + '><span><i class="fa-solid fa-star"></i> Primary</span></label>'
        + '<label class="mg-toggle"><input type="checkbox" class="gi-emergency" ' + (Number(g.is_emergency) === 1 ? 'checked' : '') + '><span><i class="fa-solid fa-bell"></i> Emergency</span></label>'
        + '</div></div>';
}
function emergencyRow(e) {
    const eid = Number(e.id) || 0;
    return '<div class="e-row mg-row" data-eid="' + eid + '">' + contactTitle(e.full_name, 'New emergency contact')
        + '<div class="mg-row-grid mg-row-grid-e">'
        + contactField('Full name', '<input class="form-control ei-name" placeholder="Full name *" value="' + esc(e.full_name) + '">')
        + contactField('Relationship', '<input class="form-control ei-rel" placeholder="Relationship" value="' + esc(e.relationship) + '">')
        + contactField('Mobile number', '<input type="tel" class="form-control ei-contact" placeholder="Contact no. *" value="' + esc(e.contact_number) + '" required pattern="09[0-9]{9}" title="11-digit mobile number (e.g. 09171234567)">')
        + contactField('Address', '<input class="form-control ei-address" value="' + esc(e.address) + '">')
        + '</div><div class="mg-toggles"><label class="mg-toggle"><input type="checkbox" class="ei-primary" ' + (Number(e.is_primary) === 1 ? 'checked' : '') + '> Primary emergency contact</label></div></div>';
}
function emailRow(c) {
    const cid = Number(c.id) || 0;
    const verified = Number(c.verified) === 1;
    const badge = verified
        ? '<span class="mg-verified"><i class="fa-solid fa-check-circle"></i> Verified</span>'
        : '<span class="mg-unverified"><i class="fa-solid fa-clock"></i> Awaiting</span>';
    return '<div class="c-row mg-row" data-cid="' + cid + '">' + contactTitle(c.full_name, 'New email recipient')
        + '<div class="mg-row-grid">'
        + contactField('Full name', '<input class="form-control ci-name" placeholder="Full name *" value="' + esc(c.full_name) + '">')
        + contactField('Email address', '<input type="email" class="form-control ci-email" placeholder="Email *" value="' + esc(c.email) + '">')
        + contactField('Mobile number', '<input type="tel" class="form-control ci-phone" placeholder="Phone *" value="' + esc(c.phone) + '" required pattern="09[0-9]{9}" title="11-digit mobile number (e.g. 09171234567)">')
        + contactField('Relationship', '<input class="form-control ci-rel" value="' + esc(c.relationship || 'parent') + '">')
        + '</div><div class="mg-row-sub">'
        + '<div class="mg-toggles">'
        + '<label class="mg-toggle"><input type="checkbox" class="ci-billing" ' + (Number(c.send_billing)===1?'checked':'') + '><span><i class="fa-solid fa-file-invoice-dollar"></i> Invoices</span></label>'
        + '<label class="mg-toggle"><input type="checkbox" class="ci-grades" ' + (Number(c.send_grades)===1?'checked':'') + '><span><i class="fa-solid fa-chart-simple"></i> Grades</span></label>'
        + '<label class="mg-toggle"><input type="checkbox" class="ci-emg" ' + (Number(c.send_emergency)===1?'checked':'') + '><span><i class="fa-solid fa-triangle-exclamation"></i> Alerts</span></label>'
        + '</div>'
        + '<div class="c-actions">'
        + badge
        + (verified
            ? '<button type="button" class="gdn-btn" onclick="sendContactAction(this,\'snapshot\')" title="Email grade snapshot"><i class="fa-solid fa-chart-simple"></i></button>'
              + '<button type="button" class="gdn-btn" onclick="sendContactAction(this,\'transcript\')" title="Email transcript"><i class="fa-solid fa-file-lines"></i></button>'
            : '')
        + '<button type="button" class="gdn-btn" onclick="sendContactAction(this,\'test\')" title="Send Test Email"><i class="fa-solid fa-envelope-circle-check"></i></button>'
        + '</div></div></div>';
}


// ─── ADD / REMOVE ROWS ──────────────────────────────────────
// NOTE: Delete/remove of guardians, emergency contacts, and email
// recipients is intentionally NOT available in this UI — it is reserved
// for the college system. Staff can add and edit, but cannot remove a
// contact record. (Backend delete endpoints remain for admin use.)

function addGuardianRow() {
    const empty = document.getElementById('mgG-empty'); if (empty) empty.remove();
    document.getElementById('mgGuardians').insertAdjacentHTML('beforeend', guardianRow({}));
    document.querySelector('#mgGuardians .mg-row:last-child input').focus();
    refreshCounts();
}
function addEmergencyRow() {
    const empty = document.getElementById('mgE-empty'); if (empty) empty.remove();
    document.getElementById('mgEmergency').insertAdjacentHTML('beforeend', emergencyRow({}));
    document.querySelector('#mgEmergency .mg-row:last-child input').focus();
    refreshCounts();
}
function addEmailRow() {
    const empty = document.getElementById('mgC-empty'); if (empty) empty.remove();
    document.getElementById('mgEmail').insertAdjacentHTML('beforeend', emailRow({}));
    document.querySelector('#mgEmail .mg-row:last-child input').focus();
    refreshCounts();
}

// ─── AUTO-FILL FROM ENROLLMENT ──────────────────────────────
async function pullEnrollment() {
    if (savingContacts) return;
    const id = currentStudentId;
    const button = document.getElementById('mgAutofill');
    button.disabled = true;
    contactStatus.textContent = 'Importing contacts…';
    saveContactsButton.disabled = true;
    savingContacts = true;
    try {
        const response = await fetch('../api/contacts.php', {
            method:'POST', headers:{'Content-Type':'application/json'},
            body:JSON.stringify({action:'pull_enrollment', student_id:id}),
        });
        const result = await response.json();
        if (!response.ok || !result.success) throw new Error(result.message || 'Could not import enrollment contacts.');
        contactReload = true;
        const guardianResponse = await contactsRequest(id, contactSources[0], contactLoad.signal);
        const guardians = await guardianResponse.json();
        if (!guardianResponse.ok || !guardians.success) throw new Error('Contacts were imported. Reopen the dialog to refresh the list.');
        const existingIds = new Set([...document.querySelectorAll('#mgGuardians .g-row')].map(row => Number(row.dataset.gid)));
        const newGuardians = (guardians.data || []).filter(guardian => !existingIds.has(Number(guardian.id)));
        if (newGuardians.length) {
            document.getElementById('mgG-empty')?.remove();
            document.getElementById('mgGuardians').insertAdjacentHTML('beforeend', newGuardians.map(guardianRow).join(''));
        }
        refreshCounts();
        contactStatus.textContent = result.message || 'Enrollment contacts imported.';
    } catch (error) {
        contactStatus.textContent = error.message || 'Could not import enrollment contacts.';
    } finally {
        savingContacts = false;
        button.disabled = false;
        saveContactsButton.disabled = false;
    }
}

// ─── PER-ROW EMAIL ACTIONS (Test / Snapshot / Transcript) ───
async function sendContactAction(btn, kind) {
    const row = btn.closest('.c-row');
    const id = parseInt(row ? row.dataset.cid : '0', 10) || 0;
    if (!id) { contactStatus.textContent = 'Save the contact before sending email.'; return; }
    const orig = btn.innerHTML; btn.disabled = true; btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i>';
    const payload = { action: kind === 'test' ? 'test_email' : 'email_contact', id: id, student_id: currentStudentId };
    if (kind !== 'test') payload.kind = kind;
    try {
        const d = await fetch('../api/contacts.php', { method:'POST', headers:{'Content-Type':'application/json'}, body: JSON.stringify(payload) }).then(r => r.json());
        if (btn.isConnected) contactStatus.textContent = d.message;
    } catch (err) { if (btn.isConnected) contactStatus.textContent = 'Could not send email. Please try again.'; }
    btn.disabled = false; btn.innerHTML = orig;
}

// ─── SAVE ALL ───────────────────────────────────────────────
function ph11(v) {
    let d = String(v || '').replace(/\D/g, '');
    if (d.length === 12 && d.startsWith('63')) d = '0' + d.slice(2);
    if (d.length === 13 && d.startsWith('63')) d = '0' + d.slice(2);
    return /^09\d{9}$/.test(d);
}

async function saveAll() {
    if (!currentStudentId || savingContacts) return;
    savingContacts = true;
    const btn = saveContactsButton;
    btn.disabled = true;
    btn.textContent = 'Saving…';
    contactsDialog.querySelector('.gdn-modal-grid').inert = true;
    contactStatus.textContent = '';

    const api = (url, payload) => fetch(url, { method:'POST', headers:{'Content-Type':'application/json'}, body: JSON.stringify(payload) }).then(r => r.json());
    const seqStudents = async (action, payload) => {
        const result = await api('../api/students.php?action=' + action, payload);
        if (!result.success) throw new Error(result.message || 'Save failed');
        contactReload = true;
        return result;
    };
    const seqContacts = async (payload) => {
        const result = await api('../api/contacts.php', payload);
        if (!result.success) throw new Error(result.message || 'Save failed');
        contactReload = true;
        return result;
    };

    try {
        // Deletion is intentionally not available in this UI (reserved for
        // the college system) — save new/updated rows only.

        // NOW save guardians (only process rows that have at least a name)
        const gRows = document.querySelectorAll('.g-row');
        for (const row of gRows) {
            const fullName = row.querySelector('.gi-name').value.trim();
            if (!fullName) continue; // Skip empty rows

            const contactNumber = row.querySelector('.gi-contact').value;
            if (!ph11(contactNumber)) {
                throw new Error('Guardian contact number is required and must be an 11-digit mobile number (e.g. 09171234567).');
            }

            const res = await seqStudents('save-guardian', {
                id: parseInt(row.dataset.gid || '0', 10) || 0,
                student_id: currentStudentId,
                full_name: fullName,
                relationship: row.querySelector('.gi-rel').value,
                contact_number: contactNumber,
                email: row.querySelector('.gi-email').value,
                address: row.querySelector('.gi-address').value,
                is_primary: row.querySelector('.gi-primary').checked ? 1 : 0,
                is_emergency: row.querySelector('.gi-emergency').checked ? 1 : 0
            });
            // Remember the real DB id so a re-save updates instead of cloning.
            if (res && res.data && res.data.id) row.dataset.gid = res.data.id;
        }

        // NOW save emergency contacts (only process rows that have at least a name)
        const eRows = document.querySelectorAll('.e-row');
        for (const row of eRows) {
            const fullName = row.querySelector('.ei-name').value.trim();
            if (!fullName) continue; // Skip empty rows

            const contactNumber = row.querySelector('.ei-contact').value;
            if (!ph11(contactNumber)) {
                throw new Error('Emergency contact number is required and must be an 11-digit mobile number (e.g. 09171234567).');
            }

            const result = await seqStudents('save-emergency', {
                id: parseInt(row.dataset.eid || '0', 10) || 0,
                student_id: currentStudentId,
                full_name: fullName,
                relationship: row.querySelector('.ei-rel').value,
                contact_number: contactNumber,
                address: row.querySelector('.ei-address').value,
                is_primary: row.querySelector('.ei-primary').checked ? 1 : 0
            });
            if (result.data?.id) row.dataset.eid = result.data.id;
        }

        // NOW save email recipients (only process rows that have at least name and email)
        const cRows = document.querySelectorAll('.c-row');
        for (const row of cRows) {
            const fullName = row.querySelector('.ci-name').value.trim();
            const email = row.querySelector('.ci-email').value.trim();
            if (!fullName || !email) continue; // Skip incomplete rows

            const phone = row.querySelector('.ci-phone').value;
            if (!ph11(phone)) {
                throw new Error('Phone is required and must be an 11-digit mobile number (e.g. 09171234567).');
            }

            const result = await seqContacts({
                action: 'save',
                id: parseInt(row.dataset.cid || '0', 10) || 0,
                student_id: currentStudentId,
                full_name: fullName,
                email: email,
                relationship: row.querySelector('.ci-rel').value,
                phone: phone,
                send_billing: row.querySelector('.ci-billing').checked ? 1 : 0,
                send_grades: row.querySelector('.ci-grades').checked ? 1 : 0,
                send_emergency: row.querySelector('.ci-emg').checked ? 1 : 0
            });
            if (result.data?.id) row.dataset.cid = result.data.id;
        }

        contactStatus.textContent = 'Contacts updated.';
        window.location.reload();
    } catch (err) {
        contactStatus.textContent = err.message || 'Could not save contacts.';
        btn.disabled = false;
        btn.textContent = 'Save contacts';
        savingContacts = false;
        contactsDialog.querySelector('.gdn-modal-grid').inert = false;
    }
}

</script>

<?php include '../includes/footer.php'; ?>
