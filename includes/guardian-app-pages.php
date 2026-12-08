<?php
$settingsAction = 'guardian-portal.php' . ($student ? '?student=' . (int) $student['id'] : '');
?>
<section id="app-more" class="gp-sheet gp-app-page" aria-labelledby="gpMoreTitle">
    <header class="gp-app-page-heading"><h2 id="gpMoreTitle">More</h2><p><?= $student ? $esc($student['name']) . ' · Student and account services' : 'Account and school services' ?></p></header>
    <nav class="gp-app-directory" aria-label="More pages">
        <?php if ($student): ?>
            <h3 class="gp-directory-heading">Student and school services</h3>
            <a href="#student-details"><?= guardianAppIcon('id-card') ?><span><strong>Student details</strong><small>Enrollment, program, section, and access</small></span><?= guardianAppIcon('chevron-right') ?></a>
            <a href="#activity"><?= guardianAppIcon('right-to-bracket') ?><span><strong>Campus activity</strong><small>Recent entrance and exit taps</small></span><?= guardianAppIcon('chevron-right') ?></a>
            <a href="#events"><?= guardianAppIcon('calendar-days') ?><span><strong>School events</strong><small>Upcoming dates from the Registrar</small></span><?= guardianAppIcon('chevron-right') ?></a>
            <a href="#school-notices"><?= guardianAppIcon('bullhorn') ?><span><strong>School notices</strong><small>Announcements from the Registrar</small></span><?= guardianAppIcon('chevron-right') ?></a>
            <?php if ($canViewDocumentProgress): ?>
                <a href="#document-progress"><?= guardianAppIcon('file-lines') ?><span><strong>Document requests</strong><small>Current stage and estimated release</small></span><?= guardianAppIcon('chevron-right') ?></a>
            <?php endif; ?>
            <a href="#student-balance"><?= guardianAppIcon('wallet') ?><span><strong>Balance details</strong><small>Latest balance available to this account</small></span><?= guardianAppIcon('chevron-right') ?></a>
        <?php endif; ?>
        <h3 class="gp-directory-heading">Your account</h3>
        <a href="#school-support"><?= guardianAppIcon('headset') ?><span><strong>School support</strong><small>Contact the Registrar</small></span><?= guardianAppIcon('chevron-right') ?></a>
        <a href="#app-settings"><?= guardianAppIcon('gear') ?><span><strong>Settings</strong><small>Notifications and signed-in devices</small></span><?= guardianAppIcon('chevron-right') ?></a>
    </nav>
</section>

<?php if ($student): ?>
<?php require __DIR__ . '/guardian-notices-list.php'; ?>
<?php require __DIR__ . '/guardian-document-progress.php'; ?>
<section id="student-updates" class="gp-sheet gp-app-page" aria-labelledby="gpUpdatesTitle" data-gp-updates-url="?student=<?= (int) $student['id'] ?>&amp;view=updates">
    <header class="gp-app-page-heading gp-updates-heading">
        <div><h2 id="gpUpdatesTitle">Student updates</h2><p><?= $esc($student['name']) ?> · Latest activity</p></div>
        <button type="button" id="gpRefreshUpdates" aria-label="Refresh updates"><?= guardianAppIcon('rotate-right') ?></button>
    </header>
    <div class="gp-filter-bar">
        <label for="gpUpdateFilter">Show</label>
        <select id="gpUpdateFilter" data-gp-list-filter><option value="all">All updates</option><option value="campus">Campus taps</option><option value="grades">Grades</option><option value="calls">Registrar calls</option><option value="balance">Balance</option><option value="notices">School notices</option></select>
        <span data-gp-filter-count role="status"></span>
    </div>
    <p id="gpRefreshStatus" class="gp-refresh-status" role="status" hidden></p>
    <div class="gp-refresh-skeleton" aria-hidden="true" hidden><span></span><span></span><span></span></div>
    <p class="gp-empty" data-gp-filter-empty hidden></p>
    <?php require __DIR__ . '/guardian-app-updates.php'; ?>
</section>

<section id="student-details" class="gp-sheet gp-app-page gp-detail-page" aria-labelledby="gpDetailsTitle">
    <header class="gp-app-page-heading"><a class="gp-back" href="#overview"><?= guardianAppIcon('arrow-left') ?> Home</a><h2 id="gpDetailsTitle">Student details</h2></header>
    <div class="gp-profile-hero">
        <span class="gp-initials" aria-hidden="true"><?= $esc($initials) ?><?php if ($hasPhoto): ?><img data-guardian-portrait alt="" width="64" height="64" src="api/guardian-student-photo.php?student=<?= (int) $student['id'] ?>"><?php endif; ?></span>
        <div><h3><?= $esc($student['name']) ?></h3><p>Student No. <?= $esc($student['student_number'] ?: 'Not on file') ?></p><span class="gp-standing" data-standing="<?= $esc($profile['status']) ?>"><?= $esc(studentStatusLabel($profile['status'])) ?></span></div>
    </div>
    <h3 class="gp-home-heading">Enrollment</h3>
    <dl class="gp-app-facts">
        <div><dt>Program</dt><dd><?= $esc($profile['course'] ?: 'Not on file') ?></dd></div>
        <div><dt>Year level</dt><dd><?= $esc($profile['year_level'] ? ((int) $profile['year_level'] >= 11 ? 'Grade ' : 'Year ') . $profile['year_level'] : 'Not on file') ?></dd></div>
        <div><dt>Section</dt><dd><?= $esc($profile['section'] ?: 'Not on file') ?></dd></div>
        <div><dt>School year</dt><dd><?= $esc($profile['school_year'] ?: 'Not on file') ?></dd></div>
        <div><dt>Term</dt><dd><?= $esc($profile['semester'] ?: 'Not on file') ?></dd></div>
    </dl>
    <h3 class="gp-home-heading">Access</h3>
    <div class="gp-app-directory gp-home-list"><a href="#shared-records"><?= guardianAppIcon('file-shield') ?><span><strong>Shared with your account</strong><small>Grades, documents, and balance permissions</small></span><?= guardianAppIcon('chevron-right') ?></a></div>
</section>

<section id="shared-records" class="gp-sheet gp-app-page gp-detail-page" aria-labelledby="gpSharedTitle">
    <header class="gp-app-page-heading"><a class="gp-back" href="#student-details"><?= guardianAppIcon('arrow-left') ?> Details</a><h2 id="gpSharedTitle">Shared records</h2></header>
    <div class="gp-share-intro"><h3>Records for <?= $esc($student['name']) ?></h3><p>The Registrar manages which records are shared with each guardian.</p></div>
    <div class="gp-app-directory gp-home-list">
        <?php foreach ([
            ['academics', 'graduation-cap', 'Accepted grades', 'Grades reviewed by the Registrar', $sharing['grades']],
            ['document-progress', 'file-lines', 'Document requests', 'Status and pickup information', $canViewDocumentProgress],
            ['student-balance', 'wallet', 'Account balance', 'Latest balance on file', $sharing['balance']],
        ] as [$route, $icon, $label, $description, $shared]): ?>
            <a href="#<?= $route ?>"><?= guardianAppIcon($icon) ?><span><strong><?= $label ?></strong><small><?= $shared ? $description : 'Sharing is turned off' ?></small></span><span class="gp-share-badge" data-shared="<?= $shared ? 'yes' : 'no' ?>"><?= $shared ? 'Shared' : 'Restricted' ?></span></a>
        <?php endforeach; ?>
    </div>
    <a class="gp-app-inline-link" href="#school-support">Contact the Registrar <?= guardianAppIcon('arrow-right') ?></a>
</section>

<section id="student-balance" class="gp-sheet gp-app-page" aria-labelledby="gpBalanceTitle">
    <header class="gp-app-page-heading"><a href="#app-more">‹ More</a><h2 id="gpBalanceTitle">Balance details</h2><p><?= $esc($student['name']) ?></p></header>
    <div class="gp-app-page-block">
        <?php if ($balance): ?>
            <h3>Recorded balance</h3>
            <strong class="gp-app-balance-value">₱<?= number_format((float) $balance['balance'], 2) ?></strong>
            <p>Last recorded <?= $esc(date('M j, Y', strtotime($balance['updated_at']))) ?>.</p>
        <?php else: ?>
            <h3><?= $sharing['balance'] ? 'No balance on file' : 'Balance sharing is turned off' ?></h3>
            <p>Contact the Registrar to check your student’s balance.</p>
        <?php endif; ?>
        <a class="gp-app-inline-link" href="#school-support">Contact the Registrar</a>
    </div>
</section>
<?php endif; ?>

<section id="school-support" class="gp-sheet gp-app-page" aria-labelledby="gpSchoolSupportTitle">
    <header class="gp-app-page-heading"><a href="#app-more">‹ More</a><h2 id="gpSchoolSupportTitle">School support</h2><p>Office of the Registrar</p></header>
    <div class="gp-app-page-block">
        <h3>Student records and access</h3>
        <p>Ask about enrollment details, grades and balance sharing, or corrections to your linked student record.</p>
        <a class="gp-app-inline-link" href="mailto:registrar@bestlink.edu.ph">registrar@bestlink.edu.ph</a>
    </div>
</section>

<section id="app-settings" class="gp-sheet gp-app-page" aria-labelledby="gpSettingsTitle">
    <header class="gp-app-page-heading"><a href="#app-more">‹ More</a><h2 id="gpSettingsTitle">Settings</h2><p>Manage your Guardian account</p></header>
    <?php if ($settingsNotice): ?><p class="gp-notice" role="status"><?= $esc($settingsNotice) ?></p><?php endif; ?>
    <div class="gp-app-segments" role="group" aria-label="Settings sections">
        <button type="button" data-pref-tab="security" aria-controls="gpSecurity" aria-pressed="true">Security</button>
        <button type="button" data-pref-tab="preferences" aria-controls="gpPreferences" aria-pressed="false">Preferences</button>
    </div>
    <div id="gpSecurity">
        <div class="gp-app-page-block">
            <h3>Sign-in and recovery</h3>
            <p><?= $esc($guardianEmail) ?></p>
            <a class="gp-app-inline-link" href="login.php?portal=guardian&amp;forgot=1">Reset Guardian password</a>
        </div>
        <div class="gp-app-page-block">
            <h3>Signed-in devices</h3>
            <p>Sign out your other devices and keep this one signed in.</p>
            <form method="post" action="<?= $esc($settingsAction) ?>" data-gp-other-devices data-gp-sign-out="other">
                <input type="hidden" name="csrf_token" value="<?= $esc(csrfToken()) ?>">
                <button type="submit" name="action" value="sign-out-other-devices">Sign out other devices</button>
            </form>
            <p id="gpOtherDevicesStatus" role="status"></p>
        </div>
        <div class="gp-app-page-block">
            <form method="post" action="guardian-portal.php" data-gp-sign-out="current">
                <input type="hidden" name="csrf_token" value="<?= $esc(csrfToken()) ?>">
                <button type="submit" name="action" value="logout">Sign out on this device</button>
            </form>
        </div>
    </div>
    <div id="gpPreferences" hidden>
        <div class="gp-app-page-block">
            <h3>Appearance</h3>
            <label class="gp-pref-row" for="gpTheme">Theme <select id="gpTheme"><option value="system">Match phone</option><option value="light">Light</option><option value="dark">Dark</option></select></label>
            <label class="gp-pref-row" for="gpHomeDensity">Home layout <select id="gpHomeDensity"><option value="comfortable">Comfortable</option><option value="compact">Compact</option></select></label>
            <label class="gp-pref-row" for="gpTextSize">Text size <select id="gpTextSize"><option value="default">Default</option><option value="large">Larger</option></select></label>
            <p id="gpPreferencesStatus" role="status"></p>
        </div>
        <div class="gp-app-page-block">
            <h3>Call notifications</h3>
            <p id="gpNotificationSettingsStatus" role="status">Manage incoming-call alerts in your phone’s app settings.</p>
            <button type="button" id="gpNotificationSettings" hidden>Open Android notification settings</button>
        </div>
    </div>
</section>

<dialog class="gp-dialog gp-signout-confirm" id="gpSignOutConfirm" aria-labelledby="gpSignOutTitle">
    <h2 id="gpSignOutTitle">Confirm sign-out</h2><p></p>
    <form method="dialog" class="gp-actions">
        <button type="submit" value="cancel" autofocus>Cancel</button>
        <button type="submit" value="confirm" class="gp-primary">Sign out</button>
    </form>
</dialog>
