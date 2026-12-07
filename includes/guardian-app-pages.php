<?php
$settingsAction = 'guardian-portal.php' . ($student ? '?student=' . (int) $student['id'] : '');
?>
<section id="app-more" class="gp-sheet gp-app-page" aria-labelledby="gpMoreTitle">
    <header class="gp-app-page-heading"><h2 id="gpMoreTitle">More</h2><p><?= $student ? $esc($student['name']) . ' · Student and account services' : 'Account and school services' ?></p></header>
    <nav class="gp-app-directory" aria-label="More pages">
        <?php if ($student): ?>
            <a href="#student-details"><i class="fas fa-id-card" aria-hidden="true"></i><span><strong>Student details</strong><small>Enrollment, program, section, and access</small></span><i class="fas fa-chevron-right" aria-hidden="true"></i></a>
            <a href="#activity"><i class="fas fa-right-to-bracket" aria-hidden="true"></i><span><strong>Campus activity</strong><small>Recent entrance and exit taps</small></span><i class="fas fa-chevron-right" aria-hidden="true"></i></a>
            <a href="#events"><i class="fas fa-calendar-days" aria-hidden="true"></i><span><strong>School events</strong><small>Upcoming dates from the Registrar</small></span><i class="fas fa-chevron-right" aria-hidden="true"></i></a>
            <a href="#school-notices"><i class="fas fa-bullhorn" aria-hidden="true"></i><span><strong>School notices</strong><small>Announcements from the Registrar</small></span><i class="fas fa-chevron-right" aria-hidden="true"></i></a>
            <?php if ($canViewDocumentProgress): ?>
                <a href="#document-progress"><i class="fas fa-file-lines" aria-hidden="true"></i><span><strong>Document requests</strong><small>Current stage and estimated release</small></span><i class="fas fa-chevron-right" aria-hidden="true"></i></a>
            <?php endif; ?>
            <a href="#student-balance"><i class="fas fa-wallet" aria-hidden="true"></i><span><strong>Balance details</strong><small>Latest balance available to this account</small></span><i class="fas fa-chevron-right" aria-hidden="true"></i></a>
        <?php endif; ?>
        <a href="#school-support"><i class="fas fa-headset" aria-hidden="true"></i><span><strong>School support</strong><small>Contact the Registrar</small></span><i class="fas fa-chevron-right" aria-hidden="true"></i></a>
        <a href="#app-settings"><i class="fas fa-gear" aria-hidden="true"></i><span><strong>Settings</strong><small>Notifications and signed-in devices</small></span><i class="fas fa-chevron-right" aria-hidden="true"></i></a>
    </nav>
</section>

<?php if ($student): ?>
<?php require __DIR__ . '/guardian-notices-list.php'; ?>
<?php require __DIR__ . '/guardian-document-progress.php'; ?>
<section id="student-updates" class="gp-sheet gp-app-page" aria-labelledby="gpUpdatesTitle" data-gp-updates-url="?student=<?= (int) $student['id'] ?>&amp;view=updates">
    <header class="gp-app-page-heading gp-updates-heading">
        <div><h2 id="gpUpdatesTitle">Student updates</h2><p><?= $esc($student['name']) ?> · Latest activity</p></div>
        <button type="button" id="gpRefreshUpdates" aria-label="Refresh updates"><i class="fas fa-rotate-right" aria-hidden="true"></i></button>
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

<section id="student-details" class="gp-sheet gp-app-page" aria-labelledby="gpDetailsTitle">
    <header class="gp-app-page-heading"><a href="#app-more">‹ More</a><h2 id="gpDetailsTitle">Student details</h2><p><?= $esc($student['name']) ?></p></header>
    <dl class="gp-app-facts">
        <div><dt>Student number</dt><dd><?= $esc($student['student_number'] ?: 'Not on file') ?></dd></div>
        <div><dt>Enrollment status</dt><dd><?= $esc(studentStatusLabel($profile['status'])) ?></dd></div>
        <div><dt>Program</dt><dd><?= $esc($profile['course'] ?: 'Not on file') ?></dd></div>
        <div><dt>Year level</dt><dd><?= $esc($profile['year_level'] ? ((int) $profile['year_level'] >= 11 ? 'Grade ' : 'Year ') . $profile['year_level'] : 'Not on file') ?></dd></div>
        <div><dt>Section</dt><dd><?= $esc($profile['section'] ?: 'Not on file') ?></dd></div>
        <div><dt>School year</dt><dd><?= $esc($profile['school_year'] ?: 'Not on file') ?></dd></div>
        <div><dt>Semester</dt><dd><?= $esc($profile['semester'] ?: 'Not on file') ?></dd></div>
    </dl>
    <div class="gp-app-page-block">
        <h3>Shared with your account</h3>
        <p>Grades <?= $sharing['grades'] ? 'available when accepted by the Registrar' : 'sharing disabled' ?> · Balance <?= $sharing['balance'] ? 'sharing enabled' : 'sharing disabled' ?></p>
    </div>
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
    <div class="gp-app-page-block">
        <h3>Account email</h3>
        <p><?= $esc($guardianEmail) ?></p>
    </div>
    <div class="gp-app-page-block">
        <h3>Call notifications</h3>
        <p id="gpNotificationSettingsStatus" role="status">Manage incoming-call alerts in your phone’s app settings.</p>
        <button type="button" id="gpNotificationSettings" hidden>Open Android notification settings</button>
    </div>
    <div class="gp-app-page-block">
        <h3>Signed-in devices</h3>
        <p>Sign out your other devices and keep this one signed in.</p>
        <form method="post" action="<?= $esc($settingsAction) ?>" data-gp-other-devices>
            <input type="hidden" name="csrf_token" value="<?= $esc(csrfToken()) ?>">
            <button type="submit" name="action" value="sign-out-other-devices">Sign out other devices</button>
        </form>
        <p id="gpOtherDevicesStatus" role="status"></p>
    </div>
    <div class="gp-app-page-block">
        <form method="post" action="guardian-portal.php">
            <input type="hidden" name="csrf_token" value="<?= $esc(csrfToken()) ?>">
            <button type="submit" name="action" value="logout">Sign out on this device</button>
        </form>
    </div>
</section>
