<?php
$latestTap = (int) ($events[0]['scanned_epoch'] ?? 0);
$readyRequests = array_filter($documentProgress, static fn($request) => $request['document_status'] === 'Ready');
$missedCalls = array_filter($callHistory ?? [], static fn($call) => guardianCallOutcome($call) === 'Missed');
$latestEvent = $calendar[0] ?? null;
$latestNotice = $schoolNotices[0] ?? null;
?>
<div class="gp-home">
    <section class="gp-profile-hero" aria-labelledby="gpStudentName">
        <span class="gp-initials" aria-hidden="true"><?= $esc($initials) ?><?php if ($hasPhoto): ?><img data-guardian-portrait alt="" width="64" height="64" src="api/guardian-student-photo.php?student=<?= (int) $student['id'] ?>"><?php endif; ?></span>
        <div><h2 id="gpStudentName"><?= $esc($student['name']) ?></h2>
            <p><?= $esc($profile['course'] ?: 'Program not on file') ?></p>
            <span class="gp-standing" data-standing="<?= $esc($profile['status']) ?>"><?= $esc(studentStatusLabel($profile['status'])) ?></span>
        </div>
        <a class="gp-hero-action" href="#student-details">Student details <?= guardianAppIcon('arrow-right') ?></a>
    </section>
    <?php if ($readyRequests || $missedCalls): ?>
        <h2 class="gp-home-heading">Needs attention</h2>
        <div class="gp-app-directory gp-home-list">
            <?php if ($readyRequests): ?><a href="#document-progress"><?= guardianAppIcon('file-circle-check') ?><span><strong><?= count($readyRequests) === 1 ? 'Document ready for pickup' : count($readyRequests) . ' documents ready for pickup' ?></strong><small>View your document requests</small></span><?= guardianAppIcon('chevron-right') ?></a><?php endif; ?>
            <?php if ($missedCalls): ?><a href="#call-history"><?= guardianAppIcon('phone') ?><span><strong><?= count($missedCalls) === 1 ? 'Missed Registrar call' : count($missedCalls) . ' missed Registrar calls' ?></strong><small>Check recent calls</small></span><?= guardianAppIcon('chevron-right') ?></a><?php endif; ?>
        </div>
    <?php endif; ?>
    <h2 class="gp-home-heading">At a glance</h2>
    <div class="gp-home-glance">
        <a href="#student-balance"><?= guardianAppIcon('wallet') ?><span>Balance</span><strong><?= $balance ? '₱' . number_format((float) $balance['balance'], 2) : ($sharing['balance'] ? 'No balance on file' : 'Sharing disabled') ?></strong></a>
        <a href="#activity"><?= guardianAppIcon('door-open') ?><span>Campus tap</span><strong><?= $latestTap ? $esc((date('Y-m-d', $latestTap) === date('Y-m-d') ? 'Today' : date('M j', $latestTap)) . ', ' . date('g:i A', $latestTap)) : 'No recent taps' ?></strong></a>
    </div>
    <div class="gp-home-title-row"><h2 class="gp-home-heading">Latest from school</h2><a href="#student-updates">View updates <?= guardianAppIcon('arrow-right') ?></a></div>
    <div class="gp-app-directory gp-home-list">
        <?php if ($latestEvent): ?><a href="#events"><?= guardianAppIcon('calendar-days') ?><span><strong><?= $esc($latestEvent['title']) ?></strong><small><?= $esc(date('M j · g:i A', strtotime($latestEvent['starts_at']))) ?></small></span><?= guardianAppIcon('chevron-right') ?></a><?php endif; ?>
        <?php if ($latestNotice): ?><a href="#school-notices"><?= guardianAppIcon('bullhorn') ?><span><strong><?= $esc($latestNotice['title']) ?></strong><small>Registrar notice</small></span><?= guardianAppIcon('chevron-right') ?></a><?php endif; ?>
        <?php if (!$latestEvent && !$latestNotice): ?><p class="gp-empty">School announcements and upcoming events will appear here.</p><?php endif; ?>
    </div>
</div>
