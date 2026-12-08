<?php
// Provide a title, optional subtitle and description, and trusted page action markup.
?>
<header class="workspace-heading">
    <?php if (!empty($header_subtitle)): ?>
        <div class="workspace-heading-kicker">
            <?php if (!empty($header_icon)): ?><i class="fas <?= htmlspecialchars($header_icon, ENT_QUOTES, 'UTF-8') ?>" aria-hidden="true"></i><?php endif; ?>
            <?= htmlspecialchars($header_subtitle, ENT_QUOTES, 'UTF-8') ?>
        </div>
    <?php endif; ?>
    <h1><?= htmlspecialchars($header_title, ENT_QUOTES, 'UTF-8') ?></h1>
    <?php if (!empty($header_description)): ?><p><?= htmlspecialchars($header_description, ENT_QUOTES, 'UTF-8') ?></p><?php endif; ?>
</header>
<?php if (!empty($header_actions)): ?>
    <div class="workspace-heading-actions" role="group" aria-label="Page actions"><?= $header_actions ?></div>
<?php endif; ?>
