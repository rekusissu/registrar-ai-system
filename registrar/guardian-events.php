<?php
require_once __DIR__ . '/../shared/registrar_access.php';
require_once __DIR__ . '/../shared/csrf_guard.php';
require_once __DIR__ . '/../shared/guardian_portal.php';
requireLogin();
if (!in_array(getCurrentUserRole(), ['super_admin','registrar_admin'], true)) {
    http_response_code(403);
    exit('Access denied.');
}

$db = Database::getInstance();
$ready = db_table_exists('guardian_portal_events');
$error = '';
$title = $starts = $venue = $details = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCsrf();
    $action = guardianText($_POST, 'action');
    if (!$ready) {
        http_response_code(503);
        $error = 'School event storage is unavailable.';
    } elseif ($action === 'publish') {
        $title = guardianText($_POST, 'title');
        $starts = guardianText($_POST, 'starts');
        $venue = guardianText($_POST, 'venue');
        $details = guardianText($_POST, 'details');
        $date = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $starts);
        if (!$date || $date->format('Y-m-d\TH:i') !== $starts || $date <= new DateTimeImmutable()
            || $title === '' || mb_strlen($title) > 120 || mb_strlen($venue) > 120 || mb_strlen($details) > 500) {
            $error = 'Enter an event title and a future start time. Check the field lengths.';
        } else {
            $db->query('INSERT INTO guardian_portal_events(title,starts_at,venue,details,created_by) VALUES(?,?,?,?,?)',
                [$title, $date->format('Y-m-d H:i:s'), $venue ?: null, $details ?: null, getCurrentUserId()]);
        }
    } elseif (in_array($action, ['hide','show'], true)) {
        $db->query('UPDATE guardian_portal_events SET is_published=? WHERE id=? AND starts_at>=?',
            [(int) ($action === 'show'), guardianPositiveId($_POST['event_id'] ?? null), date('Y-m-d H:i:s')]);
    } else {
        http_response_code(400);
        $error = 'Choose a valid event action.';
    }
    if (!$error) {
        $_SESSION['guardian_event_notice'] = $action === 'hide' ? 'Event hidden.' : 'Event published.';
        header('Location: guardian-events.php', true, 303);
        exit;
    }
}
$notice = $_SESSION['guardian_event_notice'] ?? '';
unset($_SESSION['guardian_event_notice']);
$events = $ready ? $db->fetchAll('SELECT id,title,starts_at,venue,details,is_published FROM guardian_portal_events
    WHERE starts_at>=? ORDER BY starts_at,id', [date('Y-m-d H:i:s')]) : [];
$esc = static fn($value) => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$page_title = $workspaceTitle = 'Guardian school events';
$workspaceKicker = 'Guardians & Contacts';
$workspaceDescription = 'Publish school-wide events to the Guardian Portal.';
$workspaceIcon = 'calendar';
$APP_ROOT = '../';
$ACTIVE_NAV = 'guardians';
$extra_css = ['users-workspace.css','guardian-portal.css'];
require __DIR__ . '/../includes/header.php';
require __DIR__ . '/../includes/sidebar.php';
?>
<main class="dashboard-main">
    <div class="dashboard-container uw-workspace gp-staff">
        <?php require __DIR__ . '/../includes/account-workspace-hero.php'; ?>
        <nav class="gp-links"><a href="guardians.php">Back to Guardians &amp; Contacts</a><a href="guardian-notices.php">Guardian notices</a></nav>
        <?php if ($notice): ?><p class="gp-notice" role="status"><?= $esc($notice) ?></p><?php endif; ?>
        <?php if ($error): ?><p class="gp-notice gp-error" role="alert"><?= $esc($error) ?></p><?php endif; ?>
        <?php if (!$ready): ?><p class="gp-notice">Apply the guardian dashboard migration to manage school events.</p><?php else: ?>
        <div class="gp-dashboard-grid">
            <section class="gp-panel"><h2>Publish an event</h2><p>All guardians with a linked student can see published events.</p>
                <form method="post" class="gp-event-form">
                    <input type="hidden" name="csrf_token" value="<?= $esc(csrfToken()) ?>">
                    <label>Event title<input name="title" maxlength="120" value="<?= $esc($title) ?>" required></label>
                    <label>Start date and time (Manila)<input type="datetime-local" name="starts" value="<?= $esc($starts) ?>" required></label>
                    <label>Venue (optional)<input name="venue" maxlength="120" value="<?= $esc($venue) ?>"></label>
                    <label>Details (optional)<textarea name="details" maxlength="500" rows="3"><?= $esc($details) ?></textarea></label>
                    <button type="submit" name="action" value="publish">Publish event</button>
                </form>
            </section>
            <section class="gp-panel"><h2>Upcoming events</h2>
                <?php if (!$events): ?><p>No events scheduled.</p><?php endif; ?>
                <?php foreach ($events as $event): ?>
                    <article class="gp-contact">
                        <div><h3><?= $esc($event['title']) ?></h3><p><?= $esc(date('M j, Y · g:i A', strtotime($event['starts_at']))) ?></p>
                        <?php if ($event['venue']): ?><p><?= $esc($event['venue']) ?></p><?php endif; ?>
                        <?php if ($event['details']): ?><p><?= $esc($event['details']) ?></p><?php endif; ?></div>
                        <span class="gp-badge"><?= $event['is_published'] ? 'Published' : 'Hidden' ?></span>
                        <form method="post"><input type="hidden" name="csrf_token" value="<?= $esc(csrfToken()) ?>">
                            <input type="hidden" name="event_id" value="<?= (int) $event['id'] ?>">
                            <button type="submit" name="action" value="<?= $event['is_published'] ? 'hide' : 'show' ?>"><?= $event['is_published'] ? 'Hide event' : 'Republish event' ?></button>
                        </form>
                    </article>
                <?php endforeach; ?>
            </section>
        </div>
        <?php endif; ?>
    </div>
</main>
<?php require __DIR__ . '/../includes/footer.php'; ?>
