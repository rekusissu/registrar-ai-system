<?php
// ============================================================
//  API/AUTH.PHP
//  Authentication API endpoints — mirror of shared/auth_actions.php
//  for JSON clients. Same Phase 5 hardening (account lockout),
//  plus the session-level CSRF + per-email/IP throttle layers.
// ============================================================

header('Content-Type: application/json');

require_once __DIR__ . '/../shared/config.php';
corsSameOrigin();
require_once __DIR__ . '/../shared/session_config.php';
require_once __DIR__ . '/../shared/database.php';
require_once __DIR__ . '/../shared/auth_security.php';
require_once __DIR__ . '/../shared/csrf_guard.php';
require_once __DIR__ . '/../shared/login_throttle.php';

$method = $_SERVER['REQUEST_METHOD'];
$action = $_GET['action'] ?? '';

function failJson(string $msg, bool $locked = false, ?array $extra = null): void {
    $payload = ['success' => false, 'message' => $msg];
    if ($locked) $payload['locked'] = true;
    if ($extra)  $payload = array_merge($payload, $extra);
    echo json_encode($payload);
    exit;
}

// ─── LOGIN ──────────────────────────────────────────────────────
if ($method === 'POST' && $action === 'login') {
    $input = json_decode(file_get_contents('php://input'), true) ?: [];
    $credential = trim($input['username'] ?? ($input['email'] ?? ''));
    $password = $input['password'] ?? '';

    if ($credential === '' || $password === '') {
        failJson('ID number / username and password are required.');
    }

    $clientIp = requestClientIp();

    try {
        $db = Database::getInstance();

        // Second throttle layer: per email+IP. These functions existed in
        // shared/login_throttle.php but had zero call sites, so brute force
        // was previously unlimited.
        $throttle = loginThrottleStatus($credential, $clientIp);
        if ($throttle['blocked']) {
            $mins = max(1, (int) ceil($throttle['retry_after'] / 60));
            failJson("Too many failed attempts. Try again in {$mins} minute(s).");
        }

        $user = resolveLoginUser($db, $credential);

        // Uniform response for unknown user / wrong password / disabled,
        // and equal cost via the dummy verify. Different messages or a
        // different response time both leak whether an account exists.
        if (!$user) {
            password_verify($password, '$2y$10$usesomesillystringfore.HXwmS7cBGaWku1NvXWCFRzcYAa');
            loginThrottleRecord($credential, $clientIp, false);
            failJson('Invalid ID / username or password.');
        }
        if (!$user['is_active']) {
            loginThrottleRecord($credential, $clientIp, false);
            failJson('Invalid ID / username or password.');
        }
        if (!password_verify($password, $user['password_hash'])) {
            handleFailedAttempt($db, (int) $user['id']);
            loginThrottleRecord($credential, $clientIp, false);
            failJson('Invalid ID / username or password.');
        }
        $lockedFor = lockoutRemainingSeconds($db, (int) $user['id']);
        if ($lockedFor > 0) {
            $mins = max(1, (int) ceil($lockedFor / 60));
            loginThrottleRecord($credential, $clientIp, false);
            failJson("Account temporarily locked. Try again in {$mins} minute(s).");
        }

        resetLoginLockout($db, (int) $user['id']);
        loginThrottleRecord($credential, $clientIp, true);
        loginThrottleClear($credential, $clientIp);

        $redirect = signInSession($user);
        echo json_encode([
            'success' => true,
            'message' => 'Signed in.',
            'data' => ['step' => 'complete', 'redirect' => $redirect],
        ]);
    } catch (Exception $e) {
        failJson('Login failed. Please try again.');
    }
    exit;
}

if ($method === 'POST' && $action === 'forgot') {
    failJson('Self-service password reset is temporarily unavailable. Please contact the Registrar.');
}

// Redeem an existing password reset grant.
if ($method === 'POST' && $action === 'reset_password') {
    $input = json_decode(file_get_contents('php://input'), true) ?: [];
    $grantToken = trim((string) ($input['reset_token'] ?? ''));
    $newPassword = (string) ($input['new_password'] ?? '');
    $confirm = (string) ($input['confirm_password'] ?? '');

    if ($grantToken === '' || $newPassword === '' || $confirm === '') failJson('Please fill in all fields.');
    if ($newPassword !== $confirm) failJson('Passwords do not match.');

    // Same policy as every other password-set path.
    require_once __DIR__ . '/../shared/password_policy.php';
    $policy = checkPasswordPolicy($newPassword);
    if (!$policy['valid']) failJson($policy['message']);

    try {
        $db = Database::getInstance();

        // Take the user id from the verified grant, never from the request.
        // This is what closes the account-takeover hole.
        $userId = consumeResetGrant($db, $grantToken);
        if ($userId === null) {
            failJson('This reset link is invalid or has expired. Please start over.');
        }

        $user = $db->fetchOne("SELECT id, is_active FROM users WHERE id = ?", [$userId]);
        if (!$user) failJson('Account not found. Please start over.');
        // Neutral wording: a distinct 'disabled' reply confirms the account// exists, which is an enumeration oracle. Same message as an invalid grant.
        if (!$user['is_active']) failJson('This reset link is invalid or has expired. Please start over.');

        // Writes the hash + password_changed_at together, so every session
        // issued before now is invalidated by shared/session_config.php.
        finalizePasswordChange($db, (int) $user['id'], password_hash($newPassword, PASSWORD_DEFAULT));


        logActivity((int) $user['id'], 'password_reset', json_encode(['via' => 'reset_grant']));
        echo json_encode(['success' => true, 'message' => 'Your password has been reset. You can now sign in.', 'data' => ['step' => 'done']]);
    } catch (Exception $e) { failJson('An error occurred. Please try again.'); }
    exit;
}

// ─── LOGOUT ─────────────────────────────────────────────────────
if ($method === 'POST' && $action === 'logout') {
    session_unset();
    session_destroy();
    echo json_encode(['success' => true, 'message' => 'Logged out successfully.']);
    exit;
}

// ─── CHECK SESSION ─────────────────────────────────────────────
if ($method === 'GET' && $action === 'session') {
    if (isLoggedIn()) {
        echo json_encode([
            'success' => true,
            'data' => [
                'user' => [
                    'id' => $_SESSION['user_id'],
                    'email' => $_SESSION['email'] ?? '',
                    'full_name' => $_SESSION['full_name'] ?? 'User',
                    'role' => $_SESSION['role'] ?? '',
                ]
            ]
        ]);
    } else {
        echo json_encode(['success' => false, 'message' => 'Session expired.']);
    }
    exit;
}

echo json_encode(['success' => false, 'message' => 'Invalid request.']);