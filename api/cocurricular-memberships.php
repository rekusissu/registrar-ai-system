<?php

require_once __DIR__ . '/../shared/security_headers.php';
require_once __DIR__ . '/../shared/registrar_access.php';
require_once __DIR__ . '/../shared/cocurricular_transport.php';

if (!isLoggedIn() || !in_array(getCurrentUserRole(), ['super_admin', 'registrar_admin', 'staff'], true)) {
    cocurricularReply(403);
}
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
    header('Allow: GET');
    cocurricularReply(405);
}
$id = filter_input(INPUT_GET, 'student_id', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
if (!$id) {
    cocurricularReply(400);
}
registrarRequireStudent($id);
$number = Database::getInstance()->fetchColumn('SELECT student_number FROM students WHERE id = ?', [$id]);
if (!$number) {
    cocurricularReply(200);
}
session_write_close();

try {
    $data = cocurricularLookup(
        env('COCURRICULAR_BASE_URL'),
        '/app/shared/registrar_memberships.php',
        env('COCURRICULAR_MEMBERSHIP_KEY'),
        ['student_number' => $number]
    );
    cocurricularReply(200, $data);
} catch (Throwable $error) {
    error_log('[cocurricular-memberships] ' . $error->getMessage());
    cocurricularReply(502);
}
