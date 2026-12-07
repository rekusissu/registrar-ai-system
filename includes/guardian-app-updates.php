<?php
$updates = [];
foreach ($events as $event) {
    $updates[] = [
        'kind'=>'campus', 'at'=>(int) $event['scanned_epoch'],
        'title'=>$event['event_type'] === 'entry' ? 'Campus entry tap' : 'Campus exit tap',
        'detail'=>$event['location'] ?: 'Campus gate',
    ];
}
foreach ($terms as $term) {
    $updates[] = ['kind'=>'grades', 'at'=>strtotime($term['accepted_at']), 'title'=>'Grades accepted',
        'detail'=>implode(' · ', array_filter([$term['semester'], $term['school_year']])) ?: 'Academic term'];
}
foreach ($callHistory as $call) {
    $updates[] = ['kind'=>'calls', 'at'=>strtotime($call['finished_at'] ?? $call['created_at']),
        'title'=>$call['mode'] === 'video' ? 'Registrar video call' : 'Registrar voice call',
        'detail'=>guardianCallOutcome($call)];
}
if ($balance) {
    $updates[] = ['kind'=>'balance', 'at'=>strtotime($balance['updated_at']), 'title'=>'Balance recorded',
        'detail'=>'₱' . number_format((float) $balance['balance'], 2)];
}
foreach ($schoolNotices as $notice) {
    $updates[] = ['kind'=>'notices', 'at'=>strtotime($notice['created_at']), 'title'=>$notice['title'],
        'detail'=>$notice['student_id'] ? 'Student notice' : 'School-wide notice'];
}
usort($updates, static fn($left, $right) => $right['at'] <=> $left['at']);
$routes = ['campus'=>['#activity','id-card'], 'grades'=>['#academics','graduation-cap'],
    'calls'=>['#call-history','phone'], 'balance'=>['#student-balance','wallet'], 'notices'=>['#school-notices','bullhorn']];
$dateGroups = [];
foreach (array_slice($updates, 0, 30) as $update) {
    $dateGroups[date('Y-m-d', $update['at'])][] = $update;
}
?>
<div class="gp-update-results" data-gp-update-results>
    <?php foreach ($dateGroups as $day => $dayUpdates): ?>
        <section data-gp-filter-group>
            <h3><?= $esc($day === date('Y-m-d') ? 'Today' : date('D, M j, Y', $dayUpdates[0]['at'])) ?></h3>
            <ol>
                <?php foreach ($dayUpdates as $update): [$route, $icon] = $routes[$update['kind']]; ?>
                    <li data-gp-filter-type="<?= $esc($update['kind']) ?>">
                        <a href="<?= $esc($route) ?>">
                            <i class="fas fa-<?= $esc($icon) ?>" aria-hidden="true"></i>
                            <span><strong><?= $esc($update['title']) ?></strong><small><?= $esc($update['detail']) ?></small></span>
                            <time datetime="<?= $esc(date(DATE_ATOM, $update['at'])) ?>"><?= $esc(date('g:i A', $update['at'])) ?></time>
                        </a>
                    </li>
                <?php endforeach; ?>
            </ol>
        </section>
    <?php endforeach; ?>
</div>
