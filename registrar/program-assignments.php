<?php
require_once __DIR__ . '/../shared/registrar_access.php';
requireLogin();
if (!in_array(getCurrentUserRole(), ['super_admin', 'registrar_admin'], true)) { http_response_code(403); exit('Access denied.'); }
$workspaceTitle = $page_title = 'Program Assignments';
$workspaceKicker = 'REGISTRAR / ACCESS MANAGEMENT';
$workspaceDescription = 'Choose an account and manage which programs it can access.';
$workspaceIcon = 'diagram-project';
$APP_ROOT = '../';
$ACTIVE_NAV = 'program-assignments';
$extra_css = ['users-workspace.css', 'account-workspaces.css'];
$page_scripts = ['account-workspaces.js'];
require __DIR__ . '/../includes/header.php';
require __DIR__ . '/../includes/sidebar.php';
?>
<main class="dashboard-main">
<div class="dashboard-container uw-workspace" id="programWorkspace" data-account-workspace>
    <?php require __DIR__ . '/../includes/account-workspace-hero.php'; ?>
    <form id="paForm" class="ac-split ac-program-layout">
        <aside class="uw-directory ac-program-account" aria-labelledby="paAccountTitle">
            <div class="uw-directory-head"><div><h2 id="paAccountTitle">Staff account</h2><p>Choose whose access to edit.</p></div></div>
            <div class="ac-panel-body">
                <label for="paUser">Account</label>
                <select id="paUser" class="form-control" required disabled><option value="">Loading accounts…</option></select>
                <div id="paIdentity" class="ac-account-summary" hidden></div>
                <p id="paAccountNote" class="ac-context"><i class="fas fa-shield-halved" aria-hidden="true"></i>
                    Program assignments define which records the account can access. Its role still controls what it can do.</p>
            </div>
        </aside>
        <section class="uw-directory" aria-labelledby="paProgramTitle">
            <div class="uw-directory-head"><div><h2 id="paProgramTitle">Program access</h2><p>College programs and senior high school strands</p></div>
                <span class="uw-result-count" id="paCount">0 selected</span></div>
            <div class="ac-program-tools">
                <div class="uw-search"><label for="paSearch">Find a program</label><div><i class="fas fa-search" aria-hidden="true"></i>
                    <input id="paSearch" class="form-control" type="search" placeholder="Program name or code" disabled></div></div>
                <div class="ac-segments" role="group" aria-label="Program category">
                    <?php foreach (['all'=>'All','college'=>'College','shs'=>'SHS','selected'=>'Selected'] as $value => $label): ?>
                    <button class="uw-reset" type="button" data-pa-filter="<?= $value ?>" aria-pressed="<?= $value === 'all' ? 'true' : 'false' ?>" disabled><?= $label ?></button>
                    <?php endforeach; ?>
                </div>
            </div>
            <div id="paPrograms" class="ac-program-list" role="group" aria-label="Authorized programs"><p class="uw-empty">Loading programs…</p></div>
            <footer class="ac-panel-footer">
                <div><strong id="paChangeCount">No unsaved changes</strong><p id="paMessage" role="status"></p></div>
                <div class="ac-actions"><button class="uw-reset" type="button" id="paReset" disabled>Undo changes</button>
                    <button class="btn btn-primary" type="submit" id="paSave" disabled><i class="fas fa-check" aria-hidden="true"></i> Save access</button></div>
            </footer>
        </section>
    </form>
</div>
</main>
<?php require __DIR__ . '/../includes/footer.php'; ?>
