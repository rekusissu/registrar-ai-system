<?php
// ============================================================
//  API/SETTINGS.PHP
//  Settings API (authenticated) — change own password.
//  PUT password  { current_password, new_password }
// ============================================================

header('Content-Type: application/json');

require_once __DIR__ . '/../shared/config.php';
corsSameOrigin();
require_once __DIR__ . '/../shared/database.php';
require_once __DIR__ . '/../shared/session_config.php';
require_once __DIR__ . '/../shared/csrf_guard.php';
require_once __DIR__ . '/../shared/functions.php';

if (!isLoggedIn()) {
    echo json_encode(['success' => false, 'message' => 'Unauthorized.']);
    exit;
}

$method = $_SERVER['REQUEST_METHOD'];
$db = Database::getInstance();
$userId = (int) $_SESSION['user_id'];
$input = json_decode(file_get_contents('php://input'), true) ?: [];

if ($method !== 'PUT') {
    echo json_encode(['success' => false, 'message' => 'Invalid request.']);
    exit;
}

$section = $input['section'] ?? null;

if ($section === 'kiosk_pin') {
    requireCsrf();
    require_once __DIR__ . '/../shared/kiosk_pin.php';
    require_once __DIR__ . '/../shared/login_throttle.php';
    $user = $db->fetchOne("SELECT student_id, password_hash FROM users WHERE id=? AND role='student' AND is_active=1", [$userId]);
    if (!$user || empty($user['student_id'])) {
        http_response_code(403);
        echo json_encode(['success' => false, 'message' => 'A linked student account is required.']);
        exit;
    }

    $pin = $input['pin'] ?? null;
    if (!kioskPinValid($pin) || $pin !== ($input['confirm_pin'] ?? null)) {
        echo json_encode(['success' => false, 'message' => 'Enter the same six-digit PIN in both fields.']);
        exit;
    }
    if (preg_match('/\A([0-9])\1{5}\z/', $pin) || in_array($pin, ['123456', '654321', '012345'], true)) {
        echo json_encode(['success' => false, 'message' => 'Choose a less predictable PIN.']);
        exit;
    }

    $attemptKey = 'kiosk-pin-password:' . $userId;
    $ip = $_SERVER['REMOTE_ADDR'] ?? '';
    if (loginThrottleStatus($attemptKey, $ip)['blocked']) {
        http_response_code(429);
        echo json_encode(['success' => false, 'message' => 'Too many password attempts. Try again later.']);
        exit;
    }
    $password = $input['current_password'] ?? '';
    if (!is_string($password) || !password_verify($password, $user['password_hash'])) {
        loginThrottleRecord($attemptKey, $ip, false);
        echo json_encode(['success' => false, 'message' => 'Portal password is incorrect.']);
        exit;
    }
    loginThrottleClear($attemptKey, $ip);

    try {
        $db->query('INSERT INTO student_kiosk_pins (student_id,pin_hash,updated_at) VALUES (?,?,?)
            ON DUPLICATE KEY UPDATE pin_hash=VALUES(pin_hash), updated_at=VALUES(updated_at),
                failed_attempts=0, locked_until=NULL',
            [(int) $user['student_id'], password_hash($pin, PASSWORD_DEFAULT), date('Y-m-d H:i:s')]);
    } catch (Throwable $error) {
        error_log('[kiosk-pin-settings] ' . get_class($error));
        http_response_code(503);
        echo json_encode(['success' => false, 'message' => 'Kiosk PIN setup is unavailable. Please see the registrar.']);
        exit;
    }

    logActivity($userId, 'student_kiosk_pin_set', null, 'students', (int) $user['student_id']);
    echo json_encode(['success' => true, 'message' => 'Kiosk PIN saved.']);
    exit;
}

// ─── CHANGE PASSWORD ───────────────────────────────────────────
if ($section === 'password') {
    $current = (string)($input['current_password'] ?? '');
    $new     = (string)($input['new_password'] ?? '');

    if (strlen($new) < 6) {
        echo json_encode(['success' => false, 'message' => 'New password must be at least 6 characters.']);
        exit;
    }
    if ($current === '') {
        echo json_encode(['success' => false, 'message' => 'Current password is required.']);
        exit;
    }

    $user = $db->fetchOne("SELECT * FROM users WHERE id = ?", [$userId]);
    if (!$user || !password_verify($current, $user['password_hash'])) {
        echo json_encode(['success' => false, 'message' => 'Current password is incorrect.']);
        exit;
    }

    $db->update('users', [
        'password_hash' => password_hash($new, PASSWORD_DEFAULT),
        'updated_at'    => date('Y-m-d H:i:s'),
    ], 'id = ?', [$userId]);
    logActivity($userId, 'settings_password_change', null, 'users', $userId);
    echo json_encode(['success' => true, 'message' => 'Password updated.']);
    exit;
}

echo json_encode(['success' => false, 'message' => 'Invalid settings section.']);
