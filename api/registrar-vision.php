<?php
if (in_array($_GET['action'] ?? '', ['phone', 'camera_preview'], true)) define('SESSION_BACKGROUND_POLL', true);
require_once __DIR__ . '/../shared/config.php';
require_once __DIR__ . '/../shared/database.php';
require_once __DIR__ . '/../shared/csrf_guard.php';
require_once __DIR__ . '/../shared/functions.php';
require_once __DIR__ . '/../shared/registrar_vision.php';

header('Cache-Control: no-store');
header('Content-Type: application/json');

function visionReply(array $data, int $status = 200): never
{
    http_response_code($status);
    echo json_encode($data);
    exit;
}

$action = $_GET['action'] ?? '';
$role = getCurrentUserRole();
$admin = in_array($role, ['super_admin', 'registrar_admin'], true);
$staff = in_array($role, ['super_admin', 'registrar_admin', 'staff', 'acad_officer', 'department_head'], true);
$userId = (int) ($_SESSION['user_id'] ?? 0);
$db = Database::getInstance();

try {
    if ($action === 'snapshot') {
        if (!$userId || !$admin || $_SERVER['REQUEST_METHOD'] !== 'GET') visionReply(['ok' => false], 403);
        $id = (int) ($_GET['id'] ?? 0);
        $image = $db->fetchColumn('SELECT snapshot FROM screen_privacy_incidents
            WHERE id=? AND created_at>=DATE_SUB(NOW(),INTERVAL 7 DAY)', [$id]);
        if (!$image) visionReply(['ok' => false], 404);
        logActivity($userId, 'privacy_snapshot_view', null, 'screen_privacy_incidents', $id);
        header('Content-Type: image/jpeg');
        header('X-Content-Type-Options: nosniff');
        echo $image;
        exit;
    }
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') visionReply(['ok' => false], 405);
    requireCsrf();
    $input = json_decode(file_get_contents('php://input', false, null, 0, 4500000), true) ?: [];

    if ($action === 'camera_preview') {
        if (!$userId || $role !== 'super_admin') {
            visionReply(['ok' => false, 'message' => 'Super Admin access is required.'], 403);
        }
        $now = microtime(true);
        if ($now - ($_SESSION['vision_preview_frame'] ?? 0) < .5) {
            visionReply(['ok' => false], 429);
        }
        $encoded = $input['image'] ?? '';
        $image = is_string($encoded) && strlen($encoded) <= 400000 ? registrarVisionImage($encoded, 640) : null;
        if (!$image || $image['mime'] !== 'image/jpeg') {
            visionReply(['ok' => false, 'message' => 'The camera frame could not be read.'], 400);
        }
        $_SESSION['vision_preview_frame'] = $now;
        session_write_close();
        $result = registrarVision('preview-objects', ['image' => $encoded]);
        if (!empty($result['unavailable'])) {
            $result['message'] = 'The object detector is unavailable.';
        }
        visionReply($result, $result['ok'] ? 200 : 503);
    }

    if ($action === 'kiosk_start' || $action === 'kiosk_verify') {
        if (!registrarVisionFlag('REGISTRAR_KIOSK_FACE_PILOT') || !($_SESSION['vision_kiosk'] ?? false)) {
            visionReply(['ok' => false, 'message' => 'Face verification is unavailable. Please see the registrar.'], 403);
        }
        require_once __DIR__ . '/../shared/rfid_helpers.php';
        $uid = trim((string) ($input['uid'] ?? ''));
        $card = strlen($uid) <= 64 && $uid !== '' ? lookupCardByUid($db, $uid) : null;
        if (!$card || empty($card['student_id']) || ($card['status'] ?? '') !== 'active'
            || (!empty($card['expiry_date']) && $card['expiry_date'] < date('Y-m-d'))) {
            unset($_SESSION['vision_challenge'], $_SESSION['vision_grant']);
            visionReply(['ok' => false, 'message' => 'This card could not be verified. Please see the registrar.']);
        }
        $studentId = (int) $card['student_id'];
        if ($action === 'kiosk_start') {
            unset($_SESSION['vision_grant'], $_SESSION['vision_challenge']);
            $_SESSION['vision_attempts'] = array_values(array_filter($_SESSION['vision_attempts'] ?? [],
                static fn($at) => $at > time() - 60));
            if (count($_SESSION['vision_attempts']) >= 8) visionReply(['ok' => false, 'message' => 'Please wait before retrying.'], 429);
            $_SESSION['vision_attempts'][] = time();
            $direction = random_int(0, 1) ? 'left' : 'right';
            $_SESSION['vision_challenge'] = ['uid' => $uid, 'student_id' => $studentId,
                'direction' => $direction, 'expires' => time() + 35];
            visionReply(['ok' => true, 'direction' => $direction]);
        }
        $challenge = $_SESSION['vision_challenge'] ?? [];
        unset($_SESSION['vision_challenge']);
        if (($challenge['uid'] ?? null) !== $uid || ($challenge['student_id'] ?? null) !== $studentId
            || ($challenge['expires'] ?? 0) < time()) {
            visionReply(['ok' => false, 'message' => 'Verification expired. Please tap again.']);
        }
        $row = $db->fetchOne("SELECT d.file_path, r.file_hash FROM student_face_references r
            JOIN documents d ON d.id=r.document_id AND d.student_id=r.student_id
            WHERE r.student_id=? AND d.doc_type='photo'", [$studentId]);
        $reference = $row ? registrarVisionStudentDocument($row) : null;
        if (!$reference || !hash_equals($row['file_hash'], hash('sha256', base64_decode($reference)))) {
            visionReply(['ok' => false, 'message' => 'An approved ID photo is required. Please see the registrar.']);
        }
        foreach (['front', 'turn'] as $key) {
            if (!is_string($input[$key] ?? null) || !registrarVisionImage($input[$key], 960)) {
                visionReply(['ok' => false, 'message' => 'Camera image unavailable. Please retry or see the registrar.']);
            }
        }
        $result = registrarVision('verify', ['reference' => $reference, 'front' => $input['front'],
            'turn' => $input['turn'], 'direction' => $challenge['direction']]);
        if ($result['ok']) {
            $_SESSION['vision_grant'] = ['uid' => $uid, 'student_id' => $studentId, 'expires' => time() + 60];
        }
        visionReply(['ok' => $result['ok'], 'message' => $result['message']]);
    }

    if (!$userId || !$staff) visionReply(['ok' => false, 'message' => 'Sign in to continue.'], 403);
    if ($action === 'quality') {
        if (!$admin) visionReply(['ok' => false], 403);
        $result = registrarVisionPhotoCheck((string) ($input['photo'] ?? ''));
        unset($result['feature'], $result['normalized']);
        visionReply($result);
    }
    if ($action === 'approve_reference') {
        if (!$admin || ($input['identity_confirmed'] ?? false) !== true) visionReply(['ok' => false], 403);
        $id = (int) ($input['document_id'] ?? 0);
        $row = $db->fetchOne("SELECT d.student_id,d.file_path FROM documents d
            JOIN students s ON s.id=d.student_id WHERE d.id=? AND d.doc_type='photo'
            AND s.status <> 'archived'", [$id]);
        $photo = $row ? registrarVisionStudentDocument($row) : null;
        if (!$photo) visionReply(['ok' => false, 'message' => 'Choose a readable JPEG or PNG ID photo.']);
        $result = registrarVisionPhotoCheck($photo);
        if (!$result['ok']) visionReply(['ok' => false, 'message' => $result['message']]);
        $db->query("INSERT INTO student_face_references (student_id,document_id,file_hash,approved_by)
            VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE document_id=VALUES(document_id),file_hash=VALUES(file_hash),
            approved_by=VALUES(approved_by),approved_at=CURRENT_TIMESTAMP",
            [(int) $row['student_id'], $id, hash('sha256', base64_decode($photo)), $userId]);
        logActivity($userId, 'student_face_reference_approve', null, 'documents', $id);
        visionReply(['ok' => true, 'message' => 'Approved for kiosk verification.']);
    }
    if ($action === 'review') {
        if (!$admin) visionReply(['ok' => false], 403);
        $id = (int) ($input['id'] ?? 0);
        $decision = $input['decision'] ?? '';
        if (!in_array($decision, ['reviewed_unconfirmed', 'false_alert'], true)) visionReply(['ok' => false], 400);
        $db->beginTransaction();
        try {
            $before = $db->fetchOne('SELECT review_status FROM screen_privacy_incidents WHERE id=? FOR UPDATE', [$id]);
            if (!$before) {
                $db->rollBack();
                visionReply(['ok' => false, 'message' => 'Incident not found.'], 404);
            }
            if ($before['review_status'] !== $decision) {
                $after = ['review_status' => $decision];
                $db->update('screen_privacy_incidents', $after, 'id = ?', [$id]);
                writeAuditActivity($db, $userId, 'privacy_incident_review', null, 'screen_privacy_incidents', $id, $before, $after);
            }
            $db->commit();
        } catch (Throwable $e) {
            $db->rollBack();
            throw $e;
        }
        visionReply(['ok' => true]);
    }
    if ($action === 'unlock' && registrarVisionFlag('REGISTRAR_SCREEN_GUARD')) {
        $now = time();
        $recent = array_values(array_filter($_SESSION['vision_unlock_attempts'] ?? [], static fn($at) => $at > $now - 60));
        if (count($recent) >= 5) visionReply(['ok' => false, 'message' => 'Wait one minute before retrying.'], 429);
        $recent[] = $now;
        $_SESSION['vision_unlock_attempts'] = $recent;
        $hash = $db->fetchColumn('SELECT password_hash FROM users WHERE id=? AND is_active=1', [$userId]);
        if (!$hash || !password_verify((string) ($input['password'] ?? ''), $hash)) {
            visionReply(['ok' => false, 'message' => 'The account password is incorrect.'], 403);
        }
        unset($_SESSION['vision_unlock_attempts'], $_SESSION['vision_screen_locked']);
        visionReply(['ok' => true]);
    }
    if ($action === 'phone' && registrarVisionFlag('REGISTRAR_SCREEN_GUARD')) {
        if (!empty($_SESSION['vision_screen_locked'])) visionReply(['ok' => true, 'cover' => true]);
        $now = microtime(true);
        if ($now - ($_SESSION['vision_last_frame'] ?? 0) < .45) visionReply(['ok' => false], 429);
        $_SESSION['vision_last_frame'] = $now;
        $encoded = (string) ($input['frame'] ?? '');
        $image = registrarVisionImage($encoded, 960);
        if (!$image || $image['mime'] !== 'image/jpeg') visionReply(['ok' => false], 400);
        $detected = registrarVision('phone', ['image' => $encoded]);
        if (!$detected['ok']) visionReply(['ok' => false, 'message' => $detected['message']]);
        $last = $_SESSION['vision_last_raised'] ?? 0;
        $_SESSION['vision_last_raised'] = $detected['raised'] ? $now : 0;
        if (!$detected['raised'] || $now - $last > 3) visionReply(['ok' => true, 'cover' => false]);
        $_SESSION['vision_last_raised'] = 0;
        $_SESSION['vision_screen_locked'] = true;

        $incident = null;
        if ($now - ($_SESSION['vision_last_incident'] ?? 0) > 12) {
            $_SESSION['vision_last_incident'] = $now;
            try {
                $capture = registrarVisionFlag('REGISTRAR_SCREEN_SNAPSHOTS');
                $incident = $db->insert('screen_privacy_incidents', ['operator_id' => $userId,
                    'snapshot' => $capture ? $image['bytes'] : null]);
                logActivity($userId, 'privacy_incident_detected', 'Possible screen capture. Account is the signed-in operator, not a confirmed identity.',
                    'screen_privacy_incidents', $incident);
                if ($capture && registrarVisionFlag('REGISTRAR_SCREEN_STAFF_SEARCH')) {
                    // Keep matching out of the path that returns the cover instruction.
                    register_shutdown_function(static function () use ($db, $encoded, $incident) {
                        try {
                            if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
                            $face = registrarVision('incident-face', ['image' => $encoded]);
                            $candidate = $face['ok'] ? registrarVisionPossibleStaff($db, $face['feature']) : null;
                            if ($candidate) $db->update('screen_privacy_incidents',
                                ['possible_staff_id' => $candidate], 'id = ?', [$incident]);
                        } catch (Throwable $e) {
                            error_log('[screen-privacy] Candidate check failed.');
                        }
                    });
                }
                $db->query('UPDATE screen_privacy_incidents SET snapshot=NULL WHERE snapshot IS NOT NULL
                    AND created_at<DATE_SUB(NOW(),INTERVAL 7 DAY)');
            } catch (Throwable $e) {
                error_log('[screen-privacy] Incident storage failed.');
            }
        }
        session_write_close();
        visionReply(['ok' => true, 'cover' => true, 'incident' => $incident]);
    }
    visionReply(['ok' => false, 'message' => 'This feature is unavailable.'], 404);
} catch (Throwable $e) {
    error_log('[registrar-vision] ' . get_class($e));
    visionReply(['ok' => false, 'message' => 'The verification service could not complete the request.'], 503);
}
