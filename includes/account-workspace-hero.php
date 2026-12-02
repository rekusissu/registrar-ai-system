<?php
// Optional action: $workspaceActionUrl and $workspaceActionLabel.
?>
<header class="uw-hero">
    <span class="uw-emblem" aria-hidden="true"><i class="fas fa-<?= htmlspecialchars($workspaceIcon, ENT_QUOTES, 'UTF-8') ?>"></i></span>
    <div class="uw-title">
        <span><?= htmlspecialchars($workspaceKicker) ?></span>
        <h1><?= htmlspecialchars($workspaceTitle) ?></h1>
        <p><?= htmlspecialchars($workspaceDescription) ?></p>
    </div>
    <?php if (isset($workspaceActionUrl, $workspaceActionLabel)): ?>
        <a class="btn btn-primary uw-add" href="<?= htmlspecialchars($workspaceActionUrl, ENT_QUOTES, 'UTF-8') ?>">
            <i class="fas fa-plus" aria-hidden="true"></i> <?= htmlspecialchars($workspaceActionLabel, ENT_QUOTES, 'UTF-8') ?>
        </a>
    <?php endif; ?>
</header>
