<?php
// ============================================================
//  REGISTRAR/RFID-KIOSK.PHP
//  Campus gate scanner for signed-in Registrar workstations.
// ============================================================

require_once __DIR__ . '/../shared/security_headers.php';
require_once __DIR__ . '/../shared/csrf_guard.php';
require_once __DIR__ . '/../shared/database.php';
requireRole('staff');

$db = Database::getInstance();
$manageStation = in_array(getCurrentUserRole(), ['super_admin', 'registrar_admin'], true);
$readers = array_column($db->fetchAll("SELECT id,name,location,reader_type FROM card_readers WHERE status='active' ORDER BY name"), null, 'id');
$stationError = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$manageStation) {
        http_response_code(403);
        exit('Registrar administrator access is required to change the station.');
    }
    requireCsrf();
    $readerId = filter_input(INPUT_POST, 'reader_id', FILTER_VALIDATE_INT);
    if (isset($readers[$readerId])) {
        setcookie('bcp_campus_reader', (string) $readerId, [
            'expires' => time() + 31536000,
            'path' => app_url('registrar/rfid-kiosk.php'),
            'secure' => (bool) ini_get('session.cookie_secure'),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        header('Location: rfid-kiosk.php', true, 303);
        exit;
    }
    http_response_code(422);
    $stationError = 'Select an active RFID reader.';
}
$localConfig = __DIR__ . '/../shared/config.local.php';
if (is_file($localConfig)) include_once $localConfig;
$defaultReader = defined('SCANNER_READER_ID') ? (int) SCANNER_READER_ID : 0;
$savedReader = filter_input(INPUT_COOKIE, 'bcp_campus_reader', FILTER_VALIDATE_INT);
$currentReader = $readers[$savedReader] ?? $readers[$defaultReader] ?? null;
$currentReaderId = $currentReader ? (int) $currentReader['id'] : 0;
header('Cache-Control: private, no-store');

?><!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>BCP RFID Scanner</title>
    <meta name='csrf-token' content='<?= csrfToken() ?>' />
    <script src='../js/csrf.js'></script>
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css">
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
<style>
* { margin:0; padding:0; box-sizing:border-box; }
html,body { height:100%; }
body {
    font-family:'Inter',-apple-system,BlinkMacSystemFont,sans-serif;
    background:linear-gradient(145deg,#f0f4ff,#e8eef9,#f4f8ff);
    min-height:100vh; display:flex; align-items:center; justify-content:center;
    color:#1e293b;
}
.kiosk { width:100%; max-width:580px; padding:24px 20px 32px; text-align:center; }

.top-bar { display:flex; align-items:center; justify-content:space-between; margin-bottom:28px; }
.school-brand { display:flex; align-items:center; gap:10px; }
.school-brand img { width:38px; height:38px; object-fit:contain; border-radius:8px; }
.school-brand .name { text-align:left; }
.school-brand .name .college { font-size:13px; font-weight:700; color:#0f172a; line-height:1.1; }
.school-brand .name .sub { font-size:10px; color:#94a3b8; }

.station-trigger {
    display:flex; align-items:center; gap:5px; padding:6px 14px; border-radius:999px;
    font-size:11px; font-weight:600; cursor:pointer; border:none; font-family:inherit;
    background:#eef4ff; color:#2563eb; transition:all .2s;
}
.station-trigger:hover { background:#dbeafe; }
.station-trigger.none { background:#fef3c7; color:#b45309; }

/* Modal - no auto-focus trap */
.station-dialog { margin:auto; padding:22px; width:min(420px,calc(100vw - 32px)); border:1px solid #c7d7fe; border-radius:16px; background:#fff; color:#172554; }
.station-dialog::backdrop { background:#10234488; }
.station-dialog h2 { margin:0 0 12px; font-size:20px; }
.station-dialog label { display:block; margin-bottom:6px; font-weight:600; }
.wide-select { width:100%; padding:10px 12px; border:1px solid #c7d7fe; border-radius:8px; background:#fff; color:inherit; }
.station-error { margin-top:12px; color:#9f1239; }
.modal-actions { display:flex; gap:10px; justify-content:flex-end; margin-top:14px; }
.modal-actions button { padding:8px 18px; border-radius:10px; font-size:13px; font-weight:600; cursor:pointer; border:none; font-family:inherit; }
.btn-cancel { background:#f1f5f9; color:#475569; }
.btn-cancel:hover { background:#e2e8f0; }
.btn-confirm { background:#2563eb; color:white; }
.btn-confirm:hover { background:#1d4ed8; }
.btn-confirm:disabled { opacity:0.5; cursor:not-allowed; }

/* Main scan ready */
.ready { display:block; }
.ready.hide { display:none; }
.ready-icon { width:88px; height:88px; margin:0 auto 22px; background:white; border-radius:50%; display:flex; align-items:center; justify-content:center; font-size:32px; color:#2563eb; box-shadow:0 4px 20px rgba(37,99,235,0.12); position:relative; }
.ready-icon::after{content:'';position:absolute;inset:-5px;border-radius:50%;border:2px solid rgba(37,99,235,0.15);animation:ripple 2s ease-out infinite;}
@keyframes ripple{0%{transform:scale(0.92);opacity:1}100%{transform:scale(1.4);opacity:0}}
.ready h2{font-size:20px;font-weight:700;color:#0f172a;margin-bottom:4px;}
.ready p{font-size:14px;color:#64748b;}
.ready .hint{font-size:12px;color:#94a3b8;margin-top:14px;display:flex;align-items:center;justify-content:center;gap:6px;}

#cardUid{position:fixed;left:-9999px;opacity:0;}

.result{display:none;}
.result.show{display:block;animation:slideUp .4s ease;}
@keyframes slideUp{from{opacity:0;transform:translateY(16px)}to{opacity:1;transform:translateY(0)}}
.status-badge{display:inline-flex;align-items:center;gap:8px;padding:8px 20px;border-radius:999px;font-size:13px;font-weight:700;margin-bottom:16px;}
.status-badge.granted{background:#dcfce7;color:#16a34a;}
.status-badge.denied{background:#fee2e2;color:#dc2626;}
.profile-card{background:white;border-radius:20px;padding:28px 24px 20px;box-shadow:0 4px 24px rgba(0,0,0,0.06);border:1px solid #e2e8f0;}
.avatar{width:76px;height:76px;border-radius:50%;margin:0 auto 10px;display:flex;align-items:center;justify-content:center;font-size:30px;font-weight:700;color:white;border:3px solid #f1f5f9;}
.avatar.blue{background:linear-gradient(135deg,#2563eb,#1d4ed8)}
.avatar.green{background:linear-gradient(135deg,#16a34a,#15803d)}
.avatar.purple{background:linear-gradient(135deg,#7c3aed,#6d28d9)}
.avatar.orange{background:linear-gradient(135deg,#b45309,#92400e)}
.avatar.pink{background:linear-gradient(135deg,#db2777,#be185d)}
.name{font-size:24px;font-weight:700;color:#0f172a;}
.id-num{font-size:13px;color:#64748b;margin-top:4px;}
.course-badge{display:inline-block;padding:4px 14px;border-radius:999px;background:#eef4ff;color:#2563eb;font-size:12px;font-weight:600;margin-top:10px;}
.info-grid{display:grid;grid-template-columns:1fr 1fr;gap:10px;margin-top:16px;padding-top:14px;border-top:1px solid #f1f5f9;}
.info-block{text-align:left;}
.info-block .lbl{font-size:10px;color:#94a3b8;text-transform:uppercase;letter-spacing:0.3px;}
.info-block .val{font-size:14px;font-weight:600;color:#1e293b;margin-top:2px;}
.scan-footer{display:flex;align-items:center;justify-content:center;gap:6px;font-size:12px;color:#94a3b8;margin-top:12px;padding-top:10px;border-top:1px solid #f1f5f9;}
.denied-icon{width:76px;height:76px;border-radius:50%;margin:0 auto 10px;display:flex;align-items:center;justify-content:center;background:#f8fafc;color:#94a3b8;font-size:28px;}
.kiosk-footer{margin-top:24px;font-size:12px;color:#94a3b8;display:flex;align-items:center;justify-content:center;gap:6px;}
.kiosk-footer .dot{width:6px;height:6px;border-radius:50%;background:#16a34a;animation:pulse 1.5s infinite;}
@keyframes pulse{0%,100%{opacity:1}50%{opacity:.2}}
</style>
</head>
<body>
<div class="kiosk">
    <div class="top-bar">
        <div class="school-brand">
            <img src="../assets/images/BCP_LOGO.png" alt="BCP">
            <div class="name">
                <div class="college">Bestlink College of the Philippines</div>
                <div class="sub">RFID Access System</div>
            </div>
        </div>
        <?php if ($manageStation): ?>
            <button type="button" class="station-trigger <?= $currentReader ? '' : 'none' ?>" id="stationBtn" aria-haspopup="dialog">
                <?= $currentReader ? htmlspecialchars($currentReader['name']) : 'Set station' ?>
            </button>
        <?php else: ?>
            <span class="station-trigger <?= $currentReader ? '' : 'none' ?>">
                <?= $currentReader ? htmlspecialchars($currentReader['name']) : 'Station not configured' ?>
            </span>
        <?php endif; ?>
    </div>

    <input type="text" id="cardUid" autocomplete="off" inputmode="numeric" />

    <div class="ready" id="readyState">
        <div class="ready-icon"><i class="fas fa-credit-card"></i></div>
        <h2>Tap Your Card</h2>
        <p>Hold your RFID card near the reader</p>
        <div class="hint"><i class="fas fa-wave-square"></i> 125kHz · NFC</div>
    </div>

    <div class="result" id="result">
        <div class="status-badge" id="statusBadge"><i class="fas fa-check-circle"></i> <span id="statusText">Access Granted</span></div>
        <div class="profile-card">
            <div class="avatar blue" id="avatarEl">JD</div>
            <div class="name" id="studentName">—</div>
            <div class="id-num" id="studentId">—</div>
            <div class="course-badge" id="studentCourse">—</div>
            <div class="info-grid">
                <div class="info-block"><div class="lbl">Time</div><div class="val" id="tapTime">—</div></div>
                <div class="info-block"><div class="lbl">Date</div><div class="val" id="tapDate">—</div></div>
                <div class="info-block"><div class="lbl">Year Level</div><div class="val" id="studentYear">—</div></div>
                <div class="info-block"><div class="lbl">Station</div><div class="val" id="stationVal">—</div></div>
            </div>
            <div class="scan-footer" id="scanFooter"></div>
        </div>
    </div>

    <div class="kiosk-footer">
        <span class="dot"></span> <span>Ready</span> <span>·</span>
        <span id="lastAction" style="color:#64748b;">Awaiting tap</span>
    </div>
</div>

<?php if ($manageStation): ?>
<dialog class="station-dialog" id="stationModal" aria-labelledby="stationTitle">
    <h2 id="stationTitle">Change station</h2>
    <form method="post" action="rfid-kiosk.php">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrfToken()) ?>">
        <label for="readerSelect">Active RFID reader</label>
        <select class="wide-select" id="readerSelect" name="reader_id" required>
            <option value="">Choose a station</option>
            <?php foreach ($readers as $r): ?>
                <option value="<?= (int) $r['id'] ?>" <?= $currentReaderId === (int) $r['id'] ? 'selected' : '' ?>>
                    <?= htmlspecialchars($r['name'] . ' — ' . $r['location']) ?>
                </option>
            <?php endforeach; ?>
        </select>
        <?php if ($stationError): ?><p class="station-error" role="alert"><?= htmlspecialchars($stationError) ?></p><?php endif; ?>
        <div class="modal-actions">
            <button class="btn-cancel" id="stationCancel" type="button">Cancel</button>
            <button class="btn-confirm" type="submit" <?= !$readers ? 'disabled' : '' ?>>Save station</button>
        </div>
    </form>
</dialog>
<?php endif; ?>

<script>
(function() {
    // Main scan
    var inp=document.getElementById('cardUid'), ready=document.getElementById('readyState'), res=document.getElementById('result'),
        sb=document.getElementById('statusBadge'), st=document.getElementById('statusText'), av=document.getElementById('avatarEl'),
        sn=document.getElementById('studentName'), sid=document.getElementById('studentId'), sc=document.getElementById('studentCourse'),
        sy=document.getElementById('studentYear'), tt=document.getElementById('tapTime'), td=document.getElementById('tapDate'),
        sv=document.getElementById('stationVal'), sf=document.getElementById('scanFooter'), la=document.getElementById('lastAction');
    var cols=['blue','green','purple','orange','pink'];
    function col(s){var h=0;for(var i=0;i<(s||'').length;i++){h=((h<<5)-h)+s.charCodeAt(i);h|=0;}return cols[Math.abs(h)%cols.length];}
    function init(s){var p=(s||'').trim().split(' ');return((p[0]||'')[0]||'')+((p[1]||'')[0]||'');}
    const station = document.getElementById('stationModal');
    const reader = <?= json_encode($currentReader, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
    const openStation = document.getElementById('stationBtn');
    openStation?.addEventListener('click', () => station.showModal());
    document.getElementById('stationCancel')?.addEventListener('click', () => station.close());
    if (station?.querySelector('[role="alert"]')) station.showModal();
    if (!station?.open) inp.focus();
    document.addEventListener('click', function(event) {
        if (!station?.open && !event.target.closest('button,a,input,select')) inp.focus();
    });

    let resetResult;
    function show(ok,data){
        clearTimeout(resetResult);
        ready.classList.add('hide');res.classList.add('show');
        var n=new Date();tt.textContent=n.toLocaleTimeString('en-US',{hour:'2-digit',minute:'2-digit',second:'2-digit'});
        td.textContent=n.toLocaleDateString('en-US',{weekday:'long',month:'long',day:'numeric',year:'numeric'});
        var evtLabel=data&&data.event_type?(data.event_type==='entry'?'Entry':'Exit'):'';
        if(data&&data.actual_reader){sv.textContent=data.actual_reader.name+' ('+data.actual_reader.location+')';sf.textContent=(evtLabel?evtLabel+' · ':'')+data.actual_reader.name+' · '+data.actual_reader.location;}
        else{sv.textContent='—';sf.innerHTML='';}
        la.textContent=ok&&data&&data.student?((data.student.first_name||'')+' '+(data.student.last_name||'')).trim()+' '+(evtLabel||'tapped'):(data&&data.message?data.message:'Denied');
        if(ok&&data&&data.student){
            var s=data.student,n=((s.first_name||'')+' '+(s.last_name||'')).trim()||'Student';
            sb.className='status-badge granted';sb.innerHTML='<i class="fas fa-check-circle"></i> <span>Access Granted</span>';
            av.className='avatar '+col(n);av.textContent=init(n);sn.textContent=n;
            sid.textContent=s.student_number||'—';sc.textContent=s.course||'—';sy.textContent=s.year_level?s.year_level+' Year':'—';
        }else{
            sb.className='status-badge denied';sb.innerHTML='<i class="fas fa-times-circle"></i> <span>Access Denied</span>';
            av.className='denied-icon';av.innerHTML='<i class="fas fa-user-slash"></i>';sn.textContent='—';sid.textContent='—';sc.textContent='—';sy.textContent='—';
        }
        resetResult = setTimeout(function(){res.classList.remove('show');ready.classList.remove('hide');inp.value='';inp.focus();la.textContent='Awaiting tap';},5000);
    }
    // For a bidirectional reader, alternate successful taps within this session.
    const lastEvent = new Map();
    let scanning = false;
    inp.addEventListener('input', function() {
        this.value = this.value.replace(/[^0-9]/g, '').slice(0, 10);
        if (scanning || this.value.length !== 10) return;
        if (!reader) {
            la.textContent = 'No station selected. Ask a Registrar administrator to configure this scanner.';
            this.value = '';
            return;
        }
        scanning = true;
        la.textContent = 'Processing…';
        const uid = this.value;
        const evt = reader.reader_type === 'both' && lastEvent.get(uid) === 'entry' ? 'exit' : 'entry';
        const payload = {card_uid: uid, reader_id: reader.id, event_type: evt};
        fetch('../api/rfid-scan.php',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify(payload)})
        .then(function(r) { return r.json(); })
        .then(function(d) {
            if (d.success && reader.reader_type === 'both') lastEvent.set(uid, evt);
            show(d.success, d);
        })
        .catch(function() { show(false, {message:'Network error'}); })
        .finally(function() { inp.value = ''; scanning = false; });
    });
})();
</script>
</body>
</html>
