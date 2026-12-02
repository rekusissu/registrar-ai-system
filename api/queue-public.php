<?php
// ============================================================
//  API/QUEUE-PUBLIC.PHP
//  Public (NO login) Queue endpoints for the kiosk + monitor.
//    POST ?action=join                    kiosk tap-in
//    GET  ?action=board                   full-lineup feed (monitor/kiosk/portal)
//    GET  ?action=my_ticket&number=N      standing lookup (portal-ready)
//
//  Join is evaluated strictly in this order:
//    0. lane is a real desk + the queue is open (office hours / cut-off)
//    0b. daily tap cap for that lane
//    1. card validation (exists, linked, active)
//    2. 2 s per-card anti-bounce (same cardUid rapid re-tap)
//    3. 5 min per-student cooldown (already has a ticket that is < 5 min old)
//    4. daily tap cap for that lane
//    5. join from the back (always) — new number appended, prior ticket stays
//       Steps 3 + 4 + 5 run inside a transaction with SELECT … FOR UPDATE
//       to prevent duplicate tickets from race conditions.
// ============================================================

header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization');

require_once __DIR__ . '/../shared/config.php';
require_once __DIR__ . '/../shared/database.php';
require_once __DIR__ . '/../shared/rfid_helpers.php';
require_once __DIR__ . '/../shared/queue_helpers.php';
require_once __DIR__ . '/../shared/kiosk_pin.php';

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

$db   = Database::getInstance();
$action = $_GET['action'] ?? $_POST['action'] ?? '';

function queueKioskReply(array $data, int $status = 200): never {
    http_response_code($status);
    echo json_encode($data);
    exit;
}

if (in_array($action, ['kiosk_assist_start', 'kiosk_assist_cancel'], true)) {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') queueKioskReply(['ok' => false], 405);
    require_once __DIR__ . '/../shared/csrf_guard.php';
    requireCsrf();
    $input = json_decode(file_get_contents('php://input', false, null, 0, 8192), true) ?: [];
    if (empty($_SESSION['queue_kiosk'])) {
        queueKioskReply(['ok' => false, 'message' => 'Kiosk Assist is unavailable.'], 403);
    }
    if ($action === 'kiosk_assist_cancel') {
        if (isset($_SESSION['kiosk_assist']['request']) && $_SESSION['kiosk_assist']['request'] === ($input['request'] ?? null)) {
            unset($_SESSION['kiosk_assist']);
        }
        queueKioskReply(['ok' => true]);
    }

    unset($_SESSION['kiosk_assist']);
    $uid = $input['uid'] ?? '';
    $service = $input['txn_type'] ?? '';
    $lane = $input['priority_group'] ?? '';
    if (!is_string($uid) || $uid === '' || strlen($uid) > 50
        || !in_array($service, ['service', 'claim'], true)
        || !in_array($lane, ['student', 'priority'], true)) {
        queueKioskReply(['ok' => false, 'message' => 'Start a new queue request.'], 422);
    }
    $now = time();
    $starts = array_values(array_filter($_SESSION['kiosk_assist_starts'] ?? [], static fn($at) => $at > $now - 60));
    if (count($starts) >= 8) queueKioskReply(['ok' => false, 'message' => 'Wait a minute before trying again.'], 429);
    $_SESSION['kiosk_assist_starts'] = [...$starts, $now];
    $card = lookupCardByUid($db, $uid);
    if (!$card || empty($card['student_id']) || $card['status'] !== 'active'
        || (!empty($card['expiry_date']) && $card['expiry_date'] < date('Y-m-d'))) {
        queueKioskReply(['ok' => false, 'message' => 'This student card could not be used. Please see the registrar.']);
    }
    $request = bin2hex(random_bytes(16));
    $_SESSION['kiosk_assist'] = ['request' => $request, 'uid' => $uid, 'student_id' => (int) $card['student_id'],
        'txn_type' => $service, 'priority_group' => $lane, 'expires' => $now + 60, 'attempts' => 0];
    queueKioskReply(['ok' => true, 'request' => $request]);
}

function padNumber(int $n): string {
    return str_pad((string)$n, 3, '0', STR_PAD_LEFT);
}

/**
 * The sentence a student reads at the kiosk when no number can be
 * issued. Three closed states, three different answers — a generic
 * "the queue is closed" at 7 AM (it is not, it has not opened) or at
 * 6 PM (it has been open all day) sends people to the counter to ask,
 * which is exactly the walk-up traffic a cut-off is meant to stop.
 *
 * None of these point at the registrar. The cut-off exists precisely so
 * that a closed queue sends nobody to the counter, and "please see the
 * registrar" is the one instruction that undoes that.
 */
function queueClosedMessage(array $closed): string {
    switch ($closed['reason'] ?? '') {
        case 'before_open':
            return 'The queue opens at ' . queueTimeLabel($closed['at']) . '. Please come back then.';
        case 'after_close':
            return 'The queue closed at ' . queueTimeLabel($closed['at']) . '. Please come back tomorrow.';
        case 'forced':
            return 'The queue was closed at ' . queueTimeLabel($closed['at']) . ' today. '
                 . 'Numbers already issued are still being served.';
        default:
            return 'The queue is closed right now.';
    }
}

// 08:00:00 -> "8:00 AM". The kiosk is read from a distance, so this is
// never a 24-hour clock. Accepts a time-of-day or a full datetime —
// a forced cut-off carries the latter, and only the time is wanted.
function queueTimeLabel(?string $t): string {
    if (empty($t)) {
        return '—';
    }
    $ts = strtotime(substr((string) $t, 0, 8));
    return $ts === false ? (string) $t : date('g:i A', $ts);
}

// queue_date / joined_at are written in PHP's Asia/Manila wall clock,
// but the MySQL session may run at +00:00, so CURDATE()/NOW() can be
// 8 h behind. Always bind the PHP-computed date for "today" comparisons.
$today = date('Y-m-d');

// ─── JOIN (kiosk tap) ─────────────────────────────────────────
if ($action === 'join') {
    // must be a POST
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        echo json_encode(['success' => false, 'message' => 'Invalid request method.']);
        exit;
    }
    require_once __DIR__ . '/../shared/csrf_guard.php';
    requireCsrf();
    if (empty($_SESSION['queue_kiosk'])) {
        queueKioskReply(['success' => false, 'message' => 'Reload the kiosk before tapping again.'], 403);
    }
    $input = json_decode(file_get_contents('php://input', false, null, 0, 8192), true) ?: [];
    $card = $input['card_uid'] ?? $input['uid'] ?? '';
    $cardUid = is_string($card) ? trim($card) : '';
    $txnType = $input['txn_type'] ?? 'service';
    $priorityGroup = $input['priority_group'] ?? 'student';
    $parentCheck = ($input['parent_id_check'] ?? false) === true;
    if ($parentCheck && $priorityGroup !== 'priority') {
        echo json_encode(['success' => false, 'code' => 'bad_lane', 'message' => 'Please select Parent / Guardian again.']);
        exit;
    }

    if ($cardUid === '' || strlen($cardUid) > 50) {
        echo json_encode(['success' => false, 'message' => 'Card UID is required.']);
        exit;
    }

    // ── 0. The lane has to be a real desk ───────────────────
    // Checked before the card so a bad lane is never reported as a
    // card problem, and so an un-migrated queue_tickets (no lane
    // columns yet) cannot be written to.
    if (!in_array($txnType, ['service', 'claim'], true)
        || !in_array($priorityGroup, ['student', 'priority'], true)
        || !queueIsValidLane($txnType, $priorityGroup)) {
        echo json_encode(['success' => false, 'code' => 'bad_lane', 'message' => 'That option is not available. Please tap again.']);
        exit;
    }

    // ── 0b. Is the queue even taking numbers? ──────────────
    // Ahead of the card check: a closed queue turns every tap into the
    // same answer, and the kiosk shows the reason rather than a card
    // error. The reason distinguishes "not yet", "done for the day",
    // and "a registrar cut the line off".
    $daySettings = queueDaySettings($db, $today);
    $closed = queueIsClosed($daySettings);
    if ($closed['closed']) {
        echo json_encode([
            'success' => false,
            'code'    => 'queue_closed',
            'reason'  => $closed['reason'],
            'at'      => $closed['at'],
            'message' => queueClosedMessage($closed),
        ]);
        exit;
    }

    try {
        // ── Lightweight throttle (~15 joins/min/IP) ─────────────
        $joinCount = (int) $db->fetchColumn(
            "SELECT COUNT(*) FROM rfid_scan_logs
             WHERE event_type = 'queue_join' AND ip_address = ?
               AND scanned_at > DATE_SUB(NOW(), INTERVAL 60 SECOND)",
            [$_SERVER['REMOTE_ADDR'] ?? '0.0.0.0']
        );
        if ($joinCount >= 15) {
            echo json_encode(['success' => false, 'message' => 'Too many join attempts. Please try again shortly.']);
            exit;
        }

        // ── 1. Card validation ────────────────────────────────
        // All validation failures (not found, unlinked, lost, expired,
        // inactive) return the same generic message to prevent card-UID
        // enumeration. The specific reason is logged server-side only.
        $card = lookupCardByUid($db, $cardUid);
        $deniedLogReason = null;
        if (!$card) {
            $deniedLogReason = 'not_found';
        } elseif ($card['student_id'] === null) {
            $deniedLogReason = 'unlinked';
        } elseif (($card['status'] ?? '') === 'lost') {
            $deniedLogReason = 'lost';
        } elseif (($card['status'] ?? '') === 'inactive') {
            $deniedLogReason = 'inactive';
        } elseif (!empty($card['expiry_date']) && $card['expiry_date'] < date('Y-m-d')) {
            $deniedLogReason = 'expired';
        } elseif (($card['status'] ?? '') === 'expired') {
            $deniedLogReason = 'expired';
        }
        if ($deniedLogReason) {
            $db->insert('rfid_scan_logs', [
                'card_uid'   => $cardUid,
                'student_id' => $card ? ($card['student_id'] ?? null) : null,
                'location'   => 'Registrar Kiosk',
                'event_type' => 'queue_join',
                'status'     => 'denied',
                'scanner_id' => 'kiosk',
                'ip_address' => $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0',
            ]);
            echo json_encode(['success' => false, 'code' => 'denied', 'message' => 'Unable to process this card. Please see the registrar.']);
            exit;
        }

        $studentId = (int) $card['student_id'];
        $assist = array_key_exists('assist_request', $input) || array_key_exists('assistant_uid', $input);
        $assistant = null;
        if ($assist) {
            $pending = $_SESSION['kiosk_assist'] ?? [];
            $assistantUid = $input['assistant_uid'] ?? null;
            $request = $input['assist_request'] ?? null;
            if ($parentCheck
                || !is_string($assistantUid) || trim($assistantUid) === '' || strlen($assistantUid) > 50
                || !is_string($request) || ($pending['request'] ?? null) !== $request
                || ($pending['uid'] ?? null) !== $cardUid || ($pending['student_id'] ?? null) !== $studentId
                || ($pending['txn_type'] ?? null) !== $txnType || ($pending['priority_group'] ?? null) !== $priorityGroup
                || ($pending['expires'] ?? 0) < time() || ($pending['attempts'] ?? 0) >= 5
                || $card['status'] !== 'active') {
                echo json_encode(['success' => false, 'code' => 'assist_expired', 'message' => 'Start a new manual ID check.']);
                exit;
            }
            $_SESSION['kiosk_assist']['attempts']++;
        } elseif (!$parentCheck) {
            $pinStatus = kioskPinResult($db, $studentId, $input['pin'] ?? null);
            if ($pinStatus !== 'ok') {
                $message = match ($pinStatus) {
                    'pin_missing' => 'Set a kiosk PIN in Student Portal → Profile, or request a manual ID check.',
                    'pin_locked' => 'Too many PIN attempts. Wait five minutes or request a manual ID check.',
                    'pin_invalid' => 'Incorrect PIN. Try again.',
                    default => 'Enter your six-digit kiosk PIN.',
                };
                queueKioskReply(['success' => false, 'code' => $pinStatus, 'message' => $message]);
            }
        }
        if (!$assist) session_write_close();
        $studentName = trim(($card['first_name'] ?? '') . ' ' . ($card['last_name'] ?? '')) ?: 'Student';
        $studentNumber = $card['student_number'] ?? null;
        $course = $card['course'] ?? null;

        // ── 2. 2 s per-card anti-bounce ────────────────────────
        $recentByCard = $db->fetchOne(
            "SELECT joined_at FROM queue_tickets
             WHERE queue_date = ? AND card_uid = ?
             ORDER BY joined_at DESC LIMIT 1",
            [$today, $cardUid]
        );
        if ($recentByCard && (time() - strtotime($recentByCard['joined_at']) < 2)) {
            echo json_encode(['success' => false, 'code' => 'throttle', 'message' => 'Please wait a moment before tapping again.']);
            exit;
        }

        // ── 3. One live ticket per student per day ───────────────
        // ── 4. Join from the back (always) ──────────────────────
        // The invariant that matters is the ticket's STATUS, not its age.
        // This used to be a 5-minute TIME check, which meant a student still
        // standing in line could tap again the moment the cooldown expired and
        // be issued a second number (observed: Roldan Tiu holding #3 and #6,
        // Cathy Tenco holding #4 and #5, simultaneously). A 'waiting' or
        // 'serving' ticket blocks a new one no matter how old it is; only a
        // finished ticket (completed / no-show / cancelled / removed) allows a
        // fresh number, and then a short cooldown still guards an instant
        // re-tap the moment someone is marked served.
        //
        // Steps 3 + 4 run in a transaction with SELECT … FOR UPDATE so two
        // concurrent taps cannot both pass the live-ticket check.
        $db->beginTransaction();
        try {
            if ($assist) {
                $assistant = $db->fetchOne('SELECT r.*, s.status AS student_status FROM rfid_cards r JOIN students s ON s.id=r.student_id
                    WHERE r.card_uid=? FOR UPDATE', [trim($assistantUid)]);
                if (!$assistant || !rfidAssistEligible($assistant) || (int) $assistant['student_id'] === $studentId
                    || (int) $assistant['student_id'] !== (int) ($assistant['assist_owner_id'] ?? 0)) {
                    $db->rollBack();
                    echo json_encode(['success' => false, 'code' => 'assist_denied',
                        'message' => 'That card cannot approve this ID check. Tap an authorized assistant card.']);
                    exit;
                }
                unset($_SESSION['kiosk_assist']);
                session_write_close();
            }
            $live = $db->fetchOne(
                "SELECT * FROM queue_tickets
                 WHERE queue_date = ? AND student_id = ? AND status IN ('waiting','serving')
                 ORDER BY joined_at DESC LIMIT 1 FOR UPDATE",
                [$today, $studentId]
            );
            if ($live) {
                $db->rollBack();
                $isServing = $live['status'] === 'serving';
                $position = 0;
                if (!$isServing) {
                    $position = (int) $db->fetchColumn(
                        "SELECT COUNT(*) FROM queue_tickets
                         WHERE queue_date = ? AND status = 'waiting' AND ticket_number <= ?",
                        [$today, (int) $live['ticket_number']]
                    );
                }
                echo json_encode([
                    'success' => false,
                    'code'    => $isServing ? 'now_serving' : 'already_queued',
                    'message' => $isServing
                        ? 'You are being served now — please proceed to the window.'
                        : 'You already have number ' . padNumber((int) $live['ticket_number'])
                          . ' — you are #' . $position . ' in line.',
                    'data'    => [
                        'ticket_id'      => (int) $live['id'],
                        'ticket_number'  => (int) $live['ticket_number'],
                        'display_number' => padNumber((int) $live['ticket_number']),
                        'student_name'   => $live['student_name'],
                        'status'         => $live['status'],
                        'counter'        => (int) $live['counter'],
                        'position'       => $position,
                        'waiting_ahead'  => max(0, $position - 1),
                    ],
                ]);
                exit;
            }

            // ── 3a. THE DAY'S CAPACITY ────────────────────────────────────
            // Checked BEFORE the per-student caps, because they answer
            // different questions and only one of them can close the door
            // for everybody. max_daily_taps is the office's throughput for
            // the day - how many people the counter can actually serve -
            // so when it is reached nobody is issued a number, whoever
            // they are. The per-student caps below still run, but they are
            // an abuse guard for one person and are irrelevant once the
            // office itself is full.
            //
            // Inside the transaction and under the same FOR UPDATE lock as
            // the live-ticket check, so two rapid taps cannot both read a
            // stale count and both pass - which is exactly what happens at
            // a busy kiosk.
            $issuedToday = queueNumbersIssuedToday($db, $today);
            if (queueDailyTapLimitReached($daySettings, $issuedToday)) {
                $db->rollBack();
                $limit = queueDailyTapLimit($daySettings);
                echo json_encode([
                    'success' => false,
                    'code'    => 'day_full',
                    'message' => 'All ' . $limit . ' numbers for today have been issued. '
                               . 'The queue is closed for new arrivals — please come back tomorrow.',
                    'data'    => ['issued' => $issuedToday, 'limit' => $limit],
                ]);
                exit;
            }

            // ── 3b. Per-student tap cap for this lane ────────────────
            // Inside the transaction and before the number is drawn, so
            // two rapid taps cannot both read a stale count and both pass.
            // Read inside the same FOR UPDATE block as the live-ticket
            // check so the count is taken under the row lock.
            $tapsUsed = queueTapsToday($db, $today, $studentId);
            if (queueTapLimitReached($daySettings, $tapsUsed, $priorityGroup)) {
                $db->rollBack();
                $limit = queueTapLimit($daySettings, $priorityGroup);
                echo json_encode([
                    'success' => false,
                    'code'    => 'tap_limit',
                    'message' => 'You have already taken ' . $tapsUsed . ' ' . ($priorityGroup === 'priority' ? 'priority' : 'student')
                               . ' ' . ($tapsUsed === 1 ? 'number' : 'numbers') . ' today (limit ' . $limit . '). '
                               . 'Please see the registrar if you still need help.',
                    'data'    => ['taps_used' => $tapsUsed, 'limit' => $limit],
                ]);
                exit;
            }

            // Short cooldown — only meaningful once a previous ticket has
            // actually finished, so this cannot block a legitimate re-queue.
            $finished = $db->fetchOne(
                "SELECT * FROM queue_tickets
                 WHERE queue_date = ? AND student_id = ?
                 ORDER BY joined_at DESC LIMIT 1 FOR UPDATE",
                [$today, $studentId]
            );
            if ($finished && (time() - strtotime($finished['joined_at']) < 30)) {
                $db->rollBack();
                echo json_encode([
                    'success' => false,
                    'code'    => 'cooldown',
                    'message' => 'You were just served — please wait a moment before taking a new number.',
                    'data'    => [
                        'ticket_id'      => (int) $finished['id'],
                        'display_number' => padNumber((int) $finished['ticket_number']),
                        'student_name'   => $studentName,
                    ],
                ]);
                exit;
            }

            [$reader, $location] = resolveReaderLocation($db, null);

            $nextNumber = (int) $db->fetchColumn(
                "SELECT COALESCE(MAX(ticket_number), 0) + 1 FROM queue_tickets WHERE queue_date = ? FOR UPDATE",
                [$today]
            );
            $now = date('Y-m-d H:i:s');
            $ticket = [
                'queue_date'     => $today,
                'ticket_number'  => $nextNumber,
                'student_id'     => $studentId,
                'student_name'   => $studentName,
                'student_number' => $studentNumber,
                'course'         => $course,
                'status'         => 'waiting',
                'counter'        => 0,
                'txn_type'       => $txnType,
                'priority_group' => $priorityGroup,
                'card_uid'       => $cardUid,
                'joined_at'      => $now,
            ];
            if ($parentCheck) $ticket['parent_id_check'] = 1;
            $ticketId = $db->insert('queue_tickets', $ticket);

            if ($assistant) {
                require_once __DIR__ . '/../shared/functions.php';
                writeAuditActivity($db, null, 'queue_manual_id_check', null, 'queue_tickets', $ticketId, null, [
                    'student_id' => $studentId,
                    'student_name' => $studentName,
                    'assistant_student_id' => (int) $assistant['student_id'],
                    'assistant_card_id' => (int) $assistant['id'],
                    'ticket_number' => $nextNumber,
                    'queue_date' => $today,
                    'method' => 'manual_id_check',
                ]);
            }

            $db->commit();
        } catch (Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }

        $db->insert('rfid_scan_logs', [
            'card_uid'   => $cardUid,
            'student_id' => $studentId,
            'location'   => $location,
            'event_type' => 'queue_join',
            'status'     => 'success',
            'scanner_id' => $reader ? (string) $reader['id'] : 'kiosk',
            'ip_address' => $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0',
        ]);

        // Position is within the student's own LANE, not the whole day.
        // Four windows now drain four independent lines; "you are #3"
        // has to mean #3 among the students waiting for the same desk,
        // or a priority student is told they are third behind someone
        // they will never be called behind.
        $position = (int) $db->fetchColumn(
            "SELECT COUNT(*) FROM queue_tickets
             WHERE queue_date = ? AND status = 'waiting'
               AND txn_type = ? AND priority_group = ?
               AND ticket_number <= ?",
            [$today, $txnType, $priorityGroup, $nextNumber]
        );

        $reQueued = !empty($finished); // had a finished ticket earlier today
        $window = queueWindowForLane($txnType, $priorityGroup);
        $laneLabel = queueWindowLane((int) $window)['label'];

        echo json_encode([
            'success' => true,
            'message' => 'Ticket ready — please wait for your number to be called.',
            'data'    => [
                'ticket_id'      => (int) $ticketId,
                'ticket_number'  => $nextNumber,
                'display_number' => padNumber($nextNumber),
                'student_name'   => $studentName,
                'position'       => $position,
                'waiting_ahead'  => max(0, $position - 1),
                're_queued'      => $reQueued,
                'txn_type'       => $txnType,
                'priority_group' => $priorityGroup,
                'window'         => $window,
                'lane_label'     => $laneLabel,
            ],
        ]);
    } catch (Throwable $e) {
        json_error($e, 'Unable to join the queue.');
    }
    exit;
}

// ─── BOARD (full-lineup public feed) ──────────────────────────
if ($action === 'board') {
    try {
        $payload = windowMapToPayload(buildWindowMap($db, $today));

        // Waiting tickets are grouped by lane, not returned as one list.
        // The board's job is to answer "where do I stand" — with four
        // desks that is a different question per lane, so the client is
        // handed one ranked list per lane and does not re-sort.
        $waitingRows = $db->fetchAll(
            "SELECT id, ticket_number, student_name, txn_type, priority_group
             FROM queue_tickets
             WHERE queue_date = ? AND status = 'waiting'
             ORDER BY ticket_number ASC",
            [$today]
        );
        $lanes = [];
        foreach (queueWindows() as $w => $lane) {
            $lanes[$w] = [];
        }
        foreach ($waitingRows as $w) {
            $wNum = queueWindowForLane($w['txn_type'] ?? 'service', $w['priority_group'] ?? 'student');
            if ($wNum === null) {
                continue; // a lane with no desk; nothing to rank it under
            }
            $lanes[$wNum][] = [
                'ticket_id'     => (int) $w['id'],
                'number'        => padNumber((int) $w['ticket_number']),
                'ticket_number' => (int) $w['ticket_number'],
                'name'          => $w['student_name'],
            ];
        }
        foreach ($lanes as $wNum => $rows) {
            foreach ($rows as $i => $r) {
                $lanes[$wNum][$i]['position'] = $i + 1;
                $lanes[$wNum][$i]['next_up']  = ($i === 0);
            }
        }

        // A flat view of the whole day, oldest first. The kiosk still has
        // a "Full Queue" tab, and one ordered list is what that tab means.
        $waiting = [];
        foreach ($waitingRows as $i => $w) {
            $waiting[] = [
                'ticket_id'     => (int) $w['id'],
                'position'      => $i + 1,
                'number'        => padNumber((int) $w['ticket_number']),
                'ticket_number' => (int) $w['ticket_number'],
                'name'          => $w['student_name'],
                'next_up'       => false,
                'txn_type'      => $w['txn_type'] ?? 'service',
                'priority_group'=> $w['priority_group'] ?? 'student',
                'window'        => queueWindowForLane($w['txn_type'] ?? 'service', $w['priority_group'] ?? 'student'),
            ];
        }

        $recent = $db->fetchAll(
            "SELECT ticket_number, student_name, status, counter, served_at FROM queue_tickets
             WHERE queue_date = ? AND status IN ('completed','no-show','removed','cancelled')
             ORDER BY COALESCE(served_at, joined_at) DESC, id DESC
             LIMIT 5",
            [$today]
        );
        $recentMapped = array_map(static function ($r) {
            return [
                'number' => padNumber((int) $r['ticket_number']),
                'name'   => $r['student_name'],
                'status' => $r['status'],
                'window' => (int) ($r['counter'] ?? 0),
                'served_at' => $r['served_at'] ?? null,
            ];
        }, $recent);

        $lastNumber = (int) $db->fetchColumn(
            "SELECT COALESCE(MAX(ticket_number), 0) FROM queue_tickets WHERE queue_date = ?",
            [$today]
        );
        $waitingCount = count($waiting);
        $daySettings = queueDaySettings($db, $today);
        $closed = queueIsClosed($daySettings);

        echo json_encode([
            'success' => true,
            'data'    => [
                'windows'         => $payload['windows'],
                'serving'         => $payload['serving'],
                'waiting'         => $waiting,
                'lanes'           => $lanes,
                'queue_closed'    => (bool) $closed['closed'],
                'closed_reason'   => $closed['reason'],
                'closed_at'       => $closed['at'],
                'opens_time'      => $daySettings['opens_time'],
                'closes_time'     => $daySettings['closes_time'],
                'recently_served' => $recentMapped,
                'waiting_count'   => $waitingCount,
                'last_number'     => $lastNumber,
            ],
        ]);
    } catch (Throwable $e) {
        json_error($e, 'Unable to load the queue.');
    }
    exit;
}

// ─── MY TICKET (standing lookup, portal-ready) ────────────────
if ($action === 'my_ticket') {
    $number = (int) ($_GET['number'] ?? 0);
    if ($number <= 0) {
        echo json_encode(['success' => false, 'message' => 'A valid number is required.']);
        exit;
    }
    try {
        $ticket = $db->fetchOne(
            "SELECT * FROM queue_tickets WHERE queue_date = ? AND ticket_number = ?",
            [$today, $number]
        );
        if (!$ticket) {
            echo json_encode(['success' => false, 'message' => 'Number not found for today.', 'code' => 'not_found']);
            exit;
        }

        $ordering = ['waiting' => 0, 'serving' => 1, 'completed' => 2, 'no-show' => 3, 'cancelled' => 4, 'removed' => 5];
        // "Now serving" for THIS student, not the globally newest serving
        // ticket. With multiple windows open, ordering by id DESC returned
        // whatever was called last at any desk, so a student checked in at
        // Window 1 could be told they were being seen at Window 3. A waiting
        // student has no window yet, so this is null until they are called.
        $serving = $db->fetchOne(
            "SELECT ticket_number, student_name, counter FROM queue_tickets
             WHERE queue_date = ? AND status = 'serving' AND counter = ?",
            [$today, normalizeWindow($ticket['counter'] ?? 0)]
        );
        // The student is only "at a window" when their own ticket is the one
        // being served there.
        $atMyWindow = $serving && (int) $serving['ticket_number'] === (int) $ticket['ticket_number'];

        $position = 0;
        $waitingAhead = 0;
        $nextUp = false;
        if ($ticket['status'] === 'waiting') {
            // Ranked within the ticket's own lane, matching what the kiosk
            // told them at join time. Ranking across all four lines made
            // "you are #3" mean something different at the kiosk than in
            // the portal.
            $position = (int) $db->fetchColumn(
                "SELECT COUNT(*) FROM queue_tickets
                 WHERE queue_date = ? AND status = 'waiting'
                   AND txn_type = ? AND priority_group = ?
                   AND ticket_number <= ?",
                [$today, $ticket['txn_type'] ?? 'service', $ticket['priority_group'] ?? 'student', (int) $ticket['ticket_number']]
            );
            $waitingAhead = max(0, $position - 1);
            $nextUp = $position === 1;
        }

        $lineup = array_map(static function ($w) {
            return ['number' => padNumber((int) $w['ticket_number']), 'name' => $w['student_name']];
        }, $db->fetchAll(
            "SELECT ticket_number, student_name FROM queue_tickets
             WHERE queue_date = ? AND status = 'waiting'
             ORDER BY ticket_number ASC",
            [$today]
        ));

        echo json_encode([
            'success' => true,
            'data'    => [
                'ticket_id'       => (int) $ticket['id'],
                'ticket_number'   => (int) $ticket['ticket_number'],
                'display_number'  => padNumber((int) $ticket['ticket_number']),
                'student_name'    => $ticket['student_name'],
                'status'          => $ticket['status'],
                'status_order'    => $ordering[$ticket['status']] ?? 5,
                'position'        => $position,
                'waiting_ahead'   => $waitingAhead,
                'next_up'         => $nextUp,
                'serving_ticket'  => $atMyWindow
                    ? ['number' => padNumber((int) $serving['ticket_number']), 'name' => $serving['student_name'], 'counter' => (int) $serving['counter']]
                    : null,
                'joined_at'       => $ticket['joined_at'],
                'called_at'       => $ticket['called_at'],
                'served_at'       => $ticket['served_at'],
                'txn_type'        => $ticket['txn_type'] ?? 'service',
                'priority_group'  => $ticket['priority_group'] ?? 'student',
                'lineup'          => $lineup,
            ],
        ]);
    } catch (Throwable $e) {
        json_error($e, 'Unable to look up the number.');
    }
    exit;
}

echo json_encode(['success' => false, 'message' => 'Invalid request.']);