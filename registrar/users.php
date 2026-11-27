<?php
// ============================================================
//  REGISTRAR/USERS.PHP
//  User Management (admin-only) — create, edit, enable/disable,
//  reset passwords. Matches the students.php gen-2 design.
// ============================================================

require_once __DIR__ . '/../shared/security_headers.php';
require_once __DIR__ . '/../shared/session_config.php';
if (empty($_SESSION['user_id'])) { header('Location: ../login.php'); exit; }
requireLogin();
if (!in_array(getCurrentUserRole(), ['super_admin','registrar_admin'], true)) { http_response_code(403); exit('Access denied.'); }
require_once __DIR__ . '/../shared/database.php';
require_once __DIR__ . '/../shared/password_policy.php';

$passwordMinLength = passwordPolicyMinimumLength();
$passwordRequirements = passwordPolicyRequirements();

$db = Database::getInstance();

$photoStorage = (bool) $db->fetchColumn(
    "SELECT COUNT(*) FROM information_schema.TABLES
     WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='user_identity_photos'"
);
$photoStatusSql = $photoStorage
    ? "EXISTS (SELECT 1 FROM user_identity_photos p WHERE p.user_id=u.id)"
    : "NULL";
$users = $db->fetchAll("
    SELECT u.id, u.email, u.full_name, u.role, u.is_active, u.created_at,
           ($photoStatusSql) AS has_identity_photo,
           (SELECT MAX(a.created_at) FROM audit_logs a WHERE a.user_id=u.id AND a.action='login_success') AS last_login
    FROM users u
    WHERE u.role <> 'student'
    ORDER BY u.full_name, u.id
");
$totalUsers = count($users);
$activeUsers = count(array_filter($users, fn($u) => (int) $u['is_active'] === 1));
$missingPhotos = $photoStorage ? count(array_filter($users, fn($u) => !(int) $u['has_identity_photo'])) : null;
$roleLabels = [
    'super_admin' => 'Super Admin',
    'registrar_admin' => 'Registrar Admin',
    'staff' => 'Staff',
    'acad_officer' => 'Academic Officer',
    'department_head' => 'Department Head',
];
$quickFilters = [
    ['all', 'All accounts', $totalUsers, 'blue', 'Staff and administrators'],
    ['active', 'Active', $activeUsers, 'green', 'Can sign in'],
    ['disabled', 'Disabled', $totalUsers - $activeUsers, 'amber', 'Sign-in blocked'],
    ['missing', 'Needs ID photo', $missingPhotos, 'violet', $photoStorage ? 'Photo not on file' : 'Photo status unavailable'],
];
$esc = static fn($value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$viewerRole = getCurrentUserRole();

$page_title = 'Users';
$APP_ROOT = '../';
$ACTIVE_NAV = 'users';
$body_page = 'admin-users';           // scopes the admin-blue layer
$extra_css = ['admin.css', 'registrar-metric-strip.css', 'users-workspace.css'];
include '../includes/header.php';
include '../includes/sidebar.php';
?>
<main class="dashboard-main">
<div class="dashboard-container uw-workspace" id="staffDirectory">

<header class="uw-hero">
    <span class="uw-emblem" aria-hidden="true"><i class="fas fa-users-gear"></i></span>
    <div class="uw-title">
        <span>REGISTRAR / ACCOUNT MANAGEMENT</span>
        <h1>Users</h1>
        <p>Manage staff access, sign-in details, and ID photos.</p>
    </div>
    <button class="btn btn-primary uw-add" type="button" onclick="openAddModal()"><i class="fas fa-user-plus" aria-hidden="true"></i> Add user</button>
</header>

<div class="stu-strip uw-metrics" role="group" aria-label="Filter accounts by status">
    <?php foreach ($quickFilters as [$key, $label, $count, $tone, $detail]): ?>
        <button type="button" class="stu-metric tone-<?= $esc($tone) ?>" data-account-filter="<?= $esc($key) ?>"
            aria-pressed="<?= $key === 'all' ? 'true' : 'false' ?>" aria-controls="userBody" <?= $count === null ? 'disabled' : '' ?>>
            <span class="stu-metric-label"><?= $esc($label) ?></span>
            <strong class="stu-metric-value"><?= $count === null ? '—' : number_format($count) ?></strong>
            <span class="stu-metric-foot"><?= $esc($detail) ?></span>
        </button>
    <?php endforeach; ?>
</div>

<section class="uw-directory" aria-labelledby="uwDirectoryTitle">
    <div class="uw-directory-head">
        <div><h2 id="uwDirectoryTitle">Staff directory</h2><p>Staff and administrative accounts with registrar access.</p></div>
        <div class="uw-result-count" role="status"><strong id="showingCount"><?= number_format($totalUsers) ?></strong> of <?= number_format($totalUsers) ?> accounts</div>
    </div>
    <div class="uw-filters">
        <div class="uw-search">
            <label for="userSearch">Search accounts</label>
            <div><i class="fas fa-search" aria-hidden="true"></i><input type="search" id="userSearch" class="form-control" placeholder="Name or email" autocomplete="off"></div>
        </div>
        <div class="uw-role">
            <label for="roleFilter">Role</label>
            <select id="roleFilter" class="form-control">
                <option value="">All roles</option>
                <?php foreach ($roleLabels as $value => $label): ?><option value="<?= $esc($value) ?>"><?= $esc($label) ?></option><?php endforeach; ?>
            </select>
        </div>
        <button type="button" class="uw-reset" data-clear-account-filters disabled><i class="fas fa-rotate-left" aria-hidden="true"></i> Reset filters</button>
    </div>
    <div class="uw-table-wrap" tabindex="0" role="region" aria-label="Staff account results">
        <table class="uw-table">
            <thead><tr><th scope="col">Account</th><th scope="col">Role</th><th scope="col">Access</th><th scope="col">ID photo</th><th scope="col">Activity</th><th scope="col">Actions</th></tr></thead>
            <tbody id="userBody">
            <?php foreach ($users as $u):
                $name = trim($u['full_name']);
                $parts = preg_split('/\s+/u', $name, -1, PREG_SPLIT_NO_EMPTY);
                $initials = $parts ? mb_substr($parts[0], 0, 1) . (count($parts) > 1 ? mb_substr(end($parts), 0, 1) : '') : '?';
                $isActive = (int) $u['is_active'] === 1;
                $hasPhoto = (bool) $u['has_identity_photo'];
                $canManage = $viewerRole === 'super_admin' || $u['role'] === 'staff';
                $self = (int) $u['id'] === (int) $_SESSION['user_id'];
                $uid = (int) $u['id'];
            ?>
                <tr data-user='<?= $esc(json_encode($u, JSON_INVALID_UTF8_SUBSTITUTE)) ?>'>
                    <th scope="row"><div class="uw-account">
                        <span class="uw-avatar" aria-hidden="true"><?= $esc(mb_strtoupper($initials)) ?></span>
                        <div><strong><?= $esc($name) ?></strong><?php if ($self): ?> <span class="uw-self">You</span><?php endif; ?><small><?= $esc($u['email']) ?></small></div>
                    </div></th>
                    <td><span class="uw-role-chip" data-role="<?= $esc($u['role']) ?>"><?= $esc($roleLabels[$u['role']] ?? $u['role']) ?></span></td>
                    <td><span class="uw-badge <?= $isActive ? 'is-active' : 'is-disabled' ?>"><i class="fas fa-circle" aria-hidden="true"></i> <?= $isActive ? 'Active' : 'Disabled' ?></span></td>
                    <td><span class="uw-badge <?= !$photoStorage ? 'is-disabled' : ($hasPhoto ? 'is-active' : 'is-missing') ?>">
                        <i class="fas fa-<?= !$photoStorage ? 'circle-question' : ($hasPhoto ? 'circle-check' : 'circle-exclamation') ?>" aria-hidden="true"></i>
                        <?= !$photoStorage ? 'Unavailable' : ($hasPhoto ? 'On file' : 'Missing') ?>
                    </span></td>
                    <td class="uw-date"><strong><?= $u['last_login'] ? $esc(date('M j, Y · g:i A', strtotime($u['last_login']))) : 'No sign-in yet' ?></strong>
                        <small>Added <?= $esc(date('M j, Y', strtotime($u['created_at']))) ?></small></td>
                    <td><div class="uw-actions">
                        <?php if ($canManage): ?>
                            <button type="button" data-user-id="<?= $uid ?>" data-user-action="edit" aria-label="Edit <?= $esc($name) ?>" title="Edit account"><i class="fas fa-pen" aria-hidden="true"></i></button>
                            <button type="button" data-user-id="<?= $uid ?>" data-user-action="password" aria-label="Reset password for <?= $esc($name) ?>" title="Reset password"><i class="fas fa-key" aria-hidden="true"></i></button>
                            <?php if (!$self): $accessAction = $isActive ? 'disable' : 'enable'; ?>
                                <button type="button" data-user-id="<?= $uid ?>" data-user-action="<?= $accessAction ?>" aria-label="<?= ucfirst($accessAction) ?> <?= $esc($name) ?>" title="<?= ucfirst($accessAction) ?> account"><i class="fas fa-user-<?= $isActive ? 'slash' : 'check' ?>" aria-hidden="true"></i></button>
                            <?php endif; ?>
                        <?php else: ?><span>View only</span><?php endif; ?>
                    </div></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <div class="uw-empty" id="userNoMatches" hidden>
        <i class="fas fa-magnifying-glass" aria-hidden="true"></i><strong>No matching accounts</strong>
        <p>Try a different name or reset your filters.</p>
        <button type="button" class="uw-reset" data-clear-account-filters>Reset filters</button>
    </div>
    <?php if (!$users): ?><div class="uw-empty"><i class="fas fa-users" aria-hidden="true"></i><strong>No staff accounts to show</strong></div><?php endif; ?>
</section>
</div>
</main>


<!-- Users dialogs -->
<link rel="stylesheet" href="../css/password-field.css">
<link rel="stylesheet" href="../css/user-management-modals.css?v=<?= filemtime(__DIR__ . '/../css/user-management-modals.css') ?>">
<script defer src="../js/registrar-vision.js?v=<?= filemtime(__DIR__ . '/../js/registrar-vision.js') ?>"></script>
<div class="modal-overlay user-dialog" id="addModal" data-tw-ready="1" role="dialog" aria-modal="true" aria-hidden="true" aria-labelledby="addModalTitle">
<div class="modal-content user-dialog-card">
    <header class="user-dialog-head">
        <span class="user-dialog-icon"><i class="fas fa-user-plus" aria-hidden="true"></i></span>
        <div class="user-dialog-title">
            <span>BCP / USER MANAGEMENT</span>
            <h2 id="addModalTitle">Add User</h2>
            <p>Set up a registrar account and verify the account holder’s photo.</p>
        </div>
        <button class="user-dialog-close" type="button" onclick="closeModal('addModal')" aria-label="Close dialog"><i class="fas fa-xmark" aria-hidden="true"></i></button>
    </header>
<form id="addForm">
    <div class="user-dialog-body user-dialog-columns">
        <div class="user-form-stack">
            <section class="user-panel" aria-labelledby="addDetailsTitle">
                <div class="user-panel-heading"><h3 id="addDetailsTitle"><i class="fas fa-user" aria-hidden="true"></i> Account details</h3></div>
                <div class="form-group"><label for="addFullName">Full Name <span style="color:#dc2626;">*</span></label><input type="text" id="addFullName" class="form-control" autocomplete="name" required></div>
                <div class="user-field-row user-email-role">
                    <div class="form-group"><label for="addEmail">Email <span style="color:#dc2626;">*</span></label><input type="email" id="addEmail" class="form-control" autocomplete="email" required></div>
                    <div class="form-group"><label for="addRole">Role</label><select id="addRole" class="form-control"><option value="staff">Staff</option><?php if (getCurrentUserRole() === "super_admin"): ?><option value="registrar_admin">Registrar Admin</option><option value="acad_officer">Academic Officer</option><option value="department_head">Department Head</option><?php endif; ?></select></div>
                </div>
            </section>
            <section class="user-panel" aria-labelledby="addCredentialsTitle">
                <div class="user-panel-heading"><h3 id="addCredentialsTitle"><i class="fas fa-key" aria-hidden="true"></i> Sign-in password</h3></div>
                <div class="user-field-row">
                    <div class="form-group"><label for="addPassword">Password <span style="color:#dc2626;">*</span></label><div class="password-field-shell"><input type="text" data-masked="1" id="addPassword" class="form-control" autocomplete="new-password" required minlength="<?= $passwordMinLength ?>" aria-describedby="addPasswordMeter addPasswordError"><div class="password-tools"><button type="button" class="password-tool" data-password-toggle="addPassword" aria-label="Show password"><i class="fas fa-eye"></i></button><button type="button" class="password-tool" data-password-generate="addPassword" aria-label="Generate strong password" title="Generate strong password"><i class="fas fa-wand-magic-sparkles"></i></button></div></div></div>
                    <div class="form-group"><label for="addPasswordConfirm">Confirm Password <span style="color:#dc2626;">*</span></label><div class="password-field-shell"><input type="text" data-masked="1" id="addPasswordConfirm" class="form-control" autocomplete="new-password" required minlength="<?= $passwordMinLength ?>" aria-describedby="addPasswordError"><div class="password-tools"><button type="button" class="password-tool" data-password-toggle="addPasswordConfirm" aria-label="Show confirmation"><i class="fas fa-eye"></i></button></div></div></div>
                </div>
                <div class="password-meter" id="addPasswordMeter" data-password-meter="addPassword" data-min-length="<?= $passwordMinLength ?>"><div class="password-meter-head"><span>Password strength</span><span class="password-score" aria-live="polite">Not started</span></div><div class="password-track" aria-hidden="true"><span></span></div><div class="password-requirements">
        <?php foreach ($passwordRequirements as $key => $label): ?><div class="password-requirement" data-requirement="<?= htmlspecialchars($key, ENT_QUOTES, 'UTF-8') ?>"><i class="fas fa-times" aria-hidden="true"></i><span><?= htmlspecialchars($label, ENT_QUOTES, 'UTF-8') ?></span></div><?php endforeach; ?>
    </div></div>
                <div id="addPasswordError" class="password-error" role="alert"></div>
            </section>
        </div>
        <section class="user-panel user-photo-panel" data-vision-upload id="addIdentity" aria-labelledby="addPhotoTitle">
            <div class="user-panel-heading"><h3 id="addPhotoTitle"><i class="fas fa-id-card" aria-hidden="true"></i> 2×2 ID photo</h3><span>Required</span></div>
            <div class="user-photo-picker">
                <div class="user-photo-preview">
                    <i class="fas fa-user" aria-hidden="true"></i>
                    <img alt="Preview of selected ID photo" hidden>
                </div>
                <label class="user-photo-label" for="addIdPhoto">Choose a photo</label>
                <input type="file" id="addIdPhoto" accept="image/jpeg,image/png" aria-describedby="addPhotoGuide addPhotoStatus" required>
                <button type="button" class="user-photo-clear" data-photo-clear hidden>Remove selection</button>
                <p id="addPhotoGuide">JPEG or PNG · 300 × 300 px minimum · Up to 1.5 MB</p>
            </div>
            <div class="user-photo-check">
                <strong><i class="fas fa-shield-halved" aria-hidden="true"></i> Photo quality check</strong>
                <output id="addPhotoStatus" role="status" aria-live="polite">Choose a photo to check its clarity and framing.</output>
            </div>
            <label class="user-photo-confirm" for="addPhotoConfirmed">
                <input type="checkbox" id="addPhotoConfirmed" required>
                <span>I verified that this photo belongs to the account holder.</span>
            </label>
        </section>
    </div>
    <div class="user-save-error" id="addSaveError" role="alert"></div>
    <footer class="user-dialog-foot">
        <small><i class="fas fa-lock" aria-hidden="true"></i> The account is created when you save.</small>
        <button type="button" class="btn btn-light" onclick="closeModal('addModal')">Cancel</button>
        <button type="submit" class="btn btn-primary">Create user <i class="fas fa-arrow-right" aria-hidden="true"></i></button>
    </footer>
</form>
</div>
</div>

<div class="modal-overlay user-dialog" id="editModal" data-tw-ready="1" role="dialog" aria-modal="true" aria-hidden="true" aria-labelledby="editModalTitle">
<div class="modal-content user-dialog-card">
    <header class="user-dialog-head">
        <span class="user-dialog-icon"><i class="fas fa-user-pen" aria-hidden="true"></i></span>
        <div class="user-dialog-title">
            <span>BCP / USER MANAGEMENT</span>
            <h2 id="editModalTitle">Edit User</h2>
            <p>Update account details or replace the ID photo.</p>
        </div>
        <button class="user-dialog-close" type="button" onclick="closeModal('editModal')" aria-label="Close dialog"><i class="fas fa-xmark" aria-hidden="true"></i></button>
    </header>
<form id="editForm">
    <input type="hidden" id="editId">
    <div class="user-dialog-body user-dialog-columns">
        <section class="user-panel" aria-labelledby="editDetailsTitle">
            <div class="user-panel-heading"><h3 id="editDetailsTitle"><i class="fas fa-user" aria-hidden="true"></i> Account details</h3></div>
            <div class="form-group"><label for="editFullName">Full Name <span style="color:#dc2626;">*</span></label><input type="text" id="editFullName" class="form-control" required></div>
            <div class="form-group"><label for="editEmail">Email</label><input type="email" id="editEmail" class="form-control" readonly aria-describedby="editEmailHelp"></div>
            <p id="editEmailHelp" class="user-help">The sign-in email is fixed for this account.</p>
            <div class="form-group"><label for="editRole">Role</label><select id="editRole" class="form-control"><option value="staff">Staff</option><?php if (getCurrentUserRole() === 'super_admin'): ?><option value="registrar_admin">Registrar Admin</option><option value="acad_officer">Academic Officer</option><option value="department_head">Department Head</option><option value="super_admin" disabled>Super Admin (existing account)</option><?php endif; ?></select></div>
        </section>
        <section class="user-panel user-photo-panel" data-vision-upload id="editIdentity" aria-labelledby="editPhotoTitle">
            <div class="user-panel-heading"><h3 id="editPhotoTitle"><i class="fas fa-id-card" aria-hidden="true"></i> 2×2 ID photo</h3><span>Optional</span></div>
            <div class="user-photo-picker">
                <div class="user-photo-preview">
                    <i class="fas fa-user" aria-hidden="true"></i>
                    <img alt="Preview of selected ID photo" hidden>
                </div>
                <label class="user-photo-label" for="editIdPhoto">Add or replace photo</label>
                <input type="file" id="editIdPhoto" accept="image/jpeg,image/png" aria-describedby="editPhotoGuide editPhotoStatus">
                <button type="button" class="user-photo-clear" data-photo-clear hidden>Remove selection</button>
                <p id="editPhotoGuide">JPEG or PNG · 300 × 300 px minimum · Up to 1.5 MB</p>
            </div>
            <div class="user-photo-check">
                <strong><i class="fas fa-shield-halved" aria-hidden="true"></i> Photo quality check</strong>
                <output id="editPhotoStatus" role="status" aria-live="polite">Choose a photo to check its clarity and framing.</output>
            </div>
            <label class="user-photo-confirm" for="editPhotoConfirmed">
                <input type="checkbox" id="editPhotoConfirmed">
                <span>I verified that this photo belongs to the account holder.</span>
            </label>
        </section>
    </div>
    <div class="user-save-error" id="editSaveError" role="alert"></div>
    <footer class="user-dialog-foot">
        <small><i class="fas fa-circle-info" aria-hidden="true"></i> Choose a new photo only if it needs updating.</small>
        <button type="button" class="btn btn-light" onclick="closeModal('editModal')">Cancel</button>
        <button type="submit" class="btn btn-primary">Save changes <i class="fas fa-arrow-right" aria-hidden="true"></i></button>
    </footer>
</form>
</div>
</div>

<div class="modal-overlay user-dialog" id="passwordModal" data-tw-ready="1" role="dialog" aria-modal="true" aria-hidden="true" aria-labelledby="passwordModalTitle">
<div class="modal-content user-dialog-card">
    <header class="user-dialog-head">
        <span class="user-dialog-icon"><i class="fas fa-key" aria-hidden="true"></i></span>
        <div class="user-dialog-title">
            <span>BCP / USER MANAGEMENT</span>
            <h2 id="passwordModalTitle">Reset Password</h2>
            <p>Set a new sign-in password for this account.</p>
        </div>
        <button class="user-dialog-close" type="button" onclick="closeModal('passwordModal')" aria-label="Close dialog"><i class="fas fa-xmark" aria-hidden="true"></i></button>
    </header>
<form id="passwordForm">
    <input type="hidden" id="passwordUserId">
    <div class="user-dialog-body">
        <p id="passwordTarget" class="user-password-target"></p>
        <section class="user-panel" aria-labelledby="passwordCredentialsTitle">
            <div class="user-panel-heading"><h3 id="passwordCredentialsTitle"><i class="fas fa-lock" aria-hidden="true"></i> New credentials</h3></div>
            <div class="form-group"><label for="passwordValue">New Password <span style="color:#dc2626;">*</span></label><div class="password-field-shell"><input type="text" data-masked="1" id="passwordValue" class="form-control" autocomplete="new-password" required minlength="<?= $passwordMinLength ?>" aria-describedby="passwordMeter passwordError"><div class="password-tools"><button type="button" class="password-tool" data-password-toggle="passwordValue" aria-label="Show password"><i class="fas fa-eye"></i></button><button type="button" class="password-tool" data-password-generate="passwordValue" aria-label="Generate strong password"><i class="fas fa-wand-magic-sparkles"></i></button></div></div></div>
            <div class="form-group"><label for="passwordConfirm">Confirm Password <span style="color:#dc2626;">*</span></label><div class="password-field-shell"><input type="text" data-masked="1" id="passwordConfirm" class="form-control" autocomplete="new-password" required minlength="<?= $passwordMinLength ?>" aria-describedby="passwordError"><div class="password-tools"><button type="button" class="password-tool" data-password-toggle="passwordConfirm" aria-label="Show confirmation"><i class="fas fa-eye"></i></button></div></div></div>
            <div class="password-meter" id="passwordMeter" data-password-meter="passwordValue" data-min-length="<?= $passwordMinLength ?>"><div class="password-meter-head"><span>Password strength</span><span class="password-score" aria-live="polite">Not started</span></div><div class="password-track" aria-hidden="true"><span></span></div><div class="password-requirements"><?php foreach ($passwordRequirements as $key => $label): ?><div class="password-requirement" data-requirement="<?= htmlspecialchars($key, ENT_QUOTES, 'UTF-8') ?>"><i class="fas fa-times" aria-hidden="true"></i><span><?= htmlspecialchars($label, ENT_QUOTES, 'UTF-8') ?></span></div><?php endforeach; ?></div></div>
            <div id="passwordError" class="password-error" role="alert"></div>
        </section>
    </div>
    <footer class="user-dialog-foot">
        <small><i class="fas fa-shield-halved" aria-hidden="true"></i> Share the new password securely.</small>
        <button type="button" class="btn btn-light" onclick="closeModal('passwordModal')">Cancel</button>
        <button type="submit" class="btn btn-primary">Set password <i class="fas fa-arrow-right" aria-hidden="true"></i></button>
    </footer>
</form>
</div>
</div>

<script>
const allUsers = [];
document.querySelectorAll('#userBody tr[data-user]').forEach(row => {
    try { const d = JSON.parse(row.dataset.user); if (d) allUsers.push({ ...d, element: row }); } catch(e) {}
});
const directory = document.getElementById('staffDirectory');
const search = document.getElementById('userSearch');
const roleFilter = document.getElementById('roleFilter');
const quickFilters = [...directory.querySelectorAll('[data-account-filter]')];
const showingCount = document.getElementById('showingCount');
const noMatches = document.getElementById('userNoMatches');
const clearFilters = directory.querySelector('[data-clear-account-filters]');
let accountFilter = 'all';

function performSearch() {
    const query = search.value.trim().toLowerCase();
    let count = 0;
    for (const user of allUsers) {
        const matchesQuery = !query || [user.full_name, user.email].some(value => String(value ?? '').toLowerCase().includes(query));
        const matchesRole = !roleFilter.value || user.role === roleFilter.value;
        const active = Number(user.is_active) === 1;
        const matchesStatus = accountFilter === 'all'
            || (accountFilter === 'active' && active)
            || (accountFilter === 'disabled' && !active)
            || (accountFilter === 'missing' && user.has_identity_photo !== null && Number(user.has_identity_photo) === 0);
        user.element.hidden = !(matchesQuery && matchesRole && matchesStatus);
        if (!user.element.hidden) count++;
    }
    showingCount.textContent = count.toLocaleString();
    noMatches.hidden = count > 0 || allUsers.length === 0;
    clearFilters.disabled = !query && !roleFilter.value && accountFilter === 'all';
}

function selectAccountFilter(value) {
    accountFilter = value;
    quickFilters.forEach(button => button.setAttribute('aria-pressed', String(button.dataset.accountFilter === value)));
    performSearch();
}

search.addEventListener('input', performSearch);
roleFilter.addEventListener('change', performSearch);
quickFilters.forEach(button => button.addEventListener('click', () => selectAccountFilter(button.dataset.accountFilter)));
directory.querySelectorAll('[data-clear-account-filters]').forEach(button => button.addEventListener('click', () => {
    search.value = '';
    roleFilter.value = '';
    selectAccountFilter('all');
    search.focus();
}));
directory.addEventListener('click', event => {
    const action = event.target.closest('[data-user-action]');
    if (!action) return;
    const user = allUsers.find(entry => String(entry.id) === action.dataset.userId);
    if (!user) return;
    if (action.dataset.userAction === 'edit') editUser(user.id);
    else if (action.dataset.userAction === 'password') resetPassword(user.id, user.full_name);
    else toggleUser(user.id, user.full_name, action.dataset.userAction);
});

let lastFocusedElement = null;
function openModal(id) {
    lastFocusedElement = document.activeElement;
    const modal = document.getElementById(id);
    modal.classList.add('active');
    modal.setAttribute('aria-hidden', 'false');
    document.body.style.overflow = 'hidden';
    const body = modal.querySelector('.user-dialog-body');
    body.scrollTop = 0;
    modal.querySelector('.user-dialog-close').focus({preventScroll: true});
}
function closeModal(id) {
    const modal = document.getElementById(id);
    modal.classList.remove('active');
    modal.setAttribute('aria-hidden', 'true');
    document.body.style.overflow = '';
    if (lastFocusedElement && typeof lastFocusedElement.focus === 'function') lastFocusedElement.focus();
}
['addModal','editModal','passwordModal'].forEach(id => {
    document.getElementById(id).addEventListener('click', function(e) { if (e.target === this) closeModal(id); });
});
document.addEventListener('keydown', e => {
    const modal = document.querySelector('.user-dialog.active');
    if (!modal) return;
    if (e.key === 'Escape') { e.preventDefault(); closeModal(modal.id); return; }
    if (e.key !== 'Tab') return;
    const focusable = [...modal.querySelectorAll('input:not([type="hidden"]):not([disabled]), select, button:not([disabled]), [tabindex]:not([tabindex="-1"])')]
        .filter(element => element.tabIndex >= 0 && element.getClientRects().length);
    if (!focusable.length) return;
    const first = focusable[0], last = focusable[focusable.length - 1];
    if (e.shiftKey && document.activeElement === first) { e.preventDefault(); last.focus(); }
    else if (!e.shiftKey && document.activeElement === last) { e.preventDefault(); first.focus(); }
});

function updatePasswordMeter(passwordId) {
    const input = document.getElementById(passwordId);
    const meter = document.querySelector(`[data-password-meter="${passwordId}"]`);
    if (!input || !meter) return true;
    const value = input.value;
    const min = Number(meter.dataset.minLength || 8);
    const normalized = value.toLowerCase().trim();
    const compact = normalized.replace(/[^a-z0-9]/g, '');
    const identities = passwordId === 'addPassword'
        ? [document.getElementById('addFullName').value, document.getElementById('addEmail').value]
        : (meter.dataset.identity ? JSON.parse(meter.dataset.identity) : []);
    const identityTokens = identities.flatMap(value => value.toLowerCase().split(/[^a-z0-9]+/).filter(token => token.length >= 4));
    const commonBases = ['password','qwerty','admin','administrator','registrar','bestlink','welcome','letmein','iloveyou','changeme','default','secret'];
    const checks = {
        length: Array.from(value).length >= min && new TextEncoder().encode(value).length <= 72,
        uppercase: /[A-Z]/.test(value),
        lowercase: /[a-z]/.test(value),
        number: /[0-9]/.test(value),
        symbol: /[^A-Za-z0-9\s]/.test(value),
        common: !commonBases.some(base => new RegExp(`^${base}[0-9!@#$%^&*._-]*$`).test(normalized)),
        identity: !identityTokens.some(token => compact.includes(token.replace(/[^a-z0-9]/g, '')))
    };
    const met = Object.values(checks).filter(Boolean).length;
    const total = Object.keys(checks).length;
    meter.querySelectorAll('[data-requirement]').forEach(item => {
        const pass = checks[item.dataset.requirement] === true;
        const label = item.querySelector('span').textContent;
        item.classList.toggle('met', pass);
        item.setAttribute('aria-label', label + (pass ? ', met' : ', not met'));
        item.querySelector('i').className = pass ? 'fas fa-check' : 'fas fa-times';
    });
    const labels = ['Weak', 'Weak', 'Needs work', 'Good', 'Strong'];
    const score = meter.querySelector('.password-score');
    const fill = meter.querySelector('.password-track span');
    score.textContent = value ? labels[Math.ceil(met / total * 4)] : 'Not started';
    fill.style.width = value ? `${(met / total) * 100}%` : '0%';
    meter.classList.toggle('password-strength-complete', met === total);
    return met === total;
}

function generatePassword() {
    const randomIndex = length => {
        const limit = Math.floor(256 / length) * length;
        const bytes = crypto.getRandomValues(new Uint8Array(128));
        return bytes.find(byte => byte < limit) % length;
    };
    const sets = ['abcdefghjkmnpqrstuvwxyz', 'ABCDEFGHJKLMNPQRSTUVWXYZ', '23456789', '!@#$%&*?-_'];
    const all = sets.join('');
    const values = Array.from({ length: 16 }, () => all[randomIndex(all.length)]);
    sets.forEach((set, index) => { if (!values.some(v => set.includes(v))) values[index] = set[randomIndex(set.length)]; });
    for (let i = values.length - 1; i > 0; i--) {
        const j = randomIndex(i + 1);
        [values[i], values[j]] = [values[j], values[i]];
    }
    return values.join('');
}

document.querySelectorAll('[data-password-toggle]').forEach(button => {
    button.addEventListener('click', () => {
        const input = document.getElementById(button.dataset.passwordToggle);
        const icon = button.querySelector('i');
        if (!input || !icon) return;

        // The inputs are type="text" data-masked="1" rather than
        // type="password". A real password field makes the browser draw its own
        // reveal eye in the same corner as this button, so the user saw two.
        // ../css/password-field.css keeps the value visually masked with
        // text-security, so revealing means dropping data-masked - which also
        // means no native control can reappear underneath.
        if (input.hasAttribute('data-masked')) {
            const masked = input.dataset.masked === '1';
            if (masked) input.removeAttribute('data-masked');
            else input.dataset.masked = '1';

            icon.className = masked ? 'fas fa-eye' : 'fas fa-eye-slash';
            button.setAttribute('aria-label', masked ? 'Show password' : 'Hide password');
            button.setAttribute('aria-pressed', masked ? 'false' : 'true');
            return;
        }

        // Ordinary path for any field still on a real password input.
        const show = input.type === 'password';
        input.type = show ? 'text' : 'password';
        button.setAttribute('aria-label', show ? 'Hide password' : 'Show password');
        button.setAttribute('aria-pressed', show ? 'true' : 'false');
        icon.className = show ? 'fas fa-eye-slash' : 'fas fa-eye';
    });
});
document.querySelectorAll('[data-password-generate]').forEach(button => {
    button.addEventListener('click', () => {
        const input = document.getElementById(button.dataset.passwordGenerate);
        input.value = generatePassword();
        const confirmation = document.getElementById(input.id + 'Confirm');
        if (confirmation) confirmation.value = input.value;
        updatePasswordMeter(input.id);
        confirmation?.focus();
    });
});
document.querySelectorAll('[data-password-meter]').forEach(meter => {
    const input = document.getElementById(meter.dataset.passwordMeter);
    input.addEventListener('input', () => updatePasswordMeter(input.id));
});

function openAddModal() {
    document.getElementById('addForm').reset();
    document.getElementById('addPasswordError').textContent = '';
    document.getElementById('addSaveError').textContent = '';
    updatePasswordMeter('addPassword');
    openModal('addModal');
}

function editUser(id) {
    const u = allUsers.find(x => String(x.id) === String(id));
    if (!u) return;
    document.getElementById('editForm').reset();
    document.getElementById('editSaveError').textContent = '';
    document.getElementById('editId').value = u.id;
    document.getElementById('editFullName').value = u.full_name;
    document.getElementById('editEmail').value = u.email;
    document.getElementById('editRole').value = u.role;
    openModal('editModal');
}

function resetPassword(id, name) {
    document.getElementById('passwordForm').reset();
    document.getElementById('passwordUserId').value = id;
    document.getElementById('passwordTarget').textContent = 'Set a new password for ' + name + '.';
    document.getElementById('passwordMeter').dataset.identity = JSON.stringify([name]);
    document.getElementById('passwordError').textContent = '';
    updatePasswordMeter('passwordValue');
    openModal('passwordModal');
}

async function toggleUser(id, name, action) {
    if (!await confirmAction({
        title: action === 'disable' ? 'Disable user' : 'Enable user',
        body: (action === 'disable' ? 'Disable' : 'Enable') + ' <strong>' + escText(name) + '</strong>?',
        confirmLabel: action === 'disable' ? 'Disable' : 'Enable',
        tone: action === 'disable' ? 'danger' : 'primary'
    })) return;
    fetch('../api/users.php?id=' + id + (action === 'enable' ? '&action=enable' : ''), {
        method: 'PATCH', headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ action })
    }).then(r => r.json()).then(d => { if (d.success) window.location.reload(); else showToast(d.message || 'Failed.', 'error'); }).catch(() => showToast('Network error.', 'error'));
}

async function submitJson(url, method, body) {
    const res = await fetch(url, { method, headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body) });
    return await res.json();
}

document.getElementById('addForm').addEventListener('input', function(e) {
    if (e.target.id === 'addFullName' || e.target.id === 'addEmail') updatePasswordMeter('addPassword');
});
document.getElementById('addForm').addEventListener('submit', async function(e) {
    e.preventDefault();
    const password = document.getElementById('addPassword').value;
    const confirmation = document.getElementById('addPasswordConfirm').value;
    const error = document.getElementById('addPasswordError');
    if (!updatePasswordMeter('addPassword')) { error.textContent = 'Complete every password requirement before continuing.'; document.getElementById('addPassword').focus(); return; }
    if (password !== confirmation) { error.textContent = 'Password confirmation does not match.'; document.getElementById('addPasswordConfirm').focus(); return; }
    error.textContent = '';
    document.getElementById('addSaveError').textContent = '';
    const btn = this.querySelector('button[type="submit"]');
    const label = btn.innerHTML;
    btn.disabled = true; btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Creating...';
    try {
        const d = await submitJson('../api/users.php', 'POST', {
            full_name: document.getElementById('addFullName').value,
            email: document.getElementById('addEmail').value,
            role: document.getElementById('addRole').value,
            identity_photo: await document.getElementById('addIdentity').formPhoto(),
            identity_photo_confirmed: document.getElementById('addPhotoConfirmed').checked,
            password
        });
        if (d.photo_error) document.getElementById('addIdentity').showPhotoError(d.message);
        if (d.success) { showToast('User created successfully.', 'success'); window.location.reload(); }
        else {
            if (!d.photo_error) document.getElementById('addSaveError').textContent = d.message || 'Failed to create user.';
            btn.disabled = false; btn.innerHTML = label;
        }
    } catch(e) { document.getElementById('addSaveError').textContent = 'Could not create the account. Check your connection and try again.'; btn.disabled = false; btn.innerHTML = label; }
});

document.getElementById('editForm').addEventListener('submit', async function(e) {
    e.preventDefault();
    const id = document.getElementById('editId').value;
    const btn = this.querySelector('button[type="submit"]');
    const label = btn.innerHTML;
    document.getElementById('editSaveError').textContent = '';
    btn.disabled = true; btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Saving...';
    try {
        const d = await submitJson('../api/users.php?id=' + id, 'PUT', {
            full_name: document.getElementById('editFullName').value,
            role: document.getElementById('editRole').value,
            identity_photo: await document.getElementById('editIdentity').formPhoto(),
            identity_photo_confirmed: document.getElementById('editPhotoConfirmed').checked
        });
        if (d.photo_error) document.getElementById('editIdentity').showPhotoError(d.message);
        if (d.success) { showToast('User updated.', 'success'); window.location.reload(); }
        else {
            if (!d.photo_error) document.getElementById('editSaveError').textContent = d.message || 'Failed to update the account.';
            btn.disabled = false; btn.innerHTML = label;
        }
    } catch(e) { document.getElementById('editSaveError').textContent = 'Could not save the account. Check your connection and try again.'; btn.disabled = false; btn.innerHTML = label; }
});

document.getElementById('passwordForm').addEventListener('submit', async function(e) {
    e.preventDefault();
    const id = document.getElementById('passwordUserId').value;
    const password = document.getElementById('passwordValue').value;
    const confirmation = document.getElementById('passwordConfirm').value;
    const error = document.getElementById('passwordError');
    if (!updatePasswordMeter('passwordValue')) { error.textContent = 'Complete every password requirement before continuing.'; document.getElementById('passwordValue').focus(); return; }
    if (password !== confirmation) { error.textContent = 'Password confirmation does not match.'; document.getElementById('passwordConfirm').focus(); return; }
    error.textContent = '';
    const btn = this.querySelector('button[type="submit"]');
    const label = btn.innerHTML;
    btn.disabled = true; btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Saving...';
    try {
        const d = await submitJson('../api/users.php?id=' + id, 'PATCH', { action: 'password', password });
        if (d.success) { showToast('Password updated.', 'success'); window.location.reload(); }
        else { error.textContent = d.message || 'Failed to update password.'; showToast(d.message || 'Failed to update password.', 'error'); btn.disabled = false; btn.innerHTML = label; }
    } catch(e) { const message = 'Network error. Check your connection and try again.'; error.textContent = message; showToast(message, 'error'); btn.disabled = false; btn.innerHTML = label; }
});
</script>

<?php include '../includes/footer.php'; ?>
