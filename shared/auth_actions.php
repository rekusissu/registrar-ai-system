<?php
// shared/auth_actions.php - Login hardend for Phase 5:
//   username / student_ID / email + password → OTP → session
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

        // THE PASSWORD IS HALF THE PROOF. The other half is the code.
        //
        // This used to call signInSession() right here, so a correct
        // password was a complete login. Every other reason the OTP
        // machinery exists was still wired up - issueOtp(), the
        // otp_codes table, the verify_otp endpoint, the step-2 form in
        // login.php - and none of it ran. A stolen or reused password
        // was therefore a full account takeover, which is the one thing
        // the second factor exists to prevent.
        //
        // So no session is granted here. The code goes out, and
        // verify_otp is what actually calls signInSession().
        resetLoginLockout($db, (int) $user['id']);
        loginThrottleRecord($credential, $clientIp, true);
        loginThrottleClear($credential, $clientIp);

        // THE LOCAL DEVELOPMENT BYPASS, and the ONLY place it is honoured.
        //
        // Placed here deliberately: after the password has been proven,
        // and after the lockout/throttle bookkeeping, so a bypassed login
        // is recorded and rate-limited exactly like any other. Before
        // those, a bypass would also skip the brute-force counters.
        //
        // localOtpBypass() is true only when the flag is on AND the
        // request came from loopback AND production was not left
        // un-overridden. From a network this line is dead, so the second
        // factor stands everywhere it is actually load-bearing.
        if (localOtpBypass()) {
            $redirect = signInSession($user);
            logActivity((int) $user['id'], 'login_local_bypass', json_encode([
                'ip'      => $clientIp,
                'app_env' => defined('APP_ENV') ? APP_ENV : '?',
            ]));
            sendResponse(true, 'Signed in (local development: verification code skipped).', [
                // A step the client does not recognise, so the normal
                // "waiting for a code" screen is never shown and the
                // page redirects on success.
                'step'    => 'complete',
                'redirect' => $redirect,
                'local_bypass' => true,
            ]);
        }

        // Bind the session to this account before the code goes out, so
        // resend_otp and verify_otp cannot be aimed at a different
        // user_id mid-flow. Without this the pending check in those two
        // endpoints has nothing to match against and every verification
        // would be rejected as "Invalid request".
        $_SESSION['otp_user_id'] = (int) $user['id'];
        $_SESSION['otp_purpose'] = 'login';

        // No deliverable address means no second factor, and without a
        // second factor this login cannot complete. Saying so plainly
        // is the honest outcome: it tells a real user why they are stuck
        // instead of stranding them on a code that will never arrive.
        // The password was already proven above, so this reveals nothing
        // an attacker who has the password does not already know.
        if (!isValidEmail((string) ($user['email'] ?? ''))) {
            unset($_SESSION['otp_user_id'], $_SESSION['otp_purpose']);
            sendResponse(false, 'This account has no email address on file, so we cannot send a verification code. Please contact the registrar.');
        }

        $otp = issueOtp($db, (int) $user['id'], 'login');

        sendResponse(true, 'A verification code has been sent to your email.', [
            'step'         => 'otp',
            'user_id'      => (int) $user['id'],
            'purpose'      => 'login',
            'masked_email' => $otp['masked_email'],
            // Lets the page say "check your inbox" vs "we could not reach
            // the mail server". The CODE itself is never returned.
            'delivered'    => $otp['delivered'],
        ]);
    } catch (Exception $e) {
        sendResponse(false, 'An error occurred. Please try again.');
    }
}

// ─── RESEND OTP ACTION ─────────────────────────────────────────
// Was unauthenticated and accepted an arbitrary user_id AND purpose,
// so anyone could mint (and mail-bomb) reset codes for any account.
// Now it only re-sends a code that was already legitimately issued
// for that user and purpose in this session, and is rate limited.
if ($action === 'resend_otp') {
    $userId = (int) ($_POST['user_id'] ?? 0);
    $purpose = ($_POST['purpose'] ?? 'login') === 'reset' ? 'reset' : 'login';
    if ($userId <= 0) {
        sendResponse(false, 'Invalid request.');
    }
    // Must be the account this session is actually working on.
    $sessionUserId = (int) ($_SESSION['user_id'] ?? 0);
    $pendingUserId = (int) ($_SESSION['otp_user_id'] ?? 0);
    if (($sessionUserId !== $userId) && ($pendingUserId !== $userId)) {
        sendResponse(false, 'Invalid request.');
    }
    try {
        $db = Database::getInstance();

        // Rate limit: do not mint codes on demand.
        $throttle = loginThrottleStatus((string) $userId, requestClientIp());
        if ($throttle['blocked']) {
            sendResponse(false, 'Too many requests. Please wait before requesting another code.');
        }

        $user = $db->fetchOne("SELECT id, email FROM users WHERE id = ? AND is_active = 1", [$userId]);
        if (!$user) {
            sendResponse(false, 'Unable to resend the code. Please try again.');
        }
        if (trim((string) ($user['email'] ?? '')) === '' || !isValidEmail((string) $user['email'])) {
            // Sending to the @invalid.example sentinel could only bounce.
            sendResponse(false, 'This account has no deliverable email address. Contact the registrar.');
        }

        $otp = issueOtp($db, $userId, $purpose);
        // Never return the code. It used to be echoed as 'otp' whenever
        // delivery failed, and OTP_SHOW_ONSCREEN defaulted ON because
        // APP_ENV defaulted to 'development' — so a misconfigured host
        // handed the reset code straight to the caller.
        sendResponse(true, 'A new code has been sent.', [
            'masked_email' => $otp['masked_email'],
            'delivered'    => $otp['delivered'],
        ]);
    } catch (Exception $e) {
        sendResponse(false, 'Unable to resend the code. Please try again.');
    }
}

// ─── VERIFY OTP ACTION ─────────────────────────────────────────
// Step 2: confirm the code → establish the real session.
if ($action === 'verify_otp') {
    $userId = (int) ($_POST['user_id'] ?? 0);
    $purpose = ($_POST['purpose'] ?? 'login') === 'reset' ? 'reset' : 'login';
    $code = trim($_POST['otp'] ?? '');

    if ($userId <= 0 || $code === '') {
        sendResponse(false, 'Invalid request.');
    }

    // A code may only be verified for the account this session started
    // the flow for. Without this, anyone could aim a verify at an
    // arbitrary user_id and walk through codes they never requested.
    $sessionUserId   = (int) ($_SESSION['user_id'] ?? 0);
    $pendingUserId   = (int) ($_SESSION['otp_user_id'] ?? 0);
    if (($sessionUserId !== $userId) && ($pendingUserId !== $userId)) {
        sendResponse(false, 'Invalid request.');
    }

    try {
        $db = Database::getInstance();
        $user = $db->fetchOne("SELECT * FROM users WHERE id = ?", [$userId]);
        if (!$user) {
            sendResponse(false, 'Account not found. Please sign in again.');
        }
        if (!$user['is_active']) {
            // Neutral wording: a distinct 'disabled' reply confirms the account
            // exists, which is an enumeration oracle.
            sendResponse(false, 'This reset link is invalid or has expired. Please start over.');
        }

        if (!verifyOtpCode($db, $userId, $purpose, $code)) {
            sendResponse(false, 'Invalid or expired code. Please try again.', ['otp_invalid' => true]);
        }

        // The code is proven. Bind this session to the account so the
        // follow-up steps cannot be redirected at another user.
        $_SESSION['otp_user_id'] = $userId;
        $_SESSION['otp_purpose'] = $purpose;

        if ($purpose === 'reset') {
            // Mint the reset grant. This is the ONLY place it is created,
            // and it is returned to the client once — only its hash is
            // stored, so a leaked response cannot be replayed.
            $resetToken = issueResetGrant($db, $userId);
            logActivity($userId, 'password_reset_grant_issued');
            sendResponse(true, 'Code verified. Set your new password.', [
                'step'        => 'reset_password',
                'user_id'     => $userId,
                'reset_token' => $resetToken,
            ]);
        }

        // Login flow: grant the session and redirect.
        $redirect = signInSession($user);
        sendResponse(true, 'Login successful.', [
            'user' => [
                'id'       => (int) $user['id'],
                'email'    => $user['email'],
                'full_name'=> $user['full_name'],
                'role'     => $user['role'],
            ],
            'redirect' => $redirect,
        ]);
    } catch (Exception $e) {
        sendResponse(false, 'An error occurred. Please try again.');
    }
}

// ─── FORGOT PASSWORD ACTION ────────────────────────────────────
// Only here does the EMAIL field appear. Sends a reset OTP.
if ($action === 'forgot') {
    $email = trim($_POST['email'] ?? '');
    if ($email === '') {
        sendResponse(false, 'Please enter your email address.');
    }
    try {
        $db = Database::getInstance();

        // Rate limit before doing any work: stops an attacker using this
        // endpoint to mail-bomb an address.
        $throttle = loginThrottleStatus($email, requestClientIp());
        if ($throttle['blocked']) {
            sendResponse(false, 'Too many requests. Please wait before trying again.');
        }
        loginThrottleRecord($email, requestClientIp(), false);

        // users.email is no longer UNIQUE (a shared address is legitimate), so
        // this could match several accounts. Pick deterministically by oldest id
        // so the outcome cannot vary between requests.
        $user = $db->fetchOne("SELECT id, email, is_active FROM users WHERE email = ? ORDER BY id ASC LIMIT 1", [strtolower($email)]);
        $address = strtolower($email);
        if (guardianLoginTransportAllowed() && strlen($address) <= 100 && filter_var($address, FILTER_VALIDATE_EMAIL)
            && guardianPortalReady()) {
            $guardian = $db->fetchOne('SELECT id,password_hash FROM guardian_portal_accounts WHERE email=?', [$address]);
            if ($guardian && $guardian['password_hash'] && guardianStudents($db, (int) $guardian['id'])) {
                $code = bin2hex(random_bytes(16));
                $db->update('guardian_portal_accounts', [
                    'invite_hash' => hash('sha256', $code), 'invite_until' => date('Y-m-d H:i:s', time() + 3600),
                ], 'id=? AND password_hash=?', [$guardian['id'], $guardian['password_hash']]);
                try {
                    require_once __DIR__ . '/mail_client.php';
                    sendGuardianAccountEmail($address, $code, true);
                } catch (Throwable $failure) {
                    error_log('Guardian recovery email failed: ' . get_class($failure));
                }
            }
        }
        if (!$user || !$user['is_active'] || !isValidEmail((string) ($user['email'] ?? ''))) {
            sendResponse(true, 'If that email is registered, check your inbox for password reset instructions.', ['step'=>'email_sent']);
        }

        // Remember which account this session is legitimately working on,
        // so resend_otp/verify_otp cannot be pointed at another user.
        $_SESSION['otp_user_id'] = (int) $user['id'];
        $_SESSION['otp_purpose'] = 'reset';

        $otp = issueOtp($db, (int) $user['id'], 'reset', $user['email']);
        sendResponse(true, 'A reset code has been sent to your email.', [
            'step'          => 'otp',
            'user_id'       => (int) $user['id'],
            'purpose'       => 'reset',
            'masked_email'  => $otp['masked_email'],
            // 'delivered' tells the UI to say "check your inbox" vs
            // "we could not reach the mail server". The CODE itself is
            // never returned.
            'delivered'     => $otp['delivered'],
        ]);
    } catch (Exception $e) {
        sendResponse(false, 'An error occurred. Please try again.');
    }
}

// ─── RESET PASSWORD ACTION ─────────────────────────────────────
// THE CRITICAL FIX.
//
// This used to accept a bare user_id + new_password with no proof of
// anything, so anyone could take over any account:
//
//     POST action=reset_password&user_id=1&new_password=x
//
// It now requires a reset grant, which is minted ONLY after the reset
// OTP was verified. The grant is hashed at rest, expires in 15 minutes
// and is single-use (see issueResetGrant/consumeResetGrant).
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

        // Clear the session's pending-OTP state.
        unset($_SESSION['otp_user_id'], $_SESSION['otp_purpose']);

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
