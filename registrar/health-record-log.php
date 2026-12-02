<?php
require_once __DIR__ . '/../shared/security_headers.php';
require_once __DIR__ . '/../shared/session_config.php';
if (!isLoggedIn()) {
    header('Location: ../login.php');
    exit;
}
if (!in_array(getCurrentUserRole(), ['registrar_admin', 'super_admin'], true)) {
    http_response_code(403);
    exit('Access denied.');
}
header('Cache-Control: no-store');
require_once __DIR__ . '/../shared/database.php';
require_once __DIR__ . '/../shared/functions.php';
require_once __DIR__ . '/../shared/schema.php';
require_once __DIR__ . '/../shared/csrf_guard.php';

function healthEscape($value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function healthValue(array $source, string $key): string
{
    return is_string($source[$key] ?? null) ? trim($source[$key]) : '';
}

function healthDate(string $value): bool
{
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
    return $date && $date->format('Y-m-d') === $value;
}

function healthPositive($value): int
{
    return (int) (filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: 0);
}

function healthDateLabel(?string $value): string
{
    return $value ? date('M j, Y', strtotime($value)) : '—';
}

function healthSearchPattern(string $query): string
{
    return '%' . strtr($query, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
}

$db = Database::getInstance();
$ready = db_table_exists('student_health_log') && db_table_exists('student_health_workflow');
if (($_GET['lookup'] ?? null) === 'students' && $_SERVER['REQUEST_METHOD'] === 'GET') {
    header('Content-Type: application/json; charset=utf-8');
    if (!$ready) {
        http_response_code(503);
        echo '[]';
        exit;
    }
    $term = mb_substr(healthValue($_GET, 'find'), 0, 100);
    $pattern = healthSearchPattern($term);
    $matches = $db->fetchAll("SELECT id, student_number, CONCAT_WS(' ', first_name, last_name) AS name FROM students
        WHERE student_number LIKE ? ESCAPE '!' OR CONCAT_WS(' ', first_name, last_name) LIKE ? ESCAPE '!'
        ORDER BY last_name, first_name, id LIMIT 10", [$pattern, $pattern]);
    echo json_encode($matches, JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}
$categories = [
    'document' => 'Clearance notice',
    'referral' => 'Clinic referral',
    'accommodation' => 'Accommodation notice',
    'follow_up' => 'Follow-up',
    'reported_concern' => 'Legacy reported concern',
];
$statuses = ['open' => 'Open', 'follow_up' => 'Follow-up scheduled', 'closed' => 'Closed'];
$offices = ['campus_clinic' => 'Campus clinic', 'external_provider' => 'External provider', 'student_services' => 'Student Services'];
$outcomes = ['cleared' => 'Cleared', 'restrictions_issued' => 'Restrictions issued', 'clearance_pending' => 'Clearance pending', 'notice_received' => 'Accommodation notice received'];
$actions = ['await_clinic' => 'Await clinic response', 'verify_notice' => 'Verify notice', 'notify_student' => 'Notify student', 'confirm_accommodation' => 'Confirm accommodation handoff'];
$queueFilters = ['all' => 'All open', 'awaiting' => 'Awaiting clinic', 'today' => 'Due today', 'overdue' => 'Overdue', 'verified' => 'Outcome verified'];
$today = date('Y-m-d');
$q = mb_substr(healthValue($_GET, 'q'), 0, 100);
$studentId = healthPositive($_GET['student'] ?? null);
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !healthPositive($_POST['entry_id'] ?? null)) {
    $studentId = healthPositive($_POST['selected_student'] ?? null);
}
$studentPage = max(1, min(100000, healthPositive($_GET['directory'] ?? null)));
$recordPage = max(1, min(100000, healthPositive($_GET['page'] ?? null)));
$statusFilter = healthValue($_GET, 'status');
$categoryFilter = healthValue($_GET, 'category');
$requestedView = healthValue($_GET, 'view');
$view = in_array($requestedView, ['queue', 'students'], true) ? $requestedView : ($studentId || $q !== '' ? 'students' : 'queue');
$queueFilter = healthValue($_GET, 'queue');
if (!isset($queueFilters[$queueFilter])) $queueFilter = 'all';
if (!isset($statuses[$statusFilter])) $statusFilter = '';
if (!isset($categories[$categoryFilter])) $categoryFilter = '';
$context = ['q' => $q, 'student' => $studentId, 'directory' => $studentPage > 1 ? $studentPage : null,
    'page' => $recordPage > 1 ? $recordPage : null, 'status' => $statusFilter, 'category' => $categoryFilter,
    'view' => $view, 'queue' => $queueFilter === 'all' ? null : $queueFilter];
$healthUrl = static function (array $changes = []) use ($context): string {
    $params = array_filter(array_replace($context, $changes), static fn($value) => $value !== '' && $value !== null && $value !== 0);
    return 'health-record-log.php' . ($params ? '?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986) : '');
};
$closeUrl = $healthUrl($view === 'queue' ? ['student' => null] : []);
$newEntry = ($_GET['new'] ?? null) === '1';
$editing = ($_GET['edit'] ?? null) === '1';

$student = $studentId ? $db->fetchOne("SELECT id, student_number, first_name, last_name, course, year_level
    FROM students WHERE id = ?", [$studentId]) : null;
$error = '';
$success = $_SESSION['health_log_notice'] ?? '';
unset($_SESSION['health_log_notice']);
$entryId = healthPositive($_GET['entry'] ?? null);
$form = ['id' => 0, 'version' => 0, 'entry_date' => $today, 'category' => '', 'title' => '',
    'notes' => '', 'status' => 'open', 'follow_up_date' => '', 'issuing_office' => '', 'outcome' => '',
    'reference_number' => '', 'verified_date' => '', 'next_action' => ''];
$openDialog = false;
$reviewing = false;
$activity = [];
$workflowFields = ['issuing_office', 'outcome', 'reference_number', 'verified_date', 'next_action'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCsrf();
    if (!$ready || !$student) {
        http_response_code(!$student ? 404 : 503);
        exit('Health log unavailable.');
    }
    $form['id'] = healthPositive($_POST['entry_id'] ?? null);
    $form['version'] = healthPositive($_POST['version'] ?? null);
    foreach (array_merge(['entry_date', 'category', 'status', 'follow_up_date'], $workflowFields) as $field) {
        $form[$field] = healthValue($_POST, $field);
    }
    $legacy = $form['id'] ? $db->fetchOne('SELECT category FROM student_health_log WHERE id=? AND student_id=?',
        [$form['id'], $studentId]) : null;
    $openDialog = true;
    if (!healthDate($form['entry_date']) || $form['entry_date'] > $today) {
        $error = 'Enter a valid record date on or before today.';
    } elseif (!isset($categories[$form['category']], $statuses[$form['status']])
        || ($form['category'] === 'reported_concern' && ($legacy['category'] ?? '') !== 'reported_concern')) {
        $error = 'Choose a category and status.';
    } elseif (!isset($offices[$form['issuing_office']])) {
        $error = 'Choose the issuing or receiving office.';
    } elseif (($form['outcome'] !== '' && !isset($outcomes[$form['outcome']]))
        || ($form['next_action'] !== '' && !isset($actions[$form['next_action']]))) {
        $error = 'Choose a valid outcome and next action.';
    } elseif ($form['reference_number'] !== '' && !preg_match('~\A[\p{L}\p{N}][\p{L}\p{N} ./_\-]{0,63}\z~u', $form['reference_number'])) {
        $error = 'Use up to 64 letters, numbers, spaces, periods, slashes, underscores or dashes in the reference.';
    } elseif ($form['verified_date'] !== '' && (!healthDate($form['verified_date']) || $form['verified_date'] < $form['entry_date']
        || $form['verified_date'] > $today || !isset($outcomes[$form['outcome']]) || $form['outcome'] === 'clearance_pending')) {
        $error = 'Enter a verification date between the record date and today for a received outcome.';
    } elseif ($form['status'] === 'closed' && $form['outcome'] !== '' && $form['verified_date'] === '') {
        $error = 'Verify the outcome before closing the entry. Leave the outcome blank if the case was closed without one.';
    } elseif ($form['status'] === 'follow_up' && $form['follow_up_date'] === '') {
        $error = 'Enter a due date for this follow-up.';
    } elseif ($form['status'] === 'follow_up' && $form['next_action'] === '') {
        $error = 'Choose the next action for this follow-up.';
    } elseif ($form['follow_up_date'] !== '' && (!healthDate($form['follow_up_date']) || $form['follow_up_date'] < $form['entry_date'])) {
        $error = 'Enter a follow-up date on or after the record date.';
    }

    if ($error === '') {
        $actor = (int) $_SESSION['user_id'];
        $values = ['entry_date' => $form['entry_date'], 'category' => $form['category'],
            'status' => $form['status'], 'follow_up_date' => $form['status'] === 'closed' ? null : ($form['follow_up_date'] ?: null),
            'updated_by' => $actor];
        $db->beginTransaction();
        try {
            if ($form['id']) {
                $previous = $db->fetchOne('SELECT version, status FROM student_health_log WHERE id=? AND student_id=? FOR UPDATE',
                    [$form['id'], $studentId]);
                if (!$previous) {
                    $error = 'This entry is unavailable for the selected student.';
                } elseif ((int) $previous['version'] !== $form['version']) {
                    $error = 'Someone updated this entry while it was open. Close and reopen it to review the latest version.';
                } else {
                    $db->update('student_health_log', $values + ['version' => $form['version'] + 1],
                        'id=? AND student_id=?', [$form['id'], $studentId]);
                    $id = $form['id'];
                }
            } else {
                $id = $db->insert('student_health_log', $values + ['student_id' => $studentId, 'created_by' => $actor,
                    'title' => $categories[$form['category']], 'notes' => '']);
            }
            if ($error === '') {
                $nextAction = $form['status'] === 'closed' ? null : ($form['next_action'] ?: null);
                $handoff = [$form['issuing_office'], $form['outcome'] ?: null, $form['reference_number'] === '' ? null : $form['reference_number'],
                    $form['verified_date'] ?: null, $nextAction];
                $db->query('INSERT INTO student_health_workflow (entry_id, issuing_office, outcome, reference_number, verified_date, next_action)
                    VALUES (?, ?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE issuing_office=?, outcome=?, reference_number=?, verified_date=?, next_action=?',
                    array_merge([$id], $handoff, $handoff));
                writeAuditActivity($db, $actor, $form['id'] ? 'student_health_entry_updated' : 'student_health_entry_created',
                    null, 'student_health_log', $id);
                if ($form['status'] === 'closed' && ($previous['status'] ?? null) !== 'closed') {
                    writeAuditActivity($db, $actor, 'student_health_entry_closed', null, 'student_health_log', $id);
                }
                $db->commit();
                $_SESSION['health_log_notice'] = $form['id'] ? 'Health entry updated.' : 'Health entry added.';
                header('Location: ' . $healthUrl(['entry' => $id]), true, 303);
                exit;
            }
            $db->rollBack();
        } catch (Throwable $exception) {
            if ($db->inTransaction()) $db->rollBack();
            error_log('[health-log] Entry save failed: ' . get_class($exception));
            $error = 'The entry could not be saved. Try again.';
        }
    }
} elseif ($ready && $student && $entryId) {
    $entry = $db->fetchOne('SELECT h.id, h.version, h.entry_date, h.category, h.title, h.notes, h.status, h.follow_up_date, h.created_at,
        w.issuing_office, w.outcome, w.reference_number, w.verified_date, w.next_action
        FROM student_health_log h LEFT JOIN student_health_workflow w ON w.entry_id=h.id WHERE h.id=? AND h.student_id=?', [$entryId, $studentId]);
    if ($entry) {
        try {
            writeAuditActivity($db, $_SESSION['user_id'], 'student_health_entry_viewed', null, 'student_health_log', $entryId);
            $form = $entry;
            $openDialog = true;
            $reviewing = !$editing;
            if ($reviewing) {
                $activity[] = ['label' => $entry['category'] === 'referral' ? 'Referral recorded' : 'Entry recorded', 'date' => $entry['created_at']];
                if ($entry['verified_date']) {
                    $activity[] = ['label' => 'Outcome verified', 'date' => $entry['verified_date']];
                }
                if ($entry['status'] === 'closed') {
                    $closedAt = $db->fetchColumn("SELECT MAX(created_at) FROM audit_logs
                        WHERE table_name='student_health_log' AND record_id=? AND action='student_health_entry_closed'", [$entryId]);
                    $activity[] = ['label' => 'Case closed', 'date' => $closedAt ?: null];
                }
            }
        } catch (Throwable $exception) {
            error_log('[health-log] Entry view audit failed: ' . get_class($exception));
            $error = 'The entry could not be opened. Try again.';
        }
    } else {
        $error = 'This entry is unavailable for the selected student.';
    }
}

$studentWhere = '';
$studentParams = [];
if ($q !== '') {
    $pattern = healthSearchPattern($q);
    $studentWhere = "WHERE student_number LIKE ? ESCAPE '!' OR CONCAT_WS(' ', first_name, last_name) LIKE ? ESCAPE '!'";
    $studentParams = [$pattern, $pattern];
}
$studentTotal = $view === 'students' ? (int) $db->fetchColumn("SELECT COUNT(*) FROM students $studentWhere", $studentParams) : 0;
$studentPages = max(1, (int) ceil($studentTotal / 10));
$studentPage = min($studentPage, $studentPages);
$studentOffset = ($studentPage - 1) * 10;
$students = $view === 'students' ? $db->fetchAll("SELECT id, student_number, first_name, last_name, course FROM students
    $studentWhere ORDER BY last_name, first_name, id LIMIT 10 OFFSET $studentOffset", $studentParams) : [];
$queue = [];
$queueCounts = array_fill_keys(array_keys($queueFilters), 0);
if ($ready && $view === 'queue') {
    $queueFrom = "FROM student_health_log h INNER JOIN students s ON s.id=h.student_id
        LEFT JOIN student_health_workflow w ON w.entry_id=h.id WHERE h.status <> 'closed'";
    $queueParams = [];
    if ($q !== '') {
        $queueFrom .= " AND (s.student_number LIKE ? ESCAPE '!' OR CONCAT_WS(' ', s.first_name, s.last_name) LIKE ? ESCAPE '!')";
        $queueParams = [healthSearchPattern($q), healthSearchPattern($q)];
    }
    $queueCounts = $db->fetchOne("SELECT COUNT(*) AS `all`,
        COALESCE(SUM(w.next_action='await_clinic'),0) AS awaiting,
        COALESCE(SUM(h.follow_up_date=?),0) AS today, COALESCE(SUM(h.follow_up_date<?),0) AS overdue,
        COALESCE(SUM(w.verified_date IS NOT NULL),0) AS verified $queueFrom", array_merge([$today, $today], $queueParams));
    $queueConditions = ['all' => '', 'awaiting' => " AND w.next_action='await_clinic'",
        'today' => ' AND h.follow_up_date=?', 'overdue' => ' AND h.follow_up_date<?', 'verified' => ' AND w.verified_date IS NOT NULL'];
    $queuePages = max(1, (int) ceil($queueCounts[$queueFilter] / 12));
    $recordPage = min($recordPage, $queuePages);
    $queueOffset = ($recordPage - 1) * 12;
    $queue = $db->fetchAll("SELECT h.id, h.student_id, h.category, h.status, h.follow_up_date, h.entry_date,
        s.first_name, s.last_name, s.student_number, w.next_action, w.verified_date, w.issuing_office, w.reference_number
        $queueFrom {$queueConditions[$queueFilter]}
        ORDER BY h.follow_up_date IS NULL, h.follow_up_date, h.entry_date DESC, h.id DESC LIMIT 12 OFFSET $queueOffset",
        array_merge($queueParams, in_array($queueFilter, ['today', 'overdue'], true) ? [$today] : []));
}
$records = [];
$summary = ['total' => 0, 'pending' => 0, 'closed' => 0];
$recordPages = 1;
if ($ready && $student && $view === 'students') {
    $summary = $db->fetchOne("SELECT COUNT(*) AS total,
        COALESCE(SUM(status='follow_up'),0) AS pending, COALESCE(SUM(status='closed'),0) AS closed
        FROM student_health_log WHERE student_id=?", [$studentId]);
    $where = 'h.student_id=?';
    $params = [$studentId];
    if ($statusFilter) {
        $where .= ' AND h.status=?';
        $params[] = $statusFilter;
    }
    if ($categoryFilter) {
        $where .= ' AND h.category=?';
        $params[] = $categoryFilter;
    }
    $recordTotal = (int) $db->fetchColumn("SELECT COUNT(*) FROM student_health_log h WHERE $where", $params);
    $recordPages = max(1, (int) ceil($recordTotal / 12));
    $recordPage = min($recordPage, $recordPages);
    $recordOffset = ($recordPage - 1) * 12;
    $records = $db->fetchAll("SELECT h.id,h.entry_date,h.category,h.status,h.follow_up_date,
        w.outcome, w.verified_date, w.next_action, u.full_name AS author FROM student_health_log h LEFT JOIN users u ON u.id=h.created_by
        LEFT JOIN student_health_workflow w ON w.entry_id=h.id
        WHERE $where ORDER BY h.entry_date DESC,h.id DESC LIMIT 12 OFFSET $recordOffset", $params);
}

$page_title = $workspaceTitle = 'Health Record Log';
$workspaceKicker = 'Student records';
$workspaceDescription = 'Track clinic referrals, clearance notices, and follow-ups.';
$workspaceIcon = 'clipboard-list';
if ($ready) {
    $workspaceActionUrl = $healthUrl(['new' => 1]);
    $workspaceActionLabel = 'Add entry';
}
$APP_ROOT = '../';
$ACTIVE_NAV = 'health';
$body_page = 'health-log';
$extra_css = ['users-workspace.css', 'health-log.css'];
require __DIR__ . '/../includes/header.php';
require __DIR__ . '/../includes/sidebar.php';
?>

<main class="dashboard-main">
    <div class="dashboard-container uw-workspace hl-workspace">
        <?php require __DIR__ . '/../includes/account-workspace-hero.php'; ?>
        <nav class="hl-views" aria-label="Health Record Log views">
            <a href="health-record-log.php" <?= $view === 'queue' ? 'aria-current="page"' : '' ?>>Follow-up queue</a>
            <a href="<?= healthEscape($healthUrl(['view' => 'students', 'queue' => null, 'page' => null, 'q' => null])) ?>" <?= $view === 'students' ? 'aria-current="page"' : '' ?>>Student records</a>
        </nav>
        <?php if (!$ready): ?>
            <p class="hl-notice" role="status">Apply the Health Record Log and health workflow database migrations to open this workspace.</p>
        <?php endif; ?>
        <?php if ($success && !$reviewing): ?><p class="hl-notice hl-success" role="status"><?= healthEscape($success) ?></p><?php endif; ?>
        <?php if ($error && !$openDialog): ?><p class="hl-notice" role="alert"><?= healthEscape($error) ?></p><?php endif; ?>
        <?php if ($view === 'queue' && $ready): ?>
            <section class="hl-panel hl-queue" aria-labelledby="hlQueueTitle">
                <header class="hl-student-header">
                    <div><h2 id="hlQueueTitle">Registrar follow-ups</h2><p>Review open referrals and notices across all students.</p></div>
                    <form class="hl-queue-search" method="get" role="search" aria-label="Search follow-ups">
                        <input type="hidden" name="view" value="queue">
                        <?php if ($queueFilter !== 'all'): ?><input type="hidden" name="queue" value="<?= healthEscape($queueFilter) ?>"><?php endif; ?>
                        <label class="sr-only" for="hlQueueSearch">Search student by name or ID</label>
                        <div class="hl-queue-search-field">
                            <button type="submit" aria-label="Search follow-ups"><i class="fas fa-search" aria-hidden="true"></i></button>
                            <input id="hlQueueSearch" class="form-control" name="q" type="search" maxlength="100" value="<?= healthEscape($q) ?>" placeholder="Search student by name or ID…">
                        </div>
                        <?php if ($q !== ''): ?><a class="hl-clear" href="<?= healthEscape($healthUrl(['q' => null, 'page' => null])) ?>">Clear</a><?php endif; ?>
                    </form>
                </header>
                <nav class="hl-queue-filters" aria-label="Filter follow-ups">
                    <?php foreach ($queueFilters as $key => $label): ?>
                        <a href="<?= healthEscape($healthUrl(['queue' => $key === 'all' ? null : $key, 'page' => null])) ?>"
                            <?= $queueFilter === $key ? 'aria-current="page"' : '' ?> data-queue="<?= $key ?>">
                            <span><?= $label ?></span><strong><?= number_format((int) $queueCounts[$key]) ?></strong>
                        </a>
                    <?php endforeach; ?>
                </nav>
                <div class="hl-queue-list" tabindex="0" role="region" aria-label="Follow-up table">
                    <table class="hl-queue-table">
                        <colgroup><col><col><col><col><col><col></colgroup>
                        <thead><tr>
                            <th scope="col">Student</th><th scope="col">Record</th><th scope="col">Next action</th>
                            <th scope="col">Due date</th><th scope="col">Status</th><th scope="col">Action</th>
                        </tr></thead>
                        <tbody>
                        <?php foreach ($queue as $row):
                            $name = trim($row['first_name'] . ' ' . $row['last_name']);
                            $due = $row['follow_up_date'];
                            $queueStatus = match (true) {
                                $due && $due < $today => 'Overdue',
                                $due === $today => 'Due today',
                                !empty($row['verified_date']) => 'Outcome verified',
                                $row['next_action'] === 'await_clinic' => 'Awaiting clinic',
                                $row['status'] === 'follow_up' => 'Scheduled',
                                default => $statuses[$row['status']],
                            }; ?>
                            <tr>
                                <th scope="row"><strong><?= healthEscape($name) ?></strong>
                                    <small><?= healthEscape($offices[$row['issuing_office'] ?? ''] ?? '—') ?></small></th>
                                <td><strong><?= healthEscape($row['student_number'] ?: 'No student ID') ?></strong>
                                    <small><?= healthEscape($row['reference_number'] ? $row['reference_number'] . ' · ' . $categories[$row['category']] : $categories[$row['category']]) ?></small></td>
                                <td><?= healthEscape($actions[$row['next_action'] ?? ''] ?? '—') ?></td>
                                <td><time<?= $due ? ' datetime="' . healthEscape($due) . '"' : '' ?>><?= healthEscape(healthDateLabel($due)) ?></time></td>
                                <td><span class="hl-due" data-due="<?= healthEscape($queueStatus) ?>"><?= healthEscape($queueStatus) ?></span></td>
                                <td><a class="hl-review" href="<?= healthEscape($healthUrl(['student' => (int) $row['student_id'], 'entry' => (int) $row['id']])) ?>">
                                    Review<span class="sr-only"> <?= healthEscape($name) ?></span></a></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?php if ($queue): ?>
                    <?php if ($queuePages > 1): ?>
                        <nav class="hl-pagination" aria-label="Follow-up queue pages">
                            <span>Page <?= $recordPage ?> of <?= $queuePages ?></span>
                            <?php if ($recordPage > 1): ?><a href="<?= healthEscape($healthUrl(['page' => $recordPage - 1])) ?>">Previous</a><?php endif; ?>
                            <?php if ($recordPage < $queuePages): ?><a href="<?= healthEscape($healthUrl(['page' => $recordPage + 1])) ?>">Next</a><?php endif; ?>
                        </nav>
                    <?php endif; ?>
                <?php else: ?>
                    <div class="hl-empty hl-start"><span><i class="fas fa-clipboard-check" aria-hidden="true"></i></span>
                        <h3><?= $queueFilter === 'all' && $q === '' ? 'No open follow-ups' : 'No matching follow-ups' ?></h3>
                        <p><?= $queueFilter === 'all' && $q === '' ? 'Open referrals and notices appear here once recorded.' : 'Change the search or filter to see other open entries.' ?></p></div>
                <?php endif; ?>
            </section>
        <?php elseif ($view === 'students'): ?>
        <div class="hl-workspace-grid">
            <aside class="hl-panel hl-directory" aria-labelledby="hlDirectoryTitle">
                <div class="hl-panel-heading">
                    <h2 id="hlDirectoryTitle"><i class="fas fa-user-graduate" aria-hidden="true"></i> Student directory</h2>
                </div>
                <form method="get" class="hl-directory-search">
                    <input type="hidden" name="view" value="students">
                    <label for="healthStudentSearch">Find a student</label>
                    <div>
                        <input id="healthStudentSearch" name="q" class="form-control" value="<?= healthEscape($q) ?>"
                               placeholder="Name or student ID" maxlength="100" type="search">
                        <button type="submit" class="btn btn-secondary" aria-label="Search students"><i class="fas fa-search" aria-hidden="true"></i></button>
                    </div>
                </form>
                <nav class="hl-roster" aria-label="Health log student directory">
                    <?php foreach ($students as $row):
                        $selected = $studentId === (int) $row['id'];
                        $name = trim($row['first_name'] . ' ' . $row['last_name']); ?>
                        <a href="<?= healthEscape($healthUrl(['student' => (int) $row['id'], 'page' => null, 'status' => null, 'category' => null])) ?>"
                           <?= $selected ? 'aria-current="page"' : '' ?>>
                            <span class="hl-avatar" aria-hidden="true"><?= healthEscape(mb_strtoupper(mb_substr($row['first_name'], 0, 1) . mb_substr($row['last_name'], 0, 1))) ?></span>
                            <span><strong><?= healthEscape($name) ?></strong><small><?= healthEscape($row['student_number'] ?: 'No student ID') ?></small></span>
                            <i class="fas fa-chevron-right" aria-hidden="true"></i>
                        </a>
                    <?php endforeach; ?>
                    <?php if (!$students): ?><p class="hl-directory-empty">No students match your search.</p><?php endif; ?>
                </nav>
                <div class="hl-pagination">
                    <span><?= number_format($studentTotal) ?> <?= $studentTotal === 1 ? 'student' : 'students' ?></span>
                    <?php if ($studentPage > 1): ?><a href="<?= healthEscape($healthUrl(['directory' => $studentPage - 1])) ?>" aria-label="Previous students">‹</a><?php endif; ?>
                    <?php if ($studentPage < $studentPages): ?><a href="<?= healthEscape($healthUrl(['directory' => $studentPage + 1])) ?>" aria-label="Next students">›</a><?php endif; ?>
                </div>
            </aside>
            <section class="hl-panel hl-records" aria-label="Selected student health log">
                <?php if (!$student): ?>
                    <div class="hl-empty hl-start">
                        <span><i class="fas fa-notes-medical" aria-hidden="true"></i></span>
                        <h2><?= $studentId ? 'Student unavailable' : 'Select a student' ?></h2>
                        <p>Choose a student from the directory to view or add entries.</p>
                    </div>
                <?php else: ?>
                    <div class="hl-student-header">
                        <div>
                            <h2><?= healthEscape(trim($student['first_name'] . ' ' . $student['last_name'])) ?></h2>
                            <p><?= healthEscape(implode(' · ', array_filter([$student['student_number'], $student['course'],
                                $student['year_level'] ? 'Year ' . $student['year_level'] : '']))) ?></p>
                        </div>
                    </div>
                    <?php if ($ready): ?>
                        <dl class="hl-summary">
                            <div><dt>Total entries</dt><dd><?= (int) $summary['total'] ?></dd></div>
                            <div><dt>Follow-up</dt><dd><?= (int) $summary['pending'] ?></dd></div>
                            <div><dt>Closed</dt><dd><?= (int) $summary['closed'] ?></dd></div>
                        </dl>
                        <div class="hl-log-heading">
                            <div><h3>Record timeline</h3><p>Latest record date first</p></div>
                            <form method="get" class="hl-filters">
                                <?php foreach (['student' => $studentId, 'q' => $q, 'directory' => $studentPage] as $key => $value): ?>
                                    <input type="hidden" name="<?= $key ?>" value="<?= healthEscape($value) ?>">
                                <?php endforeach; ?>
                                <label>Status<select class="form-control" name="status"><option value="">All statuses</option>
                                    <?php foreach ($statuses as $key => $label): ?><option value="<?= $key ?>" <?= $statusFilter === $key ? 'selected' : '' ?>><?= $label ?></option><?php endforeach; ?>
                                </select></label>
                                <label>Category<select class="form-control" name="category"><option value="">All categories</option>
                                    <?php foreach ($categories as $key => $label): ?><option value="<?= $key ?>" <?= $categoryFilter === $key ? 'selected' : '' ?>><?= $label ?></option><?php endforeach; ?>
                                </select></label>
                                <button type="submit" class="btn btn-secondary">Apply</button>
                                <?php if ($statusFilter || $categoryFilter): ?>
                                    <a class="hl-clear" href="<?= healthEscape($healthUrl(['status' => null, 'category' => null, 'page' => null])) ?>">Clear</a>
                                <?php endif; ?>
                            </form>
                        </div>
                        <?php if ($records): ?>
                            <ol class="hl-timeline">
                                <?php foreach ($records as $record): ?>
                                    <li>
                                        <time datetime="<?= healthEscape($record['entry_date']) ?>"><?= healthEscape(date('M j, Y', strtotime($record['entry_date']))) ?></time>
                                        <div class="hl-entry">
                                            <div class="hl-entry-labels">
                                                <span><?= healthEscape($categories[$record['category']]) ?></span>
                                                <span class="hl-state" data-state="<?= healthEscape($record['status']) ?>"><?= healthEscape($statuses[$record['status']]) ?></span>
                                            </div>
                                            <h4><?= healthEscape($outcomes[$record['outcome'] ?? ''] ?? $categories[$record['category']]) ?></h4>
                                            <?php if ($record['verified_date']): ?><p class="hl-verified"><i class="fas fa-circle-check" aria-hidden="true"></i> Verified <?= healthEscape(date('M j, Y', strtotime($record['verified_date']))) ?></p><?php endif; ?>
                                            <p>Recorded by <?= healthEscape($record['author'] ?? 'Former staff account') ?>
                                                <?php if ($record['follow_up_date'] && $record['status'] !== 'closed'): ?>
                                                    <span class="<?= $record['follow_up_date'] < $today ? 'hl-overdue' : '' ?>">· Follow-up <?= healthEscape(date('M j, Y', strtotime($record['follow_up_date']))) ?></span>
                                                <?php endif; ?>
                                            </p>
                                        </div>
                                        <a class="hl-review" href="<?= healthEscape($healthUrl(['entry' => (int) $record['id']])) ?>">Review<span class="sr-only"> <?= healthEscape($categories[$record['category']]) ?></span><i class="fas fa-arrow-right" aria-hidden="true"></i></a>
                                    </li>
                                <?php endforeach; ?>
                            </ol>
                            <?php if ($recordPages > 1): ?>
                                <nav class="hl-pagination" aria-label="Health records pages">
                                    <span>Page <?= $recordPage ?> of <?= $recordPages ?></span>
                                    <?php if ($recordPage > 1): ?><a href="<?= healthEscape($healthUrl(['page' => $recordPage - 1])) ?>">Previous</a><?php endif; ?>
                                    <?php if ($recordPage < $recordPages): ?><a href="<?= healthEscape($healthUrl(['page' => $recordPage + 1])) ?>">Next</a><?php endif; ?>
                                </nav>
                            <?php endif; ?>
                        <?php else: ?>
                            <div class="hl-empty"><span><i class="fas fa-clipboard-list" aria-hidden="true"></i></span>
                                <h3><?= $statusFilter || $categoryFilter ? 'No entries match these filters' : 'No health entries yet' ?></h3>
                                <p><?= $statusFilter || $categoryFilter ? 'Change or clear the filters to see other entries.' : 'Use Add entry to record the first notice, referral, or follow-up.' ?></p></div>
                        <?php endif; ?>
                    <?php endif; ?>
                <?php endif; ?>
            </section>
        </div>
        <?php endif; ?>
    </div>
</main>

<?php if ($ready): ?>
<dialog class="hl-dialog <?= $reviewing ? 'hl-dialog-review' : 'hl-dialog-entry' ?>" id="healthEntryDialog"
    aria-labelledby="hlDialogTitle" data-close-url="<?= healthEscape($closeUrl) ?>"
    data-auto-open="<?= $openDialog || $newEntry ? '1' : '0' ?>">
    <div class="hl-dialog-layout">
        <header>
            <span class="hl-dialog-icon"><i class="fas fa-clipboard-list" aria-hidden="true"></i></span>
            <div><h2 id="hlDialogTitle"><?= $reviewing ? 'Review health entry' : ($form['id'] ? 'Edit health entry' : 'Add health entry') ?></h2>
                <p><?= $form['id'] && $student
                    ? healthEscape(trim($student['first_name'] . ' ' . $student['last_name']) . ' · ' . ($student['student_number'] ?: 'No student ID'))
                    : 'Record a clinic referral, clearance notice, or follow-up.' ?></p></div>
            <a class="hl-close" href="<?= healthEscape($closeUrl) ?>" data-dismiss-entry aria-label="Close entry"><i class="fas fa-xmark" aria-hidden="true"></i></a>
        </header>
        <?php if ($reviewing):
            $reviewFields = [
                'Category' => $categories[$form['category']],
                'Record date' => healthDateLabel($form['entry_date']),
                'Issuing office' => $offices[$form['issuing_office'] ?? ''] ?? '—',
                'Official reference' => $form['reference_number'] ?? '—',
                'Outcome as issued' => $outcomes[$form['outcome'] ?? ''] ?? 'No outcome recorded',
                'Verified on' => healthDateLabel($form['verified_date']),
                'Next action' => $actions[$form['next_action'] ?? ''] ?? 'None',
                'Follow-up due date' => healthDateLabel($form['follow_up_date']),
            ]; ?>
            <div class="hl-form-content">
                <?php if ($success): ?>
                    <div class="hl-review-notice" id="hlSaveNotice">
                        <p role="status"><i class="fas fa-circle-check" aria-hidden="true"></i> <?= healthEscape($success) ?></p>
                        <button type="button" aria-label="Dismiss save confirmation"><i class="fas fa-xmark" aria-hidden="true"></i></button>
                    </div>
                <?php endif; ?>
                <div class="hl-review-grid">
                    <section aria-labelledby="hlReviewHeading">
                        <div class="hl-review-heading"><h3 id="hlReviewHeading">Health record</h3>
                            <span class="hl-state" data-state="<?= healthEscape($form['status']) ?>"><?= healthEscape($statuses[$form['status']]) ?></span></div>
                        <dl class="hl-review-fields">
                            <?php foreach ($reviewFields as $label => $value): ?>
                                <div><dt><?= healthEscape($label) ?></dt><dd><?= healthEscape($value) ?></dd></div>
                            <?php endforeach; ?>
                        </dl>
                        <?php if ($form['notes'] !== '' || ($form['title'] !== '' && !in_array($form['title'], $categories, true))): ?>
                            <details class="hl-legacy"><summary>Earlier record details</summary>
                                <strong><?= healthEscape($form['title']) ?></strong><p><?= healthEscape($form['notes']) ?></p></details>
                        <?php endif; ?>
                    </section>
                    <section class="hl-activity" aria-labelledby="hlActivityHeading">
                        <h3 id="hlActivityHeading">Activity timeline</h3>
                        <ol>
                            <?php foreach ($activity as $event): ?>
                                <li><strong><?= healthEscape($event['label']) ?></strong>
                                    <?php if ($event['date']): ?><time datetime="<?= healthEscape(substr($event['date'], 0, 10)) ?>"><?= healthEscape(healthDateLabel($event['date'])) ?></time><?php endif; ?>
                                </li>
                            <?php endforeach; ?>
                        </ol>
                    </section>
                </div>
            </div>
            <footer>
                <a class="btn btn-secondary" href="<?= healthEscape($closeUrl) ?>">Close</a>
                <a class="btn btn-primary" href="<?= healthEscape($healthUrl(['entry' => (int) $form['id'], 'edit' => 1])) ?>">Edit entry</a>
            </footer>
        <?php else: ?>
        <div class="hl-form-content">
            <?php if ($error): ?><p class="hl-notice" role="alert" tabindex="-1" autofocus><?= healthEscape($error) ?></p><?php endif; ?>
            <form action="<?= healthEscape($healthUrl()) ?>" method="post" id="healthEntryForm">
            <input type="hidden" name="csrf_token" value="<?= healthEscape(csrfToken()) ?>">
            <input type="hidden" name="entry_id" value="<?= (int) $form['id'] ?>">
            <input type="hidden" name="version" value="<?= (int) $form['version'] ?>">
            <?php if (!$form['id']): ?>
                <div class="hl-student-picker" id="hlStudentPicker" data-url="health-record-log.php?lookup=students">
                    <label for="hlFindStudent">Find student by name or ID</label>
                    <input type="hidden" name="selected_student" value="<?= (int) ($student['id'] ?? 0) ?: '' ?>">
                    <div class="hl-student-picker-field">
                        <i class="fas fa-search" aria-hidden="true"></i>
                        <input type="text" class="form-control" id="hlFindStudent" role="combobox" aria-autocomplete="list" aria-controls="hlStudentOptions"
                            aria-expanded="false" aria-required="true" autocomplete="off" maxlength="175" placeholder="Search by name or student ID"
                            value="<?= $student ? healthEscape($student['first_name'] . ' ' . $student['last_name'] . ' (' . ($student['student_number'] ?: 'No student ID') . ')') : '' ?>">
                        <button type="button" id="hlClearStudent" aria-label="Clear selected student" <?= $student ? '' : 'hidden' ?>><i class="fas fa-xmark" aria-hidden="true"></i></button>
                        <button type="button" id="hlBrowseStudents" aria-label="Show students" aria-controls="hlStudentOptions" aria-expanded="false"><i class="fas fa-chevron-down" aria-hidden="true"></i></button>
                    </div>
                    <ul class="hl-student-options" id="hlStudentOptions" role="listbox" aria-label="Matching students" hidden></ul>
                    <p class="hl-student-lookup-status" role="status" hidden></p>
                </div>
            <?php endif; ?>
            <fieldset>
                <legend>Referral or notice</legend>
                <div class="hl-form-grid hl-form-grid-three">
                    <label><span class="hl-field-label">Record date <b aria-hidden="true">*</b></span><input class="form-control" name="entry_date" type="date" max="<?= $today ?>" required value="<?= healthEscape($form['entry_date']) ?>"></label>
                    <label><span class="hl-field-label">Category <b aria-hidden="true">*</b></span><select class="form-control" name="category" aria-label="Category" required><option value="">Choose a category</option>
                        <?php foreach ($categories as $key => $label): ?>
                            <?php if ($key !== 'reported_concern' || $form['category'] === $key): ?>
                                <option value="<?= $key ?>" <?= $form['category'] === $key ? 'selected' : '' ?>><?= $label ?></option>
                            <?php endif; ?>
                        <?php endforeach; ?>
                    </select></label>
                    <label><span class="hl-field-label">Issuing or receiving office <b aria-hidden="true">*</b></span><select class="form-control" name="issuing_office" aria-label="Issuing or receiving office" required>
                        <option value="">Choose an office</option>
                        <?php foreach ($offices as $key => $label): ?><option value="<?= $key ?>" <?= $form['issuing_office'] === $key ? 'selected' : '' ?>><?= $label ?></option><?php endforeach; ?>
                    </select></label>
                    <label class="hl-form-wide">Official reference <input class="form-control" name="reference_number" maxlength="64" value="<?= healthEscape($form['reference_number']) ?>" placeholder="Optional"></label>
                </div>
            </fieldset>
            <fieldset>
                <legend>Outcome and verification</legend>
                <div class="hl-form-grid">
                    <label>Outcome as issued <select class="form-control" name="outcome" id="hlOutcome">
                        <option value="">No outcome recorded</option>
                        <?php foreach ($outcomes as $key => $label): ?><option value="<?= $key ?>" <?= $form['outcome'] === $key ? 'selected' : '' ?>><?= $label ?></option><?php endforeach; ?>
                    </select></label>
                    <label><span class="hl-field-label">Verified on <small>(optional)</small></span><input class="form-control" name="verified_date" id="hlVerifiedDate" aria-label="Verified on" type="date" max="<?= $today ?>" value="<?= healthEscape($form['verified_date']) ?>"></label>
                </div>
            </fieldset>
            <fieldset>
                <legend>Registrar follow-up</legend>
                <div class="hl-form-grid hl-form-grid-three">
                    <label><span class="hl-field-label">Status <b aria-hidden="true">*</b></span><select class="form-control" name="status" id="hlEntryStatus" aria-label="Status" required>
                        <?php foreach ($statuses as $key => $label): ?><option value="<?= $key ?>" <?= $form['status'] === $key ? 'selected' : '' ?>><?= $label ?></option><?php endforeach; ?>
                    </select></label>
                    <label><span class="hl-field-label">Next action <b class="hl-required-when-scheduled" aria-hidden="true">*</b></span><select class="form-control" name="next_action" id="hlNextAction" aria-label="Next action" aria-describedby="hlFollowupHelp">
                        <option value="">None selected</option>
                        <?php foreach ($actions as $key => $label): ?><option value="<?= $key ?>" <?= $form['next_action'] === $key ? 'selected' : '' ?>><?= $label ?></option><?php endforeach; ?>
                    </select></label>
                    <label><span class="hl-field-label">Follow-up due date <b class="hl-required-when-scheduled" aria-hidden="true">*</b></span><input class="form-control" name="follow_up_date" id="hlDueDate" aria-label="Follow-up due date" aria-describedby="hlFollowupHelp" type="date" value="<?= healthEscape($form['follow_up_date']) ?>"></label>
                </div>
                <small class="sr-only" id="hlFollowupHelp">Choose a next action and due date when scheduling a follow-up.</small>
            </fieldset>
            </form>
        </div>
        <footer>
            <p class="hl-privacy"><i class="fas fa-circle-info" aria-hidden="true"></i> Keep clinical details and attachments with the clinic.</p>
            <a href="<?= healthEscape($form['id'] ? $healthUrl(['entry' => (int) $form['id']]) : $closeUrl) ?>" class="btn btn-secondary" data-dismiss-entry>Cancel</a>
            <button type="submit" form="healthEntryForm" class="btn btn-primary" <?= $student ? '' : 'disabled' ?>><?= $form['id'] ? 'Save changes' : 'Save entry' ?></button>
        </footer>
        <?php endif; ?>
    </div>
</dialog>
<script defer src="../js/health-log.js?v=<?= filemtime(__DIR__ . '/../js/health-log.js') ?>"></script>
<?php endif; ?>
<?php require __DIR__ . '/../includes/footer.php'; ?>
