<dialog class="gp-dialog gp-call-confirm" id="gpCallConfirm" aria-labelledby="gpConfirmTitle">
    <header>
        <span class="gp-confirm-icon" aria-hidden="true"><?php if (!empty($guardianCallDirectory)): ?><?= gdn_icon('phone') ?><?php else: ?><i class="fas fa-phone-volume"></i><?php endif; ?></span>
        <div><h2 id="gpConfirmTitle">Call a guardian</h2><p id="gpConfirmStudent"></p></div>
        <?php if (!empty($guardianCallDirectory)): ?>
            <button type="button" id="gpConfirmClose" aria-label="Close call confirmation"><?= gdn_icon('close') ?></button>
        <?php endif; ?>
    </header>
    <form id="gpConfirmForm">
        <label for="gpConfirmGuardian">Guardian</label>
        <select id="gpConfirmGuardian" data-native required disabled></select>
        <?php if (!empty($guardianCallDirectory)): ?>
            <fieldset id="gpConfirmModes">
                <legend>Call type</legend>
                <label><input type="radio" name="gpConfirmMode" value="voice" checked> <?= gdn_icon('phone') ?> Voice call</label>
                <label><input type="radio" name="gpConfirmMode" value="video"> <?= gdn_icon('video') ?> Video call</label>
            </fieldset>
        <?php else: ?>
            <label for="gpConfirmMode">Call type</label>
            <select id="gpConfirmMode" data-native><option value="voice">Voice call</option><option value="video">Video call</option></select>
        <?php endif; ?>
        <p id="gpConfirmStatus" role="status"></p>
        <footer class="gp-actions">
            <?php if (!empty($guardianCallDirectory)): ?><a id="gpConfirmJournal" hidden>Contact history</a><?php endif; ?>
            <button type="button" id="gpConfirmCancel" autofocus>Cancel</button>
            <button type="submit" class="gp-primary" id="gpConfirmStart" disabled>Start voice call</button>
        </footer>
    </form>
</dialog>
