<?php
// ============================================================
//  REGISTRAR/QUEUE.PHP
//  Queue serving console (registrar/admin). Live view of the
//  waiting line, now-serving ticket, and history. Actions:
//  Call Next, Complete, Skip (absent / failed to comply).
// ============================================================

require_once __DIR__ . '/../shared/security_headers.php';
require_once __DIR__ . '/../shared/session_config.php';
if (empty($_SESSION['user_id'])) { header('Location: ../login.php'); exit; }
requireRole('staff');

require_once __DIR__ . '/../shared/database.php';
$db = Database::getInstance();

$page_title = 'Queue';
$page_description = 'Live queue serving console for the registrar';
$APP_ROOT = '../';
$ACTIVE_NAV = 'queue';
$body_page = 'console';
$extra_css = ['queue.css'];
$page_scripts = ['queue.js'];

include '../includes/header.php';
include '../includes/sidebar.php';
$header_title       = 'Queue';
$header_subtitle    = 'REGISTRAR CONSOLE';
$header_description = 'Call tickets, manage service windows, and review the day’s activity.';
$header_icon        = 'fa-bullhorn';
$header_actions     = '
    <button class="btn btn-secondary" id="btnDayPanel"><i class="fas fa-sliders"></i> Queue settings</button>
    <a href="../queue/monitor.php" target="_blank" class="btn btn-secondary"><i class="fas fa-tv"></i> Open Monitor</a>
    <a href="../queue/kiosk.php" target="_blank" class="btn btn-secondary"><i class="fas fa-credit-card"></i> Open Kiosk</a>
';

?>
<style>
body[data-page="console"] {
    background: #f3f6fc;
    color: #142c52;
}
body[data-page="console"] .dashboard-main {
    min-height: 100vh;
    background: linear-gradient(180deg, #edf4ff, #f7f9fd 340px);
}
.q-console, .q-dialog {
    --q-ink: #142c52;
    --q-muted: #516680;
    --q-line: #d5e1f2;
    --q-blue: #1855cb;
}
.q-console { container: queue / inline-size; }
body[data-page="console"] main .q-console .app-page-heading {
    background: linear-gradient(112deg, #fff 15%, #e8f1ff) !important;
}
.q-console .app-page-heading .btn { box-sizing: border-box; min-height: 40px; }

.q-openbar {
    --q-state: #11623d;
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: space-between;
    gap: 10px 16px;
    padding: 9px 14px;
    margin: 0 0 16px;
    border: 1px solid #b8e0ca;
    border-radius: 12px;
    background: #effaf4;
}
.q-openbar.is-closed { --q-state: #a32229; border-color: #efc9ce; background: #fff3f4; }
.q-openbar.is-loading { --q-state: #42608d; border-color: var(--q-line); background: #f8fbff; }
.ob-status { display: flex; flex: 1 1 290px; flex-wrap: wrap; align-items: center; gap: 4px 9px; min-width: 0; }
.ob-dot { width: 8px; height: 8px; border-radius: 50%; background: var(--q-state); }
.ob-text { color: var(--q-state); font-size: 13px; }
.ob-sub { color: var(--q-muted); font-size: 12px; }
.q-openbar .ob-action { min-height: 36px; font-size: 12px; }

.q-strip { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); margin: 0 0 16px; }
.q-metric {
    --q-tone: #8a4f03;
    --q-soft: #fff1d7;
    --q-accent: #e4951f;
    display: grid;
    grid-template-columns: auto minmax(0, 1fr);
    grid-template-areas: 'icon label' 'icon value';
    align-content: center;
    align-items: center;
    gap: 5px 12px;
    min-width: 0;
    padding: 16px;
    border-right: 1px solid var(--q-line);
    background: linear-gradient(145deg, #fff 34%, #f7faff);
    box-shadow: inset 0 -3px var(--q-accent);
}
.q-metric:last-child { border-right: 0; }
.q-metric.is-serving { --q-tone: #174db4; --q-soft: #e7efff; --q-accent: #2b68e7; }
.q-metric.is-done { --q-tone: #137249; --q-soft: #def8e9; --q-accent: #1b9a63; }
.q-metric.is-noshow { --q-tone: #a12636; --q-soft: #fce9ed; --q-accent: #d95869; }
.q-metric-icon {
    grid-area: icon;
    display: grid;
    place-items: center;
    width: 38px;
    height: 38px;
    border-radius: 10px;
    color: var(--q-tone);
    background: var(--q-soft);
    font-size: 15px;
}
.q-label { grid-area: label; color: var(--q-muted); font-size: 11px; font-weight: 700; }
.q-value { grid-area: value; color: var(--q-ink); font-size: 26px; font-weight: 800; line-height: 1; font-variant-numeric: tabular-nums; }

.q-console .panel, .q-strip {
    border: 1px solid var(--q-line);
    border-radius: 15px;
    background: #fff;
    box-shadow: 0 5px 16px #17366d0a;
    overflow: hidden;
}
.q-console .panel { padding: 0; margin: 0 0 16px; min-width: 0; }
.q-console .panel-toolbar {
    display: flex;
    flex-wrap: wrap;
    justify-content: space-between;
    align-items: center;
    gap: 8px 12px;
    min-height: 50px;
    margin: 0;
    box-sizing: border-box;
    padding: 9px 16px;
    border-bottom: 1px solid var(--q-line);
    background: #f7faff;
}
.q-console .panel-title { display: flex; align-items: center; gap: 9px; margin: 0; padding: 0; font-size: 15px; font-weight: 750; color: var(--q-ink); }
.q-console .panel-title i { color: var(--q-blue); }

.q-window {
    display: grid;
    gap: 5px;
    padding: 11px 14px 12px;
    border-bottom: 1px solid var(--q-line);
    background: #f7faff;
}
.q-window select, .q-window .bcp-select { width: 100%; min-width: 0; }
.q-window .bcp-select-trigger { min-height: 44px; }
.q-window .bcp-select-trigger > span { white-space: normal; overflow-wrap: anywhere; }
.q-window label { font-size: 12px; font-weight: 650; color: var(--q-muted); }
.q-window select, .dn-input, .dn-btn, .dn-today {
    box-sizing: border-box;
    max-width: 100%;
    min-height: 34px;
    padding: 0 9px;
    border: 1px solid #c3d4eb;
    border-radius: 8px;
    background: #fff;
    color: var(--q-ink);
    font: inherit;
    font-size: 12px;
    font-weight: 600;
}
.q-window select, .dn-btn, .dn-today { cursor: pointer; }
.dn-btn:hover:not(:disabled), .dn-today:hover { background: #e9f1ff; color: var(--q-blue); }
.dn-btn:disabled { opacity: .45; cursor: default; }
.date-nav { display: flex; flex-wrap: wrap; align-items: center; gap: 5px; }
.q-console :focus-visible, .q-dialog :focus-visible { outline: 2px solid var(--q-blue); outline-offset: 2px; }
.q-console .table-responsive:focus-visible { outline-offset: -2px; }

.q-console .win-strip { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 8px; margin: 0; padding: 10px; }
.q-console .win-chip { padding: 8px 9px; border-radius: 9px; }
.q-console .win-chip.is-current { outline: 2px solid #3e76dd; outline-offset: -2px; }
.q-console .wc-lane { color: #506583; font-size: 11px; text-transform: none; }
.q-console .wc-name { color: var(--q-muted); }
.q-console .wc-t { font-size: 14px; }

.q-split { display: grid; grid-template-columns: minmax(230px, .78fr) minmax(0, 2fr); align-items: stretch; gap: 14px; margin-bottom: 16px; }
.q-console .q-split > .panel { display: flex; flex-direction: column; margin: 0; }
.q-window-badge { padding: 4px 8px; border-radius: 20px; background: #e8efff; color: #174aa5; font-size: 11px; font-weight: 750; }
.q-window-badge:empty { display: none; }

.q-idle, .q-table-empty {
    box-sizing: border-box;
    display: grid;
    place-content: center;
    justify-items: center;
    gap: 6px;
    min-height: 150px;
    padding: 16px;
    text-align: center;
}
.q-idle { flex: 1; min-height: 200px; background: radial-gradient(ellipse at 50% 25%, #eaf2ff, #fff 72%); }
.q-empty-icon { display: grid; place-items: center; width: 43px; height: 43px; border-radius: 12px; margin-bottom: 3px; background: #e8f0ff; color: var(--q-blue); font-size: 18px; }
.q-idle p, .q-table-empty p { margin: 0; color: var(--q-ink); font-size: 14px; font-weight: 750; }
.q-idle > span:not(.q-empty-icon), .q-table-empty small { color: var(--q-muted); font-size: 12px; }
.q-idle .btn { margin-top: 6px; min-height: 40px; }

.q-serving { display: grid; gap: 12px; padding: 14px; }
.q-ticket { display: grid; justify-items: center; gap: 5px; padding: 12px; border: 1px dashed #98b8ef; border-radius: 11px; background: #eaf2ff; }
.q-ticket-no, .q-table-ticket { font-family: ui-monospace, Consolas, monospace; color: var(--q-blue); font-weight: 800; font-variant-numeric: tabular-nums; }
.q-ticket-no { font-size: clamp(26px, 3vw, 42px); line-height: 1; overflow-wrap: anywhere; min-width: 0; }
.q-ticket-cap { color: var(--q-muted); font-size: 11px; font-weight: 750; }
.q-who { min-width: 0; text-align: center; }
.q-who-name { color: var(--q-ink); font-size: 18px; font-weight: 750; overflow-wrap: anywhere; }
.q-who-meta, .q-when { margin: 4px 0 0; color: var(--q-muted); font-size: 12px; overflow-wrap: anywhere; }
.q-parent-check { padding: 7px; margin: 8px 0; border-radius: 6px; background: #fff2d5; color: #754406; font-size: 12px; }
.q-serving-actions { display: flex; flex-wrap: wrap; gap: 7px; margin-top: 12px; }
.q-serving-actions .btn { flex: 1 1 auto; min-height: 40px; }
.q-console .table-responsive { margin: 0; overflow: auto; }
.q-waiting .table-responsive { max-height: 52vh; }
.q-console .table { margin: 0; width: 100%; min-width: 480px; border-collapse: collapse; }
.q-console .table:has(.q-empty-row) { min-width: 0; }
.q-console .table thead th { background: #edf3fc; color: #3b5375; border-bottom: 1px solid var(--q-line); font-size: 11px; padding: 9px 12px; white-space: nowrap; }
.q-waiting .table thead th { position: sticky; top: 0; z-index: 1; }
.q-console .table tbody td { padding: 8px 12px; border-bottom: 1px solid #e5edf7; color: var(--q-ink); font-size: 13px; vertical-align: middle; }
.q-console .table tbody tr:last-child td { border-bottom: 0; }
.q-console .table tbody tr:not(.q-empty-row):hover { background: #f7faff; }
.q-console .table td small { display: block; margin-top: 3px; color: var(--q-muted); font-size: 11px; line-height: 1.35; }
.q-console .table .q-id-note { color: #754406; }
.q-table-name { overflow-wrap: anywhere; }
.q-table-ticket, .q-wait-time { white-space: nowrap; }
.q-console .table tbody .q-wait-time { color: var(--q-muted); font-size: 12px; }
.q-console .table .q-row-action { padding-left: 6px; padding-right: 10px; text-align: right; width: 34px; }
.q-row-action .action-btn { width: 34px; height: 34px; }
.q-queue-table .chip, .q-history-table .chip { white-space: nowrap; }
.q-console .chip.lane-service { background: #e6efff; color: #1c4fae; }
.q-console .chip.lane-claim { background: #def7ee; color: #126656; }
.q-console .chip.lane-priority { background: #fff1d7; color: #865008; }
.q-console .table .q-empty-row td { padding: 0; }
.q-history-table .q-table-empty { min-height: 98px; }
.q-sr-only { position: absolute; width: 1px; height: 1px; padding: 0; margin: -1px; overflow: hidden; clip-path: inset(50%); white-space: nowrap; }

.q-dialog .modal-content { max-width: 520px; color: var(--q-ink); }
.q-dialog-skip .modal-content { max-width: 420px; }
.q-dialog .modal-header { background: linear-gradient(110deg, #fff, #ecf3ff); border-bottom: 1px solid var(--q-line); }
.q-dialog .modal-header h2 { color: var(--q-ink); }
.q-dialog .modal-header h2 i, .day-note i { color: var(--q-blue); }
.q-dialog .modal-footer { background: #f7faff; }
.day-lead, .day-note { margin: 0 0 14px; color: var(--q-muted); font-size: 13px; line-height: 1.5; }
.day-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 12px; }
.day-check { display: flex; align-items: flex-start; gap: 9px; margin-bottom: 16px; padding: 11px; border: 1px solid var(--q-line); border-radius: 9px; background: #f7faff; cursor: pointer; }
.day-check input { accent-color: var(--q-blue); }
.day-check b, .day-check small { display: block; font-size: 13px; }
.day-check small { margin-top: 3px; color: var(--q-muted); font-size: 12px; }
.day-rule { padding: 0 0 8px; margin-bottom: 12px; border-bottom: 1px solid var(--q-line); color: var(--q-ink); font-size: 13px; font-weight: 750; }
.day-note { display: flex; gap: 8px; align-items: center; margin: 0; padding: 9px; background: #eff5ff; border-radius: 8px; }
.q-confirm-copy { margin: 0 0 8px; font-size: 14px; line-height: 1.55; }
.q-dialog-skip .day-lead { margin-bottom: 0; }

@container queue (max-width: 780px) {
    .q-split { grid-template-columns: 1fr; }
}
@container queue (max-width: 620px) {
    .q-strip, .q-console .win-strip { grid-template-columns: repeat(2, minmax(0, 1fr)); }
    .q-metric:nth-child(2) { border-right: 0; }
    .q-metric { padding: 12px; }
    .q-console .app-page-heading .btn, .q-openbar .ob-action, .q-idle .btn, .q-serving-actions .btn, .q-window select, .date-nav > * { min-height: 44px; }
    .q-row-action .action-btn { width: 44px; height: 44px; }
    .q-console .table:has(.q-empty-row) thead { display: none; }
}
@container queue (max-width: 515px) {
    .q-console .q-queue-table { display: block; min-width: 0; }
    .q-console .q-queue-table thead { position: absolute; width: 1px; height: 1px; overflow: hidden; clip-path: inset(50%); display: table-header-group; }
    .q-queue-table tbody { display: block; }
    .q-queue-table tbody tr { display: grid; grid-template-columns: minmax(58px, auto) minmax(0, 1fr) auto; gap: 6px 9px; padding: 10px 12px; border-bottom: 1px solid var(--q-line); }
    .q-queue-table tbody tr:last-child { border-bottom: 0; }
    .q-console .q-queue-table tbody td { padding: 0; border: 0; }
    .q-queue-table tbody td:nth-child(3) { grid-row: 2; grid-column: 2 / 4; }
    .q-queue-table tbody td:nth-child(4) { grid-row: 2; grid-column: 1; }
    .q-console .q-queue-table tbody .q-row-action { grid-row: 1; grid-column: 3; width: auto; }
    .q-queue-table tbody .q-empty-row { display: block; padding: 0; }
}
@media (max-width: 768px) {
    body[data-page="console"] main.dashboard-main { margin-left: 0 !important; width: 100% !important; max-width: 100% !important; padding: 60px 14px 24px; }
}
@media (max-width: 420px) { .day-grid { grid-template-columns: 1fr; } }
</style>
<main class="dashboard-main">
<div class="dashboard-container q-console">
<?php include '../includes/page-header.php'; ?>

<div class="q-openbar is-loading" id="openBar">
    <div class="ob-status" role="status">
        <span class="ob-dot" aria-hidden="true"></span>
        <strong class="ob-text" id="openBarText">Checking ticket intake</strong>
        <span class="ob-sub" id="openBarSub"></span>
    </div>
    <button type="button" class="btn btn-sm btn-danger ob-action" id="btnCutOff" style="display:none;"><i class="fas fa-lock"></i> Cut off now</button>
    <button type="button" class="btn btn-sm btn-success ob-action" id="btnReopen" style="display:none;"><i class="fas fa-unlock"></i> Reopen</button>
</div>

<!-- Counts -->
<div class="q-strip">
    <div class="q-metric is-waiting">
        <span class="q-metric-icon" aria-hidden="true"><i class="fas fa-hourglass-half"></i></span>
        <div class="q-label">Waiting</div>
        <div class="q-value" id="stat-waiting">0</div>
    </div>
    <div class="q-metric is-serving">
        <span class="q-metric-icon" aria-hidden="true"><i class="fas fa-bullhorn"></i></span>
        <div class="q-label">Now serving</div>
        <div class="q-value" id="stat-serving">0</div>
    </div>
    <div class="q-metric is-done">
        <span class="q-metric-icon" aria-hidden="true"><i class="fas fa-circle-check"></i></span>
        <div class="q-label">Completed today</div>
        <div class="q-value" id="stat-completed">0</div>
    </div>
    <div class="q-metric is-noshow">
        <span class="q-metric-icon" aria-hidden="true"><i class="fas fa-user-slash"></i></span>
        <div class="q-label">No-shows</div>
        <div class="q-value" id="stat-no_show">0</div>
    </div>
</div>

<!-- All windows at a glance -->
<section class="q-windows panel" aria-labelledby="queueWindowsTitle">
    <div class="panel-toolbar">
        <h2 class="panel-title" id="queueWindowsTitle"><i class="fas fa-table-columns" aria-hidden="true"></i> Service windows</h2>
    </div>
    <div class="win-strip" id="winStrip"></div>
</section>

<!-- Serving + waiting, side by side -->
<div class="q-split">

<!-- Now serving -->
<div class="panel" id="nowServingBody">
    <div class="panel-toolbar">
        <h2 class="panel-title"><i class="fas fa-bullhorn" aria-hidden="true"></i> Now serving</h2>
        <span class="q-window-badge" id="nsWinLabel"></span>
    </div>

    <div class="q-window">
        <label for="windowSelect">Working window</label>
        <select id="windowSelect">
            <option value="1">1 &middot; Service &middot; Priority</option>
            <option value="2">2 &middot; Service &middot; Student</option>
            <option value="3">3 &middot; Claim &middot; Priority</option>
            <option value="4">4 &middot; Claim &middot; Student</option>
        </select>
    </div>

    <div id="nsEmpty" class="q-idle">
        <span class="q-empty-icon" aria-hidden="true"><i class="fas fa-bullhorn"></i></span>
        <p>No one at the window</p>
        <span>Call the next ticket to start serving</span>
        <button class="btn btn-primary" id="btnCallNext"><i class="fas fa-forward"></i> Call Next</button>
    </div>

    <div id="nsContent" style="display:none">
        <div class="q-serving">
            <div class="q-ticket">
                <div class="q-ticket-no" id="nsNumber">000</div>
                <div class="q-ticket-cap">Ticket</div>
            </div>
            <div class="q-who">
                <div class="q-who-name" id="nsName">&mdash;</div>
                <div class="q-who-meta">ID <span id="nsNumber2">&mdash;</span> &middot; <span id="nsCourse">&mdash;</span></div>
                <div class="q-when" id="nsElapsed"></div>
                <p class="q-parent-check" id="nsParentCheck" hidden><i class="fas fa-id-card" aria-hidden="true"></i> Ask for the parent or guardian’s valid ID.</p>
                <div class="q-serving-actions">
                    <button class="btn btn-success" id="nsComplete"><i class="fas fa-check"></i> Complete</button>
                    <button class="btn btn-danger" id="nsSkip"><i class="fas fa-forward"></i> Skip</button>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- Waiting line -->
<div class="panel q-waiting">
    <div class="panel-toolbar">
        <h2 class="panel-title" id="waitingTitle"><i class="fas fa-list-ol" aria-hidden="true"></i> Waiting line</h2>
    </div>
    <div class="table-responsive" role="region" aria-labelledby="waitingTitle" tabindex="0">
    <table class="table q-queue-table">
        <thead><tr>
            <th scope="col">Ticket</th><th scope="col">Student</th><th scope="col">Lane</th><th scope="col">Wait</th><th scope="col" class="q-row-action"><span class="q-sr-only">Action</span></th>
        </tr></thead>
        <tbody id="waitingBody">
            <tr class="q-empty-row"><td colspan="5"><div class="q-table-empty"><p>Loading waiting tickets…</p></div></td></tr>
        </tbody>
    </table>
    </div>
</div>

</div>

<!-- HISTORY -->
<div class="panel">
    <div class="panel-toolbar">
        <h2 class="panel-title" id="queueHistoryTitle"><i class="fas fa-clock-rotate-left" aria-hidden="true"></i> Ticket history</h2>
        <div class="date-nav">
            <button type="button" class="dn-btn" id="histPrev" title="Previous day" aria-label="Previous day"><i class="fas fa-chevron-left"></i></button>
            <input type="date" id="histDate" class="dn-input" aria-label="History date">
            <button type="button" class="dn-btn" id="histNext" title="Next day" aria-label="Next day"><i class="fas fa-chevron-right"></i></button>
            <button type="button" class="dn-today" id="histToday">Today</button>
        </div>
    </div>
    <div class="table-responsive" role="region" aria-labelledby="queueHistoryTitle" tabindex="0">
    <table class="table q-history-table">
        <thead><tr><th>Number</th><th>Student</th><th>Lane</th><th>Status</th><th>Served At</th></tr></thead>
        <tbody id="completedBody">
            <tr class="q-empty-row"><td colspan="5"><div class="q-table-empty"><p>Loading history…</p></div></td></tr>
        </tbody>
    </table>
    </div>
</div>

</div>
</main>

<!-- Queue settings: opening hours + daily tap caps -->
<div class="modal-overlay q-dialog" id="dayModal">
    <div class="modal-content" role="dialog" aria-modal="true" aria-labelledby="dayTitle">
        <div class="modal-header">
            <h2 id="dayTitle"><i class="fas fa-sliders" aria-hidden="true"></i> Queue settings</h2>
            <button type="button" class="modal-close" aria-label="Close queue settings" onclick="window.queueCloseDay()"><i class="fas fa-times"></i></button>
        </div>
        <div class="modal-body">
            <p class="day-lead">Set when the kiosk issues tickets and how many it can issue each day.</p>

            <div class="day-grid">
                <div class="form-group">
                    <label for="dayOpens">Opens</label>
                    <input type="time" id="dayOpens" class="form-control" value="08:00">
                </div>
                <div class="form-group">
                    <label for="dayCloses">Closes</label>
                    <input type="time" id="dayCloses" class="form-control" value="17:00">
                </div>
            </div>

            <label class="day-check">
                <input type="checkbox" id="dayEnabled" checked>
                <span>
                    <b>Use these hours</b>
                    <small>Untick for an open-ended queue with no cut-off.</small>
                </span>
            </label>

            <div class="day-rule"><span>Daily capacity</span></div>

            <div class="day-grid">
                <div class="form-group">
                    <label for="dayMaxDaily">Maximum tickets per day</label>
                    <input type="number" id="dayMaxDaily" class="form-control" min="0" step="1" value="0" placeholder="0 = unlimited">
                    <small class="form-text">Enter 0 for unlimited tickets.</small>
                </div>
            </div>
            <p class="day-note"><i class="fas fa-circle-info" aria-hidden="true"></i> <span id="dayIssuedNote"></span></p>
        </div>
        <div class="modal-footer">
            <button class="btn btn-light" onclick="window.queueCloseDay()">Cancel</button>
            <button class="btn btn-primary" id="daySave"><i class="fas fa-check"></i> Save settings</button>
        </div>
    </div>
</div>

<!-- Skip Confirm Modal -->
<div class="modal-overlay q-dialog q-dialog-skip" id="skipModal">
    <div class="modal-content" role="dialog" aria-modal="true" aria-labelledby="skipTitle"><div class="modal-header"><h2 id="skipTitle"><i class="fas fa-forward" aria-hidden="true"></i> Skip ticket</h2><button type="button" class="modal-close" aria-label="Close skip confirmation" onclick="window.queueCloseSkip()"><i class="fas fa-times"></i></button></div>
    <div class="modal-body">
        <p class="q-confirm-copy" id="skipMsg">Mark <strong id="skipName">—</strong> as no-show and call the next ticket?</p>
        <p class="day-lead">Use this when the student is not present or failed to comply within 5 minutes.</p>
    </div>
    <div class="modal-footer">
        <button class="btn btn-light" id="skipCancel">Cancel</button>
        <button class="btn btn-danger" id="skipConfirm"><i class="fas fa-forward"></i> Skip &amp; Next</button>
    </div>
    </div>
</div>

<?php include '../includes/footer.php'; ?>
