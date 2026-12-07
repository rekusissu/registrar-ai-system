<section id="school-notices" class="gp-sheet<?= $appLayout ? ' gp-app-page' : '' ?>" aria-labelledby="gpSchoolNoticesTitle">
    <header class="<?= $appLayout ? 'gp-app-page-heading' : 'gp-sheet-header' ?>">
        <?php if ($appLayout): ?><a href="#app-more">‹ More</a><?php endif; ?>
        <h2 id="gpSchoolNoticesTitle">School notices</h2>
    </header>
    <?php if (!$schoolNotices): ?>
        <p class="gp-empty">No notices from the Registrar yet.</p>
    <?php else: ?>
        <ul class="gp-notice-list">
            <?php foreach ($schoolNotices as $notice): ?>
                <li>
                    <div class="gp-notice-meta">
                        <span><?= $notice['student_id'] ? 'Student notice' : 'School-wide' ?></span>
                        <time datetime="<?= $esc(date(DATE_ATOM, strtotime($notice['created_at']))) ?>"><?= $esc(date('M j, Y', strtotime($notice['created_at']))) ?></time>
                    </div>
                    <h3><?= $esc($notice['title']) ?></h3>
                    <p><?= $esc($notice['message']) ?></p>
                </li>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>
</section>
