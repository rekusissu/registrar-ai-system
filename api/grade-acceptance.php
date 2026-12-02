<?php

// Retired section approval path. Grade review now uses the period roster.
require_once __DIR__ . '/../shared/security_headers.php';
require_once __DIR__ . '/../shared/session_config.php';
require_once __DIR__ . '/../shared/csrf_guard.php';
require_once __DIR__ . '/../shared/registrar_access.php';

header('Content-Type: application/json');

if (empty($_SESSION['user_id'])) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'Sign in to accept a term.']);
    exit;
}

// Registrar only. Accepting a term is a signature on an official record;
// it is not an action the student portal or Faculty's view may take. Same
// check requireRole('registrar') makes on the page, admin included.
if (!in_array(getCurrentUserRole(), ['staff','registrar_admin','super_admin'], true)) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Only a registrar can accept a term.']);
    exit;
}

// Approval needs the authoritative class subject roster for this period.
http_response_code(409);
echo json_encode([
    'success' => false,
    'message' => 'Section acceptance requires a verified term roster and subject registrations. Review received grades in Academic History.',
]);
