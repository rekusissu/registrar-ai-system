<?php
require_once __DIR__ . '/../shared/security_headers.php';
require_once __DIR__ . '/../shared/config.php';
require_once __DIR__ . '/../shared/database.php';
require_once __DIR__ . '/../shared/schema.php';
require_once __DIR__ . '/../shared/functions.php';

function masterlistReply(int $status, array $data): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

function masterlistPeriod(array $input): array
{
    $campus = $input['campus'] ?? '';
    $year = $input['school_year'] ?? '';
    $term = $input['term'] ?? '';
    if (!in_array($campus, ['quezon-city', 'bulacan'], true)
        || !is_string($year) || !preg_match('/^(20\d{2})-(20\d{2})$/D', $year, $parts)
        || (int) $parts[2] !== (int) $parts[1] + 1
        || !in_array($term, ['1st', '2nd', 'summer'], true)) {
        throw new InvalidArgumentException('Choose a campus, a valid school year, and a term.');
    }
    return [$campus, $year, $term];
}

const MASTERLIST_SOURCES = [
    'enrollment' => 'MASTERLIST_ENROLLMENT_TOKEN',
    'scheduling' => 'MASTERLIST_SCHEDULING_TOKEN',
];

function masterlistSourceTokens(): array
{
    $tokens = array_map(static fn($key) => env($key, ''), MASTERLIST_SOURCES);
    $valid = array_map(static fn($token) => preg_match('/^[a-fA-F0-9]{64}$/D', $token) ? $token : '', $tokens);
    return $valid['enrollment'] !== '' && $valid['enrollment'] === $valid['scheduling']
        ? array_fill_keys(array_keys($valid), '') : $valid;
}

function masterlistSyncUsesHttps(): bool
{
    if (in_array(strtolower((string) ($_SERVER['HTTPS'] ?? '')), ['on', '1'], true)
        || (string) ($_SERVER['SERVER_PORT'] ?? '') === '443') return true;
    $peer = $_SERVER['REMOTE_ADDR'] ?? '';
    if (APP_ENV === 'development' && in_array($peer, ['127.0.0.1', '::1'], true)) return true;
    $trusted = array_filter(array_map('trim', explode(',', env('MASTERLIST_TRUSTED_PROXY_IPS', ''))));
    return in_array($peer, $trusted, true)
        && strtolower(trim($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
}

function masterlistNormalizeRecords(string $source, mixed $records): array
{
    if (!is_array($records) || !array_is_list($records) || count($records) > 10000) {
        throw new InvalidArgumentException('records must be an array of at most 10,000 rows.');
    }
    $rows = [];
    foreach ($records as $index => $record) {
        $line = $index + 1;
        if (!is_array($record)) throw new InvalidArgumentException("Record $line must be an object.");
        $number = is_string($record['student_number'] ?? null) ? strtoupper(trim($record['student_number'])) : '';
        $program = is_string($record['program_code'] ?? null) ? strtoupper(trim($record['program_code'])) : '';
        if (!preg_match('/^[A-Z0-9][A-Z0-9.\/_-]{0,29}$/D', $number)
            || !preg_match('/^[A-Z0-9][A-Z0-9 _\/-]{0,30}$/D', $program)) {
            throw new InvalidArgumentException("Record $line has an invalid student number or program code.");
        }
        if (isset($rows[$number])) throw new InvalidArgumentException("Record $line repeats a student number.");
        $entry = ['student_number' => $number, 'program_code' => $program];
        if ($source === 'enrollment') {
            $name = is_string($record['student_name'] ?? null) ? trim($record['student_name']) : '';
            $rawLevel = $record['year_level'] ?? null;
            $level = is_int($rawLevel) || is_string($rawLevel)
                ? preg_replace('/^(GRADE|YEAR)\s+/', '', strtoupper(trim((string) $rawLevel))) : '';
            $status = is_string($record['enrollment_status'] ?? null) ? strtolower(trim($record['enrollment_status'])) : '';
            $initial = $record['initial_section'] ?? '';
            if ($name === '' || mb_strlen($name) > 160 || !in_array($level, ['1','2','3','4','5','6','11','12'], true)
                || !in_array($status, ['enrolled','withdrawn','transferred'], true)
                || !is_string($initial) || mb_strlen(trim($initial)) > 30) {
                throw new InvalidArgumentException("Record $line has invalid enrollment details.");
            }
            $entry += ['student_name' => $name, 'year_level' => $level, 'enrollment_status' => $status,
                'initial_section' => trim($initial)];
        } else {
            $section = is_string($record['section'] ?? null) ? trim($record['section']) : '';
            if ($section === '' || mb_strlen($section) > 30) {
                throw new InvalidArgumentException("Record $line has an invalid final section.");
            }
            $entry['section'] = $section;
        }
        $rows[$number] = $entry;
    }
    ksort($rows, SORT_STRING);
    return array_values($rows);
}

function masterlistFeeds(Database $db, int $periodId): array
{
    $feeds = [];
    foreach (array_keys(MASTERLIST_SOURCES) as $source) {
        $feed = $db->fetchOne('SELECT id, roster, row_count, content_hash, imported_at
            FROM masterlist_period_feeds WHERE period_id=? AND source=? ORDER BY id DESC LIMIT 1', [$periodId, $source]);
        $snapshot = $feed ? json_decode($feed['roster'], true, 512, JSON_THROW_ON_ERROR) : null;
        // Old CSV batches remain in storage, but they are no longer a live department feed.
        if (!isset($snapshot['revision'], $snapshot['records'])) {
            $feeds[$source] = null;
            continue;
        }
        $feed['revision'] = $snapshot['revision'];
        $feed['records'] = $snapshot['records'];
        unset($feed['roster']);
        $feeds[$source] = $feed;
    }
    return $feeds;
}

function masterlistEnsureStorage(): void
{
    if (!db_table_exists('masterlist_periods') || !db_table_exists('masterlist_period_feeds')
        || !db_table_exists('masterlist_period_editions')) {
        masterlistReply(503, ['success' => false, 'message' => 'Install the Masterlist term roster migration.']);
    }
}

function masterlistReceiveSync(): never
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        header('Allow: POST');
        masterlistReply(405, ['success' => false, 'message' => 'Use POST for department sync.']);
    }
    if (!masterlistSyncUsesHttps()) masterlistReply(403, ['success' => false, 'message' => 'Department sync requires HTTPS.']);
    $source = $_GET['source'] ?? '';
    $tokens = masterlistSourceTokens();
    if (!is_string($source) || !array_key_exists($source, $tokens)) {
        masterlistReply(404, ['success' => false, 'message' => 'Unknown department feed.']);
    }
    if ($tokens[$source] === '') masterlistReply(503, ['success' => false, 'message' => 'This department feed is not configured.']);
    $auth = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
    if (!preg_match('/^Bearer ([a-fA-F0-9]{64})$/iD', $auth, $match) || !hash_equals($tokens[$source], $match[1])) {
        header('WWW-Authenticate: Bearer');
        masterlistReply(401, ['success' => false, 'message' => 'Invalid department credentials.']);
    }
    if (strtolower(trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '')[0])) !== 'application/json') {
        masterlistReply(415, ['success' => false, 'message' => 'Send application/json.']);
    }

    $db = Database::getInstance();
    try {
        masterlistEnsureStorage();
        $raw = file_get_contents('php://input', false, null, 0, 8_000_001);
        if (!is_string($raw) || strlen($raw) > 8_000_000) {
            masterlistReply(413, ['success' => false, 'message' => 'Department snapshots must be at most 8 MB.']);
        }
        $input = json_decode($raw, true, 64, JSON_THROW_ON_ERROR);
        if (!is_array($input)) throw new InvalidArgumentException('Send a snapshot object.');
        $period = masterlistPeriod($input);
        $revision = $input['revision'] ?? null;
        if (($input['schema_version'] ?? null) !== 1 || !is_int($revision) || $revision < 1 || $revision > 2147483647) {
            throw new InvalidArgumentException('Use schema_version 1 and a positive integer revision.');
        }
        $records = masterlistNormalizeRecords($source, $input['records'] ?? null);
        $digest = hash('sha256', json_encode($records, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
        $db->beginTransaction();
        $db->query('INSERT INTO masterlist_periods(campus,school_year,term) VALUES (?,?,?)
            ON DUPLICATE KEY UPDATE id=id', $period);
        $periodId = (int) $db->fetchColumn('SELECT id FROM masterlist_periods WHERE campus=? AND school_year=? AND term=? FOR UPDATE', $period);
        $latest = masterlistFeeds($db, $periodId)[$source];
        $previous = (int) ($latest['revision'] ?? 0);
        if ($revision < $previous || ($revision === $previous && $latest['content_hash'] !== $digest)) {
            $db->rollBack();
            masterlistReply(409, ['success' => false, 'message' => 'A newer or different snapshot is already current.', 'current_revision' => $previous]);
        }
        $duplicate = $revision === $previous;
        if (!$duplicate) {
            $snapshot = json_encode(['revision' => $revision, 'records' => $records], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
            $id = $db->insert('masterlist_period_feeds', ['period_id' => $periodId, 'source' => $source, 'content_hash' => $digest,
                'row_count' => count($records), 'roster' => $snapshot, 'imported_by' => 0]);
            writeAuditActivity($db, null, 'masterlist_department_sync', null, 'masterlist_period_feeds', $id, null,
                ['source' => $source, 'period' => $period, 'revision' => $revision, 'rows' => count($records)]);
        }
        $db->commit();
        masterlistReply($duplicate ? 200 : 201, ['success' => true, 'source' => $source, 'revision' => $revision,
            'row_count' => count($records), 'duplicate' => $duplicate]);
    } catch (Throwable $error) {
        if ($db->inTransaction()) $db->rollBack();
        if ($error instanceof InvalidArgumentException || $error instanceof JsonException) {
            masterlistReply(422, ['success' => false, 'message' => $error instanceof JsonException
                ? 'Send a valid JSON snapshot.' : $error->getMessage()]);
        }
        error_log('[masterlist sync] ' . get_class($error));
        masterlistReply(500, ['success' => false, 'message' => 'Department snapshot could not be saved.']);
    }
}

function masterlistReconcile(array $feeds): array
{
    $enrollment = $feeds['enrollment']['records'] ?? [];
    $scheduling = array_column($feeds['scheduling']['records'] ?? [], null, 'student_number');
    $issues = $rows = [];
    foreach ($enrollment as $row) {
        $number = $row['student_number'];
        $assignment = $scheduling[$number] ?? null;
        unset($scheduling[$number]);
        $row['section'] = '';
        if ($row['enrollment_status'] === 'enrolled') {
            if (!$assignment) {
                $issues[] = ['owner' => 'Scheduling', 'message' => 'Final section is pending.', 'blocking' => false] + $row;
            } elseif ($assignment['program_code'] !== $row['program_code']) {
                $issues[] = ['owner' => 'Enrollment / Scheduling', 'message' => 'The source files disagree on this student’s program.', 'blocking' => true] + $row;
            } else {
                $row['section'] = $assignment['section'];
            }
        }
        $rows[] = $row;
    }
    foreach ($scheduling as $assignment) {
        $issues[] = ['owner' => 'Enrollment / Scheduling', 'message' => 'A section was supplied without a matching enrollment record.',
            'blocking' => true] + $assignment;
    }
    usort($rows, static fn($a, $b) => strnatcasecmp($a['student_name'], $b['student_name'])
        ?: strcmp($a['student_number'], $b['student_number']));
    return ['rows' => $rows, 'issues' => $issues];
}

function masterlistScope(array $rows, ?array $programs): array
{
    return $programs === null ? $rows : array_values(array_filter($rows,
        static fn($row) => in_array($row['program_code'], $programs, true)));
}

function masterlistIssueReport(array $period, array $edition, array $rows, string $format): never
{
    header('Cache-Control: no-store');
    $name = 'masterlist-' . implode('-', $period) . '-v' . $edition['version'];
    $labels = [[ 'quezon-city' => 'Quezon City', 'bulacan' => 'Bulacan' ][$period[0]], $period[1],
        ['1st' => 'First semester', '2nd' => 'Second semester', 'summer' => 'Summer'][$period[2]]];
    if ($format === 'csv') {
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $name . '.csv"');
        $handle = fopen('php://output', 'w');
        fprintf($handle, "\xEF\xBB\xBF");
        fputcsv($handle, ['Student number','Student name','Program','Year level','Section','Status','Campus','School year','Term','Version'], ',', '"', '');
        foreach ($rows as $row) {
            $columns = [$row['student_number'], $row['student_name'], $row['program_code'], $row['year_level'],
                $row['section'] ?: 'Awaiting section', 'Enrolled', ...$labels, $edition['version']];
            $safe = array_map(static fn($value) => preg_match('/^\s*[=+@-]/', (string) $value) ? "'" . $value : $value, $columns);
            fputcsv($handle, $safe, ',', '"', '');
        }
        fclose($handle);
    } else {
        header('Content-Type: text/html; charset=utf-8');
        $e = static fn($value) => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
        echo '<!doctype html><html lang="en"><meta charset="utf-8"><title>Published Masterlist</title>'
            . '<style>body{font:14px system-ui;color:#142c48;margin:2rem}table{width:100%;border-collapse:collapse}'
            . 'td,th{border:1px solid #aebed2;padding:8px;text-align:left}thead{display:table-header-group}'
            . 'tr{break-inside:avoid}button{padding:8px 16px}@media print{button{display:none}body{margin:0}}</style>'
            . '<h1>Published Student Masterlist</h1><p>Bestlink College of the Philippines · Office of the Registrar</p>'
            . '<p>' . $e(implode(' / ', $labels)) . ' · Version ' . $e($edition['version']) . ' · ' . count($rows) . ' enrolled</p>'
            . '<button onclick="window.print()">Print roster</button><table><thead><tr><th>Student number</th><th>Student</th>'
            . '<th>Program</th><th>Year level</th><th>Section</th></tr></thead><tbody>';
        foreach ($rows as $row) {
            echo '<tr><td>' . $e($row['student_number']) . '</td><td>' . $e($row['student_name']) . '</td><td>'
                . $e($row['program_code']) . '</td><td>' . $e($row['year_level']) . '</td><td>'
                . $e($row['section'] ?: 'Awaiting section') . '</td></tr>';
        }
        echo '</tbody></table></html>';
    }
    exit;
}

if (($_GET['task'] ?? '') === 'sync') masterlistReceiveSync();

require_once __DIR__ . '/../shared/registrar_access.php';
require_once __DIR__ . '/../shared/csrf_guard.php';
require_once __DIR__ . '/../shared/report_export_security.php';

if (!isLoggedIn()) masterlistReply(401, ['success' => false, 'message' => 'Sign in to open Masterlist.']);
if (!reportExportRole()) masterlistReply(403, ['success' => false, 'message' => 'Masterlist access is required.']);

$task = $_GET['task'] ?? 'roster';
$method = $_SERVER['REQUEST_METHOD'];
$admin = in_array(getCurrentUserRole(), ['super_admin', 'registrar_admin'], true);
$db = Database::getInstance();
try {
    masterlistEnsureStorage();
    if ($method === 'GET' && $task === 'periods') {
        masterlistReply(200, ['success' => true, 'periods' => $db->fetchAll(
            'SELECT campus, school_year, term FROM masterlist_periods ORDER BY school_year DESC, id DESC LIMIT 100')]);
    }
    if (!in_array($task, ['roster','report','publish'], true)) {
        masterlistReply(404, ['success' => false, 'message' => 'Masterlist action not available.']);
    }
    $writes = $task === 'publish';
    if ($method !== ($writes ? 'POST' : 'GET')) {
        masterlistReply(405, ['success' => false, 'message' => 'Section changes must be sent by Class Scheduling through its department feed.']);
    }
    if ($writes && !$admin) masterlistReply(403, ['success' => false, 'message' => 'Registrar administrator access is required.']);
    $input = $writes ? json_decode(file_get_contents('php://input', false, null, 0, 4_200_000), true) : $_GET;
    if (!is_array($input)) throw new InvalidArgumentException('Invalid roster request.');
    $period = masterlistPeriod($input);
    $periodSql = 'SELECT id FROM masterlist_periods WHERE campus=? AND school_year=? AND term=?';
    if ($writes) {
        $db->beginTransaction();
        $periodId = (int) $db->fetchColumn($periodSql . ' FOR UPDATE', $period);
    } else {
        $periodId = (int) $db->fetchColumn($periodSql, $period);
    }
    $feeds = $periodId ? masterlistFeeds($db, $periodId) : ['enrollment' => null, 'scheduling' => null];

    $roster = masterlistReconcile($feeds);
    if ($task === 'publish') {
        $feedIds = [(int) ($feeds['enrollment']['id'] ?? 0), (int) ($feeds['scheduling']['id'] ?? 0)];
        if (!$feeds['enrollment'] || $feedIds !== ($input['feed_ids'] ?? null)
            || array_filter($roster['issues'], static fn($issue) => $issue['blocking'])) {
            throw new DomainException('Review the latest Enrollment feed and resolve source conflicts before publishing.');
        }
        $latest = $db->fetchOne('SELECT * FROM masterlist_period_editions WHERE period_id=? ORDER BY version DESC LIMIT 1', [$periodId]);
        if ($latest && (int) $latest['enrollment_feed_id'] === $feedIds[0] && (int) $latest['scheduling_feed_id'] === $feedIds[1]) {
            $version = (int) $latest['version'];
        } else {
            $version = (int) ($latest['version'] ?? 0) + 1;
            $id = $db->insert('masterlist_period_editions', ['period_id' => $periodId, 'version' => $version,
                'enrollment_feed_id' => $feedIds[0], 'scheduling_feed_id' => $feedIds[1] ?: null,
                'roster' => json_encode($roster['rows'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                'published_by' => getCurrentUserId()]);
            writeAuditActivity($db, getCurrentUserId(), 'masterlist_publish', null, 'masterlist_period_editions', $id, null,
                ['period' => $period, 'version' => $version, 'source_feed_ids' => $feedIds]);
        }
        $db->commit();
        masterlistReply(200, ['success' => true, 'version' => $version, 'message' => 'Published Masterlist v' . $version . '.']);
    }

    $programs = registrarHasAllPrograms() ? null : registrarAssignedPrograms();
    $version = filter_var($input['version'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($task === 'report' || $version) {
        $edition = $periodId && $version ? $db->fetchOne('SELECT * FROM masterlist_period_editions WHERE period_id=? AND version=?',
            [$periodId, $version]) : null;
        if (!$edition) masterlistReply(404, ['success' => false, 'message' => 'That published roster was not found.']);
        $roster = ['rows' => json_decode($edition['roster'], true, 512, JSON_THROW_ON_ERROR), 'issues' => []];
        if ($task === 'report') {
            $format = $input['format'] ?? 'csv';
            if (!in_array($format, ['csv','print'], true)) throw new InvalidArgumentException('Unknown report format.');
            $query = is_string($input['q'] ?? null) ? mb_strtolower(trim($input['q'])) : '';
            $rows = array_filter(masterlistScope($roster['rows'], $programs), static fn($row) =>
                $row['enrollment_status'] === 'enrolled'
                && (empty($input['program']) || $row['program_code'] === $input['program'])
                && (empty($input['section']) || $row['section'] === $input['section'])
                && (empty($input['level']) || $row['year_level'] === $input['level'])
                && (($input['awaiting'] ?? '') !== '1' || $row['section'] === '')
                && ($query === '' || str_contains(mb_strtolower($row['student_name']), $query)
                    || str_contains(mb_strtolower($row['student_number']), $query)));
            requireReportExport();
            masterlistIssueReport($period, $edition, $rows, $format);
        }
    }
    $versions = $periodId ? $db->fetchAll('SELECT version, published_at FROM masterlist_period_editions
        WHERE period_id=? ORDER BY version DESC', [$periodId]) : [];
    foreach ($feeds as &$feed) {
        if ($feed) {
            unset($feed['records'], $feed['content_hash']);
            if ($programs !== null) unset($feed['row_count']);
        }
    }
    unset($feed);
    masterlistReply(200, ['success' => true, 'rows' => masterlistScope($roster['rows'], $programs),
        'issues' => masterlistScope($roster['issues'], $programs), 'feeds' => $feeds, 'versions' => $versions,
        'connections' => array_map(static fn($token) => $token !== '', masterlistSourceTokens()),
        'version' => $version ?: null]);
} catch (Throwable $error) {
    if ($db->inTransaction()) $db->rollBack();
    if ($error instanceof InvalidArgumentException || $error instanceof DomainException) {
        masterlistReply($error instanceof DomainException ? 409 : 422, ['success' => false, 'message' => $error->getMessage()]);
    }
    error_log('[masterlist] ' . $error);
    masterlistReply(500, ['success' => false, 'message' => 'The Masterlist request could not be completed.']);
}
