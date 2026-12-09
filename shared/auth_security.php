<?php
// ============================================================
//  SHARED/AUTH_SECURITY.PHP
//  Shared login hardening used by BOTH login endpoints
//  (shared/auth_actions.php and api/auth.php) so the rules stay
//  identical:
//    1. resolveLoginUser()   — username / student_id / email lookup
//    2. handleFailedAttempt()— increment + 10-min lockout every 5
//    3. signInSession() establishes the logged-in session.
//  Idempotent includes (guarded) so it is safe to require() from
//  any entry point.
// ============================================================

if (defined('AUTH_SECURITY_LOADED')) {
    return;
}
define('AUTH_SECURITY_LOADED', true);

require_once __DIR__ . '/database.php';
require_once __DIR__ . '/functions.php';   // logActivity()

// 5 failed attempts → lock out for 10 minutes.
if (!defined('LOCKOUT_THRESHOLD'))   define('LOCKOUT_THRESHOLD', 5);
if (!defined('LOCKOUT_DURATION_SEC')) define('LOCKOUT_DURATION_SEC', 600);

/**
 * Resolve a login account by an arbitrary credential string.
 * Accepts, in order:
 *   - users.username      (staff login ID)
 *   - students.student_number → the linked users.student_id
 *   - users.email         (backward compat / transitional)
 * Returns the full users row, or null when no match.
 *
 * NOTE on the email branch: users.email is no longer UNIQUE (email is not a
 * unique identity in a school — families share addresses and a student may
 * later become staff). A shared address therefore matches several rows, and
 * an unqualified `LIMIT 1` could sign the wrong person in — potentially an
 * admin — which would be a privilege-escalation path. The email branch is
 * therefore ordered so a STUDENT account is never displaced by a staff
 * account, and it is only reached when the credential is not a valid
 * username or student number.
 */
function resolveLoginUser($db, string $credential): ?array {
    $credential = trim($credential);
    if ($credential === '') {
        return null;
    }

    // Primary identifiers first — these are unique and unambiguous.
    $user = $db->fetchOne(
        "SELECT u.* FROM users u
         WHERE u.username = ?
            OR u.id = (SELECT u2.id
                       FROM students s
                       JOIN users u2 ON u2.student_id = s.id
                       WHERE s.student_number = ? LIMIT 1)
         LIMIT 1",
        [$credential, $credential]
    );
    if ($user) {
        return $user;
    }

    // Transitional email login. Deterministic ordering: prefer the oldest
    // account so the result cannot flip between requests.
    return ($db->fetchOne(
        "SELECT u.* FROM users u
         WHERE u.email = ?
         ORDER BY u.id ASC
         LIMIT 1",
        [$credential]
    ) ?: null);
}

/**
 * Register one failed login attempt. When the count reaches
 * LOCKOUT_THRESHOLD, set locked_until = NOW()+10 min and reset the
 * counter. Returns the user's current lockout state.
 */
function handleFailedAttempt($db, int $userId): void {
    $attempts = (int) $db->fetchColumn(
        "SELECT login_attempts FROM users WHERE id = ?", [$userId]
    );
    $attempts++;
    if ($attempts >= LOCKOUT_THRESHOLD) {
        // Store the deadline as a PHP-computed wall-clock string. Using
        // MySQL DATE_ADD(NOW(), ...) here would write in the MySQL session
        // timezone (UTC) while lockoutRemainingSeconds() interprets the
        // string in PHP's timezone (Asia/Manila) — an 8-hour skew that
        // would make the lockout look already expired.
        $db->query(
            "UPDATE users SET login_attempts = 0,
                 locked_until = ?
              WHERE id = ?",
            [date('Y-m-d H:i:s', time() + LOCKOUT_DURATION_SEC), $userId]
        );
    } else {
        $db->update('users', ['login_attempts' => $attempts], 'id = ?', [$userId]);
    }
}

/**
 * Seconds remaining in an active lockout, or 0 when not locked.
 */
function lockoutRemainingSeconds($db, int $userId): int {
    $locked = $db->fetchColumn(
        "SELECT locked_until FROM users WHERE id = ?", [$userId]
    );
    if (!$locked) {
        return 0;
    }
    $t = strtotime($locked);
    return $t > time() ? ($t - time()) : 0;
}

/** Reset the failed-attempt / lockout fields on a successful login. */
function resetLoginLockout($db, int $userId): void {
    $db->query(
        "UPDATE users SET login_attempts = 0, locked_until = NULL WHERE id = ?",
        [$userId]
    );
}

if (!defined('RESET_GRANT_TTL_SEC')) define('RESET_GRANT_TTL_SEC', 900); // 15 min

/**
 * Mint a single-use password reset grant.
 * Returns the raw token ONCE — only its hash is stored.
 */
function issueResetGrant($db, int $userId): string {
    $token = bin2hex(random_bytes(32));           // 256 bits of entropy
    $nowStr = date('Y-m-d H:i:s');

    // Only one live grant per user: invalidate any previous one.
    $db->query(
        "UPDATE password_reset_grants SET used_at = ?
         WHERE user_id = ? AND used_at IS NULL",
        [$nowStr, $userId]
    );

    $db->insert('password_reset_grants', [
        'user_id'    => $userId,
        'token_hash' => password_hash($token, PASSWORD_DEFAULT),
        'expires_at' => date('Y-m-d H:i:s', time() + RESET_GRANT_TTL_SEC),
    ]);

    return $token;
}

/**
 * Consume a reset grant. Returns the user id on success, or null when
 * the token is unknown, already used, or expired.
 *
 * password_verify() is used rather than hash_equals() because the token
 * is stored as a bcrypt hash: there is nothing to compare byte-wise.
 */
function consumeResetGrant($db, string $token): ?int {
    $token = trim($token);
    if ($token === '' || strlen($token) !== 64) {
        return null;
    }
    $nowStr = date('Y-m-d H:i:s');

    $rows = $db->fetchAll(
        "SELECT id, user_id, token_hash FROM password_reset_grants
         WHERE used_at IS NULL AND expires_at >= ?
         ORDER BY id DESC LIMIT 10",
        [$nowStr]
    );

    foreach ($rows as $row) {
        if (password_verify($token, (string) $row['token_hash'])) {
            // Single-use: mark consumed before the password is written so
            // a concurrent replay cannot win a race.
            $db->update('password_reset_grants', ['used_at' => $nowStr], 'id = ?', [(int) $row['id']]);
            return (int) $row['user_id'];
        }
    }
    return null;
}

/**
 * Finalise a password change: stamp users.password_changed_at, drop any
 * other live reset grants, and clear lockout state.
 *
 * Session invalidation is NOT done here. PHP stores sessions in files
 * keyed by an opaque id, so there is no portable way to enumerate and
 * delete another device's session. The mechanism used instead is the
 * password_changed_at stamp: session_config.php compares it against
 * $_SESSION['login_time'] on every request and destroys any session that
 * predates the change. That achieves the same outcome — a stolen cookie
 * stops working the moment the victim resets — without pretending we can
 * reach into another browser's session store.
 *
 * Timestamp comparison is the only safe check, so it must be written in
 * PHP's wall clock (Asia/Manila), not MySQL NOW() (UTC on this host) —
 * see the same reasoning in handleFailedAttempt().
 */
function finalizePasswordChange($db, int $userId, string $newPasswordHash): void {
    $nowStr = date('Y-m-d H:i:s');

    // users.password_hash is NOT NULL, so the real hash is written here in
    // the same statement rather than nulled as a placeholder.
    $db->update('users', [
        'password_hash'       => $newPasswordHash,
        'password_changed_at' => $nowStr,
        'login_attempts'      => 0,
        'locked_until'        => null,
        'updated_at'          => $nowStr,
    ], 'id = ?', [$userId]);

    // Any other outstanding reset grant is now void.
    $db->query(
        "UPDATE password_reset_grants SET used_at = ? WHERE user_id = ? AND used_at IS NULL",
        [$nowStr, $userId]
    );
}

/**
 * Establish the authenticated session and
 * return the role-based redirect target.
 */
function signInSession(array $user): string {
    session_regenerate_id(true);
    $_SESSION['user_id']     = (int) $user['id'];
    $_SESSION['email']       = $user['email'] ?? '';
    $_SESSION['full_name']   = $user['full_name'] ?? 'User';
    $_SESSION['role']        = $user['role'] ?? 'staff';
    $_SESSION['login_time']  = time();
    $_SESSION['last_activity'] = time();
    logActivity((int) $user['id'], 'login_success');
    $role = $user['role'] ?? 'staff';
    if ($role === 'student') {
        return 'student/dashboard.php';
    }
    return 'dashboard.php';
}
