<section id="awReview" hidden aria-labelledby="awIncomingTitle">
    <div class="aw-note">
        <span class="aw-heading-icon"><i class="fas fa-layer-group" aria-hidden="true"></i></span>
        <div><strong><?= $publishedCampuses ? 'Published term placements available' : 'Awaiting published term rosters' ?></strong>
            <p><?= $publishedCampuses
                ? 'Compare received grades with the published campus and section for this period. Subject registration data is required for completeness checks and bulk acceptance.'
                : 'Incoming grades can be inspected below. Campus and section come from the published Enrollment and Class Scheduling roster for this period.' ?></p>
        </div>
    </div>
    <div class="aw-card">
        <div class="aw-table-head"><div><h2 id="awIncomingTitle">Incoming grades</h2><p>Inspect received subjects and their source for the selected period.</p></div></div>
        <div class="aw-filters">
            <label>Find a receipt<input id="awReceiptSearch" type="search" placeholder="Search student, source, or section"></label>
            <label>Campus<select id="awReceiptCampus"><option value="">All campuses</option><option value="quezon-city">Quezon City</option><option value="bulacan">Bulacan</option><option value="unmatched">Campus not matched</option></select></label>
        </div>
        <div class="aw-table-scroll" tabindex="0" role="region" aria-label="Incoming grade records">
            <table class="aw-table"><thead><tr><th scope="col">Student</th><th scope="col">Term placement</th><th scope="col">Grades received</th><th scope="col">Action</th></tr></thead><tbody>
            <?php foreach ($incomingRows as $receipt):
                $student = $receipt['student'];
                $placement = $receipt['placement'];
                $campus = $placement ? ($placement['campus'] === 'bulacan' ? 'Bulacan' : 'Quezon City') : '';
                $sectionLabel = $placement ? trim($placement['program'].' · '.$placement['section'], ' ·') : '';
            ?>
                <tr data-aw-receipt data-campus="<?= htmlspecialchars($placement['campus'] ?? 'unmatched') ?>" data-search="<?= htmlspecialchars(implode(' ', [$student['name'], $student['number'], $sectionLabel, $campus, $receipt['source']])) ?>">
                    <td><strong><?= htmlspecialchars($student['name']) ?></strong><small><?= htmlspecialchars($student['number']) ?></small></td>
                    <td><strong><?= htmlspecialchars($sectionLabel ?: $receipt['match']) ?></strong><?php if ($placement): ?><small><?= htmlspecialchars($campus.' · '.$receipt['match'].' · Masterlist v'.$publishedCampuses[$placement['campus']]) ?></small><?php endif; ?></td>
                    <td><span class="aw-badge <?= $receipt['demo'] ? 'amber' : '' ?>"><?= $receipt['demo'] ? 'Demo · ' : '' ?><?= $receipt['subjects'] ? $receipt['subjects'].' subject rows' : 'Awaiting source records' ?></span><?php if ($receipt['source']): ?><small><?= htmlspecialchars($receipt['source']) ?></small><?php endif; ?></td>
                    <td><button class="aw-view ah-view" type="button" data-view="<?= (int) $student['id'] ?>" data-aw-selected-term>Inspect term <i class="fas fa-arrow-right" aria-hidden="true"></i></button></td>
                </tr>
            <?php endforeach; ?>
            </tbody></table>
        </div>
        <p class="aw-empty" id="awReceiptEmpty" <?= $incomingRows ? 'hidden' : '' ?>><?= $incomingRows ? 'No receipts match your filters.' : 'Awaiting source records for this period.' ?></p>
        <div class="aw-table-foot" id="awReceiptCount" role="status"><?= count($incomingRows) ?> records</div>
    </div>
</section>

<section id="awCorrections" class="aw-card" hidden aria-labelledby="awCorrectionsTitle">
    <div class="aw-table-head">
        <div><h2 id="awCorrectionsTitle">Correction queue</h2><p>Follow up on incomplete or disputed records for the selected period.</p></div>
        <a class="btn btn-light" href="academic-validation.php"><i class="fas fa-clipboard-check" aria-hidden="true"></i> Open Academic Validation</a>
    </div>
    <div class="aw-note aw-inline-note"><i class="fas fa-circle-info" aria-hidden="true"></i><p>Review remarks are saved locally. Forwarding to the source department is awaiting integration.</p></div>
    <div class="aw-table-scroll" tabindex="0" role="region" aria-label="Correction queue">
        <table class="aw-table"><thead><tr><th scope="col">Student</th><th scope="col">Review result</th><th scope="col">Latest remarks</th><th scope="col">Reviewer</th></tr></thead><tbody id="awCorrectionRows"></tbody></table>
    </div>
    <p id="awCorrectionState" class="aw-empty" role="status">Loading corrections…</p>
</section>
