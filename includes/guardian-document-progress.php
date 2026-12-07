<?php if ($canViewDocumentProgress):
    $documentTypes = [
        'form137'=>'Form 137', 'good_moral'=>'Good Moral Certificate', 'transcript'=>'Transcript',
        'certificate'=>'Certificate', 'clearance'=>'Clearance', 'diploma'=>'Diploma',
        'ctc'=>'Certified true copy', 'honorable_dismissal'=>'Honorable dismissal', 'course_description'=>'Course description',
    ];
?>
<section id="document-progress" class="gp-sheet<?= $appLayout ? ' gp-app-page' : '' ?>" aria-labelledby="gpDocumentProgressTitle">
    <header class="<?= $appLayout ? 'gp-app-page-heading' : 'gp-sheet-header' ?>">
        <?php if ($appLayout): ?><a href="#app-more">‹ More</a><?php endif; ?>
        <h2 id="gpDocumentProgressTitle">Document requests</h2>
    </header>
    <?php if (!$documentProgress): ?>
        <p class="gp-empty">No submitted document requests yet.</p>
    <?php else: ?>
        <ul class="gp-notice-list">
            <?php foreach ($documentProgress as $request): ?>
                <li>
                    <div class="gp-notice-meta">
                        <span><?= $esc($request['request_id'] ?: 'Registrar request') ?></span>
                        <span><?= $esc(str_replace('_', ' ', $request['document_status'])) ?></span>
                    </div>
                    <h3><?= $esc($documentTypes[$request['document_type']] ?? 'Document request') ?></h3>
                    <?php if ($request['estimated_release_at'] && in_array($request['document_status'], ['Filed','Pending_Clearance','Awaiting_Payment','Processing'], true)): ?>
                        <p>Estimated release <?= $esc(date('M j, Y', strtotime($request['estimated_release_at']))) ?></p>
                    <?php endif; ?>
                </li>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>
</section>
<?php endif; ?>
