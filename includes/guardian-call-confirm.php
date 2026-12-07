<dialog class="gp-dialog gp-call-confirm" id="gpCallConfirm" aria-labelledby="gpConfirmTitle">
    <header>
        <span class="gp-confirm-icon" aria-hidden="true"><i class="fas fa-phone-volume"></i></span>
        <div><h2 id="gpConfirmTitle">Call a guardian</h2><p id="gpConfirmStudent"></p></div>
    </header>
    <form id="gpConfirmForm">
        <label for="gpConfirmGuardian">Guardian</label>
        <select id="gpConfirmGuardian" data-native required disabled></select>
        <label for="gpConfirmMode">Call type</label>
        <select id="gpConfirmMode" data-native><option value="voice">Voice call</option><option value="video">Video call</option></select>
        <p id="gpConfirmStatus" role="status"></p>
        <footer class="gp-actions">
            <button type="button" id="gpConfirmManage" aria-haspopup="dialog" hidden>Manage portal access</button>
            <button type="button" id="gpConfirmCancel" autofocus>Cancel</button>
            <button type="submit" class="gp-primary" id="gpConfirmStart" disabled>Start voice call</button>
        </footer>
    </form>
</dialog>
