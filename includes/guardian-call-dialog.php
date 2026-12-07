<dialog class="gp-dialog" id="gpCall" aria-labelledby="gpCallTitle">
    <header>
        <span class="gp-call-emblem" aria-hidden="true"><img src="<?= htmlspecialchars(app_url('assets/images/BCP_LOGO.png'), ENT_QUOTES, 'UTF-8') ?>" alt="" width="48" height="48"></span>
        <h2 id="gpCallTitle" tabindex="-1">Guardian call</h2>
        <p id="gpCallStatus" role="status"></p>
        <time id="gpCallDuration" class="gp-call-duration" aria-label="Call duration" hidden>00:00</time>
        <button type="button" id="gpMinimize" class="gp-call-minimize" hidden><i class="fas fa-down-left-and-up-right-to-center" aria-hidden="true"></i><span>Minimize</span></button>
    </header>
    <div class="gp-video" hidden>
        <video id="gpRemoteVideo" autoplay playsinline></video>
        <video id="gpLocalVideo" autoplay muted playsinline></video>
        <span class="gp-self-label" aria-hidden="true">You</span>
        <div class="gp-video-options" aria-label="Video display options" role="group" hidden>
            <button type="button" id="gpVideoFit"><i class="fas fa-expand" aria-hidden="true"></i><span>Fill screen</span></button>
            <button type="button" id="gpSelfView"><i class="fas fa-eye" aria-hidden="true"></i><span>Hide self-view</span></button>
            <button type="button" id="gpSwitchCamera" hidden><i class="fas fa-camera-rotate" aria-hidden="true"></i><span>Flip camera</span></button>
        </div>
    </div>
    <p class="gp-call-feedback" id="gpCallFeedback" role="status" hidden></p>
    <div class="gp-actions">
        <button type="button" class="gp-primary" id="gpAnswer" hidden><i class="fas fa-phone" aria-hidden="true"></i>Answer</button>
        <button type="button" id="gpDecline" hidden><i class="fas fa-phone-slash" aria-hidden="true"></i>Decline</button>
        <button type="button" id="gpMute" aria-pressed="false" hidden><i class="fas fa-microphone" aria-hidden="true"></i><span>Mute</span></button>
        <button type="button" id="gpCamera" aria-pressed="false" hidden><i class="fas fa-video" aria-hidden="true"></i><span>Camera off</span></button>
        <button type="button" id="gpSpeaker" hidden><i class="fas fa-volume-high" aria-hidden="true"></i><span>Speaker</span></button>
        <button type="button" id="gpHangUp"><i class="fas fa-phone-slash" aria-hidden="true"></i><span>Close</span></button>
        <a id="gpCallHistoryJump" href="#call-history" hidden>Call history</a>
    </div>
</dialog>
