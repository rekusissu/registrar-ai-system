<?php
// VERIFY-STUDENT.PHP - Public student verification (zero PII)
require_once __DIR__ . '/shared/security_headers.php';
require_once __DIR__ . '/shared/database.php';
$db = Database::getInstance();
$verified = false; $notFound = false;
$studentId = intval($_GET['student_id'] ?? 0);
if ($studentId > 0) {
    $row = $db->fetchOne("SELECT si.id, si.status, si.expiry_date FROM student_ids si WHERE si.student_id = ? LIMIT 1", [$studentId]);
    if ($row) {
        $isValid = $row['status'] === 'active' && ($row['expiry_date'] === null || $row['expiry_date'] >= date('Y-m-d'));
        $verified = $isValid;
        if (!$isValid) $notFound = true;
    } else {
        // Fallback: check if the student exists at all (enrolled but no ID card issued yet)
        $student = $db->fetchOne("SELECT id, status FROM students WHERE id = ? LIMIT 1", [$studentId]);
        if ($student && in_array($student['status'], ['active','enrolled','probation','at-risk'], true)) {
            $verified = true;
            $autoCreatedSid = false;
        } else {
            $notFound = true;
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8" />
<meta name="viewport" content="width=device-width, initial-scale=1" />
<title>Student ID Verification | Bestlink College of the Philippines</title>
<link rel="icon" type="image/x-icon" href="assets/images/favicon.ico" />
<style>
:root {
    color-scheme: light;
    --navy: #0b2246;
    --ink: #122748;
    --muted: #495e7b;
    --line: #d5e1ef;
    --paper: #fff;
}
* { box-sizing: border-box; }
body {
    margin: 0;
    padding: 24px 16px 32px;
    color: var(--ink);
    background: radial-gradient(ellipse at top, #deedff, #f3f7fc 460px);
    font: 1rem/1.5 "Inter", "Segoe UI", system-ui, sans-serif;
}
main { width: min(100%, 33rem); margin: 0 auto; }
.verification {
    overflow: hidden;
    background: var(--paper);
    border: 1px solid #c4d6ee;
    border-radius: 22px;
    box-shadow: 0 18px 45px rgba(15, 49, 95, .11);
}
.masthead {
    padding: 24px clamp(19px, 6vw, 34px) 25px;
    color: white;
    background:
        linear-gradient(rgba(160, 205, 255, .10) 1px, transparent 1px) 0 0 / 24px 24px,
        linear-gradient(90deg, rgba(160, 205, 255, .10) 1px, transparent 1px) 0 0 / 24px 24px,
        linear-gradient(125deg, var(--navy), #164d94);
    border-bottom: 3px solid #70aefe;
}
.brand { display: flex; align-items: center; gap: 13px; }
.brand img {
    width: 53px;
    height: 53px;
    flex: 0 0 53px;
    object-fit: contain;
    padding: 4px;
    background: #f1f6ff;
    border-radius: 12px;
}
.school {
    margin: 0;
    font-size: .96rem;
    line-height: 1.3;
    font-weight: 700;
}
.office { margin: 3px 0 0; color: #d1e3fb; font-size: .875rem; }
h1 {
    margin: 24px 0 0;
    font-size: clamp(1.42rem, 5.1vw, 1.85rem);
    line-height: 1.2;
    letter-spacing: -.025em;
}
.result {
    --tone: #174b98;
    --tint: #ecf4ff;
    --edge: #b8cfee;
    padding: 26px clamp(19px, 6vw, 34px) 28px;
}
.result--verified { --tone: #086344; --tint: #eaf8f0; --edge: #b8dfcb; }
.result--unverified { --tone: #8d3029; --tint: #fff2ef; --edge: #efc4bd; }
.result-heading { display: flex; align-items: center; gap: 15px; }
.status-icon {
    display: grid;
    place-items: center;
    flex: 0 0 54px;
    width: 54px;
    height: 54px;
    border: 1px solid var(--edge);
    border-radius: 15px;
    background: var(--tint);
    color: var(--tone);
    font: 700 1.65rem/1 system-ui, sans-serif;
}
.status-icon--check::before {
    content: "";
    width: 18px;
    height: 10px;
    border: solid currentColor;
    border-width: 0 0 3px 3px;
    transform: translateY(-2px) rotate(-45deg);
}
h2 {
    margin: 0;
    color: var(--tone);
    font-size: clamp(1.28rem, 5.2vw, 1.62rem);
    line-height: 1.22;
    letter-spacing: -.02em;
}
.description { margin: 16px 0 0; color: var(--muted); }
.guidance {
    margin: 20px 0 0;
    padding: 14px 15px;
    background: #f2f6fc;
    border: 1px solid var(--line);
    border-radius: 12px;
    font-size: .9rem;
}
footer {
    padding: 15px 18px;
    border-top: 1px solid var(--line);
    color: var(--muted);
    background: #f8faff;
    font-size: .83rem;
    text-align: center;
}
@media (min-width: 700px) {
    body { padding-top: clamp(48px, 10vh, 108px); }
}
</style>
</head>
<body>
<main>
    <article class="verification" aria-labelledby="page-title">
        <header class="masthead">
            <div class="brand">
                <img src="assets/images/BCP_LOGO.png" alt="" width="53" height="53" />
                <div>
                    <p class="school">Bestlink College of the Philippines</p>
                    <p class="office">Office of the Registrar</p>
                </div>
            </div>
            <h1 id="page-title">Student ID Verification</h1>
        </header>
        <?php if ($verified): ?>
            <section class="result result--verified" aria-labelledby="result-title">
                <div class="result-heading">
                    <span class="status-icon status-icon--check" aria-hidden="true"></span>
                    <h2 id="result-title">Verified student</h2>
                </div>
                <p class="description">The Registrar found a valid student record for this QR code.</p>
                <p class="guidance">To confirm the cardholder’s identity, compare them with the photo on their student ID.</p>
            </section>
        <?php elseif ($notFound): ?>
            <section class="result result--unverified" aria-labelledby="result-title">
                <div class="result-heading">
                    <span class="status-icon" aria-hidden="true">&times;</span>
                    <h2 id="result-title">Student could not be verified</h2>
                </div>
                <p class="description">This QR code did not return a valid student record.</p>
                <p class="guidance">Scan the QR code again or contact the Office of the Registrar for help.</p>
            </section>
        <?php else: ?>
            <section class="result" aria-labelledby="result-title">
                <div class="result-heading">
                    <span class="status-icon" aria-hidden="true">&#x2316;</span>
                    <h2 id="result-title">Scan a student ID</h2>
                </div>
                <p class="description">Open your phone’s camera and point it at the QR code on the student ID. Tap the link that appears to check the student record.</p>
            </section>
        <?php endif; ?>
        <footer>For student privacy, this page only displays the verification result.</footer>
    </article>
</main>
</body>
</html>
