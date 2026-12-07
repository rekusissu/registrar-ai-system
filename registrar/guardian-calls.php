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
$student = $db->fetchOne("SELECT CONCAT_WS(' ',first_name,last_name) AS name FROM students
    WHERE id=? AND COALESCE(status,'') <> 'archived'", [$studentId]);
if (!$student) {
    http_response_code(404);
    exit;
}
$ready = guardianPortalReady();
$sharingReady = $ready && db_table_exists('guardian_portal_shares');
$documentSharingReady = $sharingReady && db_table_exists('guardian_portal_document_shares');
$notice = $error = $code = '';
$recoveryCode = false;
$managedGuardianId = 0;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCsrf();
    if (!$ready) {
        http_response_code(403);
        exit('Portal administration is unavailable.');
    }
    $action = guardianText($_POST, 'action');
    $guardianId = $managedGuardianId = guardianPositiveId($_POST['guardian_id'] ?? null);
    $confirmed = ($_POST['confirmed'] ?? null) === '1';
    $tx = $db->getConnection();
    try {
        $tx->beginTransaction();
        $guardian = $db->fetchOne("SELECT g.email FROM guardians g JOIN students s ON s.id=g.student_id
            WHERE g.id=? AND s.id=? AND COALESCE(s.status,'') <> 'archived' FOR UPDATE", [$guardianId, $studentId]);
        $email = strtolower(trim((string) ($guardian['email'] ?? '')));
        if (!$guardian || !in_array($action, ['grant','revoke','sharing','recover'], true) || ($action === 'grant' && (!$confirmed || !filter_var($email, FILTER_VALIDATE_EMAIL)))) {
            $tx->rollBack();
            $error = 'Confirm the guardian’s identity and authority, and save a valid email in Contacts before granting access.';
        } elseif ($action === 'sharing') {
            $link = $sharingReady && $confirmed ? $db->fetchOne('SELECT l.account_id FROM guardian_portal_links l
                JOIN guardian_portal_accounts a ON a.id=l.account_id
                WHERE l.guardian_id=? AND a.email=? AND a.password_hash IS NOT NULL FOR UPDATE', [$guardianId, $email]) : null;
            if (!$link) {
                $tx->rollBack();
                $error = 'Confirm authorization for an active guardian account before updating sharing.';
            } else {
                $grades = (int) (($_POST['share_grades'] ?? null) === '1');
                $balance = (int) (($_POST['share_balance'] ?? null) === '1');
                $db->query('INSERT INTO guardian_portal_shares(guardian_id,share_grades,share_balance) VALUES(?,?,?)
                    ON DUPLICATE KEY UPDATE share_grades=VALUES(share_grades),share_balance=VALUES(share_balance)', [$guardianId, $grades, $balance]);
                if ($documentSharingReady) {
                    if (($_POST['share_documents'] ?? null) === '1') {
                        $db->query('INSERT INTO guardian_portal_document_shares(guardian_id,account_id) VALUES(?,?)
                            ON DUPLICATE KEY UPDATE account_id=VALUES(account_id)', [$guardianId, $link['account_id']]);
                    } else {
                        $db->delete('guardian_portal_document_shares', 'guardian_id=?', [$guardianId]);
                    }
                }
                writeAuditActivity($db, getCurrentUserId(), 'guardian_portal_sharing_updated', null, 'guardians', $guardianId);
                $tx->commit();
                $notice = 'Guardian sharing settings saved.';
            }
        } elseif ($action === 'recover') {
            $account = $confirmed ? $db->fetchOne('SELECT a.id FROM guardian_portal_links l
                JOIN guardian_portal_accounts a ON a.id=l.account_id
                WHERE l.guardian_id=? AND a.email=? AND a.password_hash IS NOT NULL FOR UPDATE', [$guardianId, $email]) : null;
            if (!$account) {
                $tx->rollBack();
                $error = 'Verify the guardian’s identity before issuing a recovery code for an active account.';
            } else {
                $code = bin2hex(random_bytes(16));
                $db->update('guardian_portal_accounts', [
                    'invite_hash' => hash('sha256', $code), 'invite_until' => date('Y-m-d H:i:s', time() + 3600),
                ], 'id=?', [$account['id']]);
                writeAuditActivity($db, getCurrentUserId(), 'guardian_portal_recovery_issued', null, 'guardians', $guardianId);
                $tx->commit();
                $recoveryCode = true;
                $notice = 'Guardian recovery code issued.';
            }
        } elseif ($action === 'revoke') {
            if (!$confirmed) {
                $tx->rollBack();
                $error = 'Confirm that portal access should be revoked for this student.';
            } else {
                $db->delete('guardian_portal_links', 'guardian_id=?', [$guardianId]);
                writeAuditActivity($db, getCurrentUserId(), 'guardian_portal_access_revoked', null, 'guardians', $guardianId);
                $tx->commit();
                $notice = 'Portal access revoked for this student.';
            }
        } else {
            $db->query('INSERT INTO guardian_portal_accounts(email) VALUES(?) ON DUPLICATE KEY UPDATE email=email', [$email]);
            $account = $db->fetchOne('SELECT id,password_hash FROM guardian_portal_accounts WHERE email=? FOR UPDATE', [$email]);
            if ($documentSharingReady) {
                $db->delete('guardian_portal_document_shares', 'guardian_id=? AND account_id<>?', [$guardianId, $account['id']]);
            }
            if ($sharingReady) {
                $db->query('DELETE p FROM guardian_portal_shares p JOIN guardian_portal_links l ON l.guardian_id=p.guardian_id
                    WHERE p.guardian_id=? AND l.account_id<>?', [$guardianId, $account['id']]);
            }
            $db->query('INSERT INTO guardian_portal_links(guardian_id,account_id,granted_by) VALUES(?,?,?)
                ON DUPLICATE KEY UPDATE account_id=?,granted_by=?,granted_at=NOW()',
                [$guardianId, $account['id'], getCurrentUserId(), $account['id'], getCurrentUserId()]);
            if (!$account['password_hash']) {
                $code = bin2hex(random_bytes(16));
                $db->update('guardian_portal_accounts', ['invite_hash' => hash('sha256', $code),
                    'invite_until' => date('Y-m-d H:i:s', time() + 86400)], 'id=?', [$account['id']]);
            }
            writeAuditActivity($db, getCurrentUserId(), 'guardian_portal_access_granted', null, 'guardians', $guardianId);
            $tx->commit();
            $notice = 'Portal access granted for this student.';
        }
    } catch (Throwable $failure) {
        if ($tx->inTransaction()) $tx->rollBack();
        $code = '';
        $error = 'Portal access could not be updated.';
        error_log('Guardian portal grant failed: ' . get_class($failure));
    }
}
$shareColumns = $sharingReady ? ',p.share_grades,p.share_balance' : '';
$shareJoin = $sharingReady ? 'LEFT JOIN guardian_portal_shares p ON p.guardian_id=l.guardian_id' : '';
if ($documentSharingReady) {
    $shareColumns .= ',(d.guardian_id IS NOT NULL) AS share_documents';
    $shareJoin .= ' LEFT JOIN guardian_portal_document_shares d ON d.guardian_id=l.guardian_id AND d.account_id=a.id';
}
$contacts = $ready ? $db->fetchAll("SELECT g.id,g.full_name,g.relationship,g.contact_number,g.email,g.is_primary,
    (a.id IS NOT NULL) AS granted,(a.password_hash IS NOT NULL) AS activated $shareColumns
    FROM guardians g LEFT JOIN guardian_portal_links l ON l.guardian_id=g.id
    LEFT JOIN guardian_portal_accounts a ON a.id=l.account_id AND a.email=LOWER(TRIM(g.email))
    $shareJoin WHERE g.student_id=? ORDER BY g.is_primary DESC,g.id", [$studentId]) : [];
$esc = static fn($value) => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$contactsById = array_column($contacts, null, 'id');
$contactId = $managedGuardianId ?: guardianPositiveId($_GET['guardian_id'] ?? null);
$contact = $contactsById[$contactId] ?? ($contacts[0] ?? null);
header('X-Guardian-Access: fragment');
?>
<?php if (!$ready): ?>
  <p class="gp-notice" role="status">Apply the Guardian Portal database migration to enable access management.</p>
<?php elseif (!$contact): ?>
  <p class="gp-notice" role="status">Add a guardian in Manage Contacts before granting portal access.</p>
<?php else:
    $contactId = (int) $contact['id'];
    $isManagedContact = $managedGuardianId === $contactId;
    $accessStatus = $contact['activated'] ? 'Portal active' : ($contact['granted'] ? 'Activation pending' : 'Portal access off');
    $emailValid = filter_var(trim((string) $contact['email']), FILTER_VALIDATE_EMAIL);
?>
  <?php if (count($contacts) > 1): ?>
  <div class="gp-access-picker">
    <label for="gpAccessGuardian">Guardian</label>
    <select id="gpAccessGuardian" data-gp-access-guardian data-native>
      <?php foreach ($contacts as $candidate): ?>
      <option value="<?= (int) $candidate['id'] ?>" <?= (int) $candidate['id'] === $contactId ? 'selected' : '' ?>><?= $esc($candidate['full_name']) ?></option>
      <?php endforeach; ?>
    </select>
  </div>
  <?php endif; ?>
  <div class="gp-access-identity">
    <div><h3><?= $esc($contact['full_name']) ?></h3><p><?= $esc($contact['email'] ?: 'No email on file') ?></p></div>
    <span class="gp-badge <?= $contact['activated'] ? 'gp-access-active' : ($contact['granted'] ? 'gp-access-pending' : 'gp-access-off') ?>"><?= $accessStatus ?></span>
  </div>
  <?php if ($error): ?><p class="gp-notice gp-error" role="alert"><?= $esc($error) ?></p><?php endif; ?>
  <?php if ($isManagedContact && $notice && !$code): ?><p class="gp-notice" role="status"><?= $esc($notice) ?></p><?php endif; ?>
  <?php if ($isManagedContact && $code): ?>
  <section class="gp-access-section gp-access-code">
    <h3><?= $recoveryCode ? 'Recovery code' : 'Activation code' ?></h3>
    <p>Share only with the verified guardian. The code expires in <?= $recoveryCode ? 'one hour' : '24 hours' ?>.</p>
    <div class="gp-access-code-row">
      <input aria-label="<?= $recoveryCode ? 'One-time recovery code' : 'One-time activation code' ?>" type="text" value="<?= $esc($code) ?>" readonly>
      <button type="button" data-gp-copy-code>Copy code</button>
    </div>
    <p class="gp-access-copy-status" role="status"></p>
    <a href="../login.php?portal=guardian&amp;<?= $recoveryCode ? 'recover=1' : 'activate=1' ?>" target="_blank" rel="noopener"><?= $recoveryCode ? 'Open recovery link' : 'Open activation link' ?></a>
  </section>
  <?php endif; ?>
  <?php if (!$contact['activated']): ?>
  <section class="gp-access-section">
    <h3><?= $contact['granted'] ? 'Finish activation' : 'Grant access' ?></h3>
    <?php if (!$emailValid): ?>
    <p>Save a valid email for this guardian in Contacts before granting access.</p>
    <p>Use the student row’s Manage Contacts button to update the email.</p>
    <?php elseif (!$isManagedContact || !$code): ?>
    <p><?= $contact['granted'] ? 'If the guardian lost their activation code, issue a replacement.' : 'Link this guardian to the student and issue an activation code if the guardian has not set up their account.' ?></p>
    <form method="post" class="gp-access-form">
    <input type="hidden" name="csrf_token" value="<?= $esc(csrfToken()) ?>">
    <input type="hidden" name="guardian_id" value="<?= $contactId ?>">
    <input type="hidden" name="action" value="grant">
    <label class="gp-access-check"><input type="checkbox" name="confirmed" value="1" required> I verified this guardian’s identity, email, and authorization for this student.</label>
    <button type="submit" class="gp-primary"><?= $contact['granted'] ? 'Replace activation code' : 'Grant portal access' ?></button>
    </form>
    <?php else: ?><p>The guardian sets their password using their registered email and the activation code above.</p><?php endif; ?>
  </section>
  <?php endif; ?>
  <?php if ($contact['activated'] && $sharingReady): ?>
  <section class="gp-access-section">
    <h3>Shared student records</h3>
    <p>Choose which records this guardian can view for this student.</p>
    <form method="post" class="gp-access-form">
    <input type="hidden" name="csrf_token" value="<?= $esc(csrfToken()) ?>">
    <input type="hidden" name="guardian_id" value="<?= $contactId ?>">
    <div class="gp-access-options">
      <label class="gp-access-check"><input type="checkbox" name="share_grades" value="1" <?= $contact['share_grades'] ? 'checked' : '' ?>> Accepted grades</label>
      <label class="gp-access-check"><input type="checkbox" name="share_balance" value="1" <?= $contact['share_balance'] ? 'checked' : '' ?>> Account balance</label>
      <?php if ($documentSharingReady): ?><label class="gp-access-check"><input type="checkbox" name="share_documents" value="1" <?= $contact['share_documents'] ? 'checked' : '' ?>> Document request progress</label><?php endif; ?>
    </div>
    <label class="gp-access-check"><input type="checkbox" name="confirmed" value="1" required> I verified this guardian’s authorization to view the selected records.</label>
    <button type="submit" name="action" value="sharing" class="gp-primary">Save sharing settings</button>
    </form>
  </section>
  <?php endif; ?>
  <?php if ($contact['activated'] && !($isManagedContact && $code && $recoveryCode)): ?>
  <details class="gp-access-section">
    <summary>Account recovery</summary>
    <p>Issue a one-time code after checking the guardian’s identity and request.</p>
    <form method="post" class="gp-access-form">
      <input type="hidden" name="csrf_token" value="<?= $esc(csrfToken()) ?>">
      <input type="hidden" name="guardian_id" value="<?= $contactId ?>">
      <label class="gp-access-check"><input type="checkbox" name="confirmed" value="1" required> I verified the guardian’s identity and password reset request.</label>
      <button type="submit" name="action" value="recover">Issue recovery code</button>
    </form>
  </details>
  <?php endif; ?>
  <?php if ($contact['granted']): ?>
  <details class="gp-access-section gp-access-danger">
    <summary>Revoke access</summary>
    <p>This removes portal access for <?= $esc($student['name']) ?>. The guardian keeps access to their other linked students.</p>
    <form method="post" class="gp-access-form">
      <input type="hidden" name="csrf_token" value="<?= $esc(csrfToken()) ?>">
      <input type="hidden" name="guardian_id" value="<?= $contactId ?>">
      <label class="gp-access-check"><input type="checkbox" name="confirmed" value="1" required> Confirm removal of access for this student.</label>
      <button type="submit" name="action" value="revoke">Revoke access</button>
    </form>
  </details>
  <?php endif; ?>
<?php endif; ?>
