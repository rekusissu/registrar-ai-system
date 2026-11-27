<?php
require_once __DIR__ . '/../shared/security_headers.php';
require_once __DIR__ . '/../shared/session_config.php';
requireLogin();
if (!in_array(getCurrentUserRole(), ['super_admin', 'registrar_admin'], true)) {
    http_response_code(403);
    exit('Access denied.');
}
$page_title = 'Audit Logs';
$APP_ROOT = '../';
$ACTIVE_NAV = 'audit';
$body_page = 'audit-logs';
$extra_css = ['admin.css', 'users-workspace.css', 'audit-journal.css'];
$page_scripts = ['audit-journal.js'];
require __DIR__ . '/../includes/header.php';
require __DIR__ . '/../includes/sidebar.php';
?>
<main class="dashboard-main">
<div class="dashboard-container uw-workspace" id="auditWorkspace">
    <header class="uw-hero">
        <span class="uw-emblem"><i class="fas fa-shield-halved" aria-hidden="true"></i></span>
        <div class="uw-title">
            <span>REGISTRAR / SYSTEM ACCOUNTABILITY</span>
            <h1>Audit Logs</h1>
            <p>Trace sign-ins, account changes, and other recorded registrar activity.</p>
        </div>
        <button class="btn btn-primary uw-add" id="auditRefresh" type="button"><i class="fas fa-rotate" aria-hidden="true"></i> Refresh</button>
    </header>

    <section class="uw-directory" aria-labelledby="auditTitle">
        <div class="uw-directory-head">
            <div><h2 id="auditTitle">Activity journal</h2><p>Newest entries first</p></div>
            <p class="uw-result-count audit-count" id="auditCount" role="status">Loading events…</p>
        </div>
        <form class="audit-filters" id="auditFilters" role="search" aria-label="Filter audit events">
            <div class="uw-search audit-search">
                <label for="logSearch">Search events</label>
                <div><i class="fas fa-search" aria-hidden="true"></i><input class="form-control" type="search" id="logSearch" name="q" placeholder="Action, account, record #, or IP…" maxlength="120"></div>
            </div>
            <label>Actor<select class="form-control" name="user" id="userFilter"><option value="">All accounts</option><option value="unattributed">No signed-in actor</option></select></label>
            <label>Action<select class="form-control" name="action" id="actionFilter"><option value="">All actions</option></select></label>
            <label>From date<input class="form-control" type="date" name="from"></label>
            <label>To date<input class="form-control" type="date" name="to"></label>
            <div class="audit-filter-actions">
                <button class="uw-reset" id="auditReset" type="button">Reset</button>
                <button class="btn btn-primary" type="submit">Apply filters</button>
            </div>
        </form>
        <p id="auditMetaNotice" class="audit-error" role="status" hidden></p>
        <div class="uw-table-wrap audit-table-wrap" tabindex="0" role="region" aria-label="Audit results">
            <table class="uw-table audit-table">
                <thead><tr><th scope="col">Event</th><th scope="col">Actor</th><th scope="col">Target</th><th scope="col">Recorded at</th><th scope="col">Details</th></tr></thead>
                <tbody id="logBody"></tbody>
            </table>
        </div>
        <p id="auditMessage" class="uw-empty audit-message">Loading events…</p>
        <nav class="audit-pagination" aria-label="Audit log pages">
            <button type="button" id="auditPrevious" class="uw-reset" disabled><i class="fas fa-chevron-left" aria-hidden="true"></i> Previous</button>
            <span id="auditPage">Page 1</span>
            <button type="button" id="auditNext" class="uw-reset" disabled>Next <i class="fas fa-chevron-right" aria-hidden="true"></i></button>
        </nav>
    </section>
</div>
</main>

<dialog id="detailModal" class="audit-detail" aria-labelledby="auditDetailTitle">
    <div class="audit-detail-shell">
        <header class="audit-detail-head">
            <span class="uw-emblem"><i class="fas fa-clipboard-list" aria-hidden="true"></i></span>
            <div class="uw-title"><span id="auditEventNumber">AUDIT EVENT</span><h2 id="auditDetailTitle">Event details</h2></div>
            <form method="dialog"><button class="audit-close" aria-label="Close event details" autofocus><i class="fas fa-xmark" aria-hidden="true"></i></button></form>
        </header>
        <div class="audit-detail-body" id="auditDetailBody">
            <p id="auditDetailStatus" role="status"></p>
            <dl class="audit-facts" id="detailMeta" hidden></dl>
            <section class="audit-note" id="auditRecordedNote" hidden><h3>Recorded note</h3><div></div></section>
            <section id="auditChanges" hidden><h3>Recorded values</h3><div id="detailValues"></div></section>
        </div>
        <footer class="audit-detail-foot"><form method="dialog"><button class="btn btn-primary">Done</button></form></footer>
    </div>
</dialog>
<?php require __DIR__ . '/../includes/footer.php'; ?>
