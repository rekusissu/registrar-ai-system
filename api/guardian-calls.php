<?php
require_once __DIR__ . '/../shared/security_headers.php';
require_once __DIR__ . '/../shared/guardian_portal.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
$side = ($_GET['side'] ?? '') === 'staff' ? 'staff' : 'guardian';
if ($side === 'staff') {
    require_once __DIR__ . '/../shared/registrar_access.php';
    if (!isLoggedIn() || !in_array(getCurrentUserRole(), ['super_admin', 'registrar_admin', 'staff'], true)) {
        guardianError('Registrar access is required.', 403);
    }
    $actor = (int) getCurrentUserId();
} else {
    guardianStartSession();
    if (!guardianPortalReady()) guardianError('Guardian Portal storage is unavailable.', 503);
    $actor = guardianAccountId();
    if (!$actor) guardianError('Sign in to Guardian Portal.', 401);
}
require_once __DIR__ . '/../shared/csrf_guard.php';
require_once __DIR__ . '/../shared/functions.php';

$method = $_SERVER['REQUEST_METHOD'];
if (!in_array($method, ['GET', 'POST'], true)) guardianError('Method unavailable.', 405);
if ($method === 'POST') requireCsrf();
if (!guardianPortalReady()) guardianError('Guardian Portal storage is unavailable.', 503);
if ($method === 'POST' && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 26000) guardianError('Request too large.', 413);
$input = $method === 'POST' ? json_decode(file_get_contents('php://input', false, null, 0, 26001), true) : $_GET;
if (!is_array($input)) guardianError('Invalid request.', 400);
$action = guardianText($input, 'action') ?: 'poll';
if (($method === 'GET') !== in_array($action, ['poll','contacts'], true)) guardianError('Method unavailable.', 405);
session_write_close();

$db = Database::getInstance();
$active = guardianActiveLinkSql();
$id = guardianText($input, 'call');
$transaction = $db->getConnection();
try {
    if ($action === 'contacts') {
        if ($side !== 'staff') guardianError('Only the registrar can view call contacts.', 403);
        $student = guardianPositiveId($input['student'] ?? null);
        registrarRequireStudent($student);
        $contacts = $db->fetchAll("SELECT g.id,g.full_name,g.relationship,g.is_primary
            FROM guardian_portal_links l JOIN guardians g ON g.id=l.guardian_id
            JOIN guardian_portal_accounts a ON a.id=l.account_id JOIN students s ON s.id=g.student_id
            WHERE s.id=? AND a.password_hash IS NOT NULL AND $active ORDER BY g.is_primary DESC,g.id", [$student]);
        guardianReply(['success' => true, 'contacts' => $contacts]);
    }
    if ($side === 'guardian' && $action === 'device') {
        $token = guardianText($input, 'token');
        if (!preg_match('/^[A-Za-z0-9_:\-]{20,255}$/D', $token)) guardianError('Invalid device token.', 422);
        if (!guardianStudents($db, $actor)) guardianError('No active guardian access.', 403);
        $hash = guardianSessionHash();
        $transaction->beginTransaction();
        $db->delete('guardian_portal_devices', 'session_hash=? AND token<>?', [$hash, $token]);
        $db->query('INSERT INTO guardian_portal_devices(token,account_id,session_hash) VALUES(?,?,?)
            ON DUPLICATE KEY UPDATE account_id=?,session_hash=?,updated_at=NOW()', [$token, $actor, $hash, $actor, $hash]);
        $transaction->commit();
        guardianReply(['success' => true]);
    }
    if ($action === 'start') {
        if ($side !== 'staff') guardianError('Only the registrar can start a call.', 403);
        $guardian = guardianPositiveId($input['guardian'] ?? null);
        $student = guardianPositiveId($input['student'] ?? null);
        $mode = guardianText($input, 'mode');
        if (!in_array($mode, ['voice', 'video'], true)) guardianError('Choose voice or video.', 422);
        registrarRequireStudent($student);
        $transaction->beginTransaction();
        $db->fetchColumn('SELECT id FROM users WHERE id=? FOR UPDATE', [$actor]);
        $recipient = $db->fetchOne("SELECT a.id, g.full_name FROM guardian_portal_links l
            JOIN guardian_portal_accounts a ON a.id=l.account_id JOIN guardians g ON g.id=l.guardian_id
            JOIN students s ON s.id=g.student_id WHERE g.id=? AND s.id=? AND a.password_hash IS NOT NULL AND $active FOR UPDATE", [$guardian, $student]);
        if (!$recipient) {
            $transaction->rollBack();
            guardianError('The guardian must activate their portal account before receiving calls.', 409);
        }
        $busy = $db->fetchAll("SELECT * FROM guardian_calls WHERE (account_id=? OR staff_id=?)
            AND state IN ('ringing','connecting','connected') ORDER BY id FOR UPDATE", [$recipient['id'], $actor]);
        foreach ($busy as $existing) {
            $existing = guardianExpireCall($db, $existing);
            if (in_array($existing['state'], ['ringing','connecting','connected'], true)) {
                $transaction->commit();
                guardianError('There is already an active call.', 409);
            }
        }
        $id = bin2hex(random_bytes(16));
        $db->insert('guardian_calls', [
            'id' => $id, 'student_id' => $student, 'guardian_id' => $guardian, 'staff_id' => $actor,
            'account_id' => $recipient['id'], 'mode' => $mode, 'state' => 'ringing', 'created_at' => date('Y-m-d H:i:s'),
        ]);
        $transaction->commit();
        require_once __DIR__ . '/../shared/guardian_push.php';
        try { guardianPushCall($db, (int) $recipient['id'], $id, $mode); } catch (Throwable $error) {
            error_log('Guardian call push could not be delivered.');
        }
        guardianReply(['success' => true, 'call' => ['id' => $id, 'mode' => $mode, 'state' => 'ringing'], 'iceServers' => guardianIceConfig()]);
    }
    if ($id === '' && $side === 'guardian' && $action === 'poll') {
        $id = (string) $db->fetchColumn("SELECT c.id FROM guardian_calls c JOIN guardian_portal_links l
            ON l.guardian_id=c.guardian_id AND l.account_id=c.account_id JOIN guardians g ON g.id=l.guardian_id
            JOIN guardian_portal_accounts a ON a.id=l.account_id JOIN students s ON s.id=g.student_id
            WHERE c.account_id=? AND c.student_id=s.id AND $active
            AND c.state IN ('ringing','connecting','connected') ORDER BY c.created_at DESC,c.id DESC LIMIT 1", [$actor]);
        if ($id === '') guardianReply(['success' => true, 'call' => null]);
    }
    if (!preg_match('/^[a-f0-9]{32}$/D', $id)) guardianError('Call unavailable.', 404);
    $column = $side === 'staff' ? 'staff_id' : 'account_id';
    $transaction->beginTransaction();
    $call = $db->fetchOne("SELECT c.* FROM guardian_calls c WHERE c.id=? AND c.$column=? FOR UPDATE", [$id, $actor]);
    $linked = $call && $db->fetchColumn("SELECT 1 FROM guardian_portal_links l JOIN guardians g ON g.id=l.guardian_id
        JOIN guardian_portal_accounts a ON a.id=l.account_id JOIN students s ON s.id=g.student_id
        WHERE l.guardian_id=? AND a.id=? AND s.id=? AND $active", [$call['guardian_id'], $call['account_id'], $call['student_id']]);
    if (!$call || !$linked || ($side === 'staff' && !registrarCanReadStudent((int) $call['student_id']))) {
        $transaction->rollBack();
        guardianError('Call unavailable.', 404);
    }
    $call = guardianExpireCall($db, $call);
    $state = $call['state'];
    if ($action === 'poll') {
        $after = max(0, guardianPositiveId($input['after'] ?? null));
        $signals = $db->fetchAll('SELECT id,kind,payload FROM guardian_call_signals WHERE call_id=? AND sender<>? AND id>? ORDER BY id LIMIT 150', [$id, $side, $after]);
        $transaction->commit();
        guardianReply(['success' => true, 'call' => ['id' => $id, 'state' => $state, 'mode' => $call['mode']], 'signals' => $signals,
            'iceServers' => $side === 'guardian' && $after === 0 && $state === 'ringing' && $id !== guardianText($input, 'call') ? guardianIceConfig() : []]);
    }
    $change = match (true) {
        $action === 'accept' && $side === 'guardian' && $state === 'ringing' => ['state' => 'connecting', 'accepted_at' => date('Y-m-d H:i:s')],
        $action === 'connected' && $state === 'connecting' => ['state' => 'connected', 'connected_at' => date('Y-m-d H:i:s')],
        default => [],
    };
    if ($change) {
        $db->update('guardian_calls', $change, 'id=?', [$id]);
        $state = $change['state'];
    } elseif ($action === 'decline' && $side === 'guardian' && $state === 'ringing') {
        $state = guardianFinishCall($db, $call, 'declined')['state'];
    } elseif (in_array($action, ['end','failed'], true) && in_array($state, ['ringing','connecting','connected'], true)) {
        $state = guardianFinishCall($db, $call, $action === 'failed' ? 'failed' : 'ended')['state'];
    } elseif ($action === 'signal' && in_array($state, ['connecting','connected'], true)) {
        $kind = guardianText($input, 'kind');
        $payload = $input['payload'] ?? null;
        if (!is_array($payload) || !in_array($kind, ['ice', $side === 'staff' ? 'offer' : 'answer'], true)
            || ($kind === 'ice' ? !is_string($payload['candidate'] ?? null) : (($payload['type'] ?? null) !== $kind || !is_string($payload['sdp'] ?? null)))) {
            $transaction->commit();
            guardianError('Invalid call signal.', 422);
        }
        $stored = json_encode($payload, JSON_INVALID_UTF8_SUBSTITUTE);
        if (strlen($stored) > 22000 || (int) $db->fetchColumn('SELECT COUNT(*) FROM guardian_call_signals WHERE call_id=? AND sender=?', [$id, $side]) >= 150) {
            $transaction->commit();
            guardianError('Call signaling limit reached.', 429);
        }
        $db->insert('guardian_call_signals', ['call_id' => $id, 'sender' => $side, 'kind' => $kind, 'payload' => $stored]);
    } elseif (!($action === 'connected' && $state === 'connected')) {
        $transaction->commit();
        guardianError('The call is no longer in that state.', 409);
    }
    $transaction->commit();
    guardianReply(['success' => true, 'state' => $state]);
} catch (Throwable $error) {
    if ($transaction->inTransaction()) $transaction->rollBack();
    error_log('Guardian call API failed: ' . get_class($error));
    guardianError('The call service is temporarily unavailable.', 503);
}
