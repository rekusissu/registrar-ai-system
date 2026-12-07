<?php
define('GUARDIAN_CALL_MEDIA', true);
require_once __DIR__ . '/shared/security_headers.php';
require_once __DIR__ . '/shared/guardian_portal.php';
require_once __DIR__ . '/shared/functions.php';
require_once __DIR__ . '/shared/stored_file.php';
guardianStartSession();
require_once __DIR__ . '/shared/csrf_guard.php';
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex');
$ready = guardianPortalReady();
$db = Database::getInstance();
$appLayout = str_contains($_SERVER['HTTP_USER_AGENT'] ?? '', 'BCPGuardianApp/1');
$postAction = $_SERVER['REQUEST_METHOD'] === 'POST' ? guardianText($_POST, 'action') : '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $postAction === 'logout') {
    requireCsrf();
    $hash = guardianSessionHash();
    if ($hash && $ready) $db->delete('guardian_portal_sessions', 'token_hash=?', [$hash]);
    guardianAccessCookie('', time() - 3600);
    $_SESSION = [];
    session_destroy();
    setcookie(session_name(), '', ['expires' => time() - 3600, 'path' => app_url(), 'secure' => guardianHttps(), 'httponly' => true, 'samesite' => 'Strict']);
    header('Location: login.php?portal=guardian', true, 303);
    exit;
}
$account = $ready ? guardianAccountId() : 0;
if (!$account || ($_GET['activate'] ?? '') === '1') {
    $activation = ($_GET['activate'] ?? '') === '1' ? '&activate=1' : '';
    header('Location: login.php?portal=guardian' . $activation, true, 302);
    exit;
}
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCsrf();
    if ($postAction !== 'sign-out-other-devices') {
        http_response_code(405);
        exit;
    }
    $db->delete('guardian_portal_sessions', 'account_id=? AND token_hash<>?', [$account, guardianSessionHash()]);
    if (($_SERVER['HTTP_ACCEPT'] ?? '') === 'application/json') {
        header('Content-Type: application/json; charset=utf-8');
        guardianReply(['success' => true, 'message' => 'Other devices were signed out.']);
    }
    $_SESSION['guardian_settings_notice'] = 'Other devices were signed out.';
    $returnStudent = guardianPositiveId($_GET['student'] ?? null);
    header('Location: guardian-portal.php' . ($returnStudent ? '?student=' . $returnStudent : '') . '#app-settings', true, 303);
    exit;
}

$students = $account ? guardianStudents($db, $account) : [];
$studentId = guardianPositiveId($_GET['student'] ?? null);
$student = null;
foreach ($students as $candidate) {
    if ((int) $candidate['id'] === $studentId) $student = $candidate;
}
if (!$studentId) $student = $students[0] ?? null;
$esc = static fn($v) => htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
if (($_GET['view'] ?? '') === 'call-history') {
    if (!$student) {
        http_response_code(404);
        exit;
    }
    session_write_close();
    require __DIR__ . '/includes/guardian-call-history.php';
    exit;
}
$updatesOnly = ($_GET['view'] ?? '') === 'updates';
if ($updatesOnly && (!$student || !$appLayout)) {
    http_response_code(404);
    exit;
}
if ($updatesOnly) session_write_close();
$events = $student ? $db->fetchAll("SELECT l.event_type,l.location,UNIX_TIMESTAMP(l.scanned_at) AS scanned_epoch
    FROM rfid_scan_logs l JOIN guardian_gate_scans gs ON gs.scan_id=l.id
    WHERE l.student_id=? AND l.status='success' AND l.event_type IN ('entry','exit')
      AND l.scanned_at >= NOW() - INTERVAL 30 DAY ORDER BY l.scanned_at DESC,l.id DESC LIMIT 50", [$student['id']]) : [];
$noCall = !$students;
$profile = $sharing = $balance = null;
$hasPhoto = false;
$terms = $calendar = $schoolNotices = $documentProgress = [];
$canViewDocumentProgress = false;
if ($student) {
    $activeLink = guardianActiveLinkSql();
    $shareColumns = db_table_exists('guardian_portal_shares')
        ? 'MAX(p.share_grades) AS grades, MAX(p.share_balance) AS balance'
        : '0 AS grades, 0 AS balance';
    $shareJoin = db_table_exists('guardian_portal_shares') ? 'LEFT JOIN guardian_portal_shares p ON p.guardian_id=g.id' : '';
    $photoSelect = db_table_exists('documents') ? studentPhotoSelectSql() : 'NULL';
    $profile = $db->fetchOne("SELECT course,year_level,section,school_year,semester,status,$photoSelect AS photo_path
        FROM students s WHERE id=?", [$student['id']]);
    $hasPhoto = storedFileDiskPath($profile['photo_path']) !== null;
    $sharing = $db->fetchOne("SELECT $shareColumns FROM guardian_portal_links l
        JOIN guardian_portal_accounts a ON a.id=l.account_id JOIN guardians g ON g.id=l.guardian_id
        JOIN students s ON s.id=g.student_id $shareJoin WHERE a.id=? AND s.id=? AND $activeLink", [$account, $student['id']]);
    if ($sharing['balance'] && db_table_exists('finance')) {
        $balance = $db->fetchOne('SELECT balance,updated_at FROM finance WHERE student_id=?', [$student['id']]);
    }
    if ($sharing['grades'] && db_table_exists('academic_grades') && db_column_exists('academic_history', 'accepted_at')) {
        $terms = $db->fetchAll("SELECT h.id,h.school_year,h.semester,h.accepted_at FROM academic_history h
            WHERE h.student_id=? AND h.accepted_at IS NOT NULL
            AND EXISTS (SELECT 1 FROM academic_grades g WHERE g.academic_history_id=h.id)
            AND NOT EXISTS (SELECT 1 FROM academic_grades g WHERE g.academic_history_id=h.id AND g.source_system='demo')
            ORDER BY h.school_year DESC, h.semester DESC, h.id DESC LIMIT 12", [$student['id']]);
        $termIds = array_column($terms, 'id');
        $gradesByTerm = [];
        if ($termIds && !$updatesOnly) {
            $placeholders = implode(',', array_fill(0, count($termIds), '?'));
            foreach ($db->fetchAll("SELECT academic_history_id,subject,subject_code,final_rating,grade_status
                FROM academic_grades WHERE academic_history_id IN ($placeholders) ORDER BY subject_code,subject,id", $termIds) as $grade) {
                $gradesByTerm[$grade['academic_history_id']][] = $grade;
            }
        }
    }
    if (!$updatesOnly && db_table_exists('guardian_portal_events')) {
        $calendar = $db->fetchAll('SELECT title,starts_at,venue,details FROM guardian_portal_events
            WHERE is_published=1 AND starts_at>=? ORDER BY starts_at,id LIMIT 12', [date('Y-m-d H:i:s')]);
    }
    if (db_table_exists('guardian_portal_notices')) {
        $schoolNotices = $db->fetchAll("SELECT n.student_id,n.title,n.message,n.created_at
            FROM guardian_portal_notices n WHERE n.is_published=1 AND (n.student_id IS NULL OR n.student_id=?)
            AND EXISTS (SELECT 1 FROM guardian_portal_links l JOIN guardian_portal_accounts a ON a.id=l.account_id
                JOIN guardians g ON g.id=l.guardian_id JOIN students s ON s.id=g.student_id
                WHERE a.id=? AND s.id=? AND $activeLink)
            ORDER BY n.created_at DESC,n.id DESC LIMIT 20", [$student['id'], $account, $student['id']]);
    }
    if (!$updatesOnly && db_table_exists('guardian_portal_document_shares') && db_table_exists('document_requests')) {
        $documentAccess = "SELECT 1 FROM guardian_portal_document_shares d
            JOIN guardian_portal_links l ON l.guardian_id=d.guardian_id AND l.account_id=d.account_id
            JOIN guardian_portal_accounts a ON a.id=l.account_id JOIN guardians g ON g.id=l.guardian_id
            JOIN students s ON s.id=g.student_id WHERE a.id=? AND s.id=? AND $activeLink";
        $canViewDocumentProgress = (bool) $db->fetchColumn($documentAccess . ' LIMIT 1', [$account, $student['id']]);
        if ($canViewDocumentProgress) {
            $documentProgress = $db->fetchAll("SELECT request_id,document_type,document_status,estimated_release_at
                FROM document_requests WHERE student_id=? AND document_status<>'Draft'
                AND EXISTS ($documentAccess) ORDER BY id DESC LIMIT 25", [$student['id'], $account, $student['id']]);
        }
    }
}
$callHistory = $appLayout && $student ? guardianCallHistory($db, $account, (int) $student['id']) : null;
if ($updatesOnly) {
    require __DIR__ . '/includes/guardian-app-updates.php';
    exit;
}
$settingsNotice = $_SESSION['guardian_settings_notice'] ?? '';
unset($_SESSION['guardian_settings_notice']);
$guardianEmail = $appLayout ? $db->fetchColumn('SELECT email FROM guardian_portal_accounts WHERE id=?', [$account]) : '';
$initials = '';
if ($student) {
    $nameParts = preg_split('/\s+/u', trim($student['name']), -1, PREG_SPLIT_NO_EMPTY);
    $initials = mb_strtoupper(mb_substr($nameParts[0] ?? '', 0, 1)
        . (count($nameParts) > 1 ? mb_substr(end($nameParts), 0, 1) : ''));
}
$workspaceIcon = 'graduation-cap';
$workspaceKicker = 'Guardian services';
$workspaceTitle = 'Student overview';
$workspaceDescription = 'Review grades, school events, account balances, and campus activity.';
?>
<!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="csrf-token" content="<?= $esc(csrfToken()) ?>">
<title>Guardian Portal — BCP Registrar</title>
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css">
<link rel="stylesheet" href="css/users-workspace.css?v=<?= filemtime(__DIR__ . '/css/users-workspace.css') ?>">
<link rel="stylesheet" href="css/guardian-portal.css?v=<?= filemtime(__DIR__ . '/css/guardian-portal.css') ?>">
<?php if ($appLayout): ?><link rel="stylesheet" href="css/guardian-android.css?v=<?= filemtime(__DIR__ . '/css/guardian-android.css') ?>"><?php endif; ?>
</head><body class="gp-page<?= $appLayout ? ' gp-app' : '' ?>">
<a class="gp-skip" href="#overview">Skip to student overview</a>
<div class="gp-shell">
    <?php if ($appLayout): ?>
    <header class="gp-app-header">
        <span class="gp-app-brand-logo" aria-hidden="true"><img src="assets/images/BCP_LOGO.png" alt="" width="34" height="40"></span>
        <div class="gp-app-brand-copy"><h1>BCP Guardian</h1><p>Bestlink College of the Philippines</p></div>
        <a class="gp-app-header-link" href="#app-settings" aria-label="Settings"><i class="fas fa-gear" aria-hidden="true"></i></a>
    </header>
    <?php else: ?>
    <aside class="gp-rail">
        <header class="gp-brand">
            <img src="assets/images/BCP_LOGO.png" alt="" width="38" height="44">
            <span><strong>Guardian Portal</strong><small>Bestlink College<br> of the Philippines</small></span>
        </header>
        <div class="gp-rail-account">
            <span class="gp-rail-avatar" aria-hidden="true"><i class="fas fa-user"></i></span>
            <div><strong>Guardian access</strong><small><?= count($students) ?> linked <?= count($students) === 1 ? 'student' : 'students' ?></small></div>
        </div>
        <?php if ($student): ?>
        <nav class="gp-nav" aria-label="Portal sections">
            <a href="#overview"><i class="fas fa-house" aria-hidden="true"></i> Overview</a>
            <a href="#academics"><i class="fas fa-book-open" aria-hidden="true"></i> Academics</a>
            <a href="#events"><i class="fas fa-calendar-days" aria-hidden="true"></i> School events</a>
            <a href="#activity"><i class="fas fa-id-card" aria-hidden="true"></i> Campus activity</a>
            <a href="#call-history"><i class="fas fa-clock-rotate-left" aria-hidden="true"></i> Call history</a>
        </nav>
        <?php endif; ?>
        <form method="post" action="guardian-portal.php"><input type="hidden" name="csrf_token" value="<?= $esc(csrfToken()) ?>"><button type="submit" name="action" value="logout"><i class="fas fa-right-from-bracket" aria-hidden="true"></i> Sign out</button></form>
    </aside>
    <?php endif; ?>
<main id="overview" class="gp-dashboard" <?= $noCall ? '' : 'data-guardian-calls="guardian" data-endpoint="api/guardian-calls.php"' ?>>
    <?php if (!$noCall): ?>
        <div class="gp-call-tray" id="gpCallTray" role="region" aria-label="Minimized call" hidden>
            <i id="gpTrayIcon" class="fas fa-phone" aria-hidden="true"></i>
            <div><strong id="gpTrayType">Registrar call</strong><span id="gpTrayStatus">Call in progress</span></div>
            <button type="button" id="gpRestoreCall" <?= $appLayout ? 'aria-label="Return to call"' : '' ?>><?= $appLayout ? 'Return' : 'Return to call' ?></button>
            <button type="button" id="gpTrayEnd">End</button>
            <p id="gpTrayNotice" role="status" hidden></p>
        </div>
    <?php endif; ?>
    <?php if (!$appLayout): require __DIR__ . '/includes/account-workspace-hero.php'; endif; ?>
    <?php if (!$students): ?><section class="gp-panel"><h2>No linked students</h2><p>Contact the Registrar to check your current access.</p></section>
    <?php else: ?>
        <?php if (count($students) > 1 || !$student): ?>
            <nav class="gp-links" aria-label="Linked students">
            <span class="gp-picker-label">Linked students</span>
            <?php foreach ($students as $row): ?><a href="?student=<?= (int) $row['id'] ?>" <?= $student && $row['id'] === $student['id'] ? 'aria-current="page"' : '' ?>><?= $esc($row['name']) ?></a><?php endforeach; ?>
            </nav>
        <?php endif; ?>
        <?php if ($student): ?>
        <section class="gp-student" aria-labelledby="gpStudentName">
            <div class="gp-identity">
                <span class="gp-initials" aria-hidden="true"><?= $esc($initials ?: '·') ?>
                    <?php if ($hasPhoto): ?><img data-guardian-portrait alt="" width="61" height="61" src="api/guardian-student-photo.php?student=<?= (int) $student['id'] ?>"><?php endif; ?>
                </span>
                <div class="gp-profile-copy">
                    <?php if (!$appLayout): ?><p><?= $esc($student['student_number']) ?></p><?php endif; ?>
                    <h2 id="gpStudentName"><?= $esc($student['name']) ?></h2>
                    <p><?= $esc($profile['course'] ?: 'Program not on file') ?></p>
                    <?php if ($appLayout): ?>
                        <?php if ($student['student_number']): ?><p>Student No. <?= $esc($student['student_number']) ?></p><?php endif; ?>
                        <span class="gp-standing" data-standing="<?= $esc($profile['status']) ?>"><?= $esc(studentStatusLabel($profile['status'])) ?></span>
                    <?php endif; ?>
                </div>
            </div>
            <?php if ($appLayout): ?>
            <a class="gp-enrollment-link" href="#student-details" aria-label="View student details"><i class="fas fa-chevron-right" aria-hidden="true"></i></a>
            <?php else: ?>
            <span class="gp-standing" data-standing="<?= $esc($profile['status']) ?>"><?= $esc(studentStatusLabel($profile['status'])) ?></span>
            <dl>
                <div><dt>Year level</dt><dd><?= $esc($profile['year_level'] ? ((int) $profile['year_level'] >= 11 ? 'Grade ' : 'Year ') . $profile['year_level'] : 'Not on file') ?></dd></div>
                <div><dt>Section</dt><dd><?= $esc($profile['section'] ?: 'Not on file') ?></dd></div>
                <div><dt>School year</dt><dd><?= $esc($profile['school_year'] ?: 'Not on file') ?></dd></div>
                <div><dt>Semester</dt><dd><?= $esc($profile['semester'] ?: 'Not on file') ?></dd></div>
            </dl>
            <?php endif; ?>
        </section>
        <section class="gp-at-a-glance" aria-label="At a glance">
            <div><span class="gp-symbol gp-symbol-blue" aria-hidden="true"><i class="fas fa-wallet"></i></span><h2><?= $appLayout ? 'Balance' : 'Account balance' ?></h2>
                <strong><?= $balance ? '₱' . number_format((float) $balance['balance'], 2) : ($sharing['balance'] ? 'No balance on file' : 'Sharing disabled') ?></strong>
                <?php if ($appLayout): ?><a class="gp-app-balance-link" href="#student-balance" aria-label="View balance details"><i class="fas fa-chevron-right" aria-hidden="true"></i></a>
                <?php else: ?>
                    <p><?= $balance ? 'Recorded ' . $esc(date('M j, Y', strtotime($balance['updated_at']))) : 'Contact the Registrar for balance information.' ?></p>
                <?php endif; ?>
            </div>
            <div><span class="gp-symbol gp-symbol-green" aria-hidden="true"><i class="fas <?= $appLayout ? 'fa-wifi' : 'fa-id-card' ?>"></i></span><h2><?= $appLayout ? 'Campus tap' : 'Latest campus tap' ?></h2>
                <?php if ($appLayout): ?>
                    <?php $latestTap = (int) ($events[0]['scanned_epoch'] ?? 0); ?>
                    <strong class="gp-app-tap-time"><?= $latestTap ? $esc((date('Y-m-d', $latestTap) === date('Y-m-d') ? 'Today' : date('M j', $latestTap)) . ', ' . date('g:i A', $latestTap)) : 'No recent taps' ?></strong>
                    <a class="gp-app-tap-link" href="#activity" aria-label="View campus activity"><i class="fas fa-chevron-right" aria-hidden="true"></i></a>
                <?php else: ?>
                    <strong><?= $events ? ($events[0]['event_type'] === 'entry' ? 'Entry tap' : 'Exit tap') : 'No recent taps' ?></strong>
                    <p><?= $events ? $esc(date('M j · g:i A', (int) $events[0]['scanned_epoch'])) . ' · ' . $esc($events[0]['location'] ?: 'Campus gate') : 'Campus activity covers the past 30 days.' ?></p>
                <?php endif; ?>
            </div>
            <?php if (!$appLayout): ?>
                <div><span class="gp-symbol gp-symbol-violet" aria-hidden="true"><i class="fas fa-phone"></i></span><h2>Registrar calls</h2><p role="status" id="gpAvailability">Keep the portal open to receive web calls.</p><a class="gp-history-link" href="#call-history">View call history</a></div>
            <?php endif; ?>
        </section>
        <div class="gp-content">
        <section id="academics" class="gp-sheet gp-academics<?= $terms ? ' gp-has-grades' : '' ?>" aria-labelledby="gpAcademicsTitle">
            <header class="gp-sheet-header"><span class="gp-symbol gp-symbol-blue" aria-hidden="true"><i class="fas <?= $appLayout ? 'fa-chart-simple' : 'fa-book-open' ?>"></i></span><div><h2 id="gpAcademicsTitle"><?= $appLayout ? 'Grades' : 'Academic performance' ?></h2>
            <p><?= $sharing['grades'] ? 'Final ratings for terms accepted by the Registrar.' : 'The Registrar hasn’t enabled grade sharing for this student.' ?></p></div>
            <?php if ($appLayout && $terms): ?><a class="gp-app-record-link" href="#academics" aria-label="View all grades"><i class="fas fa-chevron-right" aria-hidden="true"></i></a><?php endif; ?>
            </header>
            <?php if ($sharing['grades'] && !$terms): ?><p class="gp-empty">No accepted grades are available yet.</p><?php endif; ?>
            <?php if ($appLayout && $terms): ?>
                <dl class="gp-app-grade-preview">
                    <?php foreach (array_slice($gradesByTerm[$terms[0]['id']] ?? [], 0, 2) as $grade): ?>
                        <div><dt><?= $esc($grade['subject']) ?></dt><dd><?= $esc($grade['final_rating'] ?? '—') ?></dd></div>
                    <?php endforeach; ?>
                </dl>
            <?php endif; ?>
            <?php foreach ($terms as $index => $term): ?>
                <details <?= $index === 0 ? 'open' : '' ?>>
                    <summary><?= $esc(implode(' · ', array_filter([$term['semester'], $term['school_year']])) ?: 'Academic term') ?></summary>
                    <table>
                        <thead><tr><th scope="col">Subject</th><th scope="col">Final rating</th><th scope="col">Result</th></tr></thead>
                        <tbody><?php foreach ($gradesByTerm[$term['id']] ?? [] as $grade): ?>
                        <tr><td><strong><?= $esc($grade['subject']) ?></strong><small><?= $esc($grade['subject_code']) ?></small></td>
                            <td><?= $esc($grade['final_rating'] ?? '—') ?></td>
                            <td><span class="gp-result" data-result="<?= $esc($grade['grade_status']) ?>"><?= $esc(ucfirst($grade['grade_status'] ?? '—')) ?></span></td></tr>
                        <?php endforeach; ?></tbody>
                    </table>
                </details>
            <?php endforeach; ?>
        </section>
        <section id="events" class="gp-sheet gp-agenda" aria-labelledby="gpAgendaTitle">
            <header class="gp-sheet-header"><span class="gp-symbol gp-symbol-violet" aria-hidden="true"><i class="fas fa-calendar-days"></i></span><div><h2 id="gpAgendaTitle"><?= $appLayout ? 'Upcoming Events' : 'School events' ?></h2><p><?= $appLayout ? 'Published by the Registrar.' : 'Upcoming dates published by the Registrar.' ?></p></div>
                <?php if ($appLayout && $calendar): ?><a class="gp-app-record-link" href="#events" aria-label="View all school events"><i class="fas fa-chevron-right" aria-hidden="true"></i></a><?php endif; ?>
            </header>
            <?php if (!$calendar): ?><p class="gp-empty">No upcoming events have been published.</p><?php endif; ?>
            <ul class="gp-calendar"><?php $lastMonth = ''; foreach ($calendar as $event): $starts = new DateTimeImmutable($event['starts_at']); $month = $starts->format('F Y'); ?>
                <li><?php if ($appLayout && $month !== $lastMonth): ?><strong class="gp-event-month"><?= $esc($month) ?></strong><?php endif; $lastMonth = $month; ?>
                    <time datetime="<?= $esc($starts->format(DATE_ATOM)) ?>"><small><?= $esc($starts->format('M')) ?></small><strong><?= $esc($starts->format('j')) ?></strong></time>
                    <div><h3><?= $esc($event['title']) ?></h3><p><?= $esc($starts->format('D, g:i A')) ?><?php if ($event['venue']): ?><span class="gp-event-venue"> · <?= $esc($event['venue']) ?></span><?php endif; ?></p>
                    <?php if ($event['details']): ?><p class="gp-event-details"><?= $esc($event['details']) ?></p><?php endif; ?></div></li>
            <?php endforeach; ?></ul>
        </section>
        <section id="activity" class="gp-sheet gp-activity" aria-labelledby="gpActivityTitle">
        <header class="gp-sheet-header"><span class="gp-symbol gp-symbol-green" aria-hidden="true"><i class="fas fa-id-card"></i></span><div><h2 id="gpActivityTitle">Campus activity</h2><p>Latest 50 gate taps in the past 30 days.</p></div></header>
        <?php if ($appLayout && $events): ?>
            <div class="gp-filter-bar">
                <label for="gpTapFilter">Show</label>
                <select id="gpTapFilter" data-gp-list-filter><option value="all">All taps</option><option value="entry">Entry only</option><option value="exit">Exit only</option></select>
                <span data-gp-filter-count role="status"></span>
            </div>
            <p class="gp-empty" data-gp-filter-empty hidden>No taps match this filter.</p>
        <?php endif; ?>
        <?php if (!$events): ?><p class="gp-empty">No campus taps recorded in this period.</p><?php endif; ?>
        <ul class="gp-events"><?php foreach ($events as $event): ?>
            <li data-tap="<?= $esc($event['event_type']) ?>" data-gp-filter-type="<?= $esc($event['event_type']) ?>"><span class="gp-tap-label"><?= $event['event_type'] === 'entry' ? 'Entry tap' : 'Exit tap' ?></span>
            <strong><?= $esc($event['location'] ?: 'Campus gate') ?></strong><time datetime="<?= $esc(date(DATE_ATOM, (int) $event['scanned_epoch'])) ?>"><?= $esc(date('M j, Y · g:i A', (int) $event['scanned_epoch'])) ?></time></li>
        <?php endforeach; ?></ul>
        <p class="gp-footnote">A tap records a card scan at a gate. It does not confirm the student’s current location.</p></section>
        <?php require __DIR__ . '/includes/guardian-call-history.php'; ?>
        <?php if ($appLayout): ?><p class="gp-notice gp-app-call-notice" role="status" id="gpAvailability">Keep the app open to receive calls.</p><?php endif; ?>
        </div>
        <?php else: ?><section class="gp-panel"><p>Choose a linked student above.</p></section><?php endif; ?>
        <?php if (!$student): ?><p class="gp-notice" role="status" id="gpAvailability">Keep the portal open to receive web calls.</p><?php endif; ?>
    <?php endif; ?>
    <?php if ($appLayout): require __DIR__ . '/includes/guardian-app-pages.php';
    elseif ($student): require __DIR__ . '/includes/guardian-notices-list.php';
    require __DIR__ . '/includes/guardian-document-progress.php';
    endif; ?>
    <?php if (!$noCall): require __DIR__ . '/includes/guardian-call-dialog.php'; endif; ?>
</main>
<?php if ($appLayout): ?>
    <nav class="gp-app-tabs" aria-label="App navigation">
        <a href="#overview"><i class="fas fa-house" aria-hidden="true"></i>Home</a>
        <?php if ($student): ?>
        <a href="#student-updates"><i class="fas fa-clock-rotate-left" aria-hidden="true"></i>Updates</a>
        <a href="#academics"><i class="far fa-rectangle-list" aria-hidden="true"></i>Records</a>
        <a href="#call-history"><i class="fas fa-video" aria-hidden="true"></i>Calls</a>
        <?php endif; ?>
        <a href="#app-more"><i class="fas fa-grip" aria-hidden="true"></i>More</a>
    </nav>
<?php endif; ?>
</div>
<?php if ($appLayout): ?><script defer src="js/guardian-android.js?v=<?= filemtime(__DIR__ . '/js/guardian-android.js') ?>"></script><?php endif; ?>
<?php if (!$noCall): ?><script defer src="js/guardian-calls.js?v=<?= filemtime(__DIR__ . '/js/guardian-calls.js') ?>"></script><?php endif; ?>
</body></html>
