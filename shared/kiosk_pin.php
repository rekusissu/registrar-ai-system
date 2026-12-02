<?php

function kioskPinValid($pin): bool
{
    return is_string($pin) && preg_match('/\A[0-9]{6}\z/', $pin) === 1;
}

function kioskPinResult(Database $db, int $studentId, $pin): string
{
    if (!kioskPinValid($pin)) return 'pin_required';

    $db->beginTransaction();
    try {
        $row = $db->fetchOne('SELECT pin_hash, failed_attempts, locked_until FROM student_kiosk_pins
            WHERE student_id = ? FOR UPDATE', [$studentId]);
        if (!$row) {
            $status = 'pin_missing';
        } elseif ($row['locked_until'] && strtotime($row['locked_until']) > time()) {
            $status = 'pin_locked';
        } elseif (password_verify($pin, $row['pin_hash'])) {
            if ((int) $row['failed_attempts'] || $row['locked_until']) {
                $db->update('student_kiosk_pins', ['failed_attempts' => 0, 'locked_until' => null], 'student_id = ?', [$studentId]);
            }
            $status = 'ok';
        } else {
            $failures = $row['locked_until'] ? 1 : (int) $row['failed_attempts'] + 1;
            $locked = $failures >= 5;
            $db->update('student_kiosk_pins', [
                'failed_attempts' => $failures,
                'locked_until' => $locked ? date('Y-m-d H:i:s', time() + 300) : null,
            ], 'student_id = ?', [$studentId]);
            $status = $locked ? 'pin_locked' : 'pin_invalid';
        }
        $db->commit();
        return $status;
    } catch (Throwable $error) {
        $db->rollBack();
        throw $error;
    }
}
