<?php
// ============================================================
//  AI/INSIGHTS.PHP
//  Intelligent Analytics and Reports
//
//  The core AI function of the registrar system:
//    structured dashboard → historical comparison → AI interpretation
//    → printable executive report.
//
//  Layout reuses the dashboard's own classes (css/dashboard.css is
//  loaded globally by includes/header.php) so the two pages stay
//  visually identical: .header/.title, .stats-grid/.stat-card,
//  .chart-grid/.chart-card.
// ============================================================

require_once __DIR__ . '/../shared/security_headers.php';
require_once __DIR__ . '/../shared/session_config.php';

if (!isLoggedIn()) {
    header('Location: ../login.php');
    exit;
}

require_once __DIR__ . '/../shared/config.php';
require_once __DIR__ . '/../shared/database.php';
require_once __DIR__ . '/../shared/analytics.php';

// Registrar analytics is staff work — student accounts are
// bounced the same way requireRole() does it, just with the extra roles
// this page allows (admin, registrar, staff).
if (!in_array(getCurrentUserRole(), aiInsightRoles(), true)) {
    header('Location: ../dashboard.php?error=access_denied');
    exit;
}

$period      = aiInsightPeriodFromRequest();
$build       = aiInsightBuild($period);
$cards       = $build['cards'];
$charts      = $build['charts'];
$currentYear = (int) date('Y');

// Trend badge glyph per direction.
$trendIcon = ['up' => 'fa-arrow-up', 'down' => 'fa-arrow-down', 'flat' => 'fa-minus'];

$page_title = 'Intelligent Analytics and Reports';
$body_page = 'insights';
$APP_ROOT   = '../';
$ACTIVE_NAV = 'insights';
// Footer wiring: Chart.js CDN + this page's frontend logic.
$use_chart = true;
// bcp-letterhead.js first: insights.js calls BCPPrint.printDocument() at
// click time, but load order still matters for clarity and for any future
// top-level call. footer.php cache-busts each by mtime.
$page_scripts = ['bcp-letterhead.js', 'insights.js'];

include '../includes/header.php';
include '../includes/sidebar.php';
?>
<style>
/* ============================================================
   Intelligent Analytics — registrar-blue layer.
   Mirrors registrar/guardians.php and registrar/academic-history.php:
   same header, same connected metric strip, same panel/toolbar band.
   Scoped to body[data-page="insights"].

   The chart series colours come from shared/analytics.php and are
   shared with the dashboard, so they are deliberately NOT redefined
   here. Only the neutral chrome (type, grid, tick colour) is aligned.
   ============================================================ */
body[data-page="insights"]{background:#f5f7fb;color:#0f172a}

body[data-page="insights"] .stats-grid.ins-stats{
    display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:0;
    margin:0 0 16px;background:#fff;border:1px solid #dbeafe;border-radius:16px;
    box-shadow:0 6px 22px rgba(15,23,42,.04);overflow:hidden;
}
body[data-page="insights"] .ins-stat{
    position:relative;background:transparent;border:0;border-radius:0;
    padding:17px 20px 15px;border-right:1px solid #e2e8f0;
    box-shadow:none;transition:none;margin:0;
}
body[data-page="insights"] .ins-stat:last-child{border-right:0}
body[data-page="insights"] .ins-stat::after{
    content:"";position:absolute;left:20px;right:20px;bottom:0;height:3px;background:#dbeafe;
}
body[data-page="insights"] .ins-stat:hover{
    transform:none;box-shadow:none;border-color:transparent;background:transparent;
}
body[data-page="insights"] .ins-stat.tone-blue::after{background:#1d4ed8}
body[data-page="insights"] .ins-stat.tone-green::after{background:#16a34a}
body[data-page="insights"] .ins-stat.tone-yellow::after{background:#d97706}
body[data-page="insights"] .ins-stat.tone-purple::after{background:#7c3aed}
body[data-page="insights"] .ins-stat .stat-top{
    display:flex;align-items:center;justify-content:space-between;gap:8px;
    margin:0 0 6px;min-height:20px;
}
body[data-page="insights"] .ins-stat .stat-trend{
    display:inline-flex;align-items:center;gap:4px;padding:2px 8px;border-radius:999px;
    font-size:10.5px;font-weight:700;line-height:1.5;white-space:nowrap;
}
body[data-page="insights"] .ins-stat .stat-trend i{font-size:9px}
body[data-page="insights"] .ins-stat .stat-trend.up{color:#15803d;background:#dcfce7}
body[data-page="insights"] .ins-stat .stat-trend.down{color:#b91c1c;background:#fee2e2}
body[data-page="insights"] .ins-stat .stat-trend.flat{color:#64748b;background:#f1f5f9}
body[data-page="insights"] .ins-stat .stat-value{
    font-size:28px;font-weight:800;line-height:1.1;color:#0f172a;
    font-variant-numeric:tabular-nums;
}
body[data-page="insights"] .ins-stat .stat-label{
    color:#64748b;font-size:10px;font-weight:800;letter-spacing:.07em;
    text-transform:uppercase;margin-top:2px;line-height:1.3;
}
body[data-page="insights"] .ins-stat .stat-footer{
    display:flex;align-items:center;gap:6px;margin-top:11px;padding-top:9px;
    border-top:1px solid #f1f5f9;font-size:11px;color:#64748b;line-height:1.4;
}
body[data-page="insights"] .ins-stat .stat-footer .dot{width:6px;height:6px;flex:0 0 6px;border-radius:50%}
body[data-page="insights"] .ins-stat .stat-footer .dot.green{background:#16a34a}
body[data-page="insights"] .ins-stat .stat-footer .dot.purple{background:#7c3aed}
body[data-page="insights"] .ins-stat .stat-footer .dot.blue{background:#2563eb}
body[data-page="insights"] .ins-stat .stat-footer .dot.yellow{background:#d97706}
body[data-page="insights"] .ins-stat .stat-footer .dot.red{background:#dc2626}
body[data-page="insights"] .ins-stat .stat-footer-text{
    font-size:11px;color:#64748b;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;
}

/* ── Chart cards ──────────────────────────────────
   The card header becomes the same #f8faff band the list
   pages use as a toolbar, so charts and lists share a spine. */
body[data-page="insights"] .chart-card{
    background:#fff;border:1px solid #dbeafe;border-radius:16px;
    box-shadow:0 6px 22px rgba(15,23,42,.04);overflow:hidden;padding:0;
}
body[data-page="insights"] .chart-card:hover{
    transform:none;box-shadow:0 6px 22px rgba(15,23,42,.04);border-color:#dbeafe;
}
body[data-page="insights"] .chart-card .card-header{
    display:flex;align-items:flex-start;justify-content:space-between;gap:14px;
    /* dashboard.css sets flex-wrap:wrap + margin-bottom on this element.
       Left alone, the period badge wraps to a second line inside the
       narrow 1fr column and the stale 22px margin opens a gap under the
       band. Pin the header to one row and let the title shrink instead. */
    flex-wrap:nowrap;margin:0;
    padding:15px 20px;background:#f8faff;border-bottom:1px solid #e2e8f0;
}
body[data-page="insights"] .chart-card .card-header > div{min-width:0}
body[data-page="insights"] .chart-card .card-title{
    display:flex;align-items:center;gap:9px;font-size:15px;font-weight:800;
    color:#0d1b2e;letter-spacing:-.3px;margin:0;
}
body[data-page="insights"] .chart-card .card-title i{color:#2563eb;font-size:14px}
body[data-page="insights"] .chart-card .card-subtitle{
    margin:4px 0 0;font-size:11.5px;color:#64748b;line-height:1.45;
}
body[data-page="insights"] .chart-card .card-badge{
    flex:0 0 auto;padding:3px 10px;border-radius:999px;background:#e0ecff;
    color:#1d4ed8;font-size:11px;font-weight:800;letter-spacing:0;
    font-variant-numeric:tabular-nums;white-space:nowrap;
}
body[data-page="insights"] .chart-card .card-body{padding:18px 20px 20px;background:#fff}
/* Eight ranked rows need more room than the shared 280px default. */
body[data-page="insights"] .ai-program-body{height:330px}
body[data-page="insights"] .ai-program-empty{
    display:none;flex-direction:column;align-items:center;justify-content:center;
    height:100%;text-align:center;padding:0 16px;
}
body[data-page="insights"] .ai-program-empty.is-empty{display:flex}
body[data-page="insights"] .ai-program-empty i{font-size:26px;color:#cbd5e1;margin-bottom:11px}
body[data-page="insights"] .ai-program-empty p{margin:0 0 5px;font-size:13.5px;font-weight:600;color:#64748b}
body[data-page="insights"] .ai-program-empty span{
    font-size:11.5px;color:#94a3b8;line-height:1.5;max-width:290px;
}
body[data-page="insights"] .chart-grid{gap:16px}
/* Cards size to their own content; a short card stretched to match a
   taller neighbour reads as a broken panel with dead space inside it. */
body[data-page="insights"] .chart-grid{align-items:start}
body[data-page="insights"] .chart-grid.pie-first{grid-template-columns:1fr 2fr}

/* ── RFID card: doughnut + activity trend stacked ── */
body[data-page="insights"] .ai-rfid-body{height:auto !important;display:flex;flex-direction:column;gap:18px}
body[data-page="insights"] .ai-mini-chart{position:relative;height:150px}
body[data-page="insights"] .ai-mini-label{
    font-size:10px;font-weight:800;letter-spacing:.07em;text-transform:uppercase;
    color:#64748b;margin-bottom:8px;
}
body[data-page="insights"] .ai-empty-note{font-size:12px;color:#94a3b8;text-align:center;padding:16px 8px}

/* ── AI ANALYSIS REPORT ──
   The report is a printable artifact with its own section colours, so it
   is left largely alone — only the shell is brought into the system. */
body[data-page="insights"] .ai-report-card .card-body{height:auto}
body[data-page="insights"] .ai-report-actions{display:flex;gap:8px;align-items:center;flex-wrap:wrap}
body[data-page="insights"] .ai-report-empty{text-align:center;padding:48px 20px;color:#94a3b8}
body[data-page="insights"] .ai-report-empty i{font-size:34px;color:#cbd5e1;display:block;margin-bottom:12px}
body[data-page="insights"] .ai-report-empty p{margin:0 0 4px;font-weight:600;color:#64748b;font-size:14px}
body[data-page="insights"] .ai-report-empty span{font-size:12px}
body[data-page="insights"] .ai-report-loading{display:none;text-align:center;padding:48px 20px}
body[data-page="insights"] .ai-report-loading .spinner{
    width:38px;height:38px;border:3px solid #e2e8f0;border-top-color:#2563eb;
    border-radius:50%;animation:ai-spin .8s linear infinite;margin:0 auto 12px;
}
@keyframes ai-spin{to{transform:rotate(360deg)}}
body[data-page="insights"] .ai-report-error{
    display:none;background:#fef2f2;border:1px solid #fecaca;color:#b91c1c;
    border-radius:12px;padding:12px 16px;font-size:13px;margin-bottom:14px;
    /* A failed request is reported as plain text and includes paragraphs and a
       quoted excerpt from the server. Collapsing that into one run-on line
       makes it unreadable, and whitespace collapsing in the excerpt is done
       in JS where the text is built, not by the browser. */
    white-space:pre-wrap;
}
/* The DEGRADED banner.
   Amber rather than red, because the request did not fail - it succeeded and
   returned correct figures. What is missing is a capability, not the data.

   This exists because the previous design answered a dead gateway with a
   well-formed three-section report assembled by string concatenation, sitting
   under a badge that read "AI". It looked exactly like a successful model
   call. The failure mode was not an error, it was PLAUSIBLE OUTPUT - so the
   fix is to make the absence impossible to miss, not to style it as a hint. */
body[data-page="insights"] .ai-report-unavailable{
    display:none;background:#fffbeb;border:1px solid #fcd34d;
    border-left:4px solid #d97706;color:#78350f;
    border-radius:12px;padding:14px 16px;font-size:13.5px;margin-bottom:16px;
}
body[data-page="insights"] .ai-report-unavailable strong{display:block;font-size:13px;margin-bottom:5px}
body[data-page="insights"] .ai-report-unavailable code{
    font-family:'JetBrains Mono',ui-monospace,monospace;font-size:11.5px;
    display:block;margin-top:7px;color:#92400e;word-break:break-word;
}
/* The measured figures.
   Deliberately NOT styled like the report. No section cards, no numbered
   headings, a monospaced slab on flat grey: it should look like a ledger
   extract, because that is what it is. If the figures ever share a visual
   language with the narrative, a reader cannot tell which one a model wrote -
   which is the entire mistake this block was split out to prevent. */
body[data-page="insights"] .ai-report-figures{
    display:none;margin-top:30px;border:1px solid #e2e8f0;border-radius:12px;
    background:#f8fafc;overflow:hidden;
    /* An appendix is not the next paragraph. The 6px solid cap over the
       hairline is the visual full stop between the model's argument and
       the numbers it was derived from. */
    border-top:3px solid #7694bd;
}
body[data-page="insights"] .ai-report-figures-head{
    display:flex;align-items:center;gap:9px;padding:11px 16px;
    background:#eef2f7;border-bottom:1px solid #e2e8f0;
    font-size:11px;font-weight:700;letter-spacing:.05em;text-transform:uppercase;
    color:#475569;
}
body[data-page="insights"] .ai-report-figures-head i{color:#64748b;font-size:12px}
body[data-page="insights"] .ai-report-figures-body{
    padding:14px 16px;font-size:12.5px;line-height:1.75;color:#334155;
    font-family:'JetBrains Mono',ui-monospace,SFMono-Regular,Menlo,monospace;
    white-space:pre-wrap;word-break:break-word;
    /* The ledger can be 40+ lines. Pinned to a readable measure so the
       monospace columns still line up for comparison instead of running
       the full dashboard width. */
    max-width:78ch;
}
body[data-page="insights"] .ai-report-meta{
    display:none;align-items:center;gap:10px;flex-wrap:wrap;margin-bottom:14px;
    font-size:12px;color:#64748b;
}
body[data-page="insights"] .ai-source-badge{
    font-size:11px;font-weight:700;padding:4px 10px;border-radius:999px;
    background:#ecfdf5;color:#047857;
}
body[data-page="insights"] .ai-source-badge.is-fallback{background:#fef3c7;color:#b45309}
body[data-page="insights"] .ai-report-output{
    max-width:min(76ch, 100%);margin-inline:auto;
    font-size:14px;line-height:1.7;color:#1e293b;
}
/* ── The seven sections ──────────────────────────────────────────
   These were seven bordered cards stacked on each other. At the old
   length that read fine. The report is now 700-1000 words across seven
   sections, and seven identical boxes became a wall: the eye took in
   chrome instead of argument, and every section looked equally
   important, which is exactly what a sequential argument is not.

   So they flow as one continuous brief with a hairline between them.
   The numeral is a LOCATOR - "go back to section 3" - so it is set
   in the mono face at low contrast and every numeral is the same
   colour. The old design cycled blue/teal/purple across the numbers,
   which implies a category that does not exist: section 4 is not a
   different kind of section from section 5.
   Bullets are custom-dotted rather than the default disc so long
   recommendation lists keep a consistent optical weight.
   Measure is capped at 76ch on the column itself - prose meant to be read,
   not a dashboard column scanned. */
body[data-page="insights"] .report-section{
    background:none;border:0;border-radius:0;
    padding:20px 0 6px;margin:0;border-top:1px solid #e2e8f0;
}
body[data-page="insights"] .report-section:first-child{
    border-top:0;padding-top:4px;
}
body[data-page="insights"] .report-section-head{
    display:flex;align-items:baseline;gap:12px;margin-bottom:10px;
}
body[data-page="insights"] .report-section-num{
    flex:0 0 auto;background:none;color:#2563eb;
    font-family:'JetBrains Mono',ui-monospace,SFMono-Regular,Menlo,monospace;
    font-size:11.5px;font-weight:700;letter-spacing:.02em;
    min-width:16px;
}
body[data-page="insights"] .report-section h2{
    font-size:15px;font-weight:700;color:#0f172a;margin:0;
    letter-spacing:-.01em;line-height:1.35;
}
body[data-page="insights"] .report-section p{
    margin:0 0 11px;
}
body[data-page="insights"] .report-section ul{
    margin:0 0 6px;padding:0;list-style:none;
}
body[data-page="insights"] .report-section li{
    margin-bottom:8px;padding-left:15px;position:relative;
}
body[data-page="insights"] .report-section li::before{
    content:"";position:absolute;left:1px;top:.66em;
    width:5px;height:5px;border-radius:50%;background:#cbd5e1;
}
body[data-page="insights"] .report-section strong{color:#0f172a}
body[data-page="insights"] .ai-report-footer{
    display:none;font-size:11px;color:#94a3b8;text-align:center;
    padding:12px 12px 0;border-top:1px dashed #e2e8f0;margin-top:16px;
}
body[data-page="insights"] .ai-report-footer strong{color:#64748b}

/* ── Export dropdown (mirrors the masterlist export menu) ── */
body[data-page="insights"] .ai-export-wrap{position:relative}
body[data-page="insights"] .ai-export-menu{
    display:none;position:absolute;top:100%;right:0;z-index:50;background:#fff;
    border:1px solid #e2e8f0;border-radius:12px;box-shadow:0 12px 30px rgba(15,23,42,.12);
    min-width:180px;padding:5px;margin-top:6px;
}
body[data-page="insights"] .ai-export-menu a{
    display:block;padding:8px 12px;font-size:12px;font-weight:600;
    color:#1e293b;text-decoration:none;border-radius:7px;
}
body[data-page="insights"] .ai-export-menu a:hover{background:#f1f5f9}
body[data-page="insights"] .ai-export-menu.is-open{display:block}

@media (prefers-reduced-motion:reduce){
    body[data-page="insights"] .ins-stat{transition:none}
    body[data-page="insights"] .chart-card{transition:none}
}

.ins-workspace {
    --ins-line:#d3e0f3;
    --ins-ink:#142d53;
    --ins-muted:#506785;
    --ins-blue:#1855c5;
    container:insights / inline-size;
}
.ins-workspace :is(button,a,select):focus-visible { outline:2px solid var(--ins-blue); outline-offset:2px; }
.ins-toolbar {
    display:flex; flex-wrap:wrap; align-items:center; gap:12px 16px;
    padding:14px 16px; margin-bottom:20px; border:1px solid var(--ins-line);
    border-radius:14px; background:#fff; box-shadow:0 4px 14px #213a7210;
}
.ins-scope { display:flex; align-items:center; flex:1 1 190px; gap:10px; }
.ins-scope h2,.ins-section-head h2 { margin:0; color:var(--ins-ink); font-size:16px; font-weight:750; }
.ins-scope p { margin:3px 0 0; color:var(--ins-muted); font-size:12px; }
.ins-period-icon,.ins-stat-icon { display:grid; place-items:center; flex:0 0 38px; height:38px; border-radius:9px; color:#184eb7; background:#e8efff; }
.period-control { display:grid; grid-template-columns:minmax(104px,1fr) minmax(75px,.66fr); gap:4px 8px; min-width:0; }
.period-control label { grid-row:1; color:var(--ins-muted); font-size:11px; font-weight:700; }
.period-control select,.period-control .bcp-select { grid-row:2; width:100%; min-width:0; }
.period-control select { box-sizing:border-box; min-height:42px; padding:6px 8px; border:1px solid var(--ins-line); border-radius:8px; color:var(--ins-ink); background:#fff; font:inherit; }
.period-control.is-busy { opacity:.65; }
.ins-report-link { box-sizing:border-box; min-height:42px; margin-top:16px; }
.ins-period-error { flex:1 1 100%; margin:0; padding:8px 10px; border-radius:8px; background:#fff0f2; color:#932539; font-size:13px; }
.ins-section-head { display:flex; align-items:center; justify-content:space-between; flex-wrap:wrap; gap:6px 12px; margin:18px 0 9px; }
.ins-section-head > span { color:var(--ins-muted); font-size:12px; font-weight:650; }
body[data-page="insights"] .ins-stat { min-width:0; padding:12px 14px 14px; }
body[data-page="insights"] .ins-stat::after { left:14px; right:14px; }
.ins-stat .ins-stat-icon { flex-basis:32px; height:32px; font-size:14px; }
.ins-stat.tone-green .ins-stat-icon { background:#e1f6eb; color:#0f6a46; }
.ins-stat.tone-yellow .ins-stat-icon { background:#fff1d9; color:#85500d; }
.ins-stat.tone-purple .ins-stat-icon { background:#f0eaff; color:#6332a7; }
body[data-page="insights"] .ins-stat .stat-footer-text { color:var(--ins-muted); white-space:normal; overflow-wrap:anywhere; }
body[data-page="insights"] .ins-stat:hover { border-right-color:#e2e8f0; }
body[data-page="insights"] .ins-workspace .chart-grid { grid-template-columns:minmax(0,1fr) minmax(0,1fr); align-items:stretch; margin-bottom:18px; }
body[data-page="insights"] .ins-workspace .chart-grid.pie-first { grid-template-columns:minmax(0,2fr) minmax(0,3fr); }
.ins-workspace .chart-grid .chart-card { display:flex; flex-direction:column; min-width:0; }
body[data-page="insights"] .ins-workspace .chart-card .card-header { min-height:60px; box-sizing:border-box; align-items:center; flex-wrap:wrap; padding:12px 15px; background:#f2f6fd; }
body[data-page="insights"] .ins-workspace .chart-card .card-subtitle { color:var(--ins-muted); }
body[data-page="insights"] .ins-workspace .chart-card .card-body { padding:13px 15px 15px; }
body[data-page="insights"] .ins-workspace .chart-grid .card-body { box-sizing:border-box; height:300px; flex:1 0 300px; min-height:0; }
body[data-page="insights"] .ins-workspace .ins-activity .ai-rfid-body { display:grid; grid-template-columns:minmax(0,1fr); align-content:center; gap:10px; }
body[data-page="insights"] .ins-workspace .ai-mini-chart { height:105px; }
body[data-page="insights"] .ins-workspace .ai-mini-label { margin-bottom:3px; }
.ins-workspace .ai-mini-chart:has(.ai-empty-note[style*="block"]) canvas { visibility:hidden; }
body[data-page="insights"] .ins-workspace .ai-mini-chart .ai-empty-note { position:absolute; inset:auto 0; top:35%; padding:0; color:var(--ins-muted); }
body[data-page="insights"] .ins-workspace .ai-program-empty :is(p,span) { color:var(--ins-muted); }
body[data-page="insights"] .ins-workspace .ai-program-empty i { color:var(--ins-blue); }
.ins-workspace #insight-report { scroll-margin-top:12px; margin:22px 0 0; }
body[data-page="insights"] .ins-workspace .ai-report-card .card-header { gap:10px; }
.ins-workspace .ai-report-actions .btn { min-height:40px; }
body[data-page="insights"] .ins-workspace .ai-report-empty,
body[data-page="insights"] .ins-workspace .ai-report-loading { border:1px dashed #bdcfea; border-radius:10px; padding:24px 14px; background:#f8faff; color:var(--ins-muted); }
body[data-page="insights"] .ins-workspace .ai-report-empty i { color:var(--ins-blue); font-size:22px; }
body[data-page="insights"] .ins-workspace .ai-report-empty p { color:var(--ins-ink); }
body[data-page="insights"] .ins-workspace .ai-report-output { padding:0; }
body[data-page="insights"] .ins-workspace .report-section { background:#fff; border-color:var(--ins-line); }
body[data-page="insights"] .ins-workspace .ai-report-card .ai-export-menu { right:0; left:auto; }
body[data-page="insights"] .ins-workspace .ai-report-card { overflow:visible; }
body[data-page="insights"] .ins-workspace .ai-report-card .card-header { border-radius:15px 15px 0 0; }
body[data-page="insights"] .ins-workspace .ai-report-card .card-body { border-radius:0 0 15px 15px; }
@container insights (max-width:790px) {
    body[data-page="insights"] .stats-grid.ins-stats { grid-template-columns:repeat(2,minmax(0,1fr)); }
    body[data-page="insights"] .ins-stat:nth-child(2n) { border-right:0; }
    body[data-page="insights"] .ins-stat:nth-child(-n+2) { border-bottom:1px solid var(--ins-line); }
}
@container insights (max-width:640px) {
    body[data-page="insights"] .ins-workspace .chart-grid { grid-template-columns:minmax(0,1fr); }
    body[data-page="insights"] .ins-workspace .chart-grid.pie-first { grid-template-columns:minmax(0,1fr); }
    .ins-toolbar { gap:10px; }
    .ins-scope { flex-basis:100%; }
    .period-control { flex:1 1 180px; }
    .ins-report-link { min-height:44px; }
}
@container insights (max-width:360px) {
    .ins-report-link { margin-top:0; }
    body[data-page="insights"] .ins-stat .stat-top { gap:3px; }
    .ins-stat .ins-stat-icon { flex-basis:27px; height:27px; font-size:12px; }
}
@media (max-width:768px) {
    body[data-page="insights"] main.dashboard-main { margin-left:0!important; width:100%!important; max-width:100%!important; padding:60px 12px 24px; }
}
</style>

<main class="dashboard-main">
    <div class="dashboard-container ins-workspace">

        <?php
        $header_title = $page_title;
        $header_subtitle = 'Registrar analytics';
        $header_description = 'Review monthly trends across student records, document requests, RFID, and queue activity.';
        $header_icon = 'fa-chart-line';
        include '../includes/page-header.php';
        ?>

        <section class="ins-toolbar" aria-label="Reporting controls">
            <div class="ins-scope">
                <span class="ins-period-icon"><i class="fas fa-calendar-days" aria-hidden="true"></i></span>
                <div><h2>Reporting period</h2><p id="insComparison" role="status">Compared with <?= htmlspecialchars($period['prev_label']) ?></p></div>
            </div>
            <div id="periodControl" class="period-control">
                <label for="reportMonth">Month</label>
                <select id="reportMonth">
                    <?php for ($m = 1; $m <= 12; $m++): ?>
                        <option value="<?= $m ?>" <?= $m === $period['month'] ? 'selected' : '' ?>><?= date('F', mktime(0, 0, 0, $m, 1)) ?></option>
                    <?php endfor; ?>
                </select>
                <label for="reportYear">Year</label>
                <select id="reportYear">
                    <?php for ($y = $currentYear; $y >= $currentYear - 4; $y--): ?>
                        <option value="<?= $y ?>" <?= $y === $period['year'] ? 'selected' : '' ?>><?= $y ?></option>
                    <?php endfor; ?>
                </select>
            </div>
            <a href="#insight-report" class="btn btn-light ins-report-link"><i class="fas fa-arrow-down" aria-hidden="true"></i> AI report</a>
            <p id="insPeriodError" class="ins-period-error" role="alert" hidden></p>
        </section>

        <div class="ins-section-head"><h2>Monthly overview</h2><span id="insOverviewPeriod"><?= htmlspecialchars($period['label']) ?></span></div>
        <div class="stats-grid ins-stats dashboard-section" id="statCards">
            <?php foreach ($cards as $card): ?>
                <div class="ins-stat tone-<?= htmlspecialchars($card['tone']) ?>" data-card="<?= htmlspecialchars($card['key']) ?>">
                    <div class="stat-top">
                        <span class="ins-stat-icon"><i class="fas <?= htmlspecialchars($card['icon'] ?? 'fa-chart-simple') ?>" aria-hidden="true"></i></span>
                        <span class="stat-trend <?= htmlspecialchars($card['badge']['dir']) ?>" title="Compared with <?= htmlspecialchars($period['prev_label']) ?>">
                            <i class="fas <?= $trendIcon[$card['badge']['dir']] ?? 'fa-minus' ?>"></i>
                            <span class="stat-trend-text"><?= htmlspecialchars($card['badge']['text']) ?></span>
                        </span>
                    </div>
                    <div class="stat-value"><?= number_format((int) $card['value']) ?></div>
                    <div class="stat-label"><?= htmlspecialchars($card['label']) ?></div>
                    <div class="stat-footer">
                        <span class="dot <?= htmlspecialchars($card['footer']['dot']) ?>"></span>
                        <span class="stat-footer-text"><?= htmlspecialchars($card['footer']['text']) ?></span>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>

        <p id="insChartUnavailable" class="panel" role="status" hidden>Charts could not load. Summary totals and report controls are still available.</p>

        <!-- ── Student Population Overview ─────────────────────── -->
        <div class="ins-section-head"><h2>Student population</h2></div>

        <!-- 1 & 2 · Student status + program distribution -->
        <div class="chart-grid pie-first dashboard-section">
            <div class="chart-card">
                <div class="card-header">
                    <div>
                        <div class="card-title"><i class="fas fa-chart-pie"></i> Student status</div>
                        <div class="card-subtitle">Current academic standing</div>
                    </div>
                    <span class="card-badge">Current</span>
                </div>
                <div class="card-body"><canvas id="statusChart" role="img" aria-label="Student counts by status"></canvas></div>
            </div>
            <div class="chart-card">
                <div class="card-header">
                    <div>
                        <div class="card-title"><i class="fas fa-th-large"></i> Students by program</div>
                        <div class="card-subtitle">Current enrollment, with new students shown in dark blue</div>
                    </div>
                    <span class="card-badge" id="programBadge">Top 8</span>
                </div>
                <div class="card-body ai-program-body">
                    <canvas id="programChart" role="img" aria-label="Student counts by program"></canvas>
                    <div class="ai-program-empty" id="programEmptyNote">
                        <i class="fas fa-graduation-cap"></i>
                        <p>No students on record for this period</p>
                        <span>Program counts appear here once students are assigned a program.</span>
                    </div>
                </div>
            </div>
        </div>

        <div class="ins-section-head"><h2>Registrar activity</h2></div>
        <div class="chart-grid ins-activity dashboard-section">
            <div class="chart-card">
                <div class="card-header">
                    <div>
                        <div class="card-title"><i class="fas fa-file-lines"></i> Document requests</div>
                        <div class="card-subtitle">Requests by document type and workflow stage</div>
                    </div>
                    <span class="card-badge" id="docBadge"><?= htmlspecialchars($period['label']) ?></span>
                </div>
                <div class="card-body"><canvas id="docChart" role="img" aria-label="Document requests by type and stage"></canvas></div>
            </div>
            <div class="chart-card">
                <div class="card-header">
                    <div>
                        <div class="card-title"><i class="fas fa-id-card"></i> RFID cards</div>
                        <div class="card-subtitle" id="rfidSubtitle">Card lifecycle and activity</div>
                    </div>
                    <span class="card-badge" id="rfidBadge">12 Months</span>
                </div>
                <div class="card-body ai-rfid-body">
                    <div>
                        <div class="ai-mini-label">Cards by status</div>
                        <div class="ai-mini-chart">
                            <canvas id="rfidChart" role="img" aria-label="RFID card counts by status"></canvas>
                            <div class="ai-empty-note" id="rfidEmptyNote" style="display:none;">No RFID cards issued yet.</div>
                        </div>
                    </div>
                    <div>
                        <div class="ai-mini-label" id="rfidTrendLabel">Activity — last 12 months</div>
                        <div class="ai-mini-chart"><canvas id="rfidTrendChart" role="img" aria-label="Monthly RFID activity"></canvas></div>
                    </div>
                </div>
            </div>
        </div>

        <!-- ── AI ANALYSIS REPORT ──────────────────────────────── -->
        <section class="chart-card ai-report-card dashboard-section" id="insight-report" aria-labelledby="insightReportTitle">
            <div class="card-header">
                <div>
                    <h2 class="card-title" id="insightReportTitle"><i class="fas fa-wand-magic-sparkles" aria-hidden="true"></i> AI analysis report</h2>
                    <div class="card-subtitle">Summarize the selected month and identify follow-up actions.</div>
                </div>
                <div class="ai-report-actions">
                    <button type="button" class="btn btn-secondary" id="printBtn" style="display:none;">
                        <i class="fas fa-print"></i> Print
                    </button>
                    <div class="ai-export-wrap">
                        <button type="button" class="btn btn-secondary" id="exportBtn" aria-expanded="false" aria-controls="exportMenu" style="display:none;">
                            <i class="fas fa-download"></i> Export <i class="fas fa-caret-down" style="margin-left:4px;"></i>
                        </button>
                        <div class="ai-export-menu" id="exportMenu">
                            <a href="#" id="exportPdf"><i class="fas fa-file-pdf"></i> Export PDF</a>
                            <a href="#" id="exportTxt"><i class="fas fa-file-lines"></i> Export TXT</a>
                        </div>
                    </div>
                    <button type="button" class="btn btn-primary" id="generateBtn"><i class="fas fa-wand-magic-sparkles" aria-hidden="true"></i> Generate AI Insight</button>
                </div>
            </div>
            <div class="card-body">
                <div class="ai-report-error" id="reportError" role="alert"></div>

                <?php // Shown ONLY when the gateway did not answer. Amber, and it
                // is a full block rather than a badge, because the previous
                // version let a template stand in for the model and a reader
                // had no way to know. See aiInsightFiguresMarkdown(). ?>
                <div class="ai-report-unavailable" id="reportUnavailable">
                    <strong>No AI analysis was produced for this period.</strong>
                    Database figures are available below. The AI service did not return an interpretation.
                    <code id="reportUnavailableReason"></code>
                </div>

                <div class="ai-report-meta" id="reportMeta">
                    <span class="ai-source-badge" id="reportSourceBadge">AI-generated</span>
                    <span id="reportMetaText"></span>
                </div>

                <div class="ai-report-empty" id="reportEmpty">
                    <i class="fas fa-chart-simple"></i>
                    <p>No analysis generated yet</p>
                    <span>Choose a reporting period, then select Generate AI Insight.</span>
                </div>

                <div class="ai-report-loading" id="reportLoading" role="status">
                    <div class="spinner"></div>
                    <p style="margin:0;font-size:13px;color:#64748b;" id="reportLoadingText">Analysing registrar data…</p>
                </div>

                <div class="ai-report-output" id="reportOutput" style="display:none;"></div>

                <?php // The measured figures. Always available, always in their
                // own visual language, never wearing the report's headings. ?>
                <div class="ai-report-figures" id="reportFigures">
                    <div class="ai-report-figures-head">
                        <i class="fas fa-table-list" aria-hidden="true"></i>
                        Measured figures
                    </div>
                    <div class="ai-report-figures-body" id="reportFiguresBody"></div>
                </div>

                <div class="ai-report-footer" id="reportFooter">
                    Generated by: <strong>Registrar Information System</strong><br>
                    AI-generated information is provided for administrative reference.
                </div>
            </div>
        </section>

        <!-- Period + chart payload for js/insights.js (first paint is server-rendered) -->
        <script type="application/json" id="insightsData"><?= json_encode([
            'period'    => [
                'month'      => $period['month'],
                'year'       => $period['year'],
                'label'      => $period['label'],
                'prev_label' => $period['prev_label'],
            ],
            'cards'     => $cards,
            'charts'    => $charts,
            'endpoints' => [
                'data'   => '../api/ai-insights-data.php',
                'report' => '../api/ai-insights-report.php',
            ],
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_INVALID_UTF8_SUBSTITUTE) ?></script>

    </div><!-- /.dashboard-container -->
</main>

<?php include '../includes/footer.php'; ?>
