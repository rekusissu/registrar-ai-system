<?php
// shared/auth_actions.php - Login hardend for Phase 5:
//   username / student_ID / email + password establishes a session
//   with 10-minute lockout after every 5 failed attempts.
//   Shared hardening logic lives in shared/auth_security.php.
//   CSRF is enforced on every POST (csrf_guard.php); a second,
//   per-email/IP throttle layer lives in login_throttle.php.

// Set JSON content-type FIRST so security_headers.php skips its text/html.
header('Content-Type: application/json; charset=UTF-8');

require_once __DIR__ . '/security_headers.php';
require_once __DIR__ . '/session_config.php';
require_once __DIR__ . '/database.php';
require_once __DIR__ . '/auth_security.php';
require_once __DIR__ . '/csrf_guard.php';
require_once __DIR__ . '/login_throttle.php';
require_once __DIR__ . '/guardian_portal.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Method not allowed']);
    exit;
}

$action = $_POST['action'] ?? '';

function sendResponse($success, $message, $data = null) {
    header('Content-Type: application/json; charset=UTF-8');
    echo json_encode([
        'success' => $success,
        'message' => $message,
        'data' => $data
    ]);
    exit;
}

// ─── LOGIN ACTION ──────────────────────────────────────────────
// Verify credentials, then start the matching account's sign-in flow.
if ($action === 'login') {
    $input = $_POST['username'] ?? $_POST['email'] ?? null;
    $credential = is_string($input) ? trim($input) : '';
    $password = is_string($_POST['password'] ?? null) ? $_POST['password'] : '';

    if ($credential === '' || $password === '') {
        sendResponse(false, 'Enter your ID number, username, or email and your password.');
    }

    $clientIp = requestClientIp();

    try {
        $db = Database::getInstance();

        // Second throttle layer: per email+IP, 5 failures / 15 min.
        // Was defined in login_throttle.php with zero call sites.
        $throttle = loginThrottleStatus($credential, $clientIp);
        if ($throttle['blocked']) {
            $mins = max(1, (int) ceil($throttle['retry_after'] / 60));
            sendResponse(false, "Too many failed attempts. Try again in {$mins} minute(s).");
        }

        $user = resolveLoginUser($db, $credential);
        $userPasswordMatches = password_verify($password,
            $user['password_hash'] ?? '$2y$10$usesomesillystringfore.HXwmS7cBGaWku1NvXWCFRzcYAa');
        $guardianEmail = strtolower($credential);
        if (strlen($guardianEmail) <= 100 && filter_var($guardianEmail, FILTER_VALIDATE_EMAIL)
            && strlen($password) <= 72 && !str_contains($password, "\0") && guardianLoginTransportAllowed()
            && db_table_exists('login_attempts') && guardianPortalReady()) {
            $guardian = $db->fetchOne('SELECT id,password_hash,invite_hash,invite_until FROM guardian_portal_accounts WHERE email=?', [$guardianEmail]);
            $guardianPasswordMatches = password_verify($password,
                $guardian['password_hash'] ?? '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2uheWG/igi.');
            if ($guardianPasswordMatches && !empty($guardian['password_hash'])) {
                if ($user && $userPasswordMatches && $user['is_active'] && guardianStudents($db, (int) $guardian['id'])) {
                    loginThrottleRecord($credential, $clientIp, false);
                    sendResponse(false, 'These credentials match two accounts. Use your staff username or student ID, or ask the Registrar to reset your guardian password.');
                }
                if (guardianLoginWithPasswordOrCode($db, $guardian, $password, '', 'login')) {
                    loginThrottleClear($credential, $clientIp);
                    sendResponse(true, 'Login successful.', ['step'=>'complete', 'redirect'=>'guardian-portal.php']);
                }
            }
            if (!$userPasswordMatches && guardianTemporaryPasswordValid($guardian ?: null, $password)
                && guardianStudents($db, (int) $guardian['id'])) {
                session_write_close();
                session_id('');
                guardianStartSession();
                session_regenerate_id(true);
                $_SESSION['guardian_account_setup'] = [
                    'email' => $guardianEmail, 'code' => $password, 'expires' => time() + 600,
                ];
                loginThrottleClear($credential, $clientIp);
                sendResponse(true, 'Choose a new password.', [
                    'step'=>'guardian_setup', 'redirect'=>'login.php?portal=guardian&activate=1&setup=1',
                ]);
            }
        }

        // Uniform failure for unknown user, wrong password and disabled
        // account alike. Distinguishing them let an attacker enumerate
        // valid usernames. Equalise wording AND cost: the dummy verify
        // below removes the ~100ms timing oracle when no user matched.
        if (!$user) {
            loginThrottleRecord($credential, $clientIp, false);
            logActivity(null, 'login_failed', 'Unknown account', 'users', null);
            sendResponse(false, 'Invalid sign-in details.');
        }

        if (!$user['is_active']) {
            loginThrottleRecord($credential, $clientIp, false);
            logActivity(null, 'login_failed', 'Account disabled', 'users', (int) $user['id']);
            sendResponse(false, 'Invalid sign-in details.');
        }

        if (!$userPasswordMatches) {
            // Account lockout: 5 failures → 10 minutes. This call did not
            // exist before, so lockout was entirely inert.
            handleFailedAttempt($db, (int) $user['id']);
            loginThrottleRecord($credential, $clientIp, false);
            logActivity(null, 'login_failed', 'Incorrect password', 'users', (int) $user['id']);
            sendResponse(false, 'Invalid sign-in details.');
        }

        // Correct credentials but still locked out from earlier failures.
        $lockedFor = lockoutRemainingSeconds($db, (int) $user['id']);
        if ($lockedFor > 0) {
            $mins = max(1, (int) ceil($lockedFor / 60));
            loginThrottleRecord($credential, $clientIp, false);
            logActivity(null, 'login_failed', 'Account locked', 'users', (int) $user['id']);
            sendResponse(false, "Account temporarily locked. Try again in {$mins} minute(s).");
        }

        resetLoginLockout($db, (int) $user['id']);
        loginThrottleRecord($credential, $clientIp, true);
        loginThrottleClear($credential, $clientIp);

        $redirect = signInSession($user);
        sendResponse(true, 'Signed in.', ['step' => 'complete', 'redirect' => $redirect]);
    } catch (Exception $e) {
        sendResponse(false, 'An error occurred. Please try again.');
    }
}

if ($action === 'forgot') {
    sendResponse(false, 'Self-service password reset is temporarily unavailable. Please contact the Registrar.');
}

// Redeem an existing password reset grant.
if ($action === 'reset_password') {
    $grantToken = trim((string) ($_POST['reset_token'] ?? ''));
    $newPassword = $_POST['new_password'] ?? '';
    $confirm = $_POST['confirm_password'] ?? '';

    if ($grantToken === '' || $newPassword === '' || $confirm === '') {
        sendResponse(false, 'Please fill in all fields.');
    }
    if ($newPassword !== $confirm) {
        sendResponse(false, 'Passwords do not match.');
    }

    // Enforce the same policy as every other password-set path. This
    // endpoint previously checked only strlen >= 6.
    require_once __DIR__ . '/password_policy.php';
    require_once __DIR__ . '/functions.php';
    $policy = checkPasswordPolicy($newPassword);
    if (!$policy['valid']) {
        sendResponse(false, $policy['message']);
    }

    try {
        $db = Database::getInstance();

        // Verify the grant and take the user id from IT — never from the
        // request. This is what closes the takeover.
        $userId = consumeResetGrant($db, $grantToken);
        if ($userId === null) {
            sendResponse(false, 'This reset link is invalid or has expired. Please start over.');
        }

        $user = $db->fetchOne("SELECT id, is_active FROM users WHERE id = ?", [$userId]);
        if (!$user) {
            sendResponse(false, 'Account not found. Please start over.');
        }
        if (!$user['is_active']) {
            // Neutral wording: a distinct 'disabled' reply confirms the account
            // exists, which is an enumeration oracle.
            sendResponse(false, 'This reset link is invalid or has expired. Please start over.');
        }

        // Writes the hash AND password_changed_at in one statement. The
        // stamp makes every session issued before this moment invalid
        // (checked in shared/session_config.php).
        finalizePasswordChange($db, (int) $user['id'], password_hash($newPassword, PASSWORD_DEFAULT));


        logActivity((int) $user['id'], 'password_reset', json_encode(['via' => 'reset_grant']));
        sendResponse(true, 'Your password has been reset. You can now sign in.', ['step' => 'done']);
    } catch (Exception $e) {
        sendResponse(false, 'An error occurred. Please try again.');
    }
}

// ─── LOGOUT ACTION ──────────────────────────────────────────────
if ($action === 'logout') {
    if (!empty($_SESSION['user_id'])) logActivity((int) $_SESSION['user_id'], 'logout');
    session_unset();
    session_destroy();
    sendResponse(true, 'Logged out successfully');
}

// ─── CHECK SESSION ACTION ──────────────────────────────────────
if ($action === 'check_session') {
    if (isset($_SESSION['user_id'])) {
        sendResponse(true, 'Session is valid', [
            'user' => [
                'id' => $_SESSION['user_id'],
                'email' => $_SESSION['email'],
                'full_name' => $_SESSION['full_name'],
                'role' => $_SESSION['role']
            ]
        ]);
    } else {
        sendResponse(false, 'Session expired');
    }
}

sendResponse(false, 'Invalid action.');
?>
