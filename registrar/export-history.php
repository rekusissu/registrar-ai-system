<?php
require_once __DIR__ . '/../shared/security_headers.php';
require_once __DIR__ . '/../shared/session_config.php';
require_once __DIR__ . '/../shared/report_export_security.php';
requireLogin();
if (!reportExportRole()) { http_response_code(403); exit('Access denied.'); }

$db = Database::getInstance();
$admin = in_array(getCurrentUserRole(), ['super_admin', 'registrar_admin'], true);
$records = $db->fetchAll(
    'SELECT actor_name,actor_role,report_name,format,resource,status,ip_address,created_at,initiated_at FROM report_exports '
        . ($admin ? '' : 'WHERE user_id=? ') . 'ORDER BY id DESC LIMIT 200',
    $admin ? [] : [getCurrentUserId()]
);
$counts = array_count_values(array_column($records, 'status'));
$stats = [
    ['', 'Total events', count($records), 'blue', 'Latest 200 events at most'],
    ['initiated', 'Requests initiated', $counts['initiated'] ?? 0, 'green', 'Export or print started'],
    ['denied', 'Confirmations denied', $counts['denied'] ?? 0, 'amber', 'Password check unsuccessful'],
    ['authorized', 'Password verified', $counts['authorized'] ?? 0, 'violet', 'Authorized events'],
];
$workspaceTitle = $page_title = 'Export History';
$workspaceKicker = 'REGISTRAR / REPORT ACCOUNTABILITY';
$workspaceDescription = $admin ? 'Review report exports and password confirmations across registrar accounts.'
    : 'Review your report exports and password confirmations.';
$workspaceIcon = 'file-shield';
$APP_ROOT = '../';
$ACTIVE_NAV = 'export-history';
$extra_css = ['users-workspace.css', 'registrar-metric-strip.css', 'audit-journal.css', 'account-workspaces.css'];
$page_scripts = ['account-workspaces.js'];
require __DIR__ . '/../includes/header.php';
require __DIR__ . '/../includes/sidebar.php';
?>
<main class="dashboard-main">
<div class="dashboard-container uw-workspace" id="exportWorkspace" data-account-workspace>
    <?php require __DIR__ . '/../includes/account-workspace-hero.php'; ?>
    <div class="stu-strip uw-metrics" role="group" aria-label="Filter by export status">
        <?php foreach ($stats as [$value, $label, $count, $tone, $hint]): ?>
        <button type="button" class="stu-metric tone-<?= $tone ?>" data-export-status="<?= $value ?>" aria-pressed="<?= $value === '' ? 'true' : 'false' ?>">
            <span class="stu-metric-label"><?= $label ?></span>
            <strong class="stu-metric-value"><?= number_format($count) ?></strong>
            <span class="stu-metric-foot"><?= $hint ?></span>
        </button>
        <?php endforeach; ?>
    </div>
    <section class="uw-directory" aria-labelledby="exJournalTitle">
        <div class="uw-directory-head">
            <div><h2 id="exJournalTitle">Export journal</h2><p id="exCount" role="status"><?= count($records) ?> events</p></div>
            <button type="button" class="uw-reset" id="exHelp"><i class="fas fa-circle-info" aria-hidden="true"></i> Status guide</button>
        </div>
        <div class="uw-filters ac-export-filters">
            <div class="uw-search"><label for="exSearch">Search events</label><div><i class="fas fa-search" aria-hidden="true"></i>
                <input id="exSearch" class="form-control" type="search" placeholder="Report or account name"></div></div>
            <div><label for="exStatus">Status</label><select id="exStatus" class="form-control">
                <option value="">All statuses</option><option value="initiated">Initiated</option><option value="authorized">Authorized</option><option value="denied">Denied</option>
            </select></div>
            <div><label for="exFormat">Format</label><select id="exFormat" class="form-control">
                <option value="">All formats</option><?php foreach (array_unique(array_column($records, 'format')) as $format): ?>
                <option><?= htmlspecialchars($format) ?></option><?php endforeach; ?>
            </select></div>
            <button type="button" class="uw-reset" id="exReset">Reset filters</button>
        </div>
        <div class="uw-table-wrap" role="region" aria-label="Export results" tabindex="0">
            <table class="uw-table ac-export-table"><thead><tr><th scope="col">Report</th><th scope="col">Requested by</th>
                <th scope="col">Status</th><th scope="col">Recorded at</th><th scope="col">Details</th></tr></thead><tbody id="exRows"></tbody></table>
        </div>
        <div class="uw-empty" id="exEmpty" hidden><i class="fas fa-inbox" aria-hidden="true"></i><strong>No matching export events</strong></div>
    </section>
</div>
</main>
<dialog id="exDialog" class="audit-detail" aria-labelledby="exDialogTitle">
    <div class="audit-detail-shell">
        <header class="audit-detail-head">
            <span class="uw-emblem"><i class="fas fa-file-shield" aria-hidden="true"></i></span>
            <div class="uw-title"><span>REPORT ACCOUNTABILITY</span><h2 id="exDialogTitle">Event details</h2></div>
            <form method="dialog"><button class="audit-close" aria-label="Close export details" autofocus><i class="fas fa-xmark" aria-hidden="true"></i></button></form>
        </header>
        <div class="audit-detail-body" id="exDetail"></div>
        <footer class="audit-detail-foot"><form method="dialog"><button class="btn btn-primary">Done</button></form></footer>
    </div>
</dialog>
<script type="application/json" id="exData"><?= json_encode($records, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE) ?></script>
<?php require __DIR__ . '/../includes/footer.php'; ?>
