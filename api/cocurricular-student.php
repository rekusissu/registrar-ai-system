<?php

require_once __DIR__ . '/../shared/config.php';
require_once __DIR__ . '/../shared/app_path.php';
require_once __DIR__ . '/../shared/cocurricular_transport.php';
require_once __DIR__ . '/../shared/database.php';

$request = cocurricularRequest(env('COCURRICULAR_STUDENT_KEY'));
$kind = $request['kind'] ?? null;
$value = $request['value'] ?? null;
$limits = ['student_number' => 20, 'rfid' => 50, 'qr' => 2048];
if (!is_string($kind) || !isset($limits[$kind]) || !is_string($value)
    || trim($value) === '' || strlen($value) > $limits[$kind]) {
    cocurricularReply(400);
}
$value = trim($value);

try {
    $db = Database::getInstance();
    $select = "SELECT DISTINCT s.id, s.student_number, s.status FROM students s";
    $hasNumber = "s.student_number IS NOT NULL AND TRIM(s.student_number) <> ''";
    if ($kind === 'student_number') {
        $rows = $db->fetchAll("$select WHERE $hasNumber AND s.student_number = ? LIMIT 2", [$value]);
    } elseif ($kind === 'rfid') {
        $rows = $db->fetchAll("$select JOIN rfid_cards r ON r.student_id = s.id
            WHERE $hasNumber AND r.card_uid = ? AND r.card_type = 'rfid' AND r.status = 'active'
            AND (r.expiry_date IS NULL OR r.expiry_date >= CURDATE()) LIMIT 2", [$value]);
    } else {
        $badge = json_decode($value, true);
        $studentId = null;
        $idNumber = null;
        if (is_array($badge) && ($badge['type'] ?? null) === 'student_id') {
            $studentId = $badge['student_id'] ?? null;
            $idNumber = $badge['id_number'] ?? null;
            if (!is_string($idNumber) || trim($idNumber) === '' || strlen($idNumber) > 20) {
                cocurricularReply(200);
            }
        } elseif (preg_match('/[?]student_id=([1-9][0-9]*)$/D', $value, $match)
            && hash_equals(app_public_url('verify-student.php?student_id=' . $match[1]), $value)) {
            $studentId = $match[1];
        }
        if ((!is_string($studentId) && !is_int($studentId))
            || !filter_var($studentId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 2147483647]])) {
            cocurricularReply(200);
        }
        $cardNumber = $idNumber === null ? '' : 'AND si.id_number = ?';
        $params = $idNumber === null ? [$studentId] : [$studentId, $idNumber];
        $rows = $db->fetchAll("$select JOIN student_ids si ON si.student_id = s.id
            WHERE $hasNumber AND s.id = ? AND si.id_type = 'school_id' AND si.status = 'active'
            AND (si.expiry_date IS NULL OR si.expiry_date >= CURDATE()) $cardNumber LIMIT 2", $params);
    }
    if (count($rows) !== 1 || !empty($db->fetchColumn(
        'SELECT 1 FROM students WHERE student_number = ? AND id <> ? LIMIT 1',
        [$rows[0]['student_number'], $rows[0]['id']]
    ))) {
        cocurricularReply(200);
    }
    unset($rows[0]['id']);
    cocurricularReply(200, $rows[0]);
} catch (Throwable $error) {
    error_log('[cocurricular-student] ' . $error->getMessage());
    cocurricularReply(500);
}
