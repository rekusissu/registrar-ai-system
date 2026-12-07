<?php
require_once __DIR__ . '/../shared/registrar_access.php';
require_once __DIR__ . '/../shared/csrf_guard.php';
require_once __DIR__ . '/../shared/guardian_portal.php';
requireLogin();
header('Cache-Control: no-store');
if (!in_array(getCurrentUserRole(), ['super_admin','registrar_admin'], true)) {
    http_response_code(403);
    exit('Access denied.');
}

$db = Database::getInstance();
$ready = db_table_exists('guardian_portal_notices');
$error = '';
$title = $message = $studentNumber = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCsrf();
    $action = guardianText($_POST, 'action');
    if (!$ready) {
        http_response_code(503);
        $error = 'Guardian notice storage is unavailable.';
    } elseif ($action === 'publish') {
        $title = guardianText($_POST, 'title');
        $message = guardianText($_POST, 'message');
        $audience = guardianText($_POST, 'audience');
        $studentNumber = guardianText($_POST, 'student_number');
        $targets = $audience === 'student' && $studentNumber !== '' ? $db->fetchAll(
            "SELECT id FROM students WHERE student_number=? AND COALESCE(status,'') <> 'archived' LIMIT 2", [$studentNumber]
        ) : [];
        if (!in_array($audience, ['school','student'], true) || ($audience === 'student' && count($targets) !== 1)) {
            $error = 'Choose an audience and enter one valid student number for a student notice.';
        } elseif ($title === '' || $message === '' || mb_strlen($title) > 120 || mb_strlen($message) > 1000) {
            $error = 'Enter a title and message within the specified limits.';
        } else {
            $studentId = $targets ? (int) $targets[0]['id'] : null;
            if ($studentId) registrarRequireStudent($studentId);
            $id = $db->insert('guardian_portal_notices', ['student_id'=>$studentId, 'title'=>$title, 'message'=>$message,
                'created_by'=>getCurrentUserId(), 'created_at'=>date('Y-m-d H:i:s')]);
            writeAuditActivity($db, getCurrentUserId(), 'guardian_notice_published', null, 'guardian_portal_notices', $id);
        }
    } elseif (in_array($action, ['hide','show'], true)) {
        $id = guardianPositiveId($_POST['notice_id'] ?? null);
        $row = $db->fetchOne('SELECT id,student_id FROM guardian_portal_notices WHERE id=?', [$id]);
        if (!$row) {
            $error = 'Notice not found.';
        } else {
            if ($row['student_id']) registrarRequireStudent((int) $row['student_id']);
            $db->update('guardian_portal_notices', ['is_published'=>(int) ($action === 'show')], 'id=?', [$id]);
            writeAuditActivity($db, getCurrentUserId(), $action === 'show' ? 'guardian_notice_published' : 'guardian_notice_hidden',
                null, 'guardian_portal_notices', $id);
        }
    } else {
        http_response_code(400);
        $error = 'Choose a valid notice action.';
    }
    if (!$error) {
        $_SESSION['guardian_notice_feedback'] = $action === 'hide' ? 'Notice hidden.' : 'Notice published.';
        header('Location: guardian-notices.php', true, 303);
        exit;
    }
}
$feedback = $_SESSION['guardian_notice_feedback'] ?? '';
unset($_SESSION['guardian_notice_feedback']);
$notices = $ready ? $db->fetchAll('SELECT n.id,n.title,n.message,n.is_published,n.student_id,s.student_number
    FROM guardian_portal_notices n LEFT JOIN students s ON s.id=n.student_id ORDER BY n.created_at DESC,n.id DESC LIMIT 50') : [];
$esc = static fn($value) => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$page_title = $workspaceTitle = 'Guardian notices';
$workspaceKicker = 'Guardians & Contacts';
$workspaceDescription = 'Publish announcements to the school or to guardians linked to one student.';
$workspaceIcon = 'bullhorn';
$APP_ROOT = '../';
$ACTIVE_NAV = 'guardians';
$extra_css = ['users-workspace.css','guardian-portal.css'];
require __DIR__ . '/../includes/header.php';
require __DIR__ . '/../includes/sidebar.php';
?>
<main class="dashboard-main">
    <div class="dashboard-container uw-workspace gp-staff">
        <?php require __DIR__ . '/../includes/account-workspace-hero.php'; ?>
        <nav class="gp-links"><a href="guardians.php">Back to Guardians &amp; Contacts</a><a href="guardian-events.php">School events</a></nav>
        <?php if ($feedback): ?><p class="gp-notice" role="status"><?= $esc($feedback) ?></p><?php endif; ?>
        <?php if ($error): ?><p class="gp-notice gp-error" role="alert"><?= $esc($error) ?></p><?php endif; ?>
        <?php if (!$ready): ?><p class="gp-notice">Apply the guardian dashboard migration to manage notices.</p><?php else: ?>
        <div class="gp-dashboard-grid">
            <section class="gp-panel"><h2>Publish a notice</h2>
                <form method="post" class="gp-event-form">
                    <input type="hidden" name="csrf_token" value="<?= $esc(csrfToken()) ?>">
                    <label>Audience<select name="audience"><option value="school">School-wide</option><option value="student" <?= ($_POST['audience'] ?? '') === 'student' ? 'selected' : '' ?>>One student’s guardians</option></select></label>
                    <label>Student number for a student notice<input name="student_number" maxlength="30" value="<?= $esc($studentNumber) ?>"></label>
                    <label>Notice title<input name="title" maxlength="120" value="<?= $esc($title) ?>" required></label>
                    <label>Message<textarea name="message" maxlength="1000" rows="4" required><?= $esc($message) ?></textarea></label>
                    <button type="submit" name="action" value="publish">Publish notice</button>
                </form>
            </section>
            <section class="gp-panel"><h2>Recent notices</h2>
                <?php if (!$notices): ?><p>No notices have been published.</p><?php endif; ?>
                <?php foreach ($notices as $item): if ($item['student_id'] && !registrarCanReadStudent((int) $item['student_id'])) continue; ?>
                    <article class="gp-contact">
                        <div><h3><?= $esc($item['title']) ?></h3><p><?= $esc($item['student_number'] ?: 'School-wide') ?></p><p><?= $esc($item['message']) ?></p></div>
                        <span class="gp-badge"><?= $item['is_published'] ? 'Published' : 'Hidden' ?></span>
                        <form method="post">
                            <input type="hidden" name="csrf_token" value="<?= $esc(csrfToken()) ?>">
                            <input type="hidden" name="notice_id" value="<?= (int) $item['id'] ?>">
                            <button type="submit" name="action" value="<?= $item['is_published'] ? 'hide' : 'show' ?>"><?= $item['is_published'] ? 'Hide notice' : 'Republish notice' ?></button>
                        </form>
                    </article>
                <?php endforeach; ?>
            </section>
        </div>
        <?php endif; ?>
    </div>
</main>
<?php require __DIR__ . '/../includes/footer.php'; ?>
