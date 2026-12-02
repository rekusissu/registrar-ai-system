<?php
// ============================================================
//  API/RFID.PHP
//  RFID card management + inventory API
// ============================================================

header('Content-Type: application/json');

require_once __DIR__ . '/../shared/config.php';
corsSameOrigin();
require_once __DIR__ . '/../shared/database.php';
require_once __DIR__ . '/../shared/stored_file.php';
require_once __DIR__ . '/../shared/ai_client.php';
require_once __DIR__ . '/../shared/session_config.php';
require_once __DIR__ . '/../shared/csrf_guard.php';

if (!isLoggedIn()) {
    echo json_encode(['success' => false, 'message' => 'Unauthorized.']);
    exit;
}
if (!in_array(getCurrentUserRole(), ['super_admin','registrar_admin','staff'], true)) {
    echo json_encode(['success' => false, 'message' => 'Forbidden.']);
    exit;
}

$method = $_SERVER['REQUEST_METHOD'];
$id = isset($_GET['id']) ? intval($_GET['id']) : null;
$action = $_GET['action'] ?? '';

try {
    $db = Database::getInstance();
    if ($method === 'POST' && $action === 'kiosk-assist') {
        requireCsrf();
        if (!in_array(getCurrentUserRole(), ['super_admin', 'registrar_admin'], true)) {
            http_response_code(403);
            echo json_encode(['success' => false, 'message' => 'Administrator access is required.']);
            exit;
        }
        require_once __DIR__ . '/../shared/functions.php';
        require_once __DIR__ . '/../shared/rfid_helpers.php';
        $input = json_decode(file_get_contents('php://input'), true);
        $enabled = $input['enabled'] ?? null;
        if (!$id || !is_bool($enabled)) {
            http_response_code(422);
            echo json_encode(['success' => false, 'message' => 'Choose a card and an Assist action.']);
            exit;
        }
        $db->beginTransaction();
        try {
            $card = $db->fetchOne('SELECT r.*, s.status AS student_status FROM rfid_cards r
                LEFT JOIN students s ON s.id=r.student_id WHERE r.id=? FOR UPDATE', [$id]);
            if (!$card || !array_key_exists('assist_owner_id', $card) || ($enabled && !rfidAssistEligible($card))) {
                $db->rollBack();
                http_response_code(409);
                echo json_encode(['success' => false, 'message' => 'Assist is available for active RFID cards assigned to active or enrolled students.']);
                exit;
            }
            $previous = $card['assist_owner_id'] === null ? null : (int) $card['assist_owner_id'];
            $owner = $enabled ? (int) $card['student_id'] : null;
            if ($previous !== $owner) {
                $db->update('rfid_cards', ['assist_owner_id' => $owner], 'id = ?', [$id]);
                writeAuditActivity($db, $_SESSION['user_id'], $enabled ? 'rfid_assist_grant' : 'rfid_assist_revoke',
                    null, 'rfid_cards', $id, ['assistant_student_id' => $previous], ['assistant_student_id' => $owner]);
            }
            $db->commit();
        } catch (Throwable $e) {
            $db->rollBack();
            throw $e;
        }
        echo json_encode(['success' => true, 'message' => $enabled ? 'Kiosk Assist granted.' : 'Kiosk Assist revoked.']);
        exit;
    }

    if ($method === 'POST' && ($action === 'quick-assign' || $action === '')) {
        requireCsrf();
        require_once __DIR__ . '/../shared/rfid_assignment.php';
        $input = json_decode(file_get_contents('php://input'), true);
        if (!is_array($input)) { http_response_code(422); echo json_encode(['success'=>false,'message'=>'Invalid request.']); exit; }
        try {
            $assigned = assignRfidCredential($db, $input, $action === 'quick-assign');
            echo json_encode(['success'=>true,'message'=>'RFID card assigned. Student ID card and verification QR code are ready.','data'=>$assigned]);
        } catch (InvalidArgumentException $e) {
            http_response_code(422); echo json_encode(['success'=>false,'message'=>$e->getMessage()]);
        } catch (RuntimeException $e) {
            if ($e->getCode() !== 409) throw $e;
            http_response_code(409); echo json_encode(['success'=>false,'message'=>$e->getMessage()]);
        }
        exit;
    }


    // CHECK UID EXISTS
    if ($method === 'GET' && isset($_GET['check_uid'])) {
        $uid = trim($_GET['check_uid']);
        $card = $db->fetchOne(
            "SELECT rf.id, rf.status, CONCAT(s.first_name, ' ', s.last_name) AS student FROM rfid_cards rf LEFT JOIN students s ON rf.student_id = s.id WHERE rf.card_uid = ?",
            [$uid]
        );
        echo json_encode(['exists' => !!$card, 'student' => $card ? $card['student'] : null, 'status' => $card ? $card['status'] : null]);
        exit;
    }

    // GET AVAILABLE CARDS
    if ($method === 'GET' && $action === 'available') {
        $cards = $db->fetchAll(
            "SELECT id, card_uid, registered_at FROM rfid_cards WHERE status = 'available' AND student_id IS NULL ORDER BY card_uid ASC LIMIT 500"
        );
        echo json_encode(['success' => true, 'data' => $cards]);
        exit;
    }

    // Preview and final registration use the same classification rules.
    if ($method === 'POST' && in_array($action, ['preview-register','register'], true)) {
        requireCsrf();
        require_once __DIR__ . '/../shared/rfid_batch.php';
        try {
            $input=json_decode(file_get_contents('php://input'),true);
            if(!is_array($input))throw new InvalidArgumentException('Invalid batch request.');
            $uids=rfidBatchInput($input);
            if(!is_string($input['notes']??'') || mb_strlen($input['notes']??'')>1000)throw new InvalidArgumentException('Batch notes must be 1,000 characters or fewer.');
            $data=$action==='preview-register'?rfidBatchPreview($db,$uids):rfidBatchRegister($db,$uids,trim($input['notes']??''));
            echo json_encode(['success'=>true]+$data,JSON_INVALID_UTF8_SUBSTITUTE);
        } catch(InvalidArgumentException $e) {
            http_response_code(422);echo json_encode(['success'=>false,'message'=>$e->getMessage()]);
        }
        exit;
    }

    // DISTRIBUTION ASSISTANT: PREVIEW
    if ($method === 'GET' && $action === 'distribution-preview') {
        $available = $db->fetchAll("SELECT id, card_uid, registered_at FROM rfid_cards WHERE status = 'available' AND student_id IS NULL ORDER BY registered_at ASC, card_uid ASC LIMIT 1000");
        // Which students to offer a card to, and in what order.
        //
        // This named 'archived' (which the column could not store, so the guard
        // never excluded anything) and ordered by probation / at-risk / loa,
        // which no longer exist. The CASE therefore ranked every real student
        // as 6 and fell through to name order, and the status filter it applied
        // to rfid_cards.status mixed student statuses into a card-status list.
        //
        // Now: only students who could actually attend get a card, ordered
        // active first then enrolled, and the card-status filter is the card's
        // own vocabulary.
        $studentsWithoutCards = $db->fetchAll("SELECT s.id, s.student_number, s.first_name, s.middle_name, s.last_name, s.course, s.year_level, s.status FROM students s WHERE COALESCE(s.status, 'enrolled') IN ('active','enrolled') AND NOT EXISTS (SELECT 1 FROM rfid_cards r WHERE r.student_id = s.id AND r.status IN ('active','enrolled')) ORDER BY CASE COALESCE(s.status, 'enrolled') WHEN 'active' THEN 1 WHEN 'enrolled' THEN 2 ELSE 3 END, s.last_name, s.first_name, s.id LIMIT 1000");
        // Active students get first pick; enrolled follow. A graduate, an alum
        // and a withdrawal are not offered a card at all - they are not on
        // campus, and the filter above now excludes them for real.
        $priority = ['active' => 1, 'enrolled' => 2];
        usort($studentsWithoutCards, static function (array $a, array $b) use ($priority): int { return ($priority[$a['status'] ?? 'enrolled'] ?? 3) <=> ($priority[$b['status'] ?? 'enrolled'] ?? 3) ?: strcasecmp((string)$a['last_name'], (string)$b['last_name']) ?: (int)$a['id'] <=> (int)$b['id']; });
        $assignments = [];
        foreach (array_slice($studentsWithoutCards, 0, count($available)) as $index => $student) {
            $card = $available[$index];
            $fullName = trim(($student['first_name'] ?? '') . ' ' . ($student['last_name'] ?? ''));
            $assignments[] = ['card_id' => (int)$card['id'], 'card_uid' => (string)$card['card_uid'], 'student_id' => (int)$student['id'], 'student_name' => $fullName, 'student_number' => (string)($student['student_number'] ?? ''), 'course' => (string)($student['course'] ?? ''), 'year_level' => $student['year_level'], 'status' => (string)($student['status'] ?? 'active'), 'eligible' => $fullName !== '', 'reason' => $fullName === '' ? 'Needs review: student has no usable name.' : 'Eligible student with no active RFID card.'];
        }
        $skipped = array_values(array_filter($assignments, static fn(array $row): bool => !$row['eligible']));
        $assignments = array_values(array_filter($assignments, static fn(array $row): bool => $row['eligible']));
        $aiSummary = aiGenerate('You are a registrar RFID distribution reviewer. Summarize the proposed plan in two concise sentences. Do not invent students or cards, do not make changes, and remind the registrar to review every proposed pair.', json_encode(['available_cards' => count($available), 'eligible_students' => count($studentsWithoutCards), 'proposed' => count($assignments), 'needs_review' => count($skipped)]), ['max_tokens' => 180, 'temperature' => 0.1]);
        $fallbackSummary = sprintf('%d available card(s) can be reviewed for %d student(s) without an active card.', count($available), count($studentsWithoutCards));
        echo json_encode(['success' => true, 'data' => ['summary' => $fallbackSummary, 'ai_summary' => $aiSummary !== '' ? $aiSummary : $fallbackSummary, 'available_cards' => count($available), 'eligible_students' => count($studentsWithoutCards), 'proposed' => count($assignments), 'needs_review' => count($skipped), 'unpaired_cards' => max(0, count($available) - count($assignments)), 'assignments' => $assignments, 'skipped' => $skipped]]);
        exit;
    }

    // DISTRIBUTION ASSISTANT: APPLY CONFIRMED PAIRS
    if ($method === 'POST' && $action === 'distribution-apply') {
        $input = json_decode(file_get_contents('php://input'), true) ?: [];
        $pairs = $input['assignments'] ?? [];
        $issuedDate = trim((string)($input['issued_date'] ?? date('Y-m-d')));
        $expiryDate = trim((string)($input['expiry_date'] ?? date('Y-m-d', strtotime('+1 year'))));
        $notes = trim((string)($input['notes'] ?? 'Bulk RFID distribution'));
        if (!is_array($pairs) || empty($pairs) || count($pairs) > 1000) {
            echo json_encode(['success' => false, 'message' => 'Select at least one valid assignment (maximum 1000).']);
            exit;
        }
        require_once __DIR__ . '/../shared/qr_generator.php';
        $conn = $db->getConnection();
        $conn->beginTransaction();
        $applied = [];
        try {
            foreach ($pairs as $pair) {
                $cardId = (int)($pair['card_id'] ?? 0);
                $studentId = (int)($pair['student_id'] ?? 0);
                $expectedCardUid = trim((string)($pair['expected_card_uid'] ?? ''));
                $expectedStudentNumber = trim((string)($pair['expected_student_number'] ?? ''));
                if (!$cardId || !$studentId) throw new RuntimeException('Each assignment needs a card and student.');
                $card = $db->fetchOne("SELECT id, card_uid, status, student_id FROM rfid_cards WHERE id = ? FOR UPDATE", [$cardId]);
                $student = $db->fetchOne("SELECT id, student_number, status FROM students WHERE id = ? FOR UPDATE", [$studentId]);
                if ($expectedCardUid !== '' && (!$card || $card['card_uid'] !== $expectedCardUid)) throw new RuntimeException('One selected card changed after the preview.');
                if ($expectedStudentNumber !== '' && (!$student || (string)($student['student_number'] ?? '') !== $expectedStudentNumber)) throw new RuntimeException('One selected student changed after the preview.');
                if (!$card || $card['status'] !== 'available' || $card['student_id'] !== null) throw new RuntimeException('One selected card is no longer available.');
                // Eligibility, and the "already has a card" check.
                //
                // The eligibility guard compared the student to 'archived', a
                // value students.status could not hold, so it never excluded
                // anyone. The duplicate-card check then listed probation, at-risk
                // and loa inside a query against rfid_cards.status - a different
                // enum entirely - so it was checking a card status for names that
                // belong to a student's record. Both are now stated in terms of
                // the statuses that actually exist, and the card check uses the
                // card's own vocabulary.
                if (!$student || !in_array($student['status'] ?? '', ['active', 'enrolled'], true)) throw new RuntimeException('One selected student is no longer eligible.');
                $existing = $db->fetchOne("SELECT id FROM rfid_cards WHERE student_id = ? AND status IN ('active','enrolled') LIMIT 1", [$studentId]);
                if ($existing) throw new RuntimeException('One selected student already has an active RFID card.');
                $db->update('rfid_cards', ['student_id' => $studentId, 'status' => 'active', 'issued_date' => $issuedDate, 'expiry_date' => $expiryDate, 'assigned_at' => date('Y-m-d H:i:s'), 'notes' => $notes], 'id = ?', [$cardId]);
                $qrPath = generateStudentQrFile($studentId);
                $existingSid = $db->fetchOne("SELECT id, id_number, qr_code_path FROM student_ids WHERE student_id = ? AND id_type = 'school_id' AND status = 'active'", [$studentId]);
                if ($existingSid) {
                    $sidUpdates = [];
                    if (empty($existingSid['qr_code_path']) && $qrPath) $sidUpdates['qr_code_path'] = $qrPath;
                    if ($sidUpdates) $db->update('student_ids', $sidUpdates, 'id = ?', [$existingSid['id']]);
                } else {
                    $sidData = ['student_id' => $studentId, 'id_type' => 'school_id', 'id_number' => '', 'issue_date' => $issuedDate, 'expiry_date' => $expiryDate, 'status' => 'active', 'rfid_card_id' => $cardId];
                    if ($qrPath) $sidData['qr_code_path'] = $qrPath;
                    $db->insert('student_ids', $sidData);
                }
                $db->insert('audit_logs', ['user_id' => (int)($_SESSION['user_id'] ?? 0), 'action' => 'rfid_bulk_assignment', 'table_name' => 'rfid_cards', 'record_id' => $cardId, 'old_values' => json_encode(['status' => 'available', 'student_id' => null]), 'new_values' => json_encode(['status' => 'active', 'student_id' => $studentId, 'card_uid' => $card['card_uid']]), 'created_at' => date('Y-m-d H:i:s')]);
                $applied[] = ['card_id' => $cardId, 'card_uid' => $card['card_uid'], 'student_id' => $studentId];
            }
            $conn->commit();
        } catch (Throwable $e) {
            if ($conn->inTransaction()) $conn->rollBack();
            echo json_encode(['success' => false, 'message' => $e->getMessage()]);
            exit;
        }
        echo json_encode(['success' => true, 'message' => count($applied) . ' RFID card(s) assigned successfully.', 'data' => ['applied' => $applied]]);
        exit;
    }


    // ARCHIVE CARD
    if ($method === 'POST' && $action === 'archive') {
        $input = json_decode(file_get_contents('php://input'), true);
        $cardId = intval($input['card_id'] ?? 0);
        $reason = trim($input['reason'] ?? '');

        if (!$cardId) {
            echo json_encode(['success' => false, 'message' => 'Card ID is required.']);
            exit;
        }

        $card = $db->fetchOne("SELECT id, status FROM rfid_cards WHERE id = ?", [$cardId]);
        if (!$card) {
            echo json_encode(['success' => false, 'message' => 'Card not found.']);
            exit;
        }

        $db->update('rfid_cards', ['status' => 'archived', 'archive_reason' => $reason ?: null], 'id = ?', [$cardId]);
        $db->query("UPDATE student_ids SET status = 'inactive' WHERE rfid_card_id = ?", [$cardId]);

        echo json_encode(['success' => true, 'message' => 'Card archived.']);
        exit;
    }

    // INVENTORY STATS
    if ($method === 'GET' && $action === 'inventory-stats') {
        $counts = $db->fetchOne("SELECT COUNT(*) AS total, SUM(status = 'active') AS active, SUM(status = 'available' AND student_id IS NULL) AS available, SUM(status = 'expired') AS expired, SUM(status = 'lost') AS lost, SUM(status = 'archived') AS archived FROM rfid_cards");

        $weeklyRows = $db->fetchAll("SELECT YEAR(assigned_at) AS yr, WEEK(assigned_at) AS wk, COUNT(*) AS cnt FROM rfid_cards WHERE assigned_at IS NOT NULL AND assigned_at >= DATE_SUB(NOW(), INTERVAL 12 WEEK) GROUP BY yr, wk ORDER BY yr, wk");
        $avgWeekly = 0;
        if (!empty($weeklyRows)) {
            $totalAssigned = array_sum(array_column($weeklyRows, 'cnt'));
            $avgWeekly = round($totalAssigned / count($weeklyRows), 1);
        }
        $runway = $avgWeekly > 0 && ($counts['available'] ?? 0) > 0 ? round($counts['available'] / $avgWeekly, 1) : (($counts['available'] ?? 0) > 0 ? 999 : 0);

        $batches = $db->fetchAll("SELECT DATE(registered_at) AS batch_date, COUNT(*) AS cnt, MIN(notes) AS notes FROM rfid_cards WHERE registered_at IS NOT NULL GROUP BY DATE(registered_at) ORDER BY batch_date DESC LIMIT 5");
        $expiringSoon = $db->fetchColumn("SELECT COUNT(*) FROM rfid_cards WHERE status = 'active' AND expiry_date IS NOT NULL AND expiry_date BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL 60 DAY)") ?: 0;

        echo json_encode(['success' => true, 'data' => [
            'total' => (int)($counts['total'] ?? 0), 'active' => (int)($counts['active'] ?? 0), 'available' => (int)($counts['available'] ?? 0), 'expired' => (int)($counts['expired'] ?? 0), 'lost' => (int)($counts['lost'] ?? 0), 'archived' => (int)($counts['archived'] ?? 0),
            'weekly_rate' => $avgWeekly, 'runway_weeks' => $runway, 'batches' => $batches, 'expiring_soon' => (int)$expiringSoon,
        ]]);
        exit;
    }

    // GET ALL RFID CARDS
    if ($method === 'GET' && !$id && !$action) {
        $studentId = isset($_GET['student_id']) ? intval($_GET['student_id']) : null;
        $sel = "rf.*, CONCAT(s.first_name, ' ', s.last_name) AS student_name, s.student_number, s.course, s.year_level, s.photo AS student_photo, (SELECT d.file_path FROM documents d WHERE d.student_id = s.id AND d.doc_type = 'photo' AND LOWER(d.file_type) IN ('jpg', 'jpeg', 'png', 'webp', 'gif') ORDER BY d.created_at DESC, d.id DESC LIMIT 1) AS id_photo, si.id_number AS student_id_number, si.qr_code_path, si.id_type AS id_type, si.issue_date AS id_issue_date, si.expiry_date AS id_expiry_date, si.status AS id_status";
        $from = "FROM rfid_cards rf LEFT JOIN students s ON rf.student_id = s.id LEFT JOIN student_ids si ON si.rfid_card_id = rf.id AND si.id_type = 'school_id'";
        if ($studentId) {
            $cards = $db->fetchAll("SELECT $sel $from WHERE rf.student_id = ? ORDER BY rf.id DESC", [$studentId]);
        } else {
            $cards = $db->fetchAll("SELECT $sel $from ORDER BY rf.id DESC");
        }
        echo json_encode(['success' => true, 'data' => $cards]);
        exit;
    }

    // GET SINGLE RFID CARD
    if ($method === 'GET' && $id) {
        $card = $db->fetchOne(
            "SELECT rf.*, CONCAT(s.first_name, ' ', s.last_name) AS student_name, s.student_number, s.course, s.year_level, s.photo AS student_photo, (SELECT d.file_path FROM documents d WHERE d.student_id = s.id AND d.doc_type = 'photo' AND LOWER(d.file_type) IN ('jpg', 'jpeg', 'png', 'webp', 'gif') ORDER BY d.created_at DESC, d.id DESC LIMIT 1) AS id_photo, si.id_number AS student_id_number FROM rfid_cards rf LEFT JOIN students s ON rf.student_id = s.id LEFT JOIN student_ids si ON si.rfid_card_id = rf.id AND si.id_type = 'school_id' WHERE rf.id = ?",
            [$id]
        );
        if ($card) {
            header('Cache-Control: no-store, private');
            $card['photo_url'] = storedFileDiskPath($card['id_photo'] ?? '')
                ? '../api/student-photo.php?student_id=' . (int)$card['student_id'] : '';
            $photoDisk = storedFileDiskPath($card['id_photo'] ?? '');
            if ($card['photo_url'] !== '' && $photoDisk) $card['photo_url'] .= '&v=' . filemtime($photoDisk);
            echo json_encode(['success' => true, 'data' => $card]);
        } else {
            echo json_encode(['success' => false, 'message' => 'RFID card not found.']);
        }
        exit;
    }

    // UPDATE RFID CARD
    if ($method === 'PUT' && $id) {
        $input = json_decode(file_get_contents('php://input'), true);
        $data = [];
        $allowedFields = ['student_id', 'status', 'issued_date', 'expiry_date', 'notes', 'archive_reason'];
        foreach ($allowedFields as $field) {
            if (array_key_exists($field, $input)) $data[$field] = $input[$field];
        }
        if (empty($data)) { echo json_encode(['success' => false, 'message' => 'No data to update.']); exit; }
        $db->update('rfid_cards', $data, 'id = ?', [$id]);
        echo json_encode(['success' => true, 'message' => 'Card updated successfully.']);
        exit;
    }

    // DELETE RFID CARD
    if ($method === 'DELETE' && $id) {
        $db->query("UPDATE student_ids SET status = 'inactive' WHERE rfid_card_id = ?", [$id]);
        $db->delete('rfid_cards', 'id = ?', [$id]);
        echo json_encode(['success' => true, 'message' => 'Card deleted successfully.']);
        exit;
    }

    echo json_encode(['success' => false, 'message' => 'Invalid request.']);
} catch (Exception $e) {
    json_error($e);
}
?>
