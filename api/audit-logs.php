<?php
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

require_once __DIR__ . '/../shared/config.php';
corsSameOrigin();
require_once __DIR__ . '/../shared/session_config.php';
require_once __DIR__ . '/../shared/functions.php';

function auditReply(array $payload, int $status = 200): never {
    http_response_code($status);
    echo json_encode($payload, JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
    exit;
}

if (!isLoggedIn()) auditReply(['success' => false, 'message' => 'Sign in to view audit logs.'], 401);
if (!in_array(getCurrentUserRole(), ['super_admin', 'registrar_admin'], true)) {
    auditReply(['success' => false, 'message' => 'Access denied.'], 403);
}
if ($_SERVER['REQUEST_METHOD'] !== 'GET') auditReply(['success' => false, 'message' => 'Invalid request.'], 405);

function auditActionLabel(string $action): string {
    return match ($action) {
        'login_success' => 'Signed in',
        'login_failed' => 'Sign-in rejected',
        'login_local_bypass' => 'Local sign-in bypass',
        'logout' => 'Signed out',
        'user_create' => 'Account created',
        'user_update' => 'Account updated',
        'user_enable' => 'Account enabled',
        'user_disable' => 'Account disabled',
        'user_delete' => 'Account disabled via delete',
        'user_photo_update' => 'Account ID photo updated',
        'user_password_reset' => 'Staff reset password',
        'student_face_reference_approve' => 'Student ID photo approved',
        'privacy_incident_detected' => 'Possible screen capture',
        'privacy_incident_review' => 'Screen incident reviewed',
        'privacy_snapshot_view' => 'Incident snapshot viewed',
        default => ucfirst(str_replace('_', ' ', $action)),
    };
}

function auditParam(string $key): string {
    $value = $_GET[$key] ?? '';
    if (!is_string($value)) auditReply(['success' => false, 'message' => 'Invalid filter.'], 422);
    return trim($value);
}

function auditPayload(?string $json): mixed {
    if ($json === null) return null;
    return auditSafeValues(json_decode($json, true, 512, JSON_THROW_ON_ERROR));
}

$db = Database::getInstance();
$fromSql = " FROM audit_logs al LEFT JOIN users u ON u.id=al.user_id LEFT JOIN users subject ON subject.id=al.record_id AND al.table_name='users'";
try {
    if (auditParam('meta') === '1') {
        $users = $db->fetchAll("SELECT DISTINCT al.user_id, u.full_name $fromSql
            WHERE al.user_id IS NOT NULL ORDER BY u.full_name, al.user_id");
        $actions = $db->fetchAll('SELECT DISTINCT action FROM audit_logs ORDER BY action');
        foreach ($actions as &$entry) $entry['label'] = auditActionLabel($entry['action']);
        unset($entry);
        auditReply(['success' => true, 'data' => ['users' => $users, 'actions' => $actions]]);
    }
    if (($id = auditParam('id')) !== '') {
        if (!ctype_digit($id) || !(int) $id) auditReply(['success' => false, 'message' => 'Invalid event number.'], 422);
        $event = $db->fetchOne("SELECT al.*,u.full_name AS user_name,u.email AS user_email,subject.full_name AS target_name $fromSql WHERE al.id=?", [(int) $id]);
        if (!$event) auditReply(['success' => false, 'message' => 'This event is no longer available.'], 404);
        $oldValues = auditPayload($event['old_values']);
        $event['details'] = null;
        if ($event['new_values'] === null && is_array($oldValues) && array_keys($oldValues) === ['details']) {
            $event['details'] = $oldValues['details'];
            if (is_string($event['details'])) {
                $structured = json_decode($event['details'], true);
                if (is_array($structured)) $event['details'] = auditSafeValues($structured);
            }
            $oldValues = null;
        }
        $event['old_values'] = $oldValues;
        $event['new_values'] = auditPayload($event['new_values']);
        $event['action_label'] = auditActionLabel($event['action']);
        auditReply(['success' => true, 'data' => $event]);
    }

    $q = auditParam('q');
    $user = auditParam('user');
    $action = auditParam('action');
    $from = auditParam('from');
    $to = auditParam('to');
    foreach ([$from, $to] as $date) {
        if ($date !== '' && (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $date, $parts)
            || !checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1]))) {
            auditReply(['success' => false, 'message' => 'Enter a valid date range.'], 422);
        }
    }
    if ($from !== '' && $to !== '' && $from > $to) auditReply(['success' => false, 'message' => 'The start date must come before the end date.'], 422);
    $where = [];
    $params = [];
    if ($q !== '') {
        // Escape LIKE wildcards so a name or email is treated as typed.
        $needle = '%' . strtr($q, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
        $conditions = [];
        foreach (['al.action', "REPLACE(al.action,'_',' ')", 'al.table_name', 'al.ip_address', 'u.full_name', 'u.email', 'subject.full_name', 'subject.email'] as $column) {
            $conditions[] = "$column LIKE ? ESCAPE '!'";
            $params[] = $needle;
        }
        $codes = array_values(array_filter(array_column($db->fetchAll('SELECT DISTINCT action FROM audit_logs'), 'action'),
            static fn($code) => stripos(auditActionLabel($code), $q) !== false));
        if ($codes) {
            $conditions[] = 'al.action IN (' . implode(',', array_fill(0, count($codes), '?')) . ')';
            array_push($params, ...$codes);
        }
        if (ctype_digit(ltrim($q, '#'))) {
            $conditions[] = 'al.id = ? OR al.record_id = ?';
            $params[] = (int) ltrim($q, '#');
            $params[] = (int) ltrim($q, '#');
        }
        $where[] = '(' . implode(' OR ', $conditions) . ')';
    }
    if ($user === 'unattributed') $where[] = 'al.user_id IS NULL';
    elseif ($user !== '') {
        if (!ctype_digit($user) || !(int) $user) auditReply(['success' => false, 'message' => 'Invalid account filter.'], 422);
        $where[] = 'al.user_id=?';
        $params[] = (int) $user;
    }
    if ($action !== '') { $where[] = 'al.action=?'; $params[] = $action; }
    if ($from !== '') { $where[] = 'al.created_at>=?'; $params[] = $from . ' 00:00:00'; }
    if ($to !== '') { $where[] = 'al.created_at<=?'; $params[] = $to . ' 23:59:59'; }
    $filterSql = $where ? ' WHERE ' . implode(' AND ', $where) : '';
    $total = (int) $db->fetchColumn("SELECT COUNT(*) $fromSql $filterSql", $params);
    $limit = min(100, max(10, (int) auditParam('limit') ?: 25));
    $pages = max(1, (int) ceil($total / $limit));
    $page = min($pages, max(1, (int) auditParam('page')));
    $offset = ($page - 1) * $limit;
    $events = $db->fetchAll("SELECT al.id,al.action,al.user_id,al.table_name,al.record_id,al.ip_address,al.created_at,
        u.full_name AS user_name,u.email AS user_email,subject.full_name AS target_name $fromSql $filterSql
        ORDER BY al.id DESC LIMIT $limit OFFSET $offset", $params);
    foreach ($events as &$event) $event['action_label'] = auditActionLabel($event['action']);
    unset($event);
    auditReply(['success' => true, 'data' => $events, 'meta' => compact('total', 'page', 'limit', 'pages')]);
} catch (Throwable $e) {
    error_log('[audit-list] ' . get_class($e) . ': ' . $e->getMessage());
    auditReply(['success' => false, 'message' => 'The audit log could not be loaded.'], 500);
}
