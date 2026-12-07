<?php
require_once __DIR__ . '/../shared/security_headers.php';
require_once __DIR__ . '/../shared/guardian_portal.php';
require_once __DIR__ . '/../shared/stored_file.php';

header('Cache-Control: private, no-store');
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if (!in_array($method, ['GET', 'HEAD'], true)) {
    header('Allow: GET, HEAD');
    http_response_code(405);
    exit;
}
if (!guardianPortalReady() || !($account = guardianAccountId())) {
    http_response_code(401);
    exit;
}
$studentId = guardianPositiveId($_GET['student'] ?? null);
if (!$studentId || !db_table_exists('documents')) {
    http_response_code(404);
    exit;
}

$active = guardianActiveLinkSql();
$photoSelect = studentPhotoSelectSql();
$photo = Database::getInstance()->fetchColumn("SELECT $photoSelect
    FROM guardian_portal_links l JOIN guardian_portal_accounts a ON a.id=l.account_id
    JOIN guardians g ON g.id=l.guardian_id JOIN students s ON s.id=g.student_id
    WHERE a.id=? AND s.id=? AND $active LIMIT 1", [$account, $studentId]);
$path = storedFileDiskPath(is_string($photo) ? $photo : null);
$real = $path ? realpath($path) : false;
$relative = storedFileRel(is_string($photo) ? $photo : null);
$uploadDirectory = str_starts_with($relative, 'assets/uploads/') ? 'assets/uploads' : 'uploads';
$root = realpath(dirname(__DIR__) . '/' . $uploadDirectory);
if (!$real || !$root || !str_starts_with(str_replace('\\', '/', $real), str_replace('\\', '/', $root) . '/')) {
    http_response_code(404);
    exit;
}
$mime = @getimagesize($real)['mime'] ?? '';
if (!in_array($mime, ['image/jpeg', 'image/png', 'image/webp', 'image/gif'], true)) {
    http_response_code(404);
    exit;
}
header('Content-Type: ' . $mime);
header('Content-Disposition: inline');
header('Content-Length: ' . filesize($real));
if ($method === 'GET') readfile($real);
