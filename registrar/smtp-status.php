<?php
// ============================================================
//  REGISTRAR/SMTP-STATUS.PHP
//  SMTP diagnostic page (admin only). Shows whether email is
//  configured, where the credentials come from, and offers two
//  live tests: SMTP connection + a real test email. Passwords
//  are never printed.
// ============================================================

require_once __DIR__ . '/../shared/security_headers.php';
require_once __DIR__ . '/../shared/session_config.php';
if (empty($_SESSION['user_id'])) { header('Location: ../login.php'); exit; }
requireRole('super_admin');
require_once __DIR__ . '/../shared/csrf_guard.php';
require_once __DIR__ . '/../shared/config.php';
require_once __DIR__ . '/../shared/database.php';

$hasVendor   = is_file(__DIR__ . '/../vendor/autoload.php');
$hasPhpMailer = false;
if ($hasVendor) {
    require_once __DIR__ . '/../vendor/autoload.php';
    $hasPhpMailer = class_exists('PHPMailer\PHPMailer\PHPMailer');
}

/** Never print the password — scrub it from error text. */
function smtpRedact(string $text): string {
    foreach (['SMTP_PASS', 'BREVO_API_KEY', 'GMAIL_API_CLIENT_SECRET', 'GMAIL_REFRESH_TOKEN'] as $name) {
        if (defined($name) && (string) constant($name) !== '') $text = str_replace((string) constant($name), '[redacted]', $text);
    }
    return $text;
}

/** Which transport will actually carry a send right now. */
function smtpActiveTransport(): string {
    if (defined('BREVO_CONFIGURED') && BREVO_CONFIGURED) {
        $sender = (defined('MAIL_FROM') ? MAIL_FROM : '') ?: (defined('SMTP_USER') ? SMTP_USER : '');
        return $sender !== '' ? 'Brevo API' : 'Brevo API (no sender address)';
    }
    if (defined('GMAIL_API_CONFIGURED') && GMAIL_API_CONFIGURED) return 'Gmail API';
    if (defined('SMTP_HOST') && SMTP_HOST !== '' && defined('SMTP_USER') && SMTP_USER !== '') {
        return class_exists('PHPMailer\PHPMailer\PHPMailer') ? 'SMTP' : 'SMTP (PHPMailer not installed)';
    }
    return 'None';
}

/** Connect + authenticate only (no message is sent). */
function smtpRunConnectionTest(): array {
    $transport = smtpActiveTransport();
    // The old test only spoke SMTP, so a working Brevo-only setup reported
    // "SMTP is not configured" and looked broken when it was not.
    if (strpos($transport, 'Brevo') === 0) {
        $sender = (defined('MAIL_FROM') ? MAIL_FROM : '') ?: (defined('SMTP_USER') ? SMTP_USER : '');
        if ($sender === '') {
            return ['ok' => false, 'message' => 'Brevo API key is present, but no sender address is set. Add MAIL_FROM to an address verified in Brevo.'];
        }
        if (!function_exists('curl_init')) {
            return ['ok' => false, 'message' => 'The PHP cURL extension is not enabled on this host. Brevo needs cURL — enable php_curl.'];
        }
        return ['ok' => true, 'message' => 'Email is sent via the Brevo API (not SMTP). No SMTP connection test applies. Sender: ' . $sender . '. Use "Send Test Email" to verify delivery.'];
    }
    if (strpos($transport, 'Gmail') === 0) {
        return ['ok' => true, 'message' => 'Email is sent via the Gmail API (not SMTP). No SMTP connection test applies. Use "Send Test Email" to verify delivery.'];
    }
    if (!defined('SMTP_HOST') || SMTP_HOST === '') {
        return ['ok' => false, 'message' => 'No email transport is configured. Set BREVO_API_KEY (simplest) or the SMTP_* variables.'];
    }
    if (!class_exists('PHPMailer\PHPMailer\PHPMailer')) {
        return ['ok' => false, 'message' => 'PHPMailer is not installed (vendor/autoload.php missing).'];
    }
    $mail = new \PHPMailer\PHPMailer\PHPMailer(true);
    try {
        $mail->isSMTP();
        $mail->Host       = SMTP_HOST;
        $mail->Port       = SMTP_PORT;
        $mail->SMTPAuth   = true;
        $mail->Username   = SMTP_USER;
        $mail->Password   = SMTP_PASS;
        $mail->SMTPSecure = \PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_STARTTLS;
        $mail->Timeout    = 15;
        $ok = $mail->smtpConnect();
        if ($ok) {
            $mail->smtpClose();
            return ['ok' => true, 'message' => 'Connected and authenticated to ' . SMTP_HOST . ':' . SMTP_PORT . ' successfully.'];
        }
        return ['ok' => false, 'message' => smtpRedact('Connection/auth failed: ' . $mail->ErrorInfo)];
    } catch (\Throwable $e) {
        return ['ok' => false, 'message' => smtpRedact('Exception: ' . $e->getMessage())];
    }
}

/** Send a real test email to the configured MAIL_FROM address. */
function smtpRunSendTest(): array {
    if (!defined('EMAIL_CONFIGURED') || !EMAIL_CONFIGURED) {
        return ['ok' => false, 'message' => 'Email is not configured — add SMTP credentials via env vars or shared/email_secret.local.'];
    }
    if (!function_exists('sendEmail')) {
        $mailClient = __DIR__ . '/../shared/mail_client.php';
        if (is_file($mailClient)) require_once $mailClient;
    }
    if (!function_exists('sendEmail')) {
        return ['ok' => false, 'message' => 'shared/mail_client.php could not be loaded.'];
    }
    $to = (defined('MAIL_FROM') && MAIL_FROM !== '') ? MAIL_FROM : (SMTP_USER ?? '');
    if ($to === '') {
        return ['ok' => false, 'message' => 'No sender address configured (MAIL_FROM / SMTP_USER).'];
    }
    $ok = sendEmail(
        ['email' => $to, 'name' => defined('MAIL_FROM_NAME') ? MAIL_FROM_NAME : 'Registrar'],
        'Registrar Email Test - ' . date('Y-m-d H:i'),
        '<p>This is a test email from the Registrar system to verify email delivery.</p>'
    );
    if ($ok) {
        return ['ok' => true, 'message' => 'Test email submitted to ' . $to . '. Check the inbox (and spam folder).'];
    }
    // Show the transport's own reason. Pointing at the PHP error log was
    // useless on shared hosting, where the admin has no way to read it —
    // the page said "test failed" and nothing else, so a simple Brevo
    // sender-verification step looked like a server-side mystery.
    $reason = trim(smtpRedact(function_exists('mailLastError') ? mailLastError() : ''));
    return ['ok' => false, 'message' => 'Test email could not be sent. '
        . ($reason !== '' ? 'Reason: ' . $reason . ' ' : '')
        . 'Each transport is tried in turn (Brevo → Gmail API → SMTP), so this message is the last failure. See the "Check transport" button for the live configuration.'];
}

// ---- handle POST actions (CSRF enforced) ----
$actionResult = null;
if (strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    requireCsrf();
    $action = $_POST['action'] ?? '';
    if ($action === 'test_connection') {
        $actionResult = smtpRunConnectionTest();
    } elseif ($action === 'test_send') {
        $actionResult = smtpRunSendTest();
    } else {
        $actionResult = ['ok' => false, 'message' => 'Unknown action.'];
    }
}

// ---- diagnostics ----
// The old check only looked at SMTP_HOST, so a Brevo-only deployment
// reported "Not found (falling back to empty)" while mail was in fact
// configured and working. Probe every transport that can enable email.
$configKeys = ['BREVO_API_KEY', 'GMAIL_API_CLIENT_ID', 'GMAIL_API_CLIENT_SECRET', 'GMAIL_REFRESH_TOKEN',
    'SMTP_HOST', 'SMTP_USER', 'SMTP_PASS', 'MAIL_FROM'];
$usingEnvironment = false;
$usingFile = false;
foreach ($configKeys as $configKey) {
    if (env($configKey)) $usingEnvironment = true;
    elseif (emailSecretFromLocal($configKey)) $usingFile = true;
}
$credSource = $usingEnvironment && $usingFile ? 'Environment and local config'
    : ($usingEnvironment ? 'Environment' : ($usingFile ? 'Local config' : 'Not set'));
$configured = defined('EMAIL_CONFIGURED') && EMAIL_CONFIGURED;
$hasOpenssl = extension_loaded('openssl');
$hasCurl    = function_exists('curl_init');
$transport  = smtpActiveTransport();
$mailFrom   = (defined('MAIL_FROM') ? MAIL_FROM : '') ?: (defined('SMTP_USER') ? SMTP_USER : '');

$smtpReady = $configured && $mailFrom !== '' && match ($transport) {
    'Brevo API', 'Gmail API' => $hasCurl,
    'SMTP' => $hasPhpMailer && $hasOpenssl,
    default => false,
};
$smtpSummary = [
    ['Setup status', $smtpReady ? 'Configured' : 'Needs attention', $smtpReady ? 'green' : 'amber', 'Local configuration check'],
    ['Preferred transport', $transport, 'blue', 'First configured delivery path'],
    ['Configured sender', $mailFrom ?: 'Not set', 'violet', 'Used for test emails'],
];
$diagnostics = [
    ['Credential source', $credSource],
    ['Preferred transport', $transport],
    ['Configured sender', $mailFrom ?: 'Not set'],
    ['Brevo API key', BREVO_CONFIGURED ? 'Present' : 'Not set'],
    ['Gmail API credentials', GMAIL_API_CONFIGURED ? 'Configured' : 'Not set'],
    ['SMTP host', SMTP_HOST !== '' ? SMTP_HOST . ':' . (int) SMTP_PORT : 'Not set'],
    ['PHPMailer', $hasPhpMailer ? 'Installed' : 'Not installed'],
    ['cURL', $hasCurl ? 'Enabled' : 'Unavailable'],
    ['OpenSSL', $hasOpenssl ? 'Enabled' : 'Unavailable'],
];

$workspaceTitle = $page_title = 'SMTP Status';
$workspaceKicker = 'REGISTRAR / EMAIL DIAGNOSTICS';
$workspaceDescription = 'Review outgoing email configuration and run a delivery test.';
$workspaceIcon = 'envelope-circle-check';
$APP_ROOT = '../';
$ACTIVE_NAV = 'smtp';
$body_page = 'smtp-status';
$extra_css = ['users-workspace.css', 'registrar-metric-strip.css', 'account-workspaces.css'];
require __DIR__ . '/../includes/header.php';
require __DIR__ . '/../includes/sidebar.php';
?>
<main class="dashboard-main">
<div class="dashboard-container uw-workspace" id="smtpWorkspace" data-account-workspace>
    <?php require __DIR__ . '/../includes/account-workspace-hero.php'; ?>
    <div class="stu-strip ac-smtp-summary" aria-label="Email configuration summary">
        <?php foreach ($smtpSummary as [$label, $value, $tone, $hint]): ?>
            <div class="stu-metric tone-<?= $tone ?>">
                <p class="stu-metric-label"><?= $label ?></p>
                <strong class="stu-metric-value"><?= htmlspecialchars($value) ?></strong>
                <div class="stu-metric-foot"><?= $hint ?></div>
            </div>
        <?php endforeach; ?>
    </div>
    <?php if ($actionResult): ?>
    <section class="ac-feedback ac-smtp-feedback" data-ok="<?= $actionResult['ok'] ? 'true' : 'false' ?>" role="status">
        <strong><?= $actionResult['ok'] ? 'Test completed' : 'Test failed' ?></strong>
        <p><?= htmlspecialchars($actionResult['message']) ?></p>
    </section>
    <?php endif; ?>
    <div class="ac-split ac-smtp-layout">
        <section class="uw-directory" aria-labelledby="smtpConfigTitle">
            <div class="uw-directory-head"><div><h2 id="smtpConfigTitle">Configuration</h2><p>Mail transport, sender, and server requirements.</p></div></div>
            <div class="ac-panel-body">
                <dl class="ac-facts ac-diagnostics">
                    <?php foreach ($diagnostics as [$label,$value]): ?>
                    <div><dt><?= htmlspecialchars($label) ?></dt><dd><?= htmlspecialchars($value) ?></dd></div>
                    <?php endforeach; ?>
                </dl>
            </div>
        </section>
        <section class="uw-directory" aria-labelledby="smtpTestTitle">
            <div class="uw-directory-head"><div><h2 id="smtpTestTitle">Delivery tests</h2><p>Check setup or send a message to the configured sender.</p></div></div>
            <form method="post" class="ac-panel-body ac-smtp-tests">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrfToken(), ENT_QUOTES, 'UTF-8') ?>">
                <div class="ac-test-option">
                    <span class="uw-avatar"><i class="fas fa-plug" aria-hidden="true"></i></span>
                    <div><h3>Check transport</h3><p>Checks the current setup. This action sends no email.</p>
                        <button type="submit" name="action" value="test_connection" class="uw-reset">Check transport</button></div>
                </div>
                <div class="ac-test-option">
                    <span class="uw-avatar"><i class="fas fa-paper-plane" aria-hidden="true"></i></span>
                    <div><h3>Send test email</h3><p><?= $mailFrom !== '' ? 'Recipient: ' . htmlspecialchars($mailFrom) : 'Configure a sender address to run this test.' ?></p>
                        <button type="submit" name="action" value="test_send" class="btn btn-primary" <?= $configured && $mailFrom !== '' ? '' : 'disabled' ?>>Send test email</button></div>
                </div>
            </form>
        </section>
    </div>
</div>
</main>
<?php require __DIR__ . '/../includes/footer.php'; ?>
