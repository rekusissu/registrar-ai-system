<?php
// ============================================================
//  SETTINGS.PHP  (Root)
//  Account settings for every logged-in role:
//    - Staff roles: view profile info + change password
//    - Students:    change password only (their record lives in
//                   student/profile.php)
//  Wired to api/settings.php (authenticated, role-agnostic).
// ============================================================

require_once __DIR__ . '/shared/security_headers.php';
require_once __DIR__ . '/shared/session_config.php';
requireLogin();

require_once __DIR__ . '/shared/database.php';
$db = Database::getInstance();
$me = $db->fetchOne("SELECT id, email, full_name, role, username, created_at, updated_at FROM users WHERE id = ?", [$_SESSION['user_id']]);

$currentRole = $me['role'] ?? $_SESSION['role'] ?? '';
$isStudent   = ($currentRole === 'student');

$workspaceTitle = $page_title = 'Account Settings';
$workspaceKicker = 'REGISTRAR / ACCOUNT SECURITY';
$workspaceDescription = $isStudent ? 'Manage your sign-in password.' : 'Review your account details and manage your password.';
$workspaceIcon = 'user-gear';
$page_description = 'Account Settings';
$APP_ROOT = './';
$ACTIVE_NAV = 'settings';
$body_page = 'settings';   // scopes the registrar-blue layer below
$extra_css = ['users-workspace.css', 'account-workspaces.css', 'password-field.css'];
if ($isStudent) array_unshift($extra_css, 'student.css');

include 'includes/header.php';
include 'includes/sidebar.php';

$userName  = $me['full_name'] ?? $_SESSION['full_name'] ?? 'User';
$userRole  = $currentRole !== '' ? $currentRole : 'Staff';
$userEmail = $me['email'] ?? '';
$roleLabels = [
    'super_admin' => 'Super Admin', 'registrar_admin' => 'Registrar Admin',
    'acad_officer' => 'Academic Officer', 'department_head' => 'Department Head',
    'admin' => 'Administrator', 'registrar' => 'Registrar',
    'staff' => 'Staff',        'student'  => 'Student',
];
$roleLabel = $roleLabels[strtolower($userRole)] ?? ucfirst($userRole);
$initials = '';
foreach (preg_split('/\s+/', trim($userName)) as $part) {
    if ($part !== '') { $initials .= mb_strtoupper(mb_substr($part, 0, 1)); }
}
$initials = mb_substr($initials, 0, 2) ?: '?';
$fmtDate = function ($v) {
    if (empty($v)) return null;
    $t = strtotime($v);
    return $t ? date('M j, Y', $t) : null;
};
$memberSince = $fmtDate($me['created_at'] ?? null);


?>
<main class="dashboard-main">
<div class="dashboard-container uw-workspace" id="accountSettingsWorkspace" data-account-workspace>
    <?php require __DIR__ . '/includes/account-workspace-hero.php'; ?>
    <div class="ac-split<?= $isStudent ? ' ac-settings-student' : '' ?>">
        <?php if (!$isStudent): ?>
        <section class="uw-directory" aria-labelledby="setIdentityTitle">
            <div class="uw-directory-head"><div><h2 id="setIdentityTitle">Profile</h2><p>Managed by your registrar administrator.</p></div></div>
            <div class="ac-panel-body">
                <div class="ac-account-summary">
                    <span class="uw-avatar" aria-hidden="true"><?= htmlspecialchars($initials) ?></span>
                    <div><strong><?= htmlspecialchars($userName) ?></strong><small><?= htmlspecialchars($roleLabel) ?></small></div>
                </div>
                <dl class="ac-facts">
                    <div><dt>Sign-in email</dt><dd><?= htmlspecialchars($userEmail ?: 'Not set') ?></dd></div>
                    <div><dt>Staff ID</dt><dd><?= htmlspecialchars($me['username'] ?: 'Not set') ?></dd></div>
                    <div><dt>Member since</dt><dd><?= htmlspecialchars($memberSince ?? 'Unknown') ?></dd></div>
                </dl>
            </div>
        </section>
        <?php endif; ?>
        <section class="uw-directory" aria-labelledby="setPwTitle">
            <div class="uw-directory-head"><div><h2 id="setPwTitle">Change password</h2><p>Choose a password you do not use for another account.</p></div></div>
            <form id="passwordForm" class="ac-panel-body ac-password-form">
                <div class="ac-field">
                    <label for="currentPassword">Current password</label>
                    <div class="ac-password-input">
                        <input type="text" id="currentPassword" data-masked="1" class="form-control" autocomplete="current-password" required>
                        <button type="button" class="pw-toggle" data-target="currentPassword" aria-label="Show current password" aria-pressed="false"><i class="fas fa-eye" aria-hidden="true"></i></button>
                    </div>
                </div>
                <div class="ac-password-pair">
                    <div class="ac-field">
                        <label for="newPassword">New password</label>
                        <div class="ac-password-input">
                            <input type="text" id="newPassword" data-masked="1" class="form-control" autocomplete="new-password" minlength="6" aria-describedby="passwordHint" required>
                            <button type="button" class="pw-toggle" data-target="newPassword" aria-label="Show new password" aria-pressed="false"><i class="fas fa-eye" aria-hidden="true"></i></button>
                        </div>
                        <p id="passwordHint" class="ac-help">Use at least 6 characters.</p>
                    </div>
                    <div class="ac-field">
                        <label for="confirmPassword">Confirm new password</label>
                        <div class="ac-password-input">
                            <input type="text" id="confirmPassword" data-masked="1" class="form-control" autocomplete="new-password" aria-describedby="pwMismatch" required>
                            <button type="button" class="pw-toggle" data-target="confirmPassword" aria-label="Show password confirmation" aria-pressed="false"><i class="fas fa-eye" aria-hidden="true"></i></button>
                        </div>
                        <p class="ac-field-error" id="pwMismatch" hidden>Passwords do not match.</p>
                    </div>
                </div>
                <div class="ac-strength">
                    <div><strong>Password strength</strong><span id="strengthLabel" role="status">Enter a password</span></div>
                    <div id="strengthBar" aria-hidden="true"><i></i><i></i><i></i><i></i></div>
                </div>
                <p id="passwordFeedback" class="ac-feedback" role="status" hidden></p>
                <div class="ac-actions ac-password-actions"><button type="submit" class="btn btn-primary" id="passwordBtn">
                    <i class="fas fa-key" aria-hidden="true"></i> Change password</button></div>
            </form>
        </section>
    </div>
    <details class="uw-directory ac-system-info">
        <summary><i class="fas fa-server" aria-hidden="true"></i> System information</summary>
        <dl class="ac-facts ac-system-facts">
            <div><dt>Application</dt><dd>BCP Registrar System</dd></div>
            <div><dt>Version</dt><dd>1.0.0</dd></div>
            <div><dt>Environment</dt><dd><?= defined('APP_ENV') ? htmlspecialchars(APP_ENV) : 'Development' ?></dd></div>
            <div><dt>PHP</dt><dd><?= htmlspecialchars(phpversion()) ?></dd></div>
        </dl>
    </details>
</div>
</main>
<script>
    (() => {
        'use strict';
        const form = document.getElementById('passwordForm');
        const fields = ['currentPassword', 'newPassword', 'confirmPassword'].map(id => document.getElementById(id));
        const [current, next, confirmation] = fields;
        const feedback = document.getElementById('passwordFeedback');
        const mismatch = document.getElementById('pwMismatch');
        const button = document.getElementById('passwordBtn');
        const strength = document.getElementById('strengthLabel');
        const bars = [...document.getElementById('strengthBar').children];
        const names = ['current password', 'new password', 'password confirmation'];
        function mask(index, hidden) {
            fields[index].dataset.masked = hidden ? '1' : '0';
            const toggle = fields[index].nextElementSibling;
            toggle.setAttribute('aria-pressed', String(!hidden));
            toggle.setAttribute('aria-label', (hidden ? 'Show ' : 'Hide ') + names[index]);
            toggle.querySelector('i').className = hidden ? 'fas fa-eye' : 'fas fa-eye-slash';
        }
        fields.forEach((input, index) => input.nextElementSibling.addEventListener('click', () => mask(index, input.dataset.masked !== '1')));
        function updateStrength() {
            const value = next.value;
            const score = [value.length >= 6, value.length >= 10, /[A-Z]/.test(value) && /[a-z]/.test(value),
                /\d/.test(value) && /[^A-Za-z0-9]/.test(value)].filter(Boolean).length;
            strength.textContent = value ? ['Weak', 'Weak', 'Fair', 'Good', 'Strong'][score] : 'Enter a password';
            for (const [index, bar] of bars.entries()) bar.dataset.filled = index < score ? String(score) : '';
        }
        function validate() {
            const matches = confirmation.value === '' || next.value === confirmation.value;
            mismatch.hidden = matches;
            confirmation.setAttribute('aria-invalid', String(!matches));
            return matches;
        }
        function status(text, ok) {
            feedback.textContent = text;
            feedback.hidden = !text;
            feedback.dataset.ok = String(ok);
        }
        next.addEventListener('input', () => { updateStrength(); validate(); });
        confirmation.addEventListener('input', validate);
        form.addEventListener('submit', async event => {
            event.preventDefault();
            if (!validate()) { confirmation.focus(); return; }
            button.disabled = true;
            const label = button.innerHTML;
            button.textContent = 'Saving…';
            status('', false);
            try {
                const response = await fetch('api/settings.php', {
                    method: 'PUT', headers: {'Content-Type':'application/json'},
                    body: JSON.stringify({section:'password', current_password:current.value, new_password:next.value})
                });
                const result = await response.json();
                if (!result.success) { status(result.message || 'Could not change the password.', false); return; }
                form.reset();
                fields.forEach((_, index) => mask(index, true));
                updateStrength();
                validate();
                status('Password updated. Use it the next time you sign in.', true);
            } catch {
                status('Could not reach the account service. Try again.', false);
            } finally {
                button.disabled = false;
                button.innerHTML = label;
            }
        });
    })();
</script>
<?php require __DIR__ . '/includes/footer.php'; ?>
