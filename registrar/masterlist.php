<?php
require_once __DIR__ . '/../shared/security_headers.php';
require_once __DIR__ . '/../shared/registrar_access.php';
require_once __DIR__ . '/../shared/report_export_security.php';
requireLogin();
if (!reportExportRole()) { http_response_code(403); exit('Masterlist access is required.'); }

$manage = in_array(getCurrentUserRole(), ['super_admin', 'registrar_admin'], true);
$page_title = 'Masterlist';
$ACTIVE_NAV = 'masterlist';
$APP_ROOT = '../';
$extra_css = ['masterlist-workspace.css'];
include __DIR__ . '/../includes/header.php';
include __DIR__ . '/../includes/sidebar.php';
?>
<main class="dashboard-main">
<div class="term-masterlist" id="termMasterlist" data-manage="<?= $manage ? '1' : '0' ?>">
    <header class="tm-hero">
        <div class="tm-hero-icon" aria-hidden="true"><i class="fas fa-table-list"></i></div>
        <div><p class="tm-eyebrow">Office of the Registrar</p><h1>Student Masterlist</h1>
        <p>Review the department roster and publish confirmed enrollments by academic period.</p></div>
        <button class="btn btn-secondary" id="tmRefresh" type="button" disabled><i class="fas fa-rotate" aria-hidden="true"></i> Refresh roster</button>
    </header>

    <form class="tm-panel tm-period" id="tmPeriod">
        <h2>Academic period</h2>
        <label>Campus<select data-native id="tmCampus" name="campus"><option value="quezon-city">Quezon City</option><option value="bulacan">Bulacan</option></select></label>
        <label>School year<input id="tmYear" name="school_year" placeholder="2026-2027" pattern="20[0-9]{2}-20[0-9]{2}" maxlength="9" list="tmYears" required><datalist id="tmYears"></datalist></label>
        <label>Term<select data-native id="tmTerm" name="term"><option value="1st">First semester</option><option value="2nd">Second semester</option><option value="summer">Summer</option></select></label>
        <button class="btn btn-secondary" type="submit">Open roster</button>
    </form>
    <p class="tm-feedback" id="tmFeedback" role="status" hidden></p>

    <section class="tm-feeds" aria-label="Department sources">
        <div class="tm-panel tm-feed"><i class="fas fa-clipboard-check" aria-hidden="true"></i><div><h2>Enrollment</h2><p>Confirmed term enrollments</p><small id="tmEnrollment">Checking connection…</small></div></div>
        <div class="tm-panel tm-feed"><i class="fas fa-calendar-days" aria-hidden="true"></i><div><h2>Class Scheduling</h2><p>Final section assignments</p><small id="tmScheduling">Checking connection…</small></div></div>
        <div class="tm-panel tm-feed"><i class="fas fa-clock-rotate-left" aria-hidden="true"></i><div><h2>Published roster</h2>
            <label class="tm-visually-hidden" for="tmVersion">Roster version</label>
            <select data-native id="tmVersion" aria-label="Roster version"><option value="">Current working roster</option></select><small id="tmPublication">Nothing published for this period</small></div></div>
    </section>

    <section class="tm-panel tm-roster" aria-labelledby="tmRosterTitle">
        <div class="tm-roster-header">
            <div><h2 id="tmRosterTitle">Working roster</h2><p id="tmRosterMeta"></p></div>
            <div class="tm-actions">
                <?php if ($manage): ?><button class="btn btn-primary" id="tmPublishOpen" type="button" disabled><i class="fas fa-check" aria-hidden="true"></i> Publish masterlist</button><?php endif; ?>
                <span id="tmExports" hidden><a class="btn btn-secondary" id="tmPrint" target="_blank" rel="noopener">Print roster</a>
                <a class="btn btn-secondary" id="tmCsv">Download CSV</a></span>
            </div>
        </div>
        <div class="tm-tabs" aria-label="Roster views">
            <button type="button" aria-pressed="true" data-tm-view="enrolled">Enrolled <span id="tmEnrolledCount">0</span></button>
            <button type="button" aria-pressed="false" data-tm-view="awaiting">Awaiting section <span id="tmAwaitingCount">0</span></button>
            <button type="button" aria-pressed="false" data-tm-view="movements">Withdrawn / transferred <span id="tmMovementCount">0</span></button>
            <button type="button" aria-pressed="false" data-tm-view="issues">Discrepancies <span id="tmIssueCount">0</span></button>
        </div>
        <div class="tm-filters">
            <label>Search students<input type="search" id="tmSearch" placeholder="Name or student number"></label>
            <label>Program or strand<select id="tmProgram"><option value="">All programs</option></select></label>
            <label>Year level<select id="tmLevel"><option value="">All levels</option></select></label>
            <label>Section<select id="tmSection"><option value="">All sections</option></select></label>
        </div>
        <div class="tm-table-wrap">
            <table><thead id="tmTableHead"><tr><th scope="col">Student</th><th scope="col">Program / strand</th><th scope="col">Level</th><th scope="col">Section</th><th scope="col">Enrollment</th></tr></thead>
            <tbody id="tmRows"><tr><td colspan="5" class="tm-empty">Choose an academic period to open the roster.</td></tr></tbody></table>
        </div>
        <footer class="tm-table-footer"><span id="tmRowCount" role="status"></span>
            <div class="tm-actions"><button class="btn btn-secondary" id="tmPrev" type="button" disabled>Previous</button>
            <button class="btn btn-secondary" id="tmNext" type="button" disabled>Next</button></div>
        </footer>
    </section>
</div>

<?php if ($manage): ?>
<dialog class="tm-dialog" id="tmPublish" aria-labelledby="tmPublishTitle">
    <header><h2 id="tmPublishTitle">Publish this masterlist?</h2><p id="tmPublishPeriod"></p></header>
    <div class="tm-dialog-body">
        <p id="tmPublishSummary"></p>
        <p>Publishing saves a version you can reopen, print, or download later.</p>
        <p id="tmPublishError" role="alert"></p>
    </div>
    <div class="tm-dialog-actions">
        <button type="button" class="btn btn-secondary" data-tm-close>Cancel</button>
        <button type="button" class="btn btn-primary" id="tmPublishButton">Publish version</button>
    </div>
</dialog>
<?php endif; ?>
</main>
<?php $page_scripts = ['masterlist-workspace.js']; include __DIR__ . '/../includes/footer.php'; ?>
