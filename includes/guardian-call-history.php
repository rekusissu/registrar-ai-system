<?php $history = $callHistory ?? guardianCallHistory($db, $account, (int) $student['id']); ?>
<section class="gp-sheet gp-history" id="call-history" aria-labelledby="gpHistoryTitle"
         data-history-url="?student=<?= (int) $student['id'] ?>&amp;view=call-history">
    <header class="gp-sheet-header">
        <span class="gp-symbol gp-symbol-violet" aria-hidden="true"><i class="fas fa-clock-rotate-left"></i></span>
        <div><h2 id="gpHistoryTitle">Call history</h2><p>Recent Registrar calls about <?= $esc($student['name']) ?>.</p></div>
    </header>
    <?php if (!$history): ?>
        <p class="gp-empty">Previous calls will appear here.</p>
    <?php else: ?>
        <ol class="gp-history-list">
        <?php foreach ($history as $entry):
            $outcome = guardianCallOutcome($entry);
            $started = new DateTimeImmutable($entry['created_at']);
            $seconds = $entry['connected_at'] && $entry['finished_at']
                ? max(0, strtotime($entry['finished_at']) - strtotime($entry['connected_at'])) : null;
            ?>
            <li>
                <span class="gp-symbol <?= $entry['mode'] === 'video' ? 'gp-symbol-violet' : 'gp-symbol-blue' ?>" aria-hidden="true">
                    <i class="fas fa-<?= $entry['mode'] === 'video' ? 'video' : 'phone' ?>"></i>
                </span>
                <div class="gp-history-detail">
                    <strong><?= $entry['mode'] === 'video' ? 'Video call' : 'Voice call' ?></strong>
                    <time datetime="<?= $esc($started->format(DATE_ATOM)) ?>"><?= $esc($started->format('M j, Y · g:i A')) ?></time>
                </div>
                <div class="gp-history-outcome">
                    <span class="gp-history-badge" data-outcome="<?= $esc(strtolower($outcome)) ?>"><?= $esc($outcome) ?></span>
                    <?php if ($seconds !== null): ?><small><?= intdiv($seconds, 60) ?>m <?= $seconds % 60 ?>s</small><?php endif; ?>
                </div>
            </li>
        <?php endforeach; ?>
        </ol>
    <?php endif; ?>
</section>
