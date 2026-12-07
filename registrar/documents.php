<?php
// ============================================================
//  REGISTRAR/DOCUMENTS.PHP
//  Document requests + desk metrics (no Digital).
//  Filed, prepared and claimed in person at the registrar counter.
// ============================================================

require_once __DIR__ . '/../shared/security_headers.php';
require_once __DIR__ . '/../shared/session_config.php';

if (empty($_SESSION['user_id'])) {
    header('Location: ../login.php');
    exit;
}
requireRole('staff');

require_once __DIR__ . '/../shared/database.php';
require_once __DIR__ . '/../shared/functions.php';
require_once __DIR__ . '/../shared/document_process.php';
require_once __DIR__ . '/../shared/schema.php';
// The request table shows each student's face beside their name, read from
// Digital File Storage - the same photograph the Students page and the View
// modal use. It was rendering a hardcoded coloured circle with the first
// letter of the concatenated name, so "Roldan Tiu" was always "R" and always
// blue. On a counter where several people are waiting and the clerk is
// matching a face to a name, that is the one column that could carry the photo
// for free.
require_once __DIR__ . '/../shared/stored_file.php';

$db = Database::getInstance();

// -- Requests ----------------------------------------------------
//
// Everything this page reads lives behind four queries that name
// columns and tables added by the walk-in migration. On a server
// where migrations/document_walkin_only.sql has not been run they
// do not exist, PDO throws (ERRMODE_EXCEPTION), and the page
// answers a blank 500 - the one failure mode a registrar cannot
// report usefully, because they can only say "it's broken".
//
// So the reads are written to degrade rather than die, and the
// whole load is wrapped: if something still throws, the page says
// what and where, in the browser and in logs/php_errors.log,
// instead of showing nothing at all.
//
// The proper fix remains running the migration. This keeps the
// desk usable in the meantime, which is the difference between a
// missing turnaround target on a clock and no page at all.
$deskLoadError = null;

try {
    // sla_days is the newest of these and the only one named here
    // that no other page reads, which is why this page - and only
    // this page - is the one that dies on an un-migrated server.
    // requirement is treated the same way for the same reason.
    $requests = $db->fetchAll(
        "SELECT dr.*, c.name AS catalog_name, c.sku, c.fee_type, c.base_fee,
                " . db_optional_column('document_catalog', 'requirement', 'c') . ",
                " . db_optional_column('document_catalog', 'sla_days', 'c') . ",
                CONCAT(s.first_name, ' ', s.last_name) AS student_name,
                s.first_name, s.last_name, s.student_number, s.photo,
                " . db_optional_column('students', 'campus', 's') . ",
                " . studentPhotoSelectSql() . " AS photo_path,
                -- Receipt sign-off names. dr.* gives the *_by ids only,
                -- and the panel falls back to the bare id if these are
                -- missing -- an audit line nobody can attribute to a
                -- person is the one thing this column exists to avoid.
                -- LEFT JOIN, not INNER: a receipt verified by a since
                -- deleted account must still render the screenshot.
                uv.full_name AS payment_receipt_verified_by_name,
                uw.full_name AS payment_receipt_waived_by_name
           FROM document_requests dr
           LEFT JOIN document_catalog c ON c.id = dr.catalog_id
           LEFT JOIN students s ON dr.student_id = s.id
           LEFT JOIN users uv ON uv.id = dr.payment_receipt_verified_by
           LEFT JOIN users uw ON uw.id = dr.payment_receipt_waived_by
          WHERE dr.document_status <> 'Draft'
          ORDER BY dr.id DESC"
    );

    // Balances, fetched in one pass rather than per row: the desk loads
    // this on every refresh, and a query per request turns a seven-row
    // table into twenty-one round trips.
    //
    // finance is not a document table at all, so a server can be
    // missing it while every document query still works. Absent means
    // "nobody owes anything", which is the safe direction: the desk
    // under-reports holds rather than inventing them.
    $balanceByStudent = [];
    if (db_table_exists('finance')) {
        foreach ($db->fetchAll('SELECT student_id, balance FROM finance') as $f) {
            $balanceByStudent[(int) $f['student_id']] = (float) $f['balance'];
        }
    }

    // Status events grouped by request.
    $eventsByRequest = [];
    if ($requests && db_table_exists('document_request_events')) {
        $ids = array_map('intval', array_column($requests, 'id'));
        $ph = implode(',', array_fill(0, count($ids), '?'));
        $events = $db->fetchAll(
            "SELECT * FROM document_request_events WHERE request_id IN ($ph) ORDER BY id ASC",
            $ids
        );
        foreach ($events as $ev) {
            $eventsByRequest[(int) $ev['request_id']][] = $ev;
        }
    }

    // ── What the student uploaded ────────────────────────────────
    //
    // The wizard collects the requirement files and the desk could not
    // see a single one of them: the page had no reference to
    // document_request_attachments at all. A clerk was told "ask the
    // student to bring a school ID" for a request where the student had
    // already photographed and uploaded one, which is the one question
    // the upload step exists to answer.
    //
    // Fetched in ONE query for every row, not one per request: the desk
    // reloads on every filter keystroke, and a per-row query turns a
    // twelve-row table into twelve extra round trips.
    $attachmentsByRequest = [];
    if ($requests && db_table_exists('document_request_attachments')) {
        $ids = array_map('intval', array_column($requests, 'id'));
        $ph  = implode(',', array_fill(0, count($ids), '?'));
        foreach ($db->fetchAll(
            "SELECT id, request_id, requirement_code, original_name, file_path,
                    mime_type, size_bytes, uploaded_at
               FROM document_request_attachments
              WHERE request_id IN ($ph)
              ORDER BY uploaded_at ASC, id ASC",
            $ids
        ) as $att) {
            $attachmentsByRequest[(int) $att['request_id']][] = $att;
        }
    }

    // The per-SKU checklist, also in one pass, so the desk can say which
    // items are STILL outstanding rather than only what arrived.
    $checklistByCatalog = [];
    if (db_table_exists('document_type_requirements')) {
        foreach ($db->fetchAll(
            "SELECT catalog_id, code, label, is_required
               FROM document_type_requirements
              WHERE is_active = 1
              ORDER BY catalog_id ASC, sort_order ASC, id ASC"
        ) as $req) {
            $checklistByCatalog[(int) $req['catalog_id']][] = [
                'code'        => (string) $req['code'],
                'label'       => (string) $req['label'],
                'is_required' => (int) $req['is_required'] === 1,
            ];
        }
    }
} catch (Throwable $e) {
    $deskLoadError = $e->getMessage();
    error_log('[documents] desk load failed: ' . $deskLoadError);
}

if ($deskLoadError === null) {
// Attach the derived facts the desk renders from. Both are computed by
// the shared helpers so intake, the API and this page cannot disagree
// about what is holding a request up.
foreach ($requests as &$r) {
    $r['balance']  = $balanceByStudent[(int) ($r['student_id'] ?? 0)] ?? 0.0;
    $r['_blocker'] = doc_blocker($r);
    $r['_age']     = doc_age($r);

    // The paperwork the student supplied, and what is still missing.
    //
    // Derived HERE rather than by calling doc_requirement_state() per
    // row, because that helper runs its own query per request. The desk
    // already has both lists in memory from the two batched queries
    // above, so this is arithmetic over them - and the arithmetic is
    // the same one the helper does, which is why the desk and the
    // student's own wizard agree on what is outstanding.
    $rid  = (int) $r['id'];
    $atts = $attachmentsByRequest[$rid] ?? [];

    // Counted per CHECKLIST ITEM, never per file. A request can carry
    // loose files from the dropzone that belong to no item, and letting
    // those satisfy a requirement would tick a box on an unrelated
    // photograph.
    $haveByCode = [];
    foreach ($atts as $a) {
        $code = (string) ($a['requirement_code'] ?? '');
        if ($code !== '') {
            $haveByCode[$code] = ($haveByCode[$code] ?? 0) + 1;
        }
    }

    $missingItems = [];
    foreach ($checklistByCatalog[(int) ($r['catalog_id'] ?? 0)] ?? [] as $item) {
        if ($item['is_required'] && (int) ($haveByCode[$item['code']] ?? 0) === 0) {
            $missingItems[] = $item['label'];
        }
    }

    $r['_attachments'] = $atts;
    $r['_missing']      = $missingItems;
    // "Awaiting paperwork" is a true statement about a FILISHED request
    // with required items outstanding, and the single most useful thing
    // to surface on a queue: it is the request that will bounce at the
    // counter if nobody chases it.
    $r['_awaiting']     = $missingItems !== []
        && in_array((string) $r['document_status'], ['Filed', 'Pending_Clearance', 'Awaiting_Payment', 'Processing'], true);
}
unset($r);

// Desk-wide counts for the tiles, from the same derivation.
$awaitingPaperwork = 0;
$uploadedTotal     = 0;
foreach ($requests as $r) {
    if (!empty($r['_awaiting'])) $awaitingPaperwork++;
    $uploadedTotal += count($r['_attachments'] ?? []);
}

// -- Read retired event wording in the current language ---------
//
// Event notes are an append-only record: they are written once, at the
// moment something happened, and must not be rewritten afterwards.
// Rewriting them would falsify history, so the desk translates on the
// way out instead.
//
// This matters because the status realignment retired a vocabulary
// that intake still used. A request filed before it carries
// "Request submitted (DOC-?) ? awaiting payment" as its opening line,
// which describes a payment gate the walk-in flow no longer has. Left
// alone, the log contradicts the rail directly above it: the row says
// Preparing, the log below says the request is still waiting to pay.
//
// The stored row is left exactly as written. Only the displayed text
// changes, and only for the phrases that are now actively misleading.
function doc_readable_event_note(array $ev): string
{
    $note = (string) ($ev['note'] ?? '');

    // Phrase-level substitutions, longest first so the more specific
    // wording wins over the general one.
    $map = [
        'Request submitted (' => 'Request filed (',
        '? awaiting payment'  => '? fee due at filing',
        'awaiting payment'    => 'awaiting payment',
        'Awaiting_Payment'    => 'Filed',
    ];
    $out = strtr($note, $map);

    // A note that says nothing useful (the bare status label) is worse
    // than silence, so fall back to the status in plain words.
    if (trim($out) === '' || trim($out) === ($ev['status'] ?? '')) {
        $label = $statusLabel[(string) $ev['status']] ?? str_replace('_', ' ', (string) $ev['status']);
        $out = 'Status changed to ' . $label;
    }
    return $out;
}

// -- Metrics -----------------------------------------------------
//
// Four numbers the desk acts on, chosen because each one changes what
// the clerk does next. "Regular vs Express requests" told them
// nothing actionable and is gone; its slot goes to what is actually
// late, which was previously invisible on this page. The same reasoning
// retired the Express series from the daily-volume chart below.
$blockedCount = 0;
$overdueCount = 0;
$needsAction  = 0;
$oldestDays   = 0.0;
// Held rows, split by what is holding them. Zeroed here so a page render
// that somehow skipped the loop below still cannot emit an undefined
// variable in the tile caption.
$manualHoldCount = 0;
$balanceHoldCount = 0;
foreach ($requests as $r) {
    if (!empty($r['_blocker'])) {
        $blockedCount++;
        // Split the held rows by kind. The tile's caption names the cause,
        // and a caption that asserts "a balance" above a hold a person set
        // sends the clerk after money that was never the problem.
        if (($r['blocked_source'] ?? null) === 'registrar') $manualHoldCount++;
        else $balanceHoldCount++;
    }
    if (!empty($r['_age']['overdue'])) $overdueCount++;
    // The three the desk can actually work on today.
    //
    // NOT doc_actionable_statuses(), which also lists Awaiting_Payment:
    // that one is waiting on the STUDENT, and api/documents.php refuses
    // to start work on it until the receipt is checked. Counting it
    // would put a number on the desk that said the office was behind on
    // requests nobody had paid for yet.
    if (in_array((string) $r['document_status'], ['Filed', 'Pending_Clearance', 'Processing'], true)) {
        $needsAction++;
    }
    $oldestDays = max($oldestDays, (float) $r['_age']['days']);
}

// A request held on a balance is work the desk must clear before it can
// progress. A missing requirement is NOT in this number - it is an ask
// (doc_requirement_note), and counting it here made every document that
// names one look stalled from the moment it was filed.

$tatHours = $db->fetchColumn(
    "SELECT AVG(TIMESTAMPDIFF(HOUR, paid_at, ready_at))
       FROM document_requests
      WHERE ready_at IS NOT NULL AND paid_at IS NOT NULL
        AND document_status <> 'Draft'"
);
$tatHours = $tatHours !== null ? round((float) $tatHours, 1) : null;

$from = preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['from'] ?? '') ? $_GET['from'] : date('Y-m-01');
$to   = preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['to'] ?? '')   ? $_GET['to']   : date('Y-m-d');
$revenueRows = $db->fetchAll(
    "SELECT COALESCE(c.name, dr.document_type) AS doc_name,
            SUM(dr.fee_amount) AS revenue, COUNT(*) AS cnt
       FROM document_requests dr
       LEFT JOIN document_catalog c ON c.id = dr.catalog_id
      WHERE dr.document_status NOT IN ('Rejected', 'Cancelled', 'Draft')
        AND COALESCE(dr.paid_at, dr.request_date) BETWEEN ? AND ?
      GROUP BY c.id, dr.document_type ORDER BY revenue DESC",
    [$from . ' 00:00:00', $to . ' 23:59:59']
);
$revenueTotal = array_sum(array_map(fn($r) => (float) $r['revenue'], $revenueRows));

// Daily volume, last 7 days ? what came in against what is still open.
//
// This was "Express vs Regular". That split cannot draw anything now:
// Express was removed from the product and priority survives only as a
// hidden Regular value the API requires, so every row is Regular and the
// Express series is permanently zero. A legend promising two series with
// one always empty is worse than no legend ? it reads as a rendering
// fault, and it spends the panel on a distinction the clerk cannot act on.
//
// So it now answers the question a counter desk asks every morning: did
// we keep up? Each day stacks the work that has been settled against the
// work still open, and the outstanding remainder is the backlog. One
// series carries meaning on every day, including the empty ones.
// A Draft is excluded entirely, and a Cancelled request counts as
// SETTLED rather than outstanding.
//
// Both exclusions are about the same thing: this chart answers "did we
// keep up?", and neither an abandoned form nor a withdrawn request is
// work the office owes. A draft counted as outstanding is the worst of
// the three errors available here - it would report a backlog nobody
// has asked for, on a day the desk was fully caught up.
$volumeRows = $db->fetchAll(
    "SELECT DATE(request_date) AS d,
            SUM(CASE WHEN document_status IN ('Claimed','Rejected','Cancelled') THEN 1 ELSE 0 END) AS settled,
            SUM(CASE WHEN document_status IN ('Filed','Pending_Clearance','Awaiting_Payment','Processing','Ready','Shipped') THEN 1 ELSE 0 END) AS outstanding
       FROM document_requests
      WHERE request_date >= ?
        AND document_status <> 'Draft'
      GROUP BY DATE(request_date)",
    [date('Y-m-d', strtotime('-6 days')) . ' 00:00:00']
);
$volByDay = [];
foreach ($volumeRows as $v) {
    $volByDay[$v['d']] = [
        'settled'     => (int) $v['settled'],
        'outstanding' => (int) $v['outstanding'],
    ];
}
$days = $settledSeries = $outstandingSeries = [];
for ($i = 6; $i >= 0; $i--) {
    $d = date('Y-m-d', strtotime("-$i days"));
    $days[] = date('M j', strtotime($d));
    $settledSeries[] = $volByDay[$d]['settled'] ?? 0;
    $outstandingSeries[] = $volByDay[$d]['outstanding'] ?? 0;
}

// SELECT * cannot name a column, so it cannot be made tolerant the way the
// query above is: on a server missing sla_days / requirement the keys are
// simply absent from every row, and the New Request modal reads them
// directly. Filled back in as null, which is what an empty requirement
// already means to that form.
$catalog   = db_fill_optional(
    $db->fetchAll("SELECT * FROM document_catalog WHERE is_active = 1 ORDER BY id"),
    'document_catalog',
    ['sla_days', 'requirement']
);
// The student picker must mirror the Student Management module, which lists
// every student row regardless of status. Filtering on `status = 'active'`
// hid anyone whose status is the column default ('enrolled'), plus
// probation / at-risk / loa, so the modal came up empty. Only soft-deleted
// rows are excluded so a request can't be filed for a removed student.
$students  = $db->fetchAll(
    "SELECT s.*, CONCAT(s.first_name,' ',s.last_name) AS name, " . studentPhotoSelectSql() . " AS photo_path
       FROM students s
      WHERE status IS NULL OR status NOT IN ('archived')
      ORDER BY name"
);

// Read from shared/doc_wizard.php rather than kept here, because this
// was the second hand-written copy of the status vocabulary and the two
// had already drifted: the desk knew about Awaiting_Payment and the
// student list did not. Adding Draft and Cancelled to a third copy
// would have fixed one portal and broken the other.
//
// The desk's own wording is kept where it differs on purpose:
// "Waiting on payment" rather than "Awaiting payment", because that is
// what a clerk says at a counter.
require_once __DIR__ . '/../shared/doc_wizard.php';
$statusPill = [];
$statusLabel = [];
foreach (doc_status_meta() as $key => $meta) {
    $statusPill[$key] = [$meta['pill'], $meta['icon']];
    $statusLabel[$key] = $meta['label'];
}
$statusLabel['Awaiting_Payment']  = 'Waiting on payment';
$statusLabel['Pending_Clearance'] = 'Pending Clearance';
$catIcon = [
    'DOC-TOR'     => ['linear-gradient(135deg,#2563eb,#1d4ed8)','fa-file-invoice'],
    'DOC-COE'     => ['linear-gradient(135deg,#16a34a,#15803d)','fa-certificate'],
    'DOC-GM'      => ['linear-gradient(135deg,#0d9488,#0f766e)','fa-handshake-angle'],
    'DOC-DIPLOMA' => ['linear-gradient(135deg,#7c3aed,#6d28d9)','fa-graduation-cap'],
    'DOC-CTC'     => ['linear-gradient(135deg,#4f46e5,#4338ca)','fa-copy'],
    'DOC-HD'      => ['linear-gradient(135deg,#ea580c,#c2410c)','fa-sign-out-alt'],
    'DOC-CD'      => ['linear-gradient(135deg,#db2777,#be185d)','fa-book-open'],
];

$page_title = 'Document Requests';
$page_description = 'Document requests, workflow actions, and performance metrics';
$body_page = 'documents';   // scopes css/docket.css
$APP_ROOT = '../';
$ACTIVE_NAV = 'documents';
$extra_css = ['documents.css'];
$use_chart = true;
// Loads js/documents.js, which builds the revenue and daily-volume
// charts from the canvases' data-attributes.
//
// This was simply missing, and the failure was silent: Chart.js still
// loaded (so $use_chart did its job and nothing 404'd), the page had
// two correctly-populated <canvas> elements sitting in correctly-sized
// 230px wrappers, and the only symptom was two blank boxes. Chart.js is
// only a library ? without this line nothing ever calls it, and the
// canvas keeps its default 300x150 backing store.
$page_scripts = ['documents.js'];
} // end: the desk only renders when its data loaded

// -- The one thing the desk must never do -----------------------
//
// Fail with a sentence, not with a blank window.
//
// This branch exists because a blank 500 is not a bug report. The
// registrar sees white, cannot tell what broke, and the only copy
// of the reason is a line in a log file on a server they do not
// have access to. A named cause and the command that fixes it is
// something they can act on or forward.
//
// Still a 500 - the desk genuinely cannot do its job without these
// rows - but an honest one.
if ($deskLoadError !== null) {
    http_response_code(500);
    $page_title       = 'Document Requests';
    $page_description = 'Document requests, workflow actions, and performance metrics';
    $body_page        = 'documents';   // scopes css/docket.css
    $APP_ROOT         = '../';
    $ACTIVE_NAV       = 'documents';
    $extra_css        = ['documents.css'];
    $deskErrorDetail  = $deskLoadError;
    unset($use_chart, $page_scripts);
    include '../includes/header.php';
    include '../includes/sidebar.php';
    ?>
    <link rel="stylesheet" href="../css/document-reference.css?v=20261117">
<main class="dashboard-main document-workspace">
      <div class="dashboard-container">
        <div class="panel" style="border:1px solid #fecaca;background:#fff;border-radius:16px;padding:26px 28px;box-shadow:0 8px 24px rgba(15,23,42,.045);max-width:760px">
          <div style="display:flex;gap:14px;align-items:flex-start">
            <i class="fa-solid fa-triangle-exclamation" style="font-size:26px;color:#dc2626;margin-top:2px"></i>
            <div>
              <h1 style="margin:0 0 8px;font-size:20px;font-weight:800;color:#7f1d1d">The desk could not load its requests</h1>
              <p style="margin:0 0 14px;font-size:13px;line-height:1.6;color:#475569">
                This is a database problem on the server, not something done wrong at this
                terminal. The details are below and have also been written to
                <code>logs/php_errors.log</code>.
              </p>
              <?php // The raw driver message, verbatim. It is the only thing
                    // that identifies which column or table is missing, and
                    // paraphrasing it is what turns a two-minute fix into an
                    // afternoon. It carries no user data - only schema. ?>
              <pre style="margin:0 0 16px;padding:12px 14px;background:#0f172a;color:#e2e8f0;border-radius:10px;font-size:12px;line-height:1.5;overflow-x:auto;white-space:pre-wrap"><?= htmlspecialchars($deskErrorDetail) ?></pre>
              <p style="margin:0;font-size:13px;line-height:1.6;color:#475569">
                Most likely this server is missing a database migration. Applying the ones
                in <code>migrations/</code> fixes it at the source:
              </p>
              <pre style="margin:10px 0 0;padding:12px 14px;background:#f8fafc;border:1px solid #e2e8f0;border-radius:10px;font-size:12px;line-height:1.5;overflow-x:auto">mysql -u USER -p DB_NAME &lt; migrations/document_walkin_only.sql</pre>
            </div>
          </div>
        </div>
      </div>
    </main>
    <?php
    include '../includes/footer.php';
    exit;
}
?>


<?php include '../includes/header.php'; ?>
<?php include '../includes/sidebar.php'; ?>
<?php
$header_title       = 'Document Requests';
$header_subtitle    = 'DOCUMENT SERVICES';
$header_description = 'Review requirements, confirm payments, and keep every request moving toward release.';
$header_icon        = 'fa-file-circle-check';
$header_actions     = '<button type="button" class="btn btn-primary" onclick="openNewRequest()"><i class="fa-solid fa-plus" aria-hidden="true"></i> New request</button>';

?>
<style>
/* Document requests ? registrar-blue system, shared with the other
   registrar modules (Students, Queue, Status Tracker). */
body[data-page="documents"]{background:#f5f7fb;color:#0f172a}
body[data-page="documents"] .dashboard-main{padding:24px clamp(18px,2.5vw,38px) 48px;background:linear-gradient(180deg,#eef4ff 0,#f8faff 300px,#f8faff 100%);min-height:auto}

/* -- Header --------------------------------------------- */
.dq-head{display:flex;align-items:flex-end;justify-content:space-between;gap:20px;flex-wrap:wrap;margin:0 0 16px;padding:25px 27px;border:1px solid #c7d7fe;border-radius:19px;background:linear-gradient(120deg,#eff6ff,#fff 68%);box-shadow:0 10px 30px rgba(37,99,235,.08)}
.dq-kicker{display:flex;align-items:center;gap:7px;margin-bottom:7px;color:#1d4ed8;font-size:10.5px;font-weight:800;letter-spacing:.08em;text-transform:uppercase}
.dq-head h1{margin:0 0 5px;font-size:28px;line-height:1.1;letter-spacing:-.03em;color:#172554}
.dq-head p{max-width:640px;margin:0;font-size:12.5px;line-height:1.5;color:#64748b}
.dq-head .header-actions{display:flex;align-items:center;gap:8px;flex-wrap:wrap;justify-content:flex-end}
.dq-head .btn{min-height:36px;font-size:12px}

/* -- Metric strip --------------------------------------- */
.dq-strip{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));margin:0 0 16px;background:#fff;border:1px solid #dbeafe;border-radius:16px;box-shadow:0 6px 22px rgba(15,23,42,.04);overflow:hidden}
.dq-metric{position:relative;padding:18px 20px;border-right:1px solid #e2e8f0}
.dq-metric:last-child{border-right:0}
.dq-metric::after{content:"";position:absolute;left:20px;right:20px;bottom:0;height:3px;background:#dbeafe}
.dq-metric.is-tat::after{background:#1d4ed8}
.dq-metric.is-rev::after{background:#16a34a}
.dq-metric.is-reg::after{background:#64748b}
.dq-metric.is-exp::after{background:#d97706}
.dq-metric .dq-label{font-size:10px;font-weight:800;letter-spacing:.07em;text-transform:uppercase;color:#64748b}
.dq-metric .dq-value{margin-top:6px;font-size:28px;font-weight:800;line-height:1.1;color:#0f172a;font-variant-numeric:tabular-nums;overflow-wrap:anywhere}
.dq-metric .dq-value .dq-unit{font-size:15px;font-weight:700;color:#64748b}
.dq-metric.is-rev .dq-value{color:#15803d}

/* -- Panels --------------------------------------------- */
.dq-split{display:grid;grid-template-columns:1fr 1fr;gap:16px;margin:0 0 16px}
.dq-split>.panel{margin-bottom:0}
body[data-page="documents"] .panel{border:1px solid #dbeafe;border-radius:16px;background:#fff;box-shadow:0 8px 24px rgba(15,23,42,.045);margin-bottom:16px;overflow:hidden}
body[data-page="documents"] .panel-toolbar{display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;padding:13px 18px;background:#f8faff;border-bottom:1px solid #e5e7eb}
body[data-page="documents"] .panel-title{display:flex;align-items:center;gap:8px;padding:0;font-size:13px;font-weight:700;letter-spacing:-.01em;color:#1e293b}
body[data-page="documents"] .panel-title i{color:#2563eb;font-size:12px}
body[data-page="documents"] .table-responsive{margin:0}
body[data-page="documents"] .table{margin:0;width:100%;border-collapse:collapse}
body[data-page="documents"] .table thead th{padding:11px 14px;background:#f8fafc;border-bottom:1px solid #e2e8f0;color:#475569;font-size:10px;font-weight:800;letter-spacing:.05em;text-transform:uppercase;text-align:left;white-space:nowrap}
body[data-page="documents"] .table tbody td{padding:11px 14px;border-bottom:1px solid #f1f5f9;color:#1e293b;font-size:13px;vertical-align:middle}
body[data-page="documents"] .table tbody tr[data-doc]{cursor:pointer}
body[data-page="documents"] .table tbody tr[data-doc]:hover{background:#eff6ff}
body[data-page="documents"] .student-avatar{width:32px;height:32px;font-size:12px}
body[data-page="documents"] .empty-state td{padding:0}
body[data-page="documents"] .dq-empty{display:flex;flex-direction:column;align-items:center;justify-content:center;gap:5px;min-height:220px;padding:34px 20px;text-align:center}
body[data-page="documents"] .dq-empty i{font-size:34px;color:#cbd5e1}
body[data-page="documents"] .dq-empty p{margin:0;font-size:14px;font-weight:600;color:#64748b}
body[data-page="documents"] .dq-empty span{font-size:12.5px;color:#94a3b8}

/* -- Row actions ------------------------------------------------
   A row has exactly ONE forward step and it is the thing the clerk
   came to do, so it is rendered at full strength, always. Nothing
   here is dimmed to signal "secondary" ? that made the primary
   action on every row look disabled, and it only came back on
   :focus-visible, so a mouse user never saw it clearly at all.

   Hierarchy is carried by weight and fill instead:
     primary   filled blue, full opacity   ? the next step
     danger    outline, muted red          ? available, not inviting
   De-emphasis, where it is wanted, is applied to the SECONDARY
   control only (.btn-danger), never to the action itself. */
/* Three controls in this cell, and letting them wrap pushed View onto a
   second line where it read as a footnote to the row rather than a
   control. The column is sized explicitly instead: the forward step
   gets the width it needs, Reject takes what is left, and View spans
   the pair underneath ? where a three-button row would have been too
   cramped to read. */
/* -- The process rail --------------------------------------------
   Where the request is standing in the walk-in run, drawn as a
   lollipop: a dot on each stage, a line running to the next.

   Three earlier revisions were wrong and it is worth recording how,
   because each time I treated this as something to STYLE rather than
   something to REDUCE. Square stamp pads (a costume, not a
   reference); circles on a rule (which is what this is again ? but
   then carrying four words per row); a typographic strip; and a
   tally. The tally was closest to right and still wrong, because a
   count says how many and not which. A lollipop says both: the dot
   is the station, the line is the journey between them.

   Only the CURRENT stage is named. The other three are the same on
   every row, and the "Waiting on" column already carries the state
   in words, so repeating them twenty times cost a line of height to
   say nothing row-specific.

   COLOUR comes from the palette the app already ships in
   registrar.css (.pill.active / .pending / .at-risk / .inactive)
   rather than a private one. An earlier revision invented navy,
   brass and rust, which read as a different product sitting inside
   this one - the same reason those values are wrong is the reason
   they look wrong:
     passed   green  #16a34a   the app's "done" green
     in hand  amber  #b45309   .pill.pending
     held     red    #dc2626   .pill.at-risk
     ahead    grey   #cbd5e1   .pill.inactive, the 200 step
   Amber is reserved for the station actually being worked, so it is
   the only warm mark on the row and the eye lands on it first.

   MOTION: the line inks itself left to right on load, then the dot
   for the current station rises and takes a slow pulse. It runs
   once, never on every row hover - motion here answers "where did
   this start", and repeating it would be noise. Fully disabled
   under prefers-reduced-motion, and the dots are still in their
   final positions, so the rail is legible without the animation. */
.dq-fee{font-weight:700;font-variant-numeric:tabular-nums;color:#334155}
.dq-rail{display:flex;align-items:center;gap:0;margin-top:11px;list-style:none;padding:0;width:max-content;max-width:100%}
/* Each stage owns the line that LEADS to it, so the line and the dot
   that ends it are one element's business. */
.dq-station{display:flex;align-items:center;flex:0 0 auto;position:relative;padding-right:20px}
.dq-station:last-child{padding-right:0}

/* -- The line --------------------------------------------------
   Sits behind the dots (z-index below), and stops short of the next
   dot so the two never touch. Dashed while the work is still ahead
   of it: an unfilled rule is what a not-yet-walked line looks like. */
.dq-station::before{
  content:"";position:absolute;left:11px;right:6px;top:50%;
  height:2px;margin-top:-1px;z-index:0;
  background:repeating-linear-gradient(90deg,#cbd5e1 0 4px,transparent 4px 8px);
  transform:scaleX(0);transform-origin:left center;
}
.dq-station:first-child::before{display:none}
/* Passed: the line is walked, so it is solid. */
.dq-station.is-done::before{background:#16a34a;transform:scaleX(1);animation:railInk .34s cubic-bezier(.4,0,.2,1) both;animation-delay:calc(var(--i,0) * 70ms)}
/* The line into the station in hand is half inked: it is the one
   still being travelled. */
.dq-station.is-now::before{background:repeating-linear-gradient(90deg,#b45309 0 4px,transparent 4px 8px);transform:scaleX(1);animation:railInk .34s cubic-bezier(.4,0,.2,1) both;animation-delay:calc(var(--i,0) * 70ms)}
/* Held: dashed but red. It is not progress, and must not look like
   progress that is merely slow. */
.dq-station.is-held::before{background:repeating-linear-gradient(90deg,#dc2626 0 4px,transparent 4px 8px);transform:scaleX(1);animation:railInk .34s cubic-bezier(.4,0,.2,1) both;animation-delay:calc(var(--i,0) * 70ms)}
/* Off the track: struck, not pale. */
.dq-station.is-stopped::before{background:repeating-linear-gradient(90deg,#dc2626 0 4px,transparent 4px 8px);transform:scaleX(1) rotate(-1deg)}

@keyframes railInk{from{transform:scaleX(0)}to{transform:scaleX(1)}}

/* -- The lollipop ---------------------------------------------
   A dot with a stem, so it reads as a lollipop on a wire rather
   than a plain circle: the stem is the short rise above the line
   the dot sits on. */
.dq-dot{
  position:relative;z-index:1;flex:0 0 auto;
  width:9px;height:9px;border-radius:50%;
  background:#fff;border:2px solid #cbd5e1;
}
.dq-station.is-done .dq-dot{background:#16a34a;border-color:#16a34a}
.dq-station.is-now .dq-dot{background:#b45309;border-color:#b45309;width:11px;height:11px;animation:railPop .3s cubic-bezier(.34,1.56,.64,1) both;animation-delay:calc(var(--i,0) * 70ms + 260ms)}
.dq-station.is-held .dq-dot{background:#dc2626;border-color:#dc2626;width:11px;height:11px;animation:railPop .3s cubic-bezier(.34,1.56,.64,1) both;animation-delay:calc(var(--i,0) * 70ms + 260ms)}
.dq-station.is-stopped .dq-dot{background:#fff;border-color:#dc2626}
/* The slow pulse on the one dot being worked. Infinite, but tiny
   and slow - a heartbeat, not a blink. This is the only looping
   motion on the page. */
.dq-station.is-now .dq-dot::after,.dq-station.is-held .dq-dot::after{
  content:"";position:absolute;inset:-2px;border-radius:50%;
  border:2px solid currentColor;color:#b45309;opacity:0;
  animation:railPulse 2.6s ease-out infinite;
}
.dq-station.is-held .dq-dot::after{color:#dc2626}
/* Struck through: the request never reached the end. */
.dq-station.is-stopped .dq-dot::before{
  content:"";position:absolute;left:50%;top:50%;width:17px;height:2px;
  background:#dc2626;border-radius:1px;transform:translate(-50%,-50%) rotate(-8deg);
}
@keyframes railPop{from{transform:scale(0)}to{transform:scale(1)}}
@keyframes railPulse{0%{opacity:.55;transform:scale(1)}70%{opacity:0;transform:scale(2.1)}100%{opacity:0;transform:scale(2.1)}}

/* The one word: the current station, and nothing else. */
.dq-stage-word{margin-left:10px;font-size:11.5px;font-weight:700;letter-spacing:.005em;color:#16a34a;white-space:nowrap}
.dq-stage-word.is-now{color:#b45309}
/* Green is the default colour, so a finished stage word needs no rule -
   it just must not be given is-now. */
.dq-stage-word.is-held{color:#dc2626}
.dq-stage-word.is-stopped{color:#dc2626;text-decoration:line-through;text-decoration-thickness:1px}

/* Screen-reader only: a dot is meaningless read linearly, so the
   full track is announced as a sentence instead. */
.dq-rail-sr{position:absolute;width:1px;height:1px;padding:0;margin:-1px;overflow:hidden;clip:rect(0 0 0 0);white-space:nowrap;border:0}

@media(max-width:760px){
  .dq-rail{display:none}
  .dq-rail-fallback{display:flex!important}
}
.dq-rail-fallback{display:none;align-items:center;gap:7px;margin-top:9px;font-size:11.5px;font-weight:700;color:#16a34a}
.dq-rail-fallback i{font-size:11px}
/* The state word, then the qualifier. Kept on one line: an earlier
   version let "left the track" wrap to three lines in a narrow
   column, which made the rejected row three times the height of
   every other row for no extra information. */
.dq-rail-fb-state{white-space:nowrap}
.dq-rail-fb-note{font-weight:600;font-size:10.5px;color:#64748b;white-space:nowrap}
.dq-rail-fb-note::before{content:"? ";color:#cbd5e1}
.dq-rail-fallback.is-held{color:#dc2626}
.dq-rail-fallback.is-stopped{color:#dc2626}
.dq-rail-fallback.is-stopped .dq-rail-fb-state{text-decoration:line-through;text-decoration-thickness:1px}

.row-actions{display:grid;grid-template-columns:minmax(0,1fr) auto;gap:6px 8px;align-items:center;min-width:190px}
.row-actions>.btn{width:100%}
.row-actions .dq-view{grid-column:1 / -1;width:100%}
/* "Sign & mark ready" is the longest label in the set; without this it
   wraps inside its own button and the row grows a line. */
.row-actions .btn-primary{white-space:nowrap}
@media(max-width:900px){
  .row-actions{grid-template-columns:1fr}
  .row-actions .dq-view{grid-column:auto}
}
.row-actions .btn{opacity:1}
/* Reject is a real option but not the one the clerk came for. It
   reads as an outline rather than a filled red block, so the eye goes
   to the forward step first. Still fully legible and keyboard
   reachable ? de-emphasised, not disabled. */
.row-actions .btn-danger{
  background:transparent;color:#b91c1c;border-color:#fecaca;
  font-weight:600;opacity:1;
}
.row-actions .btn-danger:hover{background:#fef2f2;border-color:#fca5a5;color:#991b1b}
.row-actions .btn-danger:focus-visible{outline:2px solid #dc2626;outline-offset:1px}
.row-actions .btn-primary:focus-visible{outline:2px solid #1d4ed8;outline-offset:2px}

/* View opens the request's detail. It is a peer of the forward step,
   not a leftover, so it gets the same quiet weight as Reject rather
   than the ghosted grey text it replaced ? a control you cannot read
   is a control that does not look clickable. */
.row-actions .dq-view{
  background:transparent;color:#475569;border-color:#cbd5e1;
  font-weight:600;opacity:1;
}
.row-actions .dq-view:hover{background:#f1f5f9;color:#0f172a;border-color:#94a3b8}
.row-actions .dq-view:focus-visible{outline:2px solid #475569;outline-offset:1px}
.row-actions .dq-view[aria-expanded="true"]{background:#f1f5f9;color:#0f172a;border-color:#94a3b8}

/* -- Filter toolbar ------------------------------------- */
.dq-filters{display:flex;align-items:center;gap:9px;flex-wrap:wrap;padding:13px 18px;border-bottom:1px solid #e5e7eb;background:#fff}
.dq-search{position:relative;flex:1 1 280px;min-width:200px}
.dq-search i{position:absolute;left:13px;top:50%;transform:translateY(-50%);color:#64748b;font-size:13px;pointer-events:none}
.dq-search input{width:100%;height:38px;box-sizing:border-box;padding:0 12px 0 36px;border:1px solid #cbd5e1;border-radius:9px;background:#f8faff;color:#1e293b;font:13px Inter,sans-serif}
.dq-search input:focus{outline:0;border-color:#2563eb;box-shadow:0 0 0 4px rgba(37,99,235,.1)}
.dq-filters select{height:38px;padding:0 10px;border:1px solid #cbd5e1;border-radius:9px;background:#f8faff;color:#1e293b;font:13px Inter,sans-serif;cursor:pointer}
.dq-filters select:focus{outline:0;border-color:#2563eb;box-shadow:0 0 0 4px rgba(37,99,235,.1)}
.dq-count{font-size:12px;color:#64748b;white-space:nowrap}
.dq-count strong{color:#0f172a}

/* -- Revenue range picker ------------------------------- */
.dq-range{display:flex;align-items:center;gap:7px}
.dq-range input[type="date"]{height:34px;width:150px;padding:0 9px;border:1px solid #cbd5e1;border-radius:8px;background:#fff;color:#1e293b;font:13px Inter,sans-serif;cursor:pointer}
.dq-range input[type="date"]:focus{outline:0;border-color:#2563eb;box-shadow:0 0 0 4px rgba(37,99,235,.1)}
.dq-range .dq-sep{color:#94a3b8;font-size:12px}
.dq-range .btn{min-height:34px;width:34px;padding:0;display:inline-flex;align-items:center;justify-content:center}

/* -- Expanded detail row -------------------------------- */
.doc-detail{background:#f8faff}
.doc-detail .dq-fields{display:flex;flex-wrap:wrap;gap:8px 22px;font-size:12.5px;color:#475569}
.doc-detail .dq-fields strong{color:#0f172a;font-weight:700}
.doc-detail .dq-log{margin-top:14px;border-top:1px solid #e2e8f0;padding-top:12px}
.doc-detail .dq-log-head{font-size:11px;font-weight:800;letter-spacing:.07em;text-transform:uppercase;color:#64748b;margin-bottom:8px}
.doc-detail .dq-log-row{display:flex;gap:10px;margin-bottom:5px;font-size:12px}
.doc-detail .dq-log-row time{color:#94a3b8;white-space:nowrap;font-variant-numeric:tabular-nums}
/* -- GCash receipt panel --------------------------------------
   The receipt is the evidence that the money moved, and it is
   the only place a registrar can check it. It renders inline
   rather than behind a link: a "View receipt" button beside a
   one-pixel thumbnail is how screenshots get waved through
   unchecked. submitted / verified / waived / missing are four
   visibly different states, because "submitted" and "verified"
   are the whole point of the distinction. */
.doc-detail .dq-receipt{margin-top:14px;border:1px solid #e2e8f0;border-radius:11px;overflow:hidden}
.doc-detail .dq-receipt-head{display:flex;flex-wrap:wrap;align-items:center;gap:9px;padding:11px 14px;background:#f8fafc;border-bottom:1px solid #e2e8f0}
.doc-detail .dq-receipt-head b{font-size:13px;color:#1e293b}
.doc-detail .rq-pill{display:inline-flex;align-items:center;gap:5px;font-size:10.5px;font-weight:800;letter-spacing:.05em;text-transform:uppercase;padding:3px 9px;border-radius:999px}
.doc-detail .rq-pill.is-submitted{background:#fef3c7;color:#92400e}
.doc-detail .rq-pill.is-verified{background:#dcfce7;color:#15803d}
.doc-detail .rq-pill.is-waived{background:#ede9fe;color:#6d28d9}
.doc-detail .rq-pill.is-none{background:#fee2e2;color:#991b1b}
.doc-detail .rq-pill.is-nr{background:#f1f5f9;color:#64748b}
.doc-detail .rq-meta{font-size:12px;color:#64748b}
.doc-detail .rq-meta span{color:#1e293b;font-weight:600}
.doc-detail .dq-receipt-body{display:flex;flex-wrap:wrap;gap:14px;padding:14px}
.doc-detail .rq-thumb{max-width:320px;max-height:260px;border:1px solid #cbd5e1;border-radius:9px;background:#fff;object-fit:contain;cursor:zoom-in}
.doc-detail .rq-side{flex:1 1 220px;min-width:200px}
.doc-detail .rq-actions{display:flex;flex-wrap:wrap;gap:8px;margin-top:12px}
.doc-detail .rq-waived-note{font-size:12px;color:#6d28d9;margin-top:8px}
.doc-detail .rq-ask{font-size:13px;color:#991b1b;padding:14px}

/* -- New Request modal --------------------------------- */
/* registrar.css makes .modal-content the scroll box (max-height:90vh,
   overflow-y:auto). Here the dialog becomes a fixed-height flex column
   instead: header and footer pinned, only the body scrolls. */
#newRequestModal{align-items:flex-start}
#newRequestModal .modal-content{display:flex;flex-direction:column;max-width:600px;max-height:calc(100vh - 40px);padding:0;border-radius:18px;border:1px solid #dbeafe;box-shadow:0 24px 60px rgba(15,23,42,.22);overflow:hidden}
#newRequestModal .modal-body{flex:1 1 auto;min-height:0;overflow-y:auto;overscroll-behavior:contain;padding:20px 22px;margin-bottom:0;background:#fff}

/* ?? The steps ???????????????????????????????????????????????????
   Numbered, because filling this form IS a sequence: who, then what,
   then why. Four uppercase headings with rules under them said "here is
   a document" rather than "this is the order to work", and the rules
   added four more horizontal lines to a form that already had a boxed
   fee ticket below it.

   The numeral carries the order, the label carries the meaning, and a
   thin rail joins them so the eye reads down one column instead of
   hopping between left-edge numbers and right-edge labels. The rail
   fills in as the step below it becomes usable, which is the only
   motion on this dialog and it answers the clerk's next question:
   "what can I do next?". */
/* ?? The steps ??????????????????????????????????????????????
   Numbered, because filling this form IS a sequence: who, then what,
   then why. Four uppercase headings with rules under them said "here is
   a document" rather than "this is the order to work", and the rules
   added four more horizontal lines to a form that already had a boxed
   fee ticket below it.

   The numeral carries the order, the label carries the meaning, and a
   thin rail joins them so the eye reads down one column instead of
   hopping between left-edge numbers and right-edge labels. The rail
   fills in as the step below it becomes usable, which is the only
   motion on this dialog and it answers the clerk's next question:
   "what can I do next?".

   The shared vocabulary now lives in css/documents.css as plain
   classes, because registrar/documents-add.php files the same row
   through the same endpoint and has to look like the same act. What
   stays here is only what is genuinely a dialog's: the fixed-height
   flex column with a pinned header and footer. The rest was copied,
   and two copies of the same form are two forms free to drift - this
   page was still offering an Express priority the modal had retired. */
#newRequestModal .form-row{grid-template-columns:1fr 1fr}
#newRequestModal .req-hint{margin-top:8px}

/* The fee ticket is in documents.css now, alongside the rest of the shared
   vocabulary. It was duplicated here once, which meant a change to the
   ticket's type or padding had to be made twice and neither copy could be
   trusted as the current one. */
#newRequestModal .nq-fee{margin-bottom:2px}
#newRequestModal .modal-footer{flex:0 0 auto;display:flex;align-items:center;justify-content:flex-end;gap:9px;padding:14px 22px;background:#f8faff;border-top:1px solid #e2e8f0}
#newRequestModal .modal-footer .btn{min-height:40px;padding:0 20px;font-size:13px}
#newRequestModal .modal-footer .btn-primary{display:inline-flex;align-items:center;gap:7px}

/* -- Document preview ---------------------------------------------
   The preview is a full document, so the shell is sized like a sheet
   of paper and scrolls internally instead of the page scrolling. */
#docPreviewShell{max-width:960px;height:min(88vh,1180px);padding:0;border-radius:18px;border:1px solid #dbeafe;box-shadow:0 24px 60px rgba(15,23,42,.22);overflow:hidden;display:flex;flex-direction:column}
#docPreviewShell .modal-footer{padding:12px 20px;flex:0 0 auto}
#docPreviewBody{padding:0;flex:1 1 auto;overflow:auto;background:#e2e8f0;min-height:0}
/* The sheet is centred on a grey mat, not stretched to fill the dialog.
   Stretching is what made the preview read as disorganised: the document
   has its own fixed page width, so forcing it to the dialog width
   reflowed the field table and pulled the seal/QR block away from the
   signature line. */
.dq-preview-frame{width:100%;height:100%;min-height:560px;border:0;display:block;background:#e2e8f0}
.dq-preview-loading{padding:60px 20px;text-align:center;color:#64748b;font-size:13px}
.dq-preview-loading i{margin-right:6px;color:#1d4ed8}
.dq-detail-actions{display:flex;flex-wrap:wrap;gap:8px;margin-top:14px;padding-top:12px;border-top:1px solid #e2e8f0}
@media(max-width:560px){#docPreviewShell{height:calc(100vh - 24px);max-width:100%}.dq-detail-actions .btn{flex:1 1 auto;justify-content:center}.dq-preview-frame{min-height:420px}}

@media(max-width:560px){#newRequestModal .modal-content{max-height:calc(100vh - 24px)}#newRequestModal .modal-body{padding:16px}#newRequestModal .form-row{grid-template-columns:1fr}#newRequestModal .modal-header{padding:15px 16px}#newRequestModal .modal-footer{padding:12px 16px}#newRequestModal .modal-footer .btn{flex:1 1 auto;justify-content:center}.nq-fee{flex-direction:column;align-items:flex-start;gap:8px}.nq-fee-amount{font-size:26px}.nq-fields{grid-template-columns:1fr}}
@media(prefers-reduced-motion:reduce){#newRequestModal .modal-header .modal-close{transition:none}}
.dq-metric.is-warn .dq-value{color:#b45309}
.dq-metric-note{font-size:10.5px;color:#94a3b8;margin-top:5px;line-height:1.3}
.dq-metric.is-warn .dq-metric-note{color:#b45309}

/* -- Waiting & lateness -----------------------------------------
   The one thing this page could not previously show: why a request
   is not moving. Two distinct ideas, kept visually distinct so a
   clerk never mistakes "someone else owes us" for "we are behind".

   .dq-wait   a blockage ? amber rule down the row's left edge
   .dq-late   past the SKU's target ? red, and red is reserved for
              lateness so the colour keeps its meaning
   Both carry an age, because "blocked" without "since when" is not
   actionable: a clearance pending four days is a chase, one pending
   four hours is not. */
/* The status pill and fee, sitting under the request name. */
.dq-facts{display:flex;align-items:center;gap:8px;margin-top:5px;padding-left:36px}
.dq-fee{font-size:12px;font-weight:700;color:#475569;font-variant-numeric:tabular-nums}

/* The request's own clock.

   A counter clerk does not think in dates, they think in "how much of
   my promise is used up". Every SKU carries a target in
   document_catalog.sla_days, so this draws that promise as a bar:
   filled for time consumed, a tick at the target.

   It is the one deliberately loud element on the page, and it earns
   that - it is the only mark that shows a request drifting toward
   late before it is actually late. */
.dq-clock{display:flex;flex-direction:column;gap:5px;min-width:104px}
/* The fill is always given a floor so a request filed an hour ago does
   not render as a bare track. A 3% sliver still reads as "just
   started" against a 1-day target while staying visible. */
.dq-clock-fill{position:absolute;left:0;top:0;bottom:0;min-width:5px;border-radius:999px;background:#475569;transition:width .2s ease}
.dq-clock-bar{position:relative;height:6px;border-radius:999px;background:#e8edf3;box-shadow:inset 0 0 0 1px #e2e8f0}
.dq-clock-tick{position:absolute;top:-3px;bottom:-3px;width:1px;background:#94a3b8}
.dq-clock-tick::after{content:"";position:absolute;left:-2px;top:-2px;width:5px;height:5px;border-radius:50%;background:#94a3b8}
.dq-clock-when{font-size:11.5px;color:#475569;font-variant-numeric:tabular-nums}
.dq-clock-when b{color:#0f172a;font-weight:700}
/* Past the target the bar turns red while the tick stays neutral, so
   "the promise ended" and "now" remain distinguishable. */
.dq-clock.is-late .dq-clock-fill{background:#dc2626}
.dq-clock.is-late .dq-clock-when{color:#b91c1c;font-weight:700}
.dq-clock.is-done .dq-clock-fill{background:#0f766e}
@media(prefers-reduced-motion:reduce){.dq-clock-fill{transition:none}}

/* Waiting.

   With exit clearance gone there is one kind of hold left: a balance,
   or a document the student must bring. Both are the student's to
   resolve, so this is always amber and never a lock - nothing here is
   a hard stop, and the desk can prepare the document regardless. */
.dq-wait{display:flex;flex-direction:column;gap:3px;max-width:34ch}
.dq-wait-line{display:flex;align-items:flex-start;gap:6px;font-size:11.5px;line-height:1.35;color:#92400e}
.dq-wait-line i{color:#d97706;margin-top:2px;flex:0 0 auto}
.dq-wait-since{font-size:10.5px;color:#b45309;padding-left:17px;font-variant-numeric:tabular-nums}
/* Lift a hold the registrar set. Deliberately the same weight as
   .dq-recheck so the two controls do not compete ? but it is a real
   action, so it gets the interactive affordances Re-check has. */
.dq-lift{border:0;background:transparent;color:#94a3b8;cursor:pointer;font-size:11px;padding:2px 4px;border-radius:4px;display:inline-flex;align-items:center;gap:4px}
.dq-lift:hover{color:#b45309;background:#fffbeb}
.dq-lift:focus-visible{outline:2px solid #b45309;outline-offset:1px}
.dq-lift:disabled{opacity:.6;cursor:default}
tr.is-blocked>td:first-child{box-shadow:inset 3px 0 0 #f59e0b}

/* Clear ? the only positive state in the process, and shown on most
   rows, so it is deliberately low-contrast rather than a green stamp
   per line. */
.dq-clear{font-size:11.5px;color:#94a3b8;display:flex;align-items:center;gap:5px}
/* The advisory ask. Visually a footnote to the status line, not a
   banner: same weight as "Next step", because that is exactly
   what it is. Amber and dashed would read as a warning, and a hold is
   what the desk already uses those for. */
.dq-bring{margin-top:6px;font-size:11px;color:#64748b;display:flex;align-items:flex-start;gap:5px;line-height:1.45}
.dq-bring i{margin-top:2px;font-size:10px;color:#94a3b8;flex:0 0 auto}
.dq-clear i{color:#22c55e}

/* -- Outstanding paperwork, on the row ------------------------
   Amber rather than red: it is an ask, not a fault. The same
   reasoning as .dq-bring above, and the same reason it is a separate
   class from .is-blocked - this request is fully workable, the student
   simply has not sent the paper yet. */
.dq-awaiting{margin-top:6px;font-size:11px;font-weight:700;color:#b45309;display:flex;align-items:center;gap:5px;line-height:1.45}
.dq-awaiting i{font-size:10px;flex:0 0 auto}
.dq-awaiting.is-clear{color:#15803d;font-weight:600}

/* -- The student's own note ---------------------------------- */
.dq-note{margin-top:6px;padding:8px 10px;border-left:3px solid #cbd5e1;background:#f8fafc;border-radius:0 7px 7px 0;font-size:12px;line-height:1.6;color:#334155}
.dq-note.is-cancel{border-left-color:#fca5a5;background:#fef2f2;color:#7f1d1d}
.dq-note code{font-size:11px}

/* -- Paperwork panel ---------------------------------------- */
.dq-paper{margin-top:12px;border:1px solid #e2e8f0;border-radius:12px;overflow:hidden;background:#fff}
.dq-paper-head{display:flex;align-items:center;gap:8px;padding:9px 14px;background:#f8fafc;border-bottom:1px solid #e2e8f0;font-size:12px;color:#334155}
.dq-paper-head i{color:#64748b;font-size:11px}

.dq-check{display:flex;flex-direction:column}
.dq-check-row{display:flex;align-items:center;gap:9px;padding:8px 14px;border-bottom:1px solid #f1f5f9;font-size:12px;flex-wrap:wrap}
.dq-check-row:last-child{border-bottom:0}
.dq-check-row.is-optional{background:#fcfcfd}
.dq-check-mark{flex:0 0 auto;width:16px;height:16px;border-radius:50%;display:grid;place-items:center;font-size:7px;color:#fff;background:#e2e8f0}
.dq-check-row.is-met .dq-check-mark{background:#16a34a}
.dq-check-label{flex:1 1 190px;min-width:0;color:#1e293b}
.dq-check-row:not(.is-met) .dq-check-label{color:#64748b}
.dq-check-missing{flex:0 0 auto;font-size:10.5px;color:#b45309;font-weight:700}
/* An optional item nobody sent. Deliberately NOT amber: amber here
   means "chase the student for this", and there is nothing to chase -
   the item said it was optional. */
.dq-check-skipped{flex:0 0 auto;font-size:10.5px;color:#94a3b8;font-style:italic}

/* A photograph of a school ID is worth more as a thumbnail than as a
   filename, so images render inline at a size where the name and number
   are legible. Everything else stays a link. */
.dq-file{display:inline-flex;align-items:center;gap:6px;padding:4px 8px;border:1px solid #e2e8f0;border-radius:8px;background:#fff;color:#334155;font-size:11px;text-decoration:none;max-width:230px}
.dq-file:hover{border-color:#93c5fd;background:#eff6ff;color:#1d4ed8}
.dq-file i{font-size:11px;color:#dc2626;flex:0 0 auto}
.dq-file-name{overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.dq-file.is-img{padding:3px}
/* 54px, not the 38px this started at. The point of the thumbnail is
   that a clerk recognises a school ID at a glance without opening it -
   and at 38px the photo is a face-sized blob with no number legible,
   which fails the actual job. It stays small next to the FILENAME,
   which is the detail it is not replacing. */
.dq-file.is-img img{width:54px;height:54px;object-fit:cover;border-radius:5px;display:block}

.dq-loose{display:flex;align-items:center;gap:7px;flex-wrap:wrap;padding:9px 14px;border-top:1px dashed #e2e8f0;background:#fcfcfd}
.dq-loose-label{font-size:11px;color:#64748b;font-weight:600}
.rq-optional{font-size:9.5px;font-weight:700;letter-spacing:.04em;text-transform:uppercase;color:#94a3b8;margin-left:6px;padding:1px 5px;border:1px solid #e2e8f0;border-radius:4px}

/* Blocked rows recede slightly: the work still matters, but it is
   not the next thing to do. Contrast is never reduced below legible
   ? these are the rows most likely to be scrolled past. */
tr.is-blocked{background:#fffdf7}
tr.is-blocked:hover{background:#fffbeb}

/* Row-level recheck, quiet until wanted. */
.dq-recheck{border:0;background:transparent;color:#94a3b8;cursor:pointer;font-size:11px;padding:2px 4px;border-radius:4px;display:inline-flex;align-items:center;gap:4px}
.dq-recheck:hover{color:#1d4ed8;background:#eff6ff}
.dq-recheck:focus-visible{outline:2px solid #1d4ed8;outline-offset:1px}

/* Row-level recheck, quiet until wanted. */
.dq-recheck{border:0;background:transparent;color:#94a3b8;cursor:pointer;font-size:11px;padding:2px 4px;border-radius:4px;display:inline-flex;align-items:center;gap:4px}
.dq-recheck:hover{color:#1d4ed8;background:#eff6ff}
.dq-recheck:focus-visible{outline:2px solid #1d4ed8;outline-offset:1px}

@media(prefers-reduced-motion:reduce){.dq-recheck{transition:none}}

/* -- Responsive ----------------------------------------- */
@media(max-width:1000px){.dq-strip{grid-template-columns:repeat(2,minmax(0,1fr))}.dq-metric:nth-child(2){border-right:0}.dq-metric:nth-child(-n+2){border-bottom:1px solid #e2e8f0}.dq-metric::after{display:none}.dq-split{grid-template-columns:1fr}}
@media(max-width:900px){.dq-head{flex-direction:column;align-items:flex-start}.dq-head .header-actions{width:100%;justify-content:flex-start}}
@media(max-width:600px){.dq-head{padding:21px 18px}.dq-head h1{font-size:25px}.dq-head .header-actions{flex-direction:column;align-items:stretch}.dq-head .btn{justify-content:center}.dq-strip{grid-template-columns:1fr}.dq-metric{border-right:0;border-bottom:1px solid #e2e8f0}.dq-metric:last-child{border-bottom:0}.dq-search,.dq-filters select{width:100%}.dq-range{width:100%}.dq-range input[type="date"]{flex:1 1 0;width:auto}}
@media(prefers-reduced-motion:reduce){.row-actions .btn{transition:none}}
</style>
<link rel="stylesheet" href="../css/document-reference.css?v=<?= filemtime(__DIR__ . '/../css/document-reference.css') ?>">


<main class="dashboard-main">
<?php include '../includes/page-header.php'; ?>
<div class="dashboard-container">

<nav class="dr-views" aria-label="Document workspace"><button type="button" data-desk-view="inbox" aria-pressed="true">Request inbox</button><button type="button" data-desk-view="queue" aria-pressed="false">Work queue</button><button type="button" data-desk-view="closed" aria-pressed="false">Completed requests</button></nav>
<div class="doc-actionbar">
 <div class="doc-action-group"><span class="doc-action-label">Request intake</span><div class="doc-action-buttons"><button type="button" class="btn btn-primary" onclick="openNewRequest()"><i class="fa-solid fa-file-circle-plus" aria-hidden="true"></i> New Request</button><button type="button" class="btn btn-secondary" onclick="document.getElementById('workflowFilter').value='review';applyFilters();document.getElementById('workflowFilter').closest('.panel').scrollIntoView({behavior:'smooth',block:'start'})"><i class="fa-solid fa-clipboard-check" aria-hidden="true"></i> Review queue</button></div></div>
 <div class="doc-action-group"><span class="doc-action-label">Document tools</span><div class="doc-action-buttons"><button type="button" class="btn btn-secondary" onclick="const reports=document.querySelector('.desk-analytics');reports.open=!reports.open;if(reports.open)reports.scrollIntoView({behavior:'smooth',block:'start'})"><i class="fa-solid fa-chart-simple" aria-hidden="true"></i> Activity reports</button><button type="button" class="btn btn-secondary" onclick="['docSearch','typeFilter','workflowFilter','statusFilter','waitFilter'].forEach(id=>{const e=document.getElementById(id);if(e)e.value=''});applyFilters()"><i class="fa-solid fa-filter-circle-xmark" aria-hidden="true"></i> Clear filters</button></div></div>
</div>


<!-- -- The four numbers that change what you do next ----------- -->
<!-- Each tile answers a question a clerk asks on arrival, and each
     one has a different consequence:
       Needs action   work the desk owns right now
       Waiting        held by someone else ? chase, do not start
       Overdue        past the target set on that document
       Longest open   how stale the oldest request has gone -->
<div class="dq-strip">
    <div class="dq-metric is-tat">
        <div class="dq-label">Needs action</div>
        <div class="dq-value"><?= (int) $needsAction ?></div>
        <div class="dq-metric-note"><?= $needsAction === 1 ? 'request' : 'requests' ?> filed or in progress</div>
    </div>
    <div class="dq-metric is-rev<?= $blockedCount > 0 ? ' is-warn' : '' ?>">
        <div class="dq-label">Needs something first</div>
        <div class="dq-value"><?= (int) $blockedCount ?></div>
        <div class="dq-metric-note">
            <?php if ($blockedCount > 0): ?>
                <?php // Was hardcoded to "a balance to settle". That is only
                      // true when the hold was derived, and it stopped being
                      // true the moment a person could set one: the tile said
                      // "a balance" above a row whose reason read "Dean's
                      // office has the affidavit", sending the clerk to look
                      // for money that was never the problem. It now says
                      // which kinds of hold are actually on the desk. ?>
                <?= $manualHoldCount > 0 && $balanceHoldCount > 0 ? 'a balance and your own holds'
                    : ($manualHoldCount > 0 ? 'held at your discretion' : 'a balance to settle') ?>
            <?php else: ?>
                nothing outstanding
            <?php endif; ?>
        </div>
    </div>
    <div class="dq-metric is-reg<?= $overdueCount > 0 ? ' is-warn' : '' ?>">
        <div class="dq-label">Past target</div>
        <div class="dq-value"><?= (int) $overdueCount ?></div>
        <div class="dq-metric-note"><?= $oldestDays >= 1 ? 'oldest open ' . doc_age_label(['days' => $oldestDays, 'hours' => 0]) : 'nothing overdue' ?></div>
    </div>
    <div class="dq-metric is-exp">
        <div class="dq-label">Collected this month</div>
        <div class="dq-value">&#8369;<?= number_format($revenueTotal, 2) ?></div>
        <div class="dq-metric-note"><?= $tatHours !== null ? 'avg ' . htmlspecialchars($tatHours) . 'h to prepare' : 'fees taken at the counter' ?></div>
    </div>
</div>

<!-- -- Charts ------------------------------------------------- -->
<details class="desk-analytics"><summary><span><i class="fa-solid fa-chart-simple" aria-hidden="true"></i> Activity &amp; reports</span><span class="desk-analytics-hint">Revenue and daily intake <i class="fa-solid fa-chevron-down" aria-hidden="true"></i></span></summary><div class="desk-analytics-body"><div class="dq-split">
    <div class="panel">
        <div class="panel-toolbar">
            <div class="panel-title"><i class="fa-solid fa-chart-bar"></i> Revenue by Document Type</div>
            <div class="dq-range">
                <input type="date" id="revFrom" value="<?= htmlspecialchars($from) ?>" aria-label="Revenue from">
                <span class="dq-sep">&ndash;</span>
                <input type="date" id="revTo" value="<?= htmlspecialchars($to) ?>" aria-label="Revenue to">
                <button class="btn btn-sm btn-secondary" onclick="applyRevFilter()" title="Apply date range"><i class="fa-solid fa-filter"></i></button>
            </div>
        </div>
        <div style="padding:16px;">
            <div class="metric-canvas">
                <canvas id="revenueChart"
                    data-labels='<?= htmlspecialchars(json_encode(array_column($revenueRows, 'doc_name'))) ?>'
                    data-data='<?= htmlspecialchars(json_encode(array_map(fn($r) => (float) $r['revenue'], $revenueRows))) ?>'
                    data-total="<?= (float) $revenueTotal ?>"></canvas>
            </div>
        </div>
    </div>
    <div class="panel">
        <div class="panel-toolbar">
            <div class="panel-title"><i class="fa-solid fa-layer-group"></i> Daily Intake, Last 7 Days</div>
        </div>
        <div style="padding:16px;">
            <div class="metric-canvas">
                <canvas id="volumeChart"
                    data-labels='<?= htmlspecialchars(json_encode($days)) ?>'
                    data-settled='<?= htmlspecialchars(json_encode($settledSeries)) ?>'
                    data-outstanding='<?= htmlspecialchars(json_encode($outstandingSeries)) ?>'></canvas>
            </div>
            <?php // No backlog total is printed here on purpose. The amber
                  // cap already carries it and "Needs Action" one tile up
                  // counts the same rows, so a second copy of the number
                  // would just be the same figure twice within one screen.
                  // What this panel adds is the shape over the week ? which
                  // days the work arrived and whether the cap is growing. ?>
        </div>
    </div>
</div>

<!-- -- Request Table ------------------------------------------- -->
</div></details>
<div class="panel">
    <div class="panel-toolbar">
        <div class="panel-title"><i class="fa-solid fa-list"></i> Document Requests</div>
    </div>
    <nav class="dr-stages" aria-label="Filter request stage"><button type="button" data-desk-stage="" aria-pressed="true">All requests <b></b></button><button type="button" data-desk-stage="Filed">Filed <b></b></button><button type="button" data-desk-stage="Processing">Processing <b></b></button><button type="button" data-desk-stage="Ready">Ready <b></b></button><button type="button" data-desk-stage="closed">Closed <b></b></button></nav>
    <div class="dq-filters">
        <div class="dq-search">
            <i class="fas fa-search"></i>
            <input type="text" id="docSearch" placeholder="Search student, document, ID&hellip;" aria-label="Search requests">
        </div>
        <select id="typeFilter" onchange="applyFilters()" aria-label="Filter by request type">
            <?php // Every request is Regular now that Express is out of the
                  // product, so a two-option filter has one reachable
                  // choice. The select is kept (not removed) because the
                  // table is rendered client-side and the column is part
                  // of its state, but it no longer offers a dead option. ?>
            <option value="">All Requests</option>
            <option value="Regular">Regular</option>
        </select>

        <select id="workflowFilter" onchange="applyFilters()" aria-label="Filter by processing stage"><option value="">All processing stages</option><option value="review">Requirements review</option><option value="payment">Payment confirmation</option><option value="prepare">Preparation</option><option value="release">Ready for release</option><option value="closed">Closed</option></select>
        <select id="statusFilter" onchange="applyFilters()" aria-label="Filter by status">
            <option value="">All Statuses</option>
            <?php // The value is the raw status, because applyFilters() compares it
                  // against tr.dataset.status, which is also the raw status.
                  // The TEXT is the plain-language label, so the enum never
                  // reaches the screen.
                  //
                  // Rendered from doc_status_meta() so a status added to the
                  // enum cannot be missing from this list - which is how
                  // Shipped became undrawable on the desk while the column
                  // existed. Draft is absent on purpose: drafts are the
                  // student's own unfinished form and are excluded from this
                  // query entirely, so offering the filter would be a dead
                  // option that always returns nothing. ?>
            <?php foreach ($statusLabel as $k => $label): ?>
                <?php if ($k === 'Draft') { continue; } ?>
                <option value="<?= htmlspecialchars((string) $k) ?>"><?= htmlspecialchars($label) ?></option>
            <?php endforeach; ?>
        </select>
        <select id="waitFilter" onchange="applyFilters()" aria-label="Filter by what a request is waiting on">
            <option value="">Anything</option>
            <option value="actionable">Needs the desk</option>
            <option value="blocked">Needs something first</option>
            <option value="late">Past target</option>
        </select>
        <span class="dq-count">Showing <strong id="showingCount"><?= count($requests) ?></strong> of <?= count($requests) ?></span>
    </div>

    <div class="table-responsive" style="overflow-x:auto;">
    <table class="table">
        <thead>
            <tr>
                <th>Student</th>
                <th>Request</th>
                <th>Stage</th>
                <th>Waiting on</th>
                <th>Filed</th>
                <th style="text-align:right;">Next action</th>
            </tr>
        </thead>
        <tbody>
            <?php if (empty($requests)): ?>
                <tr><td colspan="6" class="empty-state"><div class="dq-empty"><i class="fas fa-file-lines"></i><p>No document requests found</p><span>Requests appear here once a student or the registrar submits one.</span></div></td></tr>
            <?php else: foreach ($requests as $r):
                $pill = $statusPill[$r['document_status']] ?? ['filed','fa-folder-open'];
                $label = $statusLabel[$r['document_status']] ?? str_replace('_', ' ', $r['document_status']);
                $ci = $catIcon[$r['sku']] ?? ['linear-gradient(135deg,#64748b,#475569)','fa-file-lines'];
                $st = (string) $r['document_status'];
                $reqEvents = $eventsByRequest[(int) $r['id']] ?? [];
                $blocker  = $r['_blocker'];
                // The ask, as distinct from the hold. Both derive from the
                // same columns but mean different things, so they must not
                // be rendered with the same weight: a hold says this cannot
                // proceed, an ask says mention it to the student.
                $needsNote = doc_requirement_note($r);
                $age      = $r['_age'];
                $next     = doc_next_step($r);
                // Blocked days = how long the CURRENT hold has stood, which
                // is the number worth chasing ? not total age, which also
                // counts days the desk spent actually working.
                $heldDays = null;
                if ($blocker && !empty($blocker['since'])) {
                    $heldDays = round((time() - (strtotime($blocker['since']) ?: time())) / 86400, 1);
                }
                // How much of the target this request has used. The bar is
                // scaled to 1.5x the target so a request that has run
                // slightly over still reads as "over", not as pinned.
                $clockPct = 100.0;
                if ($age['target'] !== null && $age['target'] > 0) {
                    $clockPct = max(4.0, min(100.0, ($age['days'] / $age['target']) / 1.5 * 100));
                }
                $settled = in_array($st, ['Claimed', 'Rejected'], true);

                // -- The process rail --------------------------------
                // Position and the drawn track come from one function, so
                // the rail cannot show a station the API would disagree
                // with. `railStory` is the same information in words: four
                // coloured squares mean nothing read out linearly.
                $track     = doc_stage_track();
                $pos       = doc_stage_position($st);
                // The trailing sentence says whether the request is closed,
                // because a screen-reader user has no line to read the colour
                // off, and "Stage 4 of 4" on its own sounds like still-arriving.
                $railStory = $pos['stopped']
                    ? 'Rejected. This request left the process track.'
                    : sprintf(
                        'Stage %d of %d: %s. %s%s',
                        $pos['index'] + 1,
                        count($track),
                        $track[$pos['index']]['label'],
                        $blocker
                            ? 'Held, waiting on ' . $blocker['reason'] . '.'
                            : 'Not waiting on anything.',
                        (!$pos['stopped']
                            && $pos['index'] === count($track) - 1
                            && !$blocker)
                            ? ' Complete - the request is closed.'
                            : ''
                    );
            ?>
                <tr data-workflow="<?= doc_review_pending($r) ? 'review' : (doc_payment_pending($r) ? 'payment' : (in_array($st,['Filed','Pending_Clearance','Processing'],true)?'prepare':($st==='Ready'?'release':'closed'))) ?>" data-doc="<?= (int) $r['id'] ?>" data-status="<?= htmlspecialchars($st) ?>"
                    data-reqtype="<?= htmlspecialchars((string) $r['request_type']) ?>"
                    data-counter="<?= (int) ($r['counter'] ?? 1) ?>"
                    data-blocked="<?= $blocker ? '1' : '0' ?>"
                    data-late="<?= !empty($age['overdue']) ? '1' : '0' ?>"
                    data-actionable="<?= in_array($st, ['Filed', 'Pending_Clearance', 'Processing'], true) ? '1' : '0' ?>"
                    data-label="<?= htmlspecialchars($r['catalog_name'] ?? ucwords(str_replace('_', ' ', $r['document_type'])), ENT_QUOTES) ?>"
                    class="<?= $blocker ? 'is-blocked' : '' ?>"
                    onclick="toggleDetail(<?= (int) $r['id'] ?>)">
                    <?php // The student's photograph, from Digital File Storage.
                          // The avatar used to be a hardcoded "blue" circle holding
                          // strtoupper(substr($student_name, 0, 1)) - the first
                          // letter of the CONCATENATED name, so every student with
                          // a given first letter was the same single letter in the
                          // same colour. Roldan Tiu, Rosa Tiu and Rey Tiu all
                          // rendered as an identical blue "R".
                          //
                          // studentPhotoUrl() checks the disk, so a request whose
                          // photo was never deployed to this host falls back to
                          // initials rather than a broken image on the counter's
                          // busiest screen. studentInitials() gives first+last,
                          // matching the Students page, so the same person looks
                          // the same in both places. ?>
                    <?php
                    $avatarUrl = studentPhotoUrl(array_merge($r, ['id'=>(int)$r['student_id']]), '../');
                    $avatarIni = studentInitials((string) ($r['first_name'] ?? ''), (string) ($r['last_name'] ?? ''));
                    // Colour keyed to the student id, not the row index: the desk
                    // sorts by request id DESC, so an index-based colour changes
                    // every time a new request lands and means nothing.
                    $avatarPalette = ['blue', 'green', 'purple', 'orange', 'pink'];
                    $avatarCls = $avatarPalette[abs(crc32((string) ($r['student_id'] ?? $r['id']))) % count($avatarPalette)];
                    ?>
                    <td><div class="registry-student"><?php if($avatarUrl): ?><img class="dr-student-photo" src="<?= htmlspecialchars($avatarUrl,ENT_QUOTES) ?>" alt=""><?php else: ?><span class="registry-initials"><?= htmlspecialchars($avatarIni) ?></span><?php endif; ?><div><strong><?= htmlspecialchars($r['student_name']) ?></strong><small><?= htmlspecialchars($r['student_number']) ?></small></div></div></td>
 <td><div class="registry-document"><strong><?= htmlspecialchars($r['catalog_name']??ucwords(str_replace('_',' ',$r['document_type']))) ?></strong><small><?= htmlspecialchars($r['request_id']??('#'.$r['id'])) ?><span>·</span>₱<?= number_format((float)$r['fee_amount'],2) ?></small></div></td>
 <td><span data-state="<?= htmlspecialchars($st) ?>" class="registry-status"><?= htmlspecialchars(in_array($st,['Pending_Clearance','Awaiting_Payment'],true)?'Filed':$label) ?></span></td>
 <td><span class="dr-wait<?= $blocker?' is-held':'' ?>"><?= htmlspecialchars($blocker?$blocker['reason']:(doc_review_pending($r)?'Requirements review':(doc_payment_pending($r)?'Payment confirmation':($st==='Ready'?'Student pickup':'None')))) ?></span></td>
 <td><div class="registry-date"><?= htmlspecialchars(date('M j, Y',strtotime($r['request_date']))) ?><small><?= htmlspecialchars(date('g:i A',strtotime($r['request_date']))) ?></small></div></td>
 <td style="text-align:right"><?php if($next!==null): ?><button type="button" class="btn btn-primary btn-sm dr-next" onclick="event.stopPropagation();<?= htmlspecialchars($next['handler']) ?>(<?= (int)$r['id'] ?><?= ($next['wants']??'')==='btn'?',this':'' ?>)"><?= htmlspecialchars($next['label']) ?></button><?php endif; ?><button class="registry-view" type="button" onclick="toggleDetail(<?= (int)$r['id'] ?>);event.stopPropagation()" aria-haspopup="dialog">View request <i class="fa-solid fa-arrow-up-right-from-square" aria-hidden="true"></i></button></td>
 </tr>

                <tr class="doc-detail-row" id="detail-<?= (int)$r['id'] ?>" style="display:none;">
 <td colspan="6"><section class="rd-detail" aria-label="Request details">
 <?php $rdChannel=match((string)($r['payment_method']??'Counter')){'Online'=>'GCash','Bank_Transfer'=>'Bank transfer',default=>'Registrar counter'}; $rdReceipt=doc_receipt_state($r); $rdPayment=!empty($r['paid_at'])?'Payment confirmed':($rdReceipt==='waived'?'Receipt requirement waived':(doc_review_pending($r)?'Not requested — review comes first':($rdReceipt==='submitted'?'Receipt awaiting verification':((float)$r['fee_amount']<=0?'No fee required':'Awaiting payment')))); ?>
 <header class="rd-header"><div><span class="rd-eyebrow">REQUEST DETAILS</span><h3><?= htmlspecialchars($r['catalog_name']??ucwords(str_replace('_',' ',$r['document_type']))) ?></h3><p><?= htmlspecialchars($r['request_id']??('#'.$r['id'])) ?> <span>·</span> <?= htmlspecialchars($r['student_name']) ?></p></div><?php if($st!=='Rejected'): ?><button class="btn btn-secondary btn-sm" onclick="openPreview(<?= (int)$r['id'] ?>);event.stopPropagation()"><i class="fa-regular fa-file-lines" aria-hidden="true"></i> Preview &amp; print</button><?php endif; ?></header>
 <?php if($blocker): ?><div class="rd-hold"><span class="rd-hold-icon"><i class="fa-solid fa-pause" aria-hidden="true"></i></span><div><strong>Request on hold</strong><p><?= htmlspecialchars($blocker['reason']) ?></p><small>Since <?= htmlspecialchars(date('M j, Y',strtotime((string)$blocker['since']))) ?> · <?= ($r['blocked_source']??'')==='registrar'?'Registrar review needed to lift this hold':'Pending account or payment clearance' ?></small></div><?php if(($r['blocked_source']??'')==='registrar'): ?><button class="btn btn-sm btn-secondary" onclick="liftHold(<?= (int)$r['id'] ?>);event.stopPropagation()">Lift hold</button><?php endif; ?></div><?php endif; ?>
 <?php if($st==='Rejected'): ?><div class="rd-hold is-rejected"><div><strong>Request rejected</strong><p><?= htmlspecialchars($r['rejection_reason']??'No reason recorded') ?></p></div></div><?php endif; ?>
 <div class="rd-grid"><div class="rd-main">
  <section class="rd-section"><div class="rd-section-title"><i class="fa-regular fa-file-lines" aria-hidden="true"></i><h4>Request information</h4></div><dl class="rd-facts"><div class="rd-wide"><dt>Purpose</dt><dd><?= htmlspecialchars($r['purpose']?:'Not specified') ?></dd></div><div><dt>Quantity</dt><dd><?= (int)($r['quantity']??1) ?> <?= (int)($r['quantity']??1)===1?'copy':'copies' ?></dd></div><div><dt>Document fee</dt><dd>₱<?= number_format((float)$r['fee_amount'],2) ?></dd></div><div><dt>Submitted</dt><dd><?= htmlspecialchars(date('M j, Y · g:i A',strtotime($r['request_date']))) ?></dd></div><div><dt>Request source</dt><dd><?= ($r['source']??'walk_in')==='online'?'Student portal':'Registrar counter' ?></dd></div><div><dt>Target turnaround</dt><dd><?= $age['target']!==null?(int)$age['target'].' day'.($age['target']===1?'':'s'):'Not configured' ?></dd></div><div><dt>Collection</dt><dd>Registrar counter</dd></div></dl><?php if(!empty($r['notes'])): ?><div class="rd-student-note"><span>Student note</span><p><?= nl2br(htmlspecialchars($r['notes'])) ?></p></div><?php endif; ?></section>
  <section class="rd-section"><div class="rd-section-title"><i class="fa-solid fa-clipboard-check" aria-hidden="true"></i><h4>Requirements review</h4><span class="rd-tag"><?= !empty($r['requirements_reviewed_at'])?'Approved':(doc_review_pending($r)?'Pending review':'Already in progress') ?></span></div><p class="rd-description"><?= !empty($r['requirements_reviewed_at'])?'Reviewed on '.htmlspecialchars(date('M j, Y · g:i A',strtotime($r['requirements_reviewed_at']))):'Check supporting documents before requesting payment.' ?></p><?php if(!empty($r['requirements_review_note'])): ?><p class="rd-review-note"><?= nl2br(htmlspecialchars($r['requirements_review_note'])) ?></p><?php endif; ?>
  <?php if(!empty($r['_attachments'])): ?><div class="rd-files"><?php foreach($r['_attachments'] as $a): ?><a href="../api/file-download.php?kind=attachment&amp;attachment=<?= (int)$a['id'] ?>" target="_blank" rel="noopener"><i class="fa-solid fa-paperclip" aria-hidden="true"></i><span><?= htmlspecialchars($a['original_name']) ?></span><i class="fa-solid fa-arrow-up-right-from-square" aria-hidden="true"></i></a><?php endforeach; ?></div><?php else: ?><div class="rd-empty"><i class="fa-regular fa-folder-open" aria-hidden="true"></i><span>No supporting files uploaded</span></div><?php endif; ?>
  <?php if(!empty($r['_missing'])): ?><p class="rd-missing"><strong>Still needed:</strong> <?= htmlspecialchars(implode(', ',$r['_missing'])) ?></p><?php endif; ?></section>
  <section class="rd-section"><div class="rd-section-title"><i class="fa-solid fa-receipt" aria-hidden="true"></i><h4>Payment</h4><span class="rd-tag"><?= htmlspecialchars($rdPayment) ?></span></div><dl class="rd-facts"><div><dt>Payment channel</dt><dd><?= htmlspecialchars($rdChannel) ?></dd></div><div><dt>Amount</dt><dd>₱<?= number_format((float)$r['fee_amount'],2) ?></dd></div><?php if(!empty($r['official_receipt'])): ?><div><dt>Official receipt</dt><dd><?= htmlspecialchars($r['official_receipt']) ?></dd></div><?php endif; ?><?php if(!empty($r['paid_at'])): ?><div><dt>Confirmed on</dt><dd><?= htmlspecialchars(date('M j, Y · g:i A',strtotime($r['paid_at']))) ?></dd></div><?php endif; ?></dl>
  <?php if(doc_requires_receipt($r)): ?><div class="rd-payment-actions"><?php if(!empty($r['payment_receipt_path']) && $rdReceipt!=='waived'): ?><a class="btn btn-secondary btn-sm" href="../api/file-download.php?kind=receipt&amp;request=<?= (int)$r['id'] ?>" target="_blank" rel="noopener">Open payment receipt</a><?php endif; ?><?php if($rdReceipt==='submitted'): ?><button class="btn btn-primary btn-sm" onclick="rqVerify(<?= (int)$r['id'] ?>)">Confirm payment</button><?php endif; ?><?php if(in_array($rdReceipt,['verified','waived'],true)): ?><button class="btn btn-secondary btn-sm" onclick="rqReset(<?= (int)$r['id'] ?>)">Undo <?= $rdReceipt==='verified'?'confirmation':'waiver' ?></button><?php else: ?><button class="btn btn-secondary btn-sm" onclick="rqWaive(<?= (int)$r['id'] ?>)">Waive receipt</button><?php endif; ?></div><?php endif; ?></section>
 </div><aside class="rd-section rd-history"><div class="rd-section-title"><i class="fa-regular fa-clock" aria-hidden="true"></i><h4>Activity timeline</h4></div><?php if($reqEvents): ?><ol><?php foreach(array_reverse($reqEvents) as $ev): ?><li><time datetime="<?= htmlspecialchars(date('c',strtotime($ev['created_at']))) ?>"><?= htmlspecialchars(date('M j · g:i A',strtotime($ev['created_at']))) ?></time><p><?= htmlspecialchars(doc_readable_event_note($ev)) ?></p></li><?php endforeach; ?></ol><?php else: ?><p class="rd-description">No activity recorded yet.</p><?php endif; ?></aside></div>
 <footer class="rd-workflow-actions"><span>Next action for this request</span><div><?php if($next!==null): ?><button type="button" class="btn btn-primary" onclick="closeRequestView();<?= htmlspecialchars($next['handler']) ?>(<?= (int)$r['id'] ?><?= ($next['wants']??'')==='btn'?',this':'' ?>)"><i class="fa-solid <?= htmlspecialchars($next['icon']) ?>" aria-hidden="true"></i> <?= htmlspecialchars($next['label']) ?></button><?php endif; ?><?php if(!in_array($st,['Claimed','Rejected','Cancelled'],true)): ?><button type="button" class="btn btn-secondary" onclick="closeRequestView();rejectDoc(<?= (int)$r['id'] ?>)">Reject request</button><?php endif; ?></div></footer>
 </section></td></tr>
            <?php endforeach; endif; ?>
            <tr id="docNoMatch" style="display:none;"><td colspan="6" class="empty-state"><div class="dq-empty"><i class="fas fa-magnifying-glass"></i><p>No requests match your search</p><span>Try a different name, ID number, document, or clear the filters.</span></div></td></tr>
        </tbody>
    </table>
    </div>
</div>

</div>
</main>

<div class="modal-overlay" id="requestViewModal" role="dialog" aria-modal="true" aria-labelledby="requestViewTitle"><div class="modal-content"><div class="modal-header"><span class="dr-modal-icon"><i class="fa-solid fa-file-lines" aria-hidden="true"></i></span><div class="dr-modal-title"><h3 id="requestViewTitle">Document request</h3></div><button type="button" class="modal-close" aria-label="Close request details" onclick="closeRequestView()"><i class="fa-solid fa-xmark" aria-hidden="true"></i></button></div><div id="requestViewBody" class="modal-body"></div></div></div>
<!-- --- NEW REQUEST MODAL --------------------------------------- -->
<div class="modal-overlay" id="newRequestModal" role="dialog" aria-modal="true" aria-labelledby="nrWizardTitle">
 <div class="modal-content">
  <div class="modal-header"><span class="dr-modal-icon"><i class="fa-solid fa-file-circle-plus" aria-hidden="true"></i></span><div class="dr-modal-title"><h3 id="nrWizardTitle">New document request</h3><p>A guided intake for the registrar counter.</p></div><button type="button" class="modal-close" onclick="closeModal('newRequestModal')" aria-label="Close new request"><i class="fa-solid fa-xmark" aria-hidden="true"></i></button></div>
  <form id="newRequestForm" onsubmit="submitNewRequest(event)" novalidate>
   <nav class="nr-progress" aria-label="Request intake progress"><ol><li data-nr-nav="0"><b>1</b><span>Student</span></li><li data-nr-nav="1"><b>2</b><span>Document</span></li><li data-nr-nav="2"><b>3</b><span>Details</span></li><li data-nr-nav="3"><b>4</b><span>Review</span></li></ol></nav>
   <div class="modal-body">
    <p id="nrWizardError" class="nr-error" role="alert" hidden></p>
    <div id="nrWizardIntro" class="nr-intro"><span>STEP 1 OF 4</span><h4>Select the student</h4><p>Find the student this document will be issued to.</p></div>
    <ol class="nq-steps">
     <li class="nq-step"><div class="nq-step-body"><label class="nq-step-label" id="nrStudentLabel" for="nrStudent">Student</label><select name="student_id" id="nrStudent" class="form-control" data-searchable required aria-labelledby="nrStudentLabel">
                                <option value="">Search or select a student&hellip;</option>
                                <?php foreach ($students as $s): ?>
                                    <option value="<?= (int) $s['id'] ?>"><?= htmlspecialchars($s['student_number']) ?> &mdash; <?= htmlspecialchars($s['name']) ?></option>
                                <?php endforeach; ?>
                            </select></div></li>
     <li class="nq-step" hidden><div class="nq-step-body"><label class="nq-step-label" id="nrDocLabel" for="nrCatalog">Document catalog</label><div id="nrCatalogCards" class="nr-catalog-grid" role="group" aria-label="Choose a document"></div><select name="catalog_id" id="nrCatalog" class="form-control" required onchange="updateNrFee()" aria-labelledby="nrDocLabel">
                                <option value="">Select a document&hellip;</option>
                                <?php foreach ($catalog as $c):
                                    // The enum already carries its own preposition
                                    // ("per_page"), so appending " per " to the
                                    // de-underscored value printed "per per page" in
                                    // the clerk's dropdown. Name the unit instead,
                                    // matching how the same fee is worded elsewhere
                                    // on this page.
                                    //
                                    // Written as an array lookup, not a `match`
                                    // expression. `match` arrived in PHP 8.0, so it
                                    // is a parse error - not a runtime one - on 7.x,
                                    // and a parse error takes the whole page down
                                    // with a blank 500 before a single row renders.
                                    // This was the only `match` in the codebase, and
                                    // the only page that failed to load on a host
                                    // running PHP 7 while every other page worked.
                                    $units = ['per_page' => 'page', 'per_syllabus' => 'syllabus'];
                                    $unit = $units[$c['fee_type']] ?? '';
                                    $feeTxt = '&#8369;' . number_format((float) $c['base_fee'], 2)
                                        . ($unit !== '' ? ' per ' . $unit : ''); ?>
                                    <option value="<?= (int) $c['id'] ?>"
                                        data-fee="<?= (float) $c['base_fee'] ?>"
                                        data-fee-type="<?= htmlspecialchars($c['fee_type']) ?>"
                                        data-req="<?= htmlspecialchars((string) $c['requirement'], ENT_QUOTES) ?>">
                                        <?= htmlspecialchars($c['name']) ?> (<?= $feeTxt ?>)
                                    </option>
                                <?php endforeach; ?>
                            </select><div class="nr-quantity"><label for="nrQuantity">Quantity <span id="nrQuantityUnit">copies</span></label><input type="number" id="nrQuantity" name="quantity" value="1" min="1" max="100" inputmode="numeric"><small id="nrQuantityHelp">The final fee is calculated from the document catalog.</small></div><div id="nrHint" class="req-hint" role="status"></div></div></li>
     <li class="nq-step" hidden><div class="nq-step-body"><div class="nq-fields"><div class="nq-field"><label for="nrPurpose">Purpose <span class="nq-req">*</span></label><input type="text" name="purpose" id="nrPurpose" class="form-control" placeholder="Employment, further studies, or another purpose" maxlength="255" required></div><div class="nq-field"><label for="nrWaitingOn">Hold or correction note <span class="nr-optional">Optional</span></label><input type="text" name="waiting_on" id="nrWaitingOn" class="form-control" maxlength="160" placeholder="e.g. Waiting for original clearance"><p class="nq-hint">Record a known issue for requirements review.</p></div><div class="nq-field"><label for="nrPayment">Payment preference</label><div id="nrPaymentChoices" class="nr-payment-choices" role="group" aria-label="Payment preference"></div><select name="payment_method" id="nrPayment" class="form-control">
                                        <?php foreach (doc_payment_options() as $o): ?>
                                            <option value="<?= htmlspecialchars($o['value']) ?>"
                                                <?= $o['value'] === 'Counter' ? 'selected' : '' ?>>
                                                <?= htmlspecialchars($o['label']) ?> &mdash; <?= htmlspecialchars($o['note']) ?>
                                            </option>
                                        <?php endforeach; ?>
                                    </select><p class="nq-hint" id="nrPaymentHint">Payment follows requirements approval.</p></div></div></div></li>
     <li class="nq-step nr-review-step" hidden><div class="nq-step-body"><div id="nrReviewSummary" class="nr-review-summary"></div><div class="nr-review-notice"><i class="fa-solid fa-clipboard-check" aria-hidden="true"></i><p>This submits a request for requirements review. Payment is collected only after the Registrar approves the requirements.</p></div><label class="nr-confirm"><input type="checkbox" id="nrConfirmDetails"> I have checked the student, document, and request details.</label></div></li>
    </ol>
    <div class="nq-facts"><div class="nq-fee"><div><div class="nq-fee-cap">Estimated document fee</div><div class="nq-fee-note" id="nrFeePreview">Choose a document to see the fee</div></div><div class="nq-fee-amount" id="nrFeeAmount">&#8369;0.00</div></div><p class="nq-fact"><i class="fa-solid fa-building-columns" aria-hidden="true"></i> Collection at the registrar counter</p></div>
   </div>
   <input type="hidden" name="request_type" id="nrPriority" value="Regular">
   <div class="modal-footer"><button type="button" class="btn btn-secondary" id="nrBackBtn" onclick="nrPreviousStep()">Cancel</button><span class="nr-footer-note">Saved only when you submit</span><button type="button" class="btn btn-primary" id="nrNextBtn" onclick="nrNextStep()">Continue <i class="fa-solid fa-arrow-right" aria-hidden="true"></i></button><button type="submit" class="btn btn-primary" id="nrSubmitBtn" hidden><i class="fa-solid fa-check" aria-hidden="true"></i> File request</button></div>
  </form>
  <section id="nrSuccess" class="nr-success" hidden role="status"><span class="nr-success-icon"><i class="fa-solid fa-check" aria-hidden="true"></i></span><span class="nr-success-kicker">REQUEST CREATED</span><h4>Submitted for review</h4><p id="nrSuccessReference"></p><p>The request is now in the requirements-review queue. Review the supporting documents before requesting payment.</p><div class="nr-success-actions"><button type="button" class="btn btn-secondary" onclick="openNewRequest()">Create another request</button><a class="btn btn-primary" href="documents.php">Return to requests <i class="fa-solid fa-arrow-right" aria-hidden="true"></i></a></div></section>
 </div>
</div>

<!-- --- SIGN & MARK READY MODAL --------------------------------- -->
<div class="modal-overlay" id="approveReleaseModal" aria-labelledby="approveReleaseTitle">
    <div class="modal-content" style="max-width:420px;">
        <div class="modal-header">
            <span class="dr-modal-icon"><i class="fa-solid fa-stamp" aria-hidden="true"></i></span>
            <div class="dr-modal-title"><h3 id="approveReleaseTitle">Sign &amp; mark ready</h3></div>
            <button type="button" class="modal-close" onclick="closeModal('approveReleaseModal')" aria-label="Close sign and mark ready"><i class="fa-solid fa-xmark" aria-hidden="true"></i></button>
        </div>
        <div class="modal-body">
            <input type="hidden" id="arId">
            <p style="font-size:13px;color:#475569;margin-bottom:12px;">
                Sign the document and set it aside for the student to claim.
            </p>
            <div class="form-group">
                <label>Ready on <span style="color:#dc2626;">*</span></label>
                <input type="date" id="arReleaseDate" class="form-control" required>
            </div>
        </div>
        <div class="modal-footer" style="border-top:1px solid #e2e8f0;">
            <button class="btn btn-secondary" onclick="closeModal('approveReleaseModal')">Cancel</button>
            <button class="btn btn-primary" id="arSubmitBtn" onclick="submitApproveRelease()"><i class="fa-solid fa-stamp"></i> Mark ready</button>
        </div>
    </div>
</div>

<!-- --- REJECT MODAL --------------------------------------------- -->
<div class="modal-overlay" id="rejectModal" aria-labelledby="rejectTitle">
    <div class="modal-content" style="max-width:420px;">
        <div class="modal-header">
            <span class="dr-modal-icon"><i class="fa-solid fa-ban" aria-hidden="true"></i></span>
            <div class="dr-modal-title"><h3 id="rejectTitle">Reject request</h3></div>
            <button type="button" class="modal-close" onclick="closeModal('rejectModal')" aria-label="Close rejection"><i class="fa-solid fa-xmark" aria-hidden="true"></i></button>
        </div>
        <div class="modal-body">
            <input type="hidden" id="rejectId">
            <p style="font-size:13px;color:#475569;margin-bottom:12px;">Rejecting: <strong id="rejectLabel"></strong></p>
            <div class="form-group">
                <label>Rejection Reason <span style="color:#dc2626;">*</span></label>
                <textarea id="rejectReason" class="form-control" rows="3" placeholder="Enter reason for rejection?"></textarea>
            </div>
        </div>
        <div class="modal-footer" style="border-top:1px solid #e2e8f0;">
            <button class="btn btn-secondary" onclick="closeModal('rejectModal')">Cancel</button>
            <button class="btn btn-danger" id="rejectSubmit" onclick="submitReject()"><i class="fa-solid fa-ban"></i> Reject</button>
        </div>
    </div>
</div>

<!-- --- WAIVE RECEIPT MODAL -------------------------------------- -->
<!-- A receipt can be waived, but only with a typed reason, because the
     whole point of the gate is that "was the receipt seen, or was it
     waived?" has to be answerable from the record months later. A
     one-click waive with no reason turns the audit trail into "staff
     clicked a button" and the two states become indistinguishable -
     which is the failure the feature exists to prevent. The reason is
     required, and the API rejects a blank one too; this is a
     convenience, not the enforcement. -->
<div class="modal-overlay" id="waiveModal" aria-labelledby="waiveTitle">
    <div class="modal-content" style="max-width:440px;">
        <div class="modal-header">
            <span class="dr-modal-icon"><i class="fa-solid fa-circle-minus" aria-hidden="true"></i></span>
            <div class="dr-modal-title"><h3 id="waiveTitle">Waive receipt</h3></div>
            <button type="button" class="modal-close" onclick="closeModal('waiveModal')" aria-label="Close receipt waiver"><i class="fa-solid fa-xmark" aria-hidden="true"></i></button>
        </div>
        <div class="modal-body">
            <input type="hidden" id="waiveId">
            <p style="font-size:13px;color:#475569;margin-bottom:12px;">Waiving the receipt check for: <strong id="waiveLabel"></strong></p>
            <div style="background:#fef3c7;border:1px solid #fcd34d;border-radius:9px;padding:10px 12px;font-size:12.5px;color:#92400e;margin-bottom:14px;">
                <strong>Use this only when the payment is genuinely proven another way.</strong>
                A waiver lets the request move forward without the GCash screenshot. Your name, the date
                and this reason are stored permanently on the request.
            </div>
            <div class="form-group">
                <label>Why is the receipt not needed? <span style="color:#dc2626;">*</span></label>
                <textarea id="waiveReason" class="form-control" rows="3" placeholder="e.g. Student paid over the counter on Jan 12; confirmed by the cashier's OR number 4417."></textarea>
            </div>
        </div>
        <div class="modal-footer" style="border-top:1px solid #e2e8f0;">
            <button class="btn btn-secondary" onclick="closeModal('waiveModal')">Cancel</button>
            <button class="btn btn-primary" id="waiveSubmit" onclick="submitWaive()"><i class="fa-solid fa-circle-minus"></i> Waive receipt</button>
        </div>
    </div>
</div>

<!-- --- DOCUMENT PREVIEW ----------------------------------------- -->
<!-- The document as the student will receive it, rendered by
     api/document-preview.php from shared/document_templates.php ? the
     same source the print window uses, so what is approved on screen is
     what comes off the printer. -->
<div class="modal-overlay" id="docPreviewModal" aria-labelledby="docPreviewTitle">
    <div class="modal-content" id="docPreviewShell">
        <div class="modal-header">
            <span class="dr-modal-icon"><i class="fa-solid fa-file-lines" aria-hidden="true"></i></span>
            <div class="dr-modal-title"><h3 id="docPreviewTitle">Document preview</h3></div>
            <button type="button" class="modal-close" onclick="closeModal('docPreviewModal')" aria-label="Close preview"><i class="fa-solid fa-xmark" aria-hidden="true"></i></button>
        </div>
        <div class="modal-body" id="docPreviewBody">
            <div class="dq-preview-loading"><i class="fa-solid fa-spinner fa-spin"></i> Rendering the document?</div>
        </div>
        <div class="modal-footer" style="border-top:1px solid #e2e8f0;">
            <button class="btn btn-secondary" onclick="closeModal('docPreviewModal')">Close</button>
            <button class="btn btn-primary" onclick="printDoc(docPreviewId)"><i class="fa-solid fa-print"></i> Print</button>
        </div>
    </div>
</div>


<div class="modal-overlay review-dialog" id="requirementsReviewModal" role="dialog" aria-modal="true" aria-labelledby="requirementsReviewTitle">
 <div class="modal-content" style="max-width:640px"><div class="modal-header"><span class="dr-modal-icon"><i class="fa-solid fa-clipboard-check" aria-hidden="true"></i></span><div class="dr-modal-title"><h3 id="requirementsReviewTitle">Review requirements</h3></div><button type="button" class="modal-close" onclick="closeModal('requirementsReviewModal')" aria-label="Close review"><i class="fa-solid fa-xmark" aria-hidden="true"></i></button></div>
 <div class="modal-body"><p>Check the student's request and supporting documents before asking them to pay.</p><div id="requirementsReviewSummary" style="margin:16px 0"></div>
 <label for="requirementsReviewNote">Review note / reason for accepting documents in person</label><textarea id="requirementsReviewNote" rows="3" maxlength="1500" style="width:100%;margin:8px 0 16px" placeholder="Record any missing uploads accepted at the counter, or explain what needs correction."></textarea>
 <label style="display:flex;gap:10px;align-items:flex-start"><input type="checkbox" id="requirementsReviewConfirmed"> I have reviewed the requirements and confirmed they are acceptable.</label>
 <p id="requirementsReviewError" role="alert" style="color:#a12c24;margin-top:12px"></p></div>
 <div class="modal-footer"><button class="btn btn-secondary" type="button" onclick="holdReviewRequest()">Put on hold</button><button class="btn btn-primary" type="button" id="approveRequirementsButton" onclick="approveRequirements()">Approve requirements</button></div></div>
</div>
<div class="modal-overlay review-dialog" id="counterPaymentModal" role="dialog" aria-modal="true" aria-labelledby="counterPaymentTitle"><div class="modal-content" style="max-width:460px"><div class="modal-header"><span class="dr-modal-icon"><i class="fa-solid fa-receipt" aria-hidden="true"></i></span><div class="dr-modal-title"><h3 id="counterPaymentTitle">Record counter payment</h3></div><button type="button" class="modal-close" onclick="closeModal('counterPaymentModal')" aria-label="Close counter payment"><i class="fa-solid fa-xmark" aria-hidden="true"></i></button></div><div class="modal-body"><p>Confirm the fee has been received. This records the payment time and official receipt.</p><label for="counterOfficialReceipt">Official receipt number</label><input id="counterOfficialReceipt" maxlength="40" style="width:100%;margin:12px 0"><p id="counterPaymentError" role="alert" style="color:#a12c24"></p></div><div class="modal-footer"><button class="btn btn-secondary" type="button" onclick="closeModal('counterPaymentModal')">Cancel</button><button class="btn btn-primary" type="button" id="counterPaymentButton" onclick="confirmCounterPayment()">Confirm payment</button></div></div></div>
<script type="application/json" id="reviewRequestsData"><?= json_encode(array_map(static function($r){return ['id'=>(int)$r['id'],'student'=>$r['student_name'],'document'=>$r['catalog_name'] ?? $r['document_type'],'fee'=>(float)$r['fee_amount'],'files'=>array_map(static function($a){return ['id'=>(int)$a['id'],'name'=>$a['original_name']];},$r['_attachments']??[])];},$requests),JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) ?></script>
<script src="../js/document-review.js?v=1"></script>
<script>
// The API base, resolved by the server. The desk lives at /registrar/,
// so a bare relative "api/..." resolves to /registrar/api/... and 404s ?
// the same reason every other call here writes '../api/...'. Emitted by
// the server rather than hardcoded so the page keeps working wherever
// the app is deployed.
const DOC_API = <?= json_encode(app_url('/api')) ?>;
// -- Helpers ----------------------------------------------------

// The request currently open in the preview, so the footer's Print
// button knows what to print without re-reading the DOM.
let docPreviewId = 0;

function openModal(id) { const m = document.getElementById(id); if (m) { m.classList.add('active'); document.body.style.overflow = 'hidden'; } }
function closeModal(id) { const m = document.getElementById(id); if (m) { m.classList.remove('active'); document.body.style.overflow = ''; } }
document.querySelectorAll('.modal-overlay').forEach(m => {
    m.addEventListener('click', e => { if (e.target === m) { m.classList.remove('active'); document.body.style.overflow = ''; } });
});
document.addEventListener('keydown', e => {
    if (e.key === 'Escape') document.querySelectorAll('.modal-overlay.active').forEach(m => { m.classList.remove('active'); document.body.style.overflow = ''; });
});

function rowLabel(id) {
    const tr = document.querySelector('tr[data-doc="' + id + '"]');
    return tr ? (tr.dataset.label || 'Request #' + id) : 'Request #' + id;
}

async function putDoc(id, action, extra) {
    const body = Object.assign({ action: action }, extra || {});
    const res = await fetch('../api/documents.php?id=' + id, {
        method: 'PUT',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify(body)
    });
    return res.json();
}

// -- Payment Receipt -----------------------------------------
// The panel these drive is server-rendered from doc_receipt_state(),
// and the API returns the new state in the response. The desk is
// reloaded rather than patched in place because the button set is
// derived from that state: "submitted" offers Confirm and Waive,
// "verified"/"waived" offer Undo. Recomputing that in JS would mean
// reimplementing the same branch on the client, and the two would
// drift the first time a state was added.

// A receipt thumbnail is usually small and is often a photo of a phone
// screen, so it is shown inline and enlarged on click rather than
// opened in a new tab. The download link behind the image is the
// authoritative one; this is a look, not an edit.
function rqZoom(img) {
    const w = img.naturalWidth || 900;
    const h = img.naturalHeight || 1400;
    img.classList.toggle('rq-thumb-zoom');
    // Guard the zoom with a class rather than inline width/height so the
    // CSS owns the sizing and the thumbnail cannot be stretched past
    // its natural resolution by a very wide image.
    if (img.classList.contains('rq-thumb-zoom')) {
        img.style.maxWidth = Math.min(w, window.innerWidth * 0.9) + 'px';
    } else {
        img.style.maxWidth = '';
    }
}

async function rqVerify(id) {
    // confirmAction() is promise-based: it resolves true/false and knows
    // nothing about onConfirm, so the work goes in the continuation. An
    // object with an onConfirm key opens the dialog and silently does
    // nothing when it is dismissed - the button appears dead.
    const ok = await confirmAction({
        title: 'Confirm payment received?',
        body: 'Confirm you have checked the GCash receipt against the amount owed. This is recorded against your name and can be withdrawn, but it should be right.',
        confirmLabel: 'Confirm payment'
    });
    if (!ok) return;
    const d = await putDoc(id, 'verify_receipt');
    if (d.success) {
        showToast(d.data && d.data.can_process
            ? 'Receipt verified. This request can now be processed.'
            : 'Receipt verified.', 'success');
        setTimeout(() => location.reload(), 700);
    } else {
        showToast(d.message || 'Action failed.', 'error');
    }
}

function rqWaive(id) {
    document.getElementById('waiveId').value = id;
    document.getElementById('waiveLabel').textContent = rowLabel(id);
    document.getElementById('waiveReason').value = '';
    openModal('waiveModal');
}

async function submitWaive() {
    const id = document.getElementById('waiveId').value;
    const reason = document.getElementById('waiveReason').value.trim();
    // The API rejects a blank reason too; this is here so the clerk gets
    // the message beside the field rather than as a toast after a
    // round-trip.
    if (!reason) { showToast('Please say why the receipt is not needed.', 'error'); return; }
    const btn = document.getElementById('waiveSubmit');
    btn.disabled = true;
    btn.innerHTML = '<i class="fa-solid fa-spinner fa-spin"></i> Saving\u2026';
    try {
        const d = await putDoc(id, 'waive_receipt', { waive_reason: reason });
        if (d.success) {
            closeModal('waiveModal');
            showToast('Receipt requirement waived.', 'success');
            setTimeout(() => location.reload(), 600);
        } else {
            showToast(d.message || 'Action failed.', 'error');
        }
    } catch (err) {
        showToast('Network error.', 'error');
    } finally {
        btn.disabled = false;
        btn.innerHTML = '<i class="fa-solid fa-circle-minus"></i> Waive receipt';
    }
}

async function rqReset(id) {
    const ok = await confirmAction({
        title: 'Withdraw this sign-off?',
        body: 'The request goes back to awaiting your decision. The uploaded receipt is kept &#8212; only the staff decision is cleared.',
        confirmLabel: 'Withdraw'
    });
    if (!ok) return;
    const d = await putDoc(id, 'reset_receipt');
    if (d.success) {
        showToast('Receipt sign-off withdrawn.', 'success');
        setTimeout(() => location.reload(), 600);
    } else {
        showToast(d.message || 'Action failed.', 'error');
    }
}

// -- New Request Modal ------------------------------------------
// Guided intake logic lives in js/document-intake.js.

// -- Process ----------------------------------------------------
//
// The first step of every request, so it is the one that must never
// misfire. Two things were wrong with it before:
//
//  1. It called native confirm(). A browser dialog cannot be styled,
//     blocks the page, and reads as an error state ? the clerk's
//     first instinct is that the button is broken. The other two
//     actions use proper modals, so this one was inconsistent too.
//  2. Nothing stopped a double click. The request is fetched, the
//     status moves, the row is stale until reload ? and a second
//     click in that window sends a second transition, which the API
//     rejects with a message the clerk never sees because the page
//     reloads underneath them.
//
// So: the button disables itself and says what it is doing, and a
// failure puts the row back exactly as it was. No dialog at all ?
// starting to prepare a document is reversible, unlike signing it
// or handing it over, and those two still ask.
async function processDoc(id, btn) {
    if (btn && btn.disabled) return;
    const label = btn ? btn.innerHTML : '';
    if (btn) {
        btn.disabled = true;
        btn.innerHTML = '<i class="fa-solid fa-spinner fa-spin"></i> Starting?';
    }
    try {
        const d = await putDoc(id, 'process');
        if (d.success) {
            showToast('Set to being prepared.', 'success');
            location.reload();
            return;
        }
        showToast(d.message || 'Could not start this request.', 'error');
    } catch (e) {
        showToast('Network error. Nothing was changed.', 'error');
    }
    // Only reached on failure ? on success the page is reloading, so
    // restoring the button would only be seen for a frame.
    if (btn) { btn.disabled = false; btn.innerHTML = label; }
}

// -- Approve & Release -----------------------------------------
function approveRelease(id) {
    document.getElementById('arId').value = id;
    document.getElementById('arReleaseDate').value = '';
    openModal('approveReleaseModal');
}

async function submitApproveRelease() {
    const id = document.getElementById('arId').value;
    const releaseDate = document.getElementById('arReleaseDate').value;
    if (!releaseDate) { showToast('Please select the date the document is ready.', 'error'); return; }
    const btn = document.getElementById('arSubmitBtn');
    btn.disabled = true;
    btn.innerHTML = '<i class="fa-solid fa-spinner fa-spin"></i> Saving\u2026';
    try {
        const d = await putDoc(id, 'ready', { approval_reason: 'Signed by registrar', release_date: releaseDate });
        if (d.success) {
            closeModal('approveReleaseModal');
            // The pickup notice is sent by the same call, and it can fail
            // while the status change succeeds. Saying only "ready to
            // claim" would leave the clerk believing the student was
            // told, and the student waiting for an email that never went.
            const pick = d.data && d.data.pickup_email;
            if (pick && d.data && d.data.pickup_sent === 0) {
                showToast('Document is ready, but no pickup email went out: ' + pick, 'warning');
            } else {
                showToast('Document signed and ready to claim. ' + (pick || ''), 'success');
            }
            setTimeout(() => location.reload(), 1400);
        } else {
            showToast(d.message || 'Action failed.', 'error');
        }
    } catch (err) {
        showToast('Network error.', 'error');
    } finally {
        btn.disabled = false;
        btn.innerHTML = '<i class="fa-solid fa-stamp"></i> Mark ready';
    }
}

// -- Claim ----------------------------------------------------
// This one must ask. Unlike "start preparing", handing a document
// over takes payment and cannot be undone from the desk, so the clerk
// needs a deliberate yes.
//
// It used to call native confirm(), which the browser draws itself:
// unstyled, titled "localhost says", blocking the whole tab. It read
// as a failure rather than a question, and the clerk's first
// instinct was that the button was broken.
async function claimDoc(id, btn) {
    if (btn && btn.disabled) return;
    const btnLabel = btn ? btn.innerHTML : '';
    const docName = rowLabel(id);
    const ok = await confirmAction({
        title: 'Claim document',
        body: 'Hand <strong>' + escText(docName) + '</strong> to the student? ' +
              'This closes the request and cannot be undone from the desk.',
        confirmLabel: 'Claim & close',
        tone: 'primary'
    });
    if (!ok) return;

    // Same double-click guard as processDoc: the status moves on the
    // server but the row stays stale until reload, so a second click
    // in that window would send a second transition.
    if (btn) {
        btn.disabled = true;
        btn.innerHTML = '<i class="fa-solid fa-spinner fa-spin"></i> Claiming?';
    }
    putDoc(id, 'claim').then(d => {
        if (d.success) { showToast('Document claimed.', 'success'); location.reload(); return; }
        showToast(d.message || 'Action failed.', 'error');
        if (btn) { btn.disabled = false; btn.innerHTML = btnLabel; }
    }).catch(() => {
        showToast('Network error. Nothing was changed.', 'error');
        if (btn) { btn.disabled = false; btn.innerHTML = btnLabel; }
    });
}

/* Re-derive whether this request is still held.

   The clearance and balance gates used to be decided once, when the
   request was filed, and never looked at again ? so a student who
   paid the next morning stayed blocked forever with nothing on screen
   to say so. This asks the question again on demand. */
async function recheckDoc(id) {
    const btn = document.querySelector(`tr[data-doc="${id}"] .dq-recheck`);
    if (btn) { btn.disabled = true; btn.innerHTML = '<i class="fa-solid fa-spinner fa-spin"></i> Checking'; }
    try {
        const d = await putDoc(id, 'recheck');
        showToast(d.message || 'Checked.', d.success ? 'success' : 'error');
        // Reload either way: a release changes the status pill, the
        // waiting column and the action button all at once.
        setTimeout(() => location.reload(), 700);
    } catch (err) {
        showToast('Could not re-check. Is the server reachable?', 'error');
        if (btn) { btn.disabled = false; btn.innerHTML = '<i class="fa-solid fa-rotate"></i> Re-check'; }
    }
}

    // Lift a hold the registrar set by hand.
    //
    // Confirms first, via the house confirmAction() modal rather than a
    // native confirm(). The desk's own Collect confirmation was the reason
    // that component exists: an OS-drawn dialog looks like an error state
    // and it was mistaken for a broken button. This is the same class of
    // mistake, so it uses the same fix.
    async function liftHold(id) {
        const ok = await confirmAction({
            title: 'Lift this hold?',
            body: 'This request goes straight back into your queue. The lift is ' +
                  'recorded in the log with your name.',
            confirmLabel: 'Lift hold'
        });
        if (!ok) return;
        const btn = document.querySelector(`tr[data-doc="${id}"] .dq-lift`);
        if (btn) { btn.disabled = true; btn.innerHTML = '<i class="fa-solid fa-spinner fa-spin"></i> Lifting'; }
        try {
            const d = await putDoc(id, 'lift_hold');
            showToast(d.message || 'Hold lifted.', d.success ? 'success' : 'error');
            // Reload either way: lifting changes the hold, the amber rail,
            // the waiting column and the "Needs something first" count.
            setTimeout(() => location.reload(), 700);
        } catch (err) {
            showToast('Could not lift the hold. Is the server reachable?', 'error');
            if (btn) { btn.disabled = false; btn.innerHTML = '<i class="fa-solid fa-lock-open"></i> Lift hold'; }
        }
    }

// -- Document preview --------------------------------------------
// The endpoint returns a full HTML document, so it is loaded into an
// iframe rather than injected. Injecting it would run the preview's own
// markup inside the desk, and the desk's CSP forbids framing anyway
// (frame-ancestors 'none'), so an iframe is the only shape that works
// under our own headers. Same-origin, and the endpoint checks the
// session itself ? an iframe cannot be tricked into showing a document
// the clerk could not already fetch.
function openPreview(id) {
    docPreviewId = id;
    const shell  = document.getElementById('docPreviewShell');
    const body   = document.getElementById('docPreviewBody');
    const title  = document.getElementById('docPreviewTitle');
    const label  = rowLabel(id);
    if (title && label) title.textContent = label;
    openModal('docPreviewModal');
    if (shell) shell.classList.add('dq-preview-shell');
    if (body) body.innerHTML = '<div class="dq-preview-loading"><i class="fa-solid fa-spinner fa-spin"></i> Rendering the document?</div>';

    // Rebuild rather than reuse, so re-opening the same request always
    // re-fetches instead of flashing a cached render.
    const frame = document.createElement('iframe');
    frame.className = 'dq-preview-frame';
    frame.title = 'Document preview';
    frame.setAttribute('src', DOC_API + '/document-preview.php?id=' + encodeURIComponent(id));
    frame.addEventListener('load', () => {
        const d = frame.contentDocument;
        if (!d) return;
        // Centre the sheet on a mat. The template already caps the page
        // width for screen (@media screen .dt-doc), so nothing here may
        // restyle the document itself ? the first version of this forced
        // width/background onto the sheet and fought the template, which
        // is what made the preview look disorganised. Only the body
        // around the sheet is touched.
        //
        // The mat is a SCREEN decoration and must never reach the paper.
        // It used to be assigned as inline styles on the iframe's body,
        // which printDoc() then faithfully printed: a grey background, body
        // padding and a drop shadow around the sheet, so the printed page
        // looked like a screenshot pasted onto paper rather than a document
        // the registrar had typed. A stylesheet rule cannot undo an inline
        // style without !important, so rather than escalate to !important
        // and fight specificity, the mat is injected as a @media screen
        // block. Print then has nothing to override and the sheet prints
        // bare, exactly as dt_standalone_html() renders it.
        const sheet = d.querySelector('.dt-doc');
        if (sheet) {
            const style = d.createElement('style');
            style.textContent =
                '@media screen{' +
                'html{background:#e2e8f0}' +
                'body{background:#e2e8f0;margin:0;display:flex;' +
                'justify-content:center;align-items:flex-start;' +
                'min-height:100%;padding:20px 16px 32px}' +
                '.dt-doc{box-shadow:0 6px 24px rgba(15,23,42,.16)}' +
                '}';
            d.head.appendChild(style);
        } else {
            // No sheet wrapper (an unexpected template): fall back to
            // filling the frame rather than leaving a blank mat.
            const fallback = d.createElement('style');
            fallback.textContent = '@media screen{html{height:100%}}';
            d.head.appendChild(fallback);
        }
    });
    if (body) { body.innerHTML = ''; body.appendChild(frame); }
}

// Print the document already loaded in the preview iframe.
//
// This used to call window.open(?'&print=1'), which opened a NEW TAB on
// every print. The document is already on screen, so that was pure
// friction: the clerk read it in one tab and then had to find and close
// another. Calling print() on the iframe's own window prints exactly
// the same document, in place.
//
// The iframe is same-origin (the endpoint checks the session itself), so
// reaching into its contentWindow is permitted. If it is ever not ? a
// cross-origin response, a browser quirk ? fall back to the standalone
// view rather than failing silently.
function printDoc(id) {
    const frame = document.querySelector('.dq-preview-frame');
    if (frame) {
        if(window.ExportSecurity&&!window.ExportSecurity.isExecuting()) return window.ExportSecurity.run({report:'Registrar document',format:'print-pdf',resource:'document-preview:'+id},()=>printDoc(id));
        try {
            const w = frame.contentWindow;
            if (w && typeof w.print === 'function') {
                w.focus();
                w.print();
                return;
            }
        } catch (e) {
            // Fall through to the standalone window below.
        }
    }
    // No preview open (or it is unreachable): print it directly.
    if (!id) { showToast('Open a document first.', 'error'); return; }
    const w = window.open(DOC_API + '/document-preview.php?id=' + encodeURIComponent(id) + '&print=1', '_blank');
    if (!w) { showToast('Allow pop-ups to print this document.', 'error'); return; }
    w.addEventListener('load', () => {
        try { w.focus(); w.print(); } catch (e) { /* the user can still print manually */ }
    });
}

// -- Reject -----------------------------------------------------
function rejectDoc(id) {
    document.getElementById('rejectId').value = id;
    document.getElementById('rejectLabel').textContent = rowLabel(id);
    document.getElementById('rejectReason').value = '';
    openModal('rejectModal');
}

async function submitReject() {
    const id = document.getElementById('rejectId').value;
    const reason = document.getElementById('rejectReason').value.trim();
    if (!reason) { showToast('Please enter a rejection reason.', 'error'); return; }
    const btn = document.getElementById('rejectSubmit');
    btn.disabled = true;
    btn.innerHTML = '<i class="fa-solid fa-spinner fa-spin"></i> Rejecting\u2026';
    try {
        const d = await putDoc(id, 'reject', { rejection_reason: reason });
        if (d.success) { showToast('Request rejected.', 'success'); location.reload(); }
        else showToast(d.message || 'Action failed.', 'error');
    } catch (err) {
        showToast('Network error.', 'error');
    } finally {
        btn.disabled = false;
        btn.innerHTML = '<i class="fa-solid fa-ban"></i> Reject';
    }
}

// -- Detail Row Toggle ------------------------------------------
// `open` here means "the row is currently open", so that aria-expanded
// and the chevron can report the pre-toggle state. It was previously
// the other way round: the detail row ships with display:none, so the
// check matched the closed state, the flag was then used as "should I
// close it", and every click closed the row that was already closed.
//
// The buttons in this cell MUST end their own handler with
// event.stopPropagation(). The row itself is clickable and calls this
// same function, so a click on View that also bubbles up fires the
// handler twice: the row opens and closes within the same tick and
// ends exactly where it started. A stopPropagation on a wrapper
// element is no defence ? a wrapper is a DESCENDANT of the row, so it
// runs first and the row's handler still runs. Only stopping it at the
// button prevents the second call. tests/process_check.php clicks the
// live page and counts invocations, so this cannot come back quietly.
function toggleDetail(id) {
    const row = document.getElementById('detail-' + id);
    if (!row) return;
    const isOpen = row.style.display !== 'none';
    row.style.display = isOpen ? 'none' : '';
    // The button is the only control that reports whether the row is
    // open, and a screen-reader user has no row to click.
    document.querySelectorAll('.dq-view[data-doc="' + id + '"]').forEach(b => {
        b.setAttribute('aria-expanded', isOpen ? 'false' : 'true');
        const icon = b.querySelector('i');
        if (icon) icon.className = 'fa-solid ' + (isOpen ? 'fa-chevron-down' : 'fa-chevron-up');
    });
}

// -- Search + Filters -------------------------------------------
function applyFilters() {
    const q = (document.getElementById('docSearch').value || '').trim().toLowerCase();
    const st = document.getElementById('statusFilter').value;
    const stage = document.getElementById('workflowFilter').value;
    const rt = document.getElementById('typeFilter').value;
    const wf = document.getElementById('waitFilter').value;
    let visible = 0;
    document.querySelectorAll('table tbody tr[data-doc]').forEach(tr => {
        const text = tr.textContent.toLowerCase();
        const matchQ = !q || text.includes(q);
        const matchS = !st || tr.dataset.status === st;
        const matchR = !rt || tr.dataset.reqtype === rt;
        // The waiting filter is the one a clerk actually reaches for:
        // "show me only what is not moving" is a question the status
        // dropdown cannot answer, because blocking is not a status.
        const matchW = !wf
            || (wf === 'actionable' && tr.dataset.actionable === '1')
            || (wf === 'blocked'     && tr.dataset.blocked === '1')
            || (wf === 'late'        && tr.dataset.late === '1');
        const show = matchQ && matchS && matchR && matchW && (!stage || tr.dataset.workflow === stage);
        tr.style.display = show ? '' : 'none';
        const detail = document.getElementById('detail-' + tr.dataset.doc);
        if (detail) detail.style.display = 'none';
        if (show) visible++;
    });
    // Say so plainly when nothing matched, instead of leaving a blank table.
    const noMatch = document.getElementById('docNoMatch');
    if (noMatch) noMatch.style.display = visible === 0 ? '' : 'none';
    document.getElementById('showingCount').textContent = visible;
}
document.getElementById('docSearch').addEventListener('input', applyFilters);
applyFilters();

// -- Revenue Date Filter ----------------------------------------
function applyRevFilter() {
    const from = document.getElementById('revFrom').value;
    const to = document.getElementById('revTo').value;
    window.location.href = 'documents.php?from=' + encodeURIComponent(from) + '&to=' + encodeURIComponent(to);
}
</script>

<script src="../js/request-view-modal.js?v=1"></script>
<script src="../js/document-intake.js?v=20261117"></script>
<?php
$deskData = array_map(static function($r) {
 return ['id'=>(int)$r['id'],'reference'=>$r['request_id']??('#'.$r['id']),'student_id'=>(int)$r['student_id'],'catalog_id'=>(int)($r['catalog_id']??0),'student'=>$r['student_name'],'number'=>$r['student_number'],'document'=>$r['catalog_name']??$r['document_type'],'stage'=>$r['document_status'],'fee'=>(float)$r['fee_amount'],'quantity'=>(int)($r['quantity']??1),'campus'=>$r['campus']??'','filed'=>substr($r['request_date'],0,10),'hold'=>$r['_blocker']['reason']??'','manual_hold'=>($r['blocked_source']??'')==='registrar','review_pending'=>doc_review_pending($r),'payment_pending'=>doc_payment_pending($r),'paid_at'=>$r['paid_at']??null,'receipt'=>!empty($r['payment_receipt_path']),'receipt_state'=>doc_receipt_state($r),'receipt_image'=>in_array(strtolower(pathinfo($r['payment_receipt_path']??'',PATHINFO_EXTENSION)),['jpg','jpeg','png','webp'],true),'receipt_reference'=>$r['official_receipt']??'','payment'=>$r['payment_method']??'Counter','missing'=>$r['_missing']??[],'files'=>array_map(static function($a){return ['id'=>(int)$a['id'],'name'=>$a['original_name']];},$r['_attachments']??[])];
},$requests);
$deskStudents = array_map(static function($s){return ['id'=>(int)$s['id'],'name'=>$s['name'],'number'=>$s['student_number'],'program'=>$s['course']??'','year'=>$s['year_level']??'','campus'=>$s['campus']??'','photo'=>studentPhotoUrl($s,'../')];},$students);
$deskRequirements=[];foreach($catalog as $c){$deskRequirements[(int)$c['id']]=doc_requirements((int)$c['id']);}
?>
<script id="documentDeskData" type="application/json"><?= json_encode(['requests'=>$deskData,'students'=>$deskStudents,'requirements'=>$deskRequirements,'upload_limit'=>DOC_ATTACHMENT_MAX_BYTES,'upload_extensions'=>DOC_ATTACHMENT_EXT],JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) ?></script>
<script src="../js/document-reference.js?v=<?= filemtime(__DIR__ . '/../js/document-reference.js') ?>"></script>
<?php include '../includes/footer.php'; ?>








