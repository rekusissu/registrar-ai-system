<?php
require_once __DIR__ . '/../shared/security_headers.php';
require_once __DIR__ . '/../shared/session_config.php';
require_once __DIR__ . '/../shared/database.php';

if (!isLoggedIn()) { header('Location: ../login.php'); exit; }
if (!in_array(getCurrentUserRole(), ['super_admin', 'registrar_admin'], true)) {
    http_response_code(403);
    exit('Access denied.');
}
$rows = [];
$available = true;
try {
    $rows = Database::getInstance()->fetchAll("SELECT i.id,i.created_at,i.review_status,
        i.snapshot IS NOT NULL AND i.created_at>=DATE_SUB(NOW(),INTERVAL 7 DAY) AS has_snapshot,
        operator.full_name AS operator_name, candidate.full_name AS candidate_name
        FROM screen_privacy_incidents i LEFT JOIN users operator ON operator.id=i.operator_id
        LEFT JOIN users candidate ON candidate.id=i.possible_staff_id ORDER BY i.id DESC LIMIT 100");
} catch (Throwable $e) {
    $available = false;
}
function privacyText($value): string { return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8'); }
$APP_ROOT = '../';
$page_title = 'Screen Privacy Incidents';
require __DIR__ . '/../includes/header.php';
require __DIR__ . '/../includes/sidebar.php';
?>
<link rel="stylesheet" href="../css/registrar-vision.css?v=<?= filemtime(__DIR__ . '/../css/registrar-vision.css') ?>">
<main class="dashboard-main">
    <div class="container">
        <h1>Screen Privacy Incidents</h1>
        <p>Phone alerts require review. A possible staff match does not establish who was holding the phone.</p>
        <div class="vision-incidents">
        <?php if (!$available): ?><p>Incident storage is unavailable.</p>
        <?php elseif (!$rows): ?><p>No incidents recorded.</p><?php endif; ?>
        <?php foreach ($rows as $row): ?>
            <article class="vision-incident">
                <h2>Possible screen capture · #<?= (int) $row['id'] ?></h2>
                <p><?= privacyText($row['created_at']) ?> · Signed-in operator: <?= privacyText($row['operator_name']) ?></p>
                <p><?= privacyText(ucfirst(str_replace('_', ' ', $row['review_status']))) ?>
                   <?php if ($row['candidate_name'] && $row['review_status'] === 'identity_unconfirmed'): ?>
                     · Possible staff match: <?= privacyText($row['candidate_name']) ?>
                   <?php endif; ?></p>
                <?php if ($row['has_snapshot']): ?>
                    <a href="../api/registrar-vision.php?action=snapshot&amp;id=<?= (int) $row['id'] ?>" target="_blank" rel="noopener">View incident snapshot</a>
                <?php else: ?><span>Snapshot unavailable</span><?php endif; ?>
                <?php if ($row['review_status'] === 'identity_unconfirmed'): ?>
                <div class="vision-actions">
                    <button type="button" data-vision-review="reviewed_unconfirmed" data-id="<?= (int) $row['id'] ?>">Reviewed · Identity unconfirmed</button>
                    <button type="button" data-vision-review="false_alert" data-id="<?= (int) $row['id'] ?>">Mark false alert</button>
                </div>
                <?php endif; ?>
            </article>
        <?php endforeach; ?>
        </div>
    </div>
</main>
<script defer src="../js/registrar-vision.js?v=<?= filemtime(__DIR__ . '/../js/registrar-vision.js') ?>"></script>
<?php require __DIR__ . '/../includes/footer.php'; ?>
