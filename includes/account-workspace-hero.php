<?php
// Expected: $workspaceTitle, $workspaceKicker, $workspaceDescription, $workspaceIcon.
?>
<header class="uw-hero">
    <span class="uw-emblem" aria-hidden="true"><i class="fas fa-<?= htmlspecialchars($workspaceIcon, ENT_QUOTES, 'UTF-8') ?>"></i></span>
    <div class="uw-title">
        <span><?= htmlspecialchars($workspaceKicker) ?></span>
        <h1><?= htmlspecialchars($workspaceTitle) ?></h1>
        <p><?= htmlspecialchars($workspaceDescription) ?></p>
    </div>
</header>
