<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/database.php';
require_once __DIR__ . '/schema.php';
require_once __DIR__ . '/app_path.php';

function guardianPortalReady(): bool
{
    foreach (['guardian_portal_accounts', 'guardian_portal_links', 'guardian_portal_sessions', 'guardian_portal_devices',
        'guardian_gate_scans', 'guardian_calls', 'guardian_call_signals', 'guardian_contact_attempts'] as $table) {
        if (!db_table_exists($table)) return false;
    }
    return true;
}

function guardianStartSession(): void
{
    ini_set('session.use_strict_mode', '1');
    session_name('BCP_GUARDIAN_SESSION');
    session_set_cookie_params([
        'path' => app_url(), 'httponly' => true, 'secure' => guardianHttps(),
        'samesite' => 'Strict',
    ]);
    session_start();
}

function guardianHttps(): bool
{
    return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https'
        || ($_SERVER['SERVER_PORT'] ?? '') === '443';
}

function guardianLoginTransportAllowed(): bool
{
    return guardianHttps() || in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true);
}

function guardianText(array $input, string $key): string
{
    return is_string($input[$key] ?? null) ? trim($input[$key]) : '';
}

function guardianPositiveId($value): int
{
    return (int) (filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: 0);
}

function guardianReply(array $payload = [], int $status = 200): never
{
    http_response_code($status);
    echo json_encode($payload, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_SLASHES);
    exit;
}

function guardianError(string $message, int $status): never
{
    guardianReply(['success' => false, 'message' => $message], $status);
}

function guardianAccountId(): int
{
    $hash = guardianSessionHash();
    return $hash ? (int) Database::getInstance()->fetchColumn(
        'SELECT account_id FROM guardian_portal_sessions WHERE token_hash=? AND expires_at>?', [$hash, date('Y-m-d H:i:s')]
    ) : 0;
}

function guardianSessionHash(): ?string
{
    $token = $_COOKIE['BCP_GUARDIAN_ACCESS'] ?? '';
    return is_string($token) && preg_match('/^[a-f0-9]{64}$/D', $token) ? hash('sha256', $token) : null;
}

function guardianAccessCookie(string $value, int $expiry): void
{
    setcookie('BCP_GUARDIAN_ACCESS', $value, [
        'expires' => $expiry, 'path' => app_url(), 'secure' => guardianHttps(), 'httponly' => true, 'samesite' => 'Strict',
    ]);
}

function guardianCreateAccess(Database $db, int $account): void
{
    $previous = guardianSessionHash();
    if ($previous) $db->delete('guardian_portal_sessions', 'token_hash=?', [$previous]);
    $db->delete('guardian_portal_sessions', 'account_id=? AND expires_at<=?', [$account, date('Y-m-d H:i:s')]);
    $token = bin2hex(random_bytes(32));
    $expires = time() + 86400 * 7;
    $db->insert('guardian_portal_sessions', ['token_hash' => hash('sha256', $token), 'account_id' => $account,
        'expires_at' => date('Y-m-d H:i:s', $expires)]);
    guardianAccessCookie($token, $expires);
}

function guardianLoginWithPasswordOrCode(Database $db, ?array $account, string $password, string $code, string $mode): bool
{
    $newHash = null;
    $tokenHash = hash('sha256', $code);
    if ($mode === 'login') {
        $valid = password_verify($password, $account['password_hash'] ?? '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2uheWG/igi.');
        if (!$valid || empty($account['password_hash'])) return false;
    } else {
        if (!$account || empty($account['invite_hash']) || empty($account['invite_until'])
            || !hash_equals($account['invite_hash'], $tokenHash) || strtotime($account['invite_until']) <= time()
            || (bool) $account['password_hash'] !== ($mode === 'recover')) return false;
        $newHash = password_hash($password, PASSWORD_DEFAULT);
    }

    $accountId = (int) $account['id'];
    $tx = $db->getConnection();
    try {
        $tx->beginTransaction();
        $current = $db->fetchOne('SELECT password_hash,invite_hash,invite_until FROM guardian_portal_accounts WHERE id=? FOR UPDATE', [$accountId]);
        if (!$current || $current['password_hash'] !== $account['password_hash'] || !guardianStudents($db, $accountId)
            || ($newHash && ($current['invite_hash'] !== $tokenHash || strtotime($current['invite_until'] ?? '') <= time()))) {
            $tx->rollBack();
            return false;
        }
        if ($newHash) {
            $db->update('guardian_portal_accounts', ['password_hash'=>$newHash, 'invite_hash'=>null, 'invite_until'=>null], 'id=?', [$accountId]);
            $db->delete('guardian_portal_sessions', 'account_id=?', [$accountId]);
        }
        if (session_name() !== 'BCP_GUARDIAN_SESSION') {
            // The shared sign-in form starts in the Registrar session.
            unset($_SESSION['otp_user_id'], $_SESSION['otp_purpose']);
            session_write_close();
            session_id('');
            guardianStartSession();
        }
        session_regenerate_id(true);
        $_SESSION = [];
        guardianCreateAccess($db, $accountId);
        $tx->commit();
        return true;
    } catch (Throwable $error) {
        if ($tx->inTransaction()) $tx->rollBack();
        error_log('Guardian sign-in failed: ' . get_class($error));
        return false;
    }
}

function guardianAuthorityReady(): bool
{
    return db_column_exists('guardian_portal_links', 'authorization_basis');
}

function guardianMinorSql(): string
{
    return 's.birth_date > CURRENT_DATE - INTERVAL 18 YEAR AND s.birth_date <= CURRENT_DATE';
}

function guardianActiveLinkSql(): string
{
    $identity = "LOWER(TRIM(g.email)) = a.email AND COALESCE(s.status,'') <> 'archived'";
    if (!guardianAuthorityReady()) return $identity;
    return $identity . " AND (l.authorization_basis IS NULL OR l.authorization_basis='student'
        OR (l.authorization_basis='minor' AND " . guardianMinorSql() . '))';
}

function guardianTemporaryPasswordValid(?array $account, string $code): bool
{
    return $account && !$account['password_hash']
        && preg_match('/^[a-f0-9]{32}$/D', $code)
        && !empty($account['invite_hash'])
        && hash_equals($account['invite_hash'], hash('sha256', $code))
        && strtotime($account['invite_until'] ?? '') > time();
}

function guardianStudents(Database $db, int $account): array
{
    $active = guardianActiveLinkSql();
    return $db->fetchAll("SELECT DISTINCT s.id, CONCAT_WS(' ',s.first_name,s.last_name) AS name, s.student_number
        FROM guardian_portal_links l JOIN guardian_portal_accounts a ON a.id=l.account_id
        JOIN guardians g ON g.id=l.guardian_id JOIN students s ON s.id=g.student_id
        WHERE l.account_id=? AND $active ORDER BY name,s.id", [$account]);
}

function guardianIceConfig(): array
{
    $ice = [];
    $urls = static function (string $key, string $format): array {
        return array_values(array_filter(preg_split('/[\s,]+/', (string) env($key)), static fn($url) => preg_match($format, $url)));
    };
    $stun = $urls('GUARDIAN_STUN_URLS', '~^stuns?:[^@/\s]+$~i');
    if ($stun) $ice[] = ['urls' => $stun];
    $turn = $urls('GUARDIAN_TURN_URLS', '~^turns?:[^@/\s]+$~i');
    $secret = env('GUARDIAN_TURN_SECRET');
    if ($turn && $secret) {
        $username = (time() + 3600) . ':guardian';
        $ice[] = ['urls' => $turn, 'username' => $username, 'credential' => base64_encode(hash_hmac('sha1', $username, $secret, true))];
    }
    return $ice;
}

function guardianCallExpiry(array $call, int $now): ?string
{
    $state = $call['state'];
    if ($state === 'ringing' && $now >= strtotime($call['created_at']) + 40) {
        return 'missed';
    }
    if ($state === 'connecting' && $now >= strtotime($call['accepted_at'] ?? $call['created_at']) + 55) {
        return 'failed';
    }
    if ($state === 'connected' && $now >= strtotime($call['connected_at'] ?? $call['created_at']) + 1800) {
        return 'ended';
    }
    return null;
}

function guardianExpireCall(Database $db, array $call): array
{
    $expired = guardianCallExpiry($call, time());
    return $expired ? guardianFinishCall($db, $call, $expired) : $call;
}

function guardianCallHistory(Database $db, int $account, int $student): array
{
    $active = guardianActiveLinkSql();
    $rows = $db->fetchAll("SELECT c.mode,c.state,c.created_at,c.accepted_at,c.connected_at,c.finished_at
        FROM guardian_calls c JOIN guardian_portal_links l ON l.guardian_id=c.guardian_id AND l.account_id=c.account_id
        JOIN guardians g ON g.id=l.guardian_id JOIN guardian_portal_accounts a ON a.id=l.account_id
        JOIN students s ON s.id=g.student_id AND s.id=c.student_id
        WHERE c.account_id=? AND c.student_id=? AND $active
        ORDER BY c.created_at DESC,c.id DESC LIMIT 30", [$account, $student]);
    $now = time();
    foreach ($rows as &$row) {
        $row['state'] = guardianCallExpiry($row, $now) ?? $row['state'];
    }
    unset($row);
    return array_filter($rows, static fn($row) => in_array($row['state'], ['missed','declined','ended','failed'], true));
}

function guardianCallOutcome(array $entry): string
{
    return match ($entry['state']) {
        'missed' => 'Missed',
        'declined' => 'Declined',
        'failed' => 'Connection failed',
        default => $entry['connected_at'] ? 'Answered' : 'Canceled',
    };
}

/** Invoke while holding the call row lock. */
function guardianFinishCall(Database $db, array $call, string $state): array
{
    $db->update('guardian_calls', ['state' => $state, 'finished_at' => date('Y-m-d H:i:s')], 'id=?', [$call['id']]);
    $db->delete('guardian_call_signals', 'call_id=?', [$call['id']]);
    $name = $db->fetchColumn('SELECT full_name FROM guardians WHERE id=?', [$call['guardian_id']]);
    $db->insert('guardian_contact_attempts', [
        'student_id' => $call['student_id'], 'contact_type' => 'guardian', 'contact_id' => $call['guardian_id'],
        'contact_name' => $name ?: 'Guardian', 'channel' => 'call',
        'occasion' => $call['mode'] === 'video' ? 'Guardian Portal video call' : 'Guardian Portal voice call',
        'outcome' => $call['connected_at'] ? 'reached' : ($state === 'failed' ? 'failed' : 'no_answer'),
        'notes' => match ($state) {
            'declined' => 'Declined by guardian.',
            'missed' => 'No answer.',
            'failed' => 'The call could not connect.',
            default => $call['connected_at'] ? 'Call ended.' : 'Ended before connecting.',
        },
        'recorded_by' => $call['staff_id'], 'created_at' => date('Y-m-d H:i:s'),
    ]);
    $call['state'] = $state;
    return $call;
}
