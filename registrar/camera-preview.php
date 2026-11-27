<?php
require_once __DIR__ . '/../shared/security_headers.php';
require_once __DIR__ . '/../shared/session_config.php';
if (empty($_SESSION['user_id'])) {
    header('Location: ../login.php');
    exit;
}
requireRole('super_admin');

header('Cache-Control: no-store');
header('Permissions-Policy: geolocation=(), microphone=(), camera=(self), fullscreen=(self)');

$page_title = 'Camera Preview';
$workspaceTitle = 'Camera Preview';
$workspaceKicker = 'System tools';
$workspaceDescription = 'See what the object detector identifies in your camera feed.';
$workspaceIcon = 'video';
$APP_ROOT = '../';
$ACTIVE_NAV = 'camera-preview';
$body_page = 'camera-preview';
$extra_css = ['users-workspace.css', 'camera-preview.css'];
require __DIR__ . '/../includes/header.php';
require __DIR__ . '/../includes/sidebar.php';
?>
<main class="dashboard-main">
    <div class="dashboard-container uw-workspace camera-preview" id="cameraPreview">
        <?php require __DIR__ . '/../includes/account-workspace-hero.php'; ?>
        <div class="camera-preview-grid">
            <section class="camera-panel" aria-labelledby="cameraFeedTitle">
                <header class="camera-panel-header">
                    <h2 id="cameraFeedTitle">Live feed</h2>
                    <span class="camera-status" data-camera-status role="status">Camera off</span>
                </header>
                <div class="camera-view" data-camera-view>
                    <div class="camera-placeholder" data-camera-placeholder>
                        <i class="fa-solid fa-video" aria-hidden="true"></i>
                        <p>Start the camera to see live detections.</p>
                    </div>
                    <video autoplay muted playsinline aria-label="Live camera view" hidden></video>
                    <canvas aria-hidden="true" hidden></canvas>
                </div>
                <footer class="camera-panel-actions">
                    <button type="button" class="btn btn-primary" data-camera-start>Start camera</button>
                    <button type="button" class="btn btn-secondary" data-camera-stop disabled>Stop camera</button>
                </footer>
            </section>
            <section class="camera-panel" aria-labelledby="cameraObjectsTitle">
                <header class="camera-panel-header">
                    <h2 id="cameraObjectsTitle">Detected objects</h2>
                </header>
                <div class="camera-results">
                    <p data-camera-empty>Waiting for the camera.</p>
                    <ul data-camera-objects hidden></ul>
                </div>
                <p class="camera-note">Frames are analyzed by the vision worker and discarded. Leaving this page stops the camera.</p>
            </section>
        </div>
    </div>
</main>
<script defer src="../js/camera-preview.js?v=<?= filemtime(__DIR__ . '/../js/camera-preview.js') ?>"></script>
<?php require __DIR__ . '/../includes/footer.php'; ?>
