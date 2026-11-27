<?php
// logout.php - CLEAN VERSION

// Start session if not already started
if (session_status() === PHP_SESSION_NONE) {
    session_name('BCP_REGISTRAR_SESSION');
    session_start();
}

$actor = (int) ($_SESSION['user_id'] ?? 0);

// Clear all session variables
$_SESSION = array();

// Destroy the session
session_destroy();

// Clear session cookie
if (ini_get("session.use_cookies")) {
    $params = session_get_cookie_params();
    setcookie(
        session_name(),
        '',
        time() - 42000,
        $params["path"],
        $params["domain"],
        $params["secure"],
        $params["httponly"]
    );
}

// Redirect to login
header('Location: login.php');
if ($actor > 0) {
    try {
        require_once __DIR__ . '/shared/functions.php';
        logActivity($actor, 'logout');
    } catch (Throwable $e) {
        error_log('[audit-logout] ' . get_class($e));
    }
}
exit;
?>
