<?php
require_once __DIR__ . '/../shared/security_headers.php';
require_once __DIR__ . '/../shared/registrar_access.php';
require_once __DIR__ . '/../shared/csrf_guard.php';
require_once __DIR__ . '/../shared/guardian_portal.php';
header('Cache-Control: no-store');
requireLogin();
requireRole('staff');
$studentId = guardianPositiveId($_GET['student_id'] ?? null);
if (($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') !== 'XMLHttpRequest') {
    if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
        http_response_code(405);
        exit;
    }
    header('Location: guardians.php?portal_student=' . $studentId, true, 303);
    exit;
}
if (!in_array(getCurrentUserRole(), ['super_admin','registrar_admin'], true)) {
    http_response_code(403);
    exit;
}
registrarRequireStudent($studentId);
$db = Database::getInstance();
$minorSql = guardianMinorSql();
$student = $db->fetchOne("SELECT CONCAT_WS(' ',first_name,last_name) AS name, ($minorSql) AS minor
    FROM students s WHERE id=? AND COALESCE(status,'') <> 'archived'", [$studentId]);
if (!$student) {
    http_response_code(404);
    exit;
}
$ready = guardianPortalReady();
$authorityReady = $ready && guardianAuthorityReady();
$notice = $error = '';
$managedGuardianId = 0;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCsrf();
    if (!$authorityReady) {
        http_response_code(503);
        exit('Guardian account migration is required.');
    }

    $action = guardianText($_POST, 'action');
    $guardianId = $managedGuardianId = guardianPositiveId($_POST['guardian_id'] ?? null);
    $confirmed = ($_POST['confirmed'] ?? null) === '1';
    $tx = $db->getConnection();
    $code = null;
    try {
        $tx->beginTransaction();
        $guardian = $db->fetchOne("SELECT g.email,($minorSql) AS minor FROM guardians g JOIN students s ON s.id=g.student_id
            WHERE g.id=? AND s.id=? AND COALESCE(s.status,'') <> 'archived' FOR UPDATE", [$guardianId, $studentId]);
        $email = strtolower(trim((string) ($guardian['email'] ?? '')));
        if (!$guardian || !$confirmed || !in_array($action, ['grant','revoke'], true)) {
            throw new DomainException('Confirm authorization for the selected guardian.');
        }
        if ($action === 'revoke') {
            $db->delete('guardian_portal_links', 'guardian_id=?', [$guardianId]);
            writeAuditActivity($db, getCurrentUserId(), 'guardian_portal_access_revoked', null, 'guardians', $guardianId);
            $notice = 'Guardian access removed for this student.';
        } else {
            if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 100) {
                throw new DomainException('Save a valid guardian email in Contacts first.');
            }
            $db->query('INSERT INTO guardian_portal_accounts(email) VALUES(?) ON DUPLICATE KEY UPDATE email=email', [$email]);
            $account = $db->fetchOne('SELECT id,password_hash FROM guardian_portal_accounts WHERE email=? FOR UPDATE', [$email]);
            $existing = $db->fetchColumn('SELECT account_id FROM guardian_portal_links WHERE guardian_id=?', [$guardianId]);
            if ($existing && (int) $existing !== (int) $account['id']) {
                // Old sharing grants belong to the old email and must not transfer.
                $db->delete('guardian_portal_links', 'guardian_id=?', [$guardianId]);
            }
            $basis = $guardian['minor'] ? 'minor' : 'student';
            $db->query('INSERT INTO guardian_portal_links(guardian_id,account_id,granted_by,authorization_basis) VALUES(?,?,?,?)
                ON DUPLICATE KEY UPDATE account_id=VALUES(account_id),granted_by=VALUES(granted_by),
                authorization_basis=VALUES(authorization_basis),granted_at=NOW()',
                [$guardianId, $account['id'], getCurrentUserId(), $basis]);
            if (!$account['password_hash']) {
                $code = bin2hex(random_bytes(16));
                $db->update('guardian_portal_accounts', [
                    'invite_hash' => hash('sha256', $code), 'invite_until' => date('Y-m-d H:i:s', time() + 86400),
                ], 'id=?', [$account['id']]);
            }
            writeAuditActivity($db, getCurrentUserId(), 'guardian_portal_access_granted', $basis, 'guardians', $guardianId);
            $notice = 'Student linked to the existing Guardian account.';
        }
        $tx->commit();
    } catch (DomainException $failure) {
        if ($tx->inTransaction()) $tx->rollBack();
        $code = null;
        $error = $failure->getMessage();
    } catch (Throwable $failure) {
        if ($tx->inTransaction()) $tx->rollBack();
        $code = null;
        $error = 'The Guardian account could not be updated.';
        error_log('Guardian account update failed: ' . get_class($failure));
    }
    if ($code !== null) {
        try {
            require_once __DIR__ . '/../shared/mail_client.php';
            $sent = sendGuardianAccountEmail($email, $code);
        } catch (Throwable $failure) {
            $sent = false;
            error_log('Guardian account email failed: ' . get_class($failure));
        }
        $notice = $sent ? 'Guardian account email sent.' : '';
        if (!$sent) $error = 'The link was saved, but the account email could not be sent. Use Resend account email to try again.';
    }
}

$authorityColumn = $authorityReady ? 'l.authorization_basis' : 'NULL';
$contacts = $ready ? $db->fetchAll("SELECT g.id,g.full_name,g.email,
    (a.id IS NOT NULL) AS linked,(a.password_hash IS NOT NULL) AS activated,$authorityColumn AS authorization_basis
    FROM guardians g LEFT JOIN guardian_portal_links l ON l.guardian_id=g.id
    LEFT JOIN guardian_portal_accounts a ON a.id=l.account_id AND a.email=LOWER(TRIM(g.email))
    WHERE g.student_id=? ORDER BY g.is_primary DESC,g.id", [$studentId]) : [];
$esc = static fn($value) => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$contactsById = array_column($contacts, null, 'id');
$contactId = $managedGuardianId ?: guardianPositiveId($_GET['guardian_id'] ?? null);
$contact = $contactsById[$contactId] ?? ($contacts[0] ?? null);
header('X-Guardian-Access: fragment');
?>
<?php if ($error): ?><p class="gp-notice gp-error" role="alert"><?= $esc($error) ?></p><?php endif; ?>
<?php if ($notice): ?><p class="gp-notice" role="status"><?= $esc($notice) ?></p><?php endif; ?>
<?php if (!$authorityReady): ?>
    <p class="gp-notice" role="status">Apply the Guardian account onboarding migration to manage accounts.</p>
<?php elseif (!$contact): ?>
    <p class="gp-notice" role="status">Save a guardian and their verified email in Manage contacts first.</p>
<?php else:
    $contactId = (int) $contact['id'];
    $expired = $contact['linked'] && $contact['authorization_basis'] === 'minor' && !$student['minor'];
    $status = $expired ? 'Authorization needed' : ($contact['activated'] ? 'Active' : ($contact['linked'] ? 'Account setup pending' : 'Not linked'));
    $canProvision = !$contact['activated'] || $expired || !$contact['authorization_basis'];
?>
    <div class="gp-access-picker">
        <label for="gpAccessGuardian">Guardian</label>
        <select id="gpAccessGuardian" data-gp-access-guardian data-native>
            <?php foreach ($contacts as $candidate): ?>
            <option value="<?= (int) $candidate['id'] ?>" <?= (int) $candidate['id'] === $contactId ? 'selected' : '' ?>><?= $esc($candidate['full_name']) ?></option>
            <?php endforeach; ?>
        </select>
    </div>
    <section class="gp-access-identity">
        <div><h3><?= $esc($contact['full_name']) ?></h3><p><?= $esc($contact['email'] ?: 'No email on file') ?></p></div>
        <span class="gp-badge <?= $status === 'Active' ? 'gp-access-active' : 'gp-access-pending' ?>"><?= $esc($status) ?></span>
    </section>
    <?php if ($canProvision && filter_var($contact['email'], FILTER_VALIDATE_EMAIL)): ?>
    <section class="gp-access-section">
        <h3>Guardian authorization</h3>
        <p>Authorized guardians can view enrollment, released grades, and document request progress.</p>
        <form method="post" class="gp-access-form">
            <input type="hidden" name="csrf_token" value="<?= $esc(csrfToken()) ?>">
            <input type="hidden" name="guardian_id" value="<?= $contactId ?>">
            <label class="gp-access-check"><input type="checkbox" name="confirmed" value="1" required>
                <?= $student['minor'] ? 'I verified this parent or legal guardian’s identity, email, and authority for this student.' : 'I verified the guardian’s email and recorded this student’s authorization to share records.' ?>
            </label>
            <button type="submit" name="action" value="grant" class="gp-primary"><?= $contact['activated'] ? 'Confirm authorization' : ($contact['linked'] ? 'Resend account email' : 'Create &amp; email account') ?></button>
        </form>
    </section>
    <?php elseif (!filter_var($contact['email'], FILTER_VALIDATE_EMAIL)): ?>
        <p class="gp-notice">Save a valid guardian email in Manage contacts first.</p>
    <?php else: ?>
        <p class="gp-notice">This guardian can use the shared sign-in page and its Forgot password option.</p>
    <?php endif; ?>
    <?php if ($contact['linked']): ?>
    <details class="gp-access-section gp-access-danger">
        <summary>Remove student link</summary>
        <form method="post" class="gp-access-form">
            <input type="hidden" name="csrf_token" value="<?= $esc(csrfToken()) ?>">
            <input type="hidden" name="guardian_id" value="<?= $contactId ?>">
            <label class="gp-access-check"><input type="checkbox" name="confirmed" value="1" required> Confirm removal of access for this student.</label>
            <button type="submit" name="action" value="revoke">Remove access</button>
        </form>
    </details>
    <?php endif; ?>
<?php endif; ?>
