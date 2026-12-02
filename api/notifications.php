<?php
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') define('SESSION_BACKGROUND_POLL', true);
// ============================================================
//  API/NOTIFICATIONS.PHP
//  Staff notification bell for actionable events.
//
//  Read state is a per-user cursor (staff_notification_reads)
//  holding the highest audit_logs.id that user has already seen.
//  audit_logs is shared and append-only, so "read" cannot be a
//  column on the row itself — it is a fact about one reader.
//
//    GET                     → feed + unread count
//    GET ?unread=1           → unread count only
//    POST action=read_all    → advance the cursor to the newest row
// ============================================================

header('Content-Type: application/json');

require_once __DIR__ . '/../shared/config.php';
corsSameOrigin();
require_once __DIR__ . '/../shared/database.php';
require_once __DIR__ . '/../shared/session_config.php';
require_once __DIR__ . '/../shared/csrf_guard.php';
require_once __DIR__ . '/../shared/functions.php';

if (!isLoggedIn()) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'Unauthorized.']);
    exit;
}

$role = getCurrentUserRole();
if (!in_array($role, ['super_admin', 'registrar_admin', 'staff', 'acad_officer', 'department_head'], true)) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Forbidden.']);
    exit;
}

$db = Database::getInstance();
$userId = (int) getCurrentUserId();
$pdo = $db->getConnection();

/*
 * Match audit events to actionable records in the caller's program scope.
 * Only matching IDs and predefined labels leave this endpoint.
 */
$alerts = [];
if (in_array($role, ['super_admin', 'registrar_admin', 'staff'], true)) {
    $alerts = [
        'document_request_submit' => [
            'document_requests', 'Document request needs review', 'Check the submitted requirements.',
            'fa-file-lines', 'registrar/documents.php',
            "SELECT id FROM document_requests WHERE document_status IN ('Filed','Pending_Clearance') AND requirements_reviewed_at IS NULL",
        ],
        'document_receipt_upload' => [
            'document_requests', 'Payment receipt needs review', 'Verify the uploaded receipt.',
            'fa-receipt', 'registrar/documents.php',
            "SELECT id FROM document_requests WHERE document_status='Awaiting_Payment'
                AND payment_receipt_uploaded_at IS NOT NULL AND payment_receipt_verified_at IS NULL AND payment_receipt_waived_at IS NULL",
        ],
        'submitted contact change request' => [
            'contact_change_requests', 'Contact change needs review', 'Check the requested update.',
            'fa-address-book', 'registrar/guardians.php',
            "SELECT id FROM contact_change_requests WHERE status='pending'",
        ],
    ];
}

$conditions = [];
foreach ($alerts as $action => [$table, $title, $message, $icon, $url, $targetQuery]) {
    $scopedTargets = ProgramDataScope::rewrite($pdo, $targetQuery, []);
    $conditions[] = '(a.action=' . $pdo->quote($action) . ' AND a.table_name=' . $pdo->quote($table)
        . ' AND a.record_id IN (' . $scopedTargets . '))';
}
$feedWhere = $conditions ? implode(' OR ', $conditions) : '1=0';
$latestAlerts = "SELECT MAX(a.id) AS id FROM audit_logs a WHERE ($feedWhere) GROUP BY a.action, a.record_id";

/** Highest audit_logs.id this user has already acknowledged. */
function readCursor($db, int $userId): int {
    try {
        $row = $db->fetchOne(
            "SELECT last_read_id FROM staff_notification_reads WHERE user_id = ?",
            [$userId]
        );
        return $row ? (int) $row['last_read_id'] : 0;
    } catch (Throwable $e) {
        // Migration not applied yet — treat everything as unread
        // rather than silently reporting an empty inbox.
        error_log('[notifications] read cursor unavailable: ' . $e->getMessage());
        return 0;
    }
}

/**
 * Make sure the cursor table exists, creating it if the migration has not
 * been run against this database.
 *
 * The read side already degrades when the table is missing - it falls back
 * to "everything is unread" - but the write side used to hard-fail with
 * "Could not save your read state" on every single attempt, forever, on a
 * database where the migration had not been applied. The bell then looked
 * healthy while Mark All as Read was permanently broken, with no way for
 * the user to tell why. Creating the table on first use is idempotent and
 * costs one query on the rare path, so the two halves of the feature
 * finally fail the same way.
 *
 * @return bool True when the table is present and writable.
 */
function ensureReadTable($db): bool {
    static $ok = null;
    if ($ok !== null) {
        return $ok;
    }
    try {
        $db->query(
            "CREATE TABLE IF NOT EXISTS `staff_notification_reads` (
                `user_id`      int(11) NOT NULL,
                `last_read_id` int(11) NOT NULL DEFAULT 0,
                `updated_at`   timestamp NOT NULL DEFAULT current_timestamp()
                                ON UPDATE current_timestamp(),
                PRIMARY KEY (`user_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
        );
        $ok = true;
    } catch (Throwable $e) {
        error_log('[notifications] could not create read cursor table: ' . $e->getMessage());
        $ok = false;
    }
    return $ok;
}

try {
    $method = $_SERVER['REQUEST_METHOD'];

    // ── MARK ALL READ ──
    if ($method === 'POST') {
        $action = $_POST['action'] ?? '';
        if ($action !== 'read_all') {
            echo json_encode(['success' => false, 'message' => 'Invalid action.']);
            exit;
        }
        // The cursor table is keyed by the session's user id but is not
        // foreign-keyed to users: a session can outlive its user row after
        // a re-seed or a restored backup, and that must not turn this into
        // a 500. An older copy of this table may still carry that FK, and
        // it is the single most common cause of this write failing, so it
        // is dropped here before the insert.
        try {
            ensureReadTable($db);

            // Drop the FK only if it is actually there. An unconditional
            // ALTER raises "Can't drop ... check that it exists" on a table
            // that is already correct, and that error would be caught below
            // and reported as a failed save - turning the fix into the very
            // bug it is meant to remove.
            $hasFk = (int) $db->fetchColumn(
                "SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
                 WHERE CONSTRAINT_SCHEMA = DATABASE()
                   AND TABLE_NAME = 'staff_notification_reads'
                   AND CONSTRAINT_NAME = 'fk_snr_user'"
            );
            if ($hasFk > 0) {
                $db->query("ALTER TABLE `staff_notification_reads` DROP FOREIGN KEY `fk_snr_user`");
            }

            $maxId = (int) $pdo->query("SELECT COALESCE(MAX(id),0) FROM ($latestAlerts) pending")->fetchColumn();
            if (isset($_POST['through_id'])) {
                $through = filter_var($_POST['through_id'], FILTER_VALIDATE_INT, ['options'=>['min_range'=>0]]);
                if ($through === false) { http_response_code(422); echo json_encode(['success'=>false,'message'=>'Invalid notification boundary.']); exit; }
                $maxId = min($maxId, $through);
            }
            $db->query(
                "INSERT INTO staff_notification_reads (user_id, last_read_id)
                 VALUES (?, ?)
                 ON DUPLICATE KEY UPDATE last_read_id = GREATEST(last_read_id, VALUES(last_read_id))",
                [$userId, $maxId]
            );
            echo json_encode(['success' => true, 'message' => 'All notifications marked as read.', 'unread' => 0]);
        } catch (Throwable $e) {
            error_log('[notifications] could not store read cursor for user ' . $userId . ': ' . $e->getMessage());
            echo json_encode([
                'success' => false,
                'message' => 'Could not save your read state. Please reload and try again.',
            ]);
        }
        exit;
    }

    $cursor = readCursor($db, $userId);
    $count = $pdo->prepare("SELECT COUNT(*) FROM ($latestAlerts) pending WHERE pending.id>?");
    $count->execute([$cursor]);
    $unread = (int) $count->fetchColumn();
    if (!empty($_GET['unread'])) {
        echo json_encode(['success' => true, 'unread' => $unread]);
        exit;
    }

    $logs = $pdo->query("SELECT a.id,a.action,a.record_id,a.created_at FROM ($latestAlerts) pending
        JOIN audit_logs a ON a.id=pending.id ORDER BY a.id DESC LIMIT 50")->fetchAll(PDO::FETCH_ASSOC);
    $notifications = [];
    foreach ($logs as $log) {
        [, $title, $message, $icon, $url] = $alerts[$log['action']];
        $when = strtotime($log['created_at']);
        $age = max(0, time() - $when);
        $timeAgo = $age < 60 ? 'Just now' : ($age < 3600 ? intdiv($age, 60) . 'm ago'
            : ($age < 86400 ? intdiv($age, 3600) . 'h ago' : date('M d', $when)));
        if (str_ends_with($url, '=')) $url .= (int) $log['record_id'];
        $notifications[] = [
            'id' => (int) $log['id'],
            'title' => $title,
            'message' => $message,
            'time' => $timeAgo,
            'unread' => (int) $log['id'] > $cursor,
            'icon' => $icon,
            'url' => app_url($url),
        ];
    }
    echo json_encode(['success' => true, 'data' => $notifications, 'unread' => $unread,
        'through_id' => (int) ($logs[0]['id'] ?? 0)]);
} catch (Throwable $e) {
    error_log('[notifications] ' . $e->getMessage());
    echo json_encode(['success' => false, 'message' => 'Error.']);
}
