<?php
// ============================================================
//  PAGE-HEADER.PH  (includes/)
//  Unified page header component for the Registrar AI System.
//  Renders the blue-and-white banner background with dynamic
//  HTML/CSS content overlaid on top.
//
//  Usage:
//    $header_title       = 'Students';        // required
//    $header_subtitle    = 'STUDENT RECORDS'; // optional kicker
//    $header_description = '...';             // optional description
//    $header_icon        = 'fa-users';        // optional FontAwesome icon
//    $header_actions     = '<button>...</button>'; // optional action HTML
//    $header_image       = null;              // optional override path
//    include 'includes/page-header.php';
// ============================================================

$header_title       = $header_title       ?? 'Registrar AI System';
$header_subtitle    = $header_subtitle    ?? '';
$header_description = $header_description ?? '';
$header_icon        = $header_icon        ?? '';
$header_actions     = $header_actions     ?? '';
$header_image       = $header_image       ?? ($APP_ROOT ?? './') . 'assets/images/registrar-header.png';
?>
<!-- Standard page heading, retaining each module's title and controls. -->
<header class="header app-page-heading"><div class="title">
<?php if ($header_subtitle): ?><div class="page-kicker"><?php if ($header_icon): ?><i class="fas <?= htmlspecialchars($header_icon) ?>" aria-hidden="true"></i><?php endif; ?> <?= htmlspecialchars($header_subtitle) ?></div><?php endif; ?>
<h1><?= htmlspecialchars($header_title) ?></h1>
<?php if ($header_description): ?><p><?= htmlspecialchars($header_description) ?></p><?php endif; ?>
</div><?php if ($header_actions): ?><div class="header-actions"><?= $header_actions ?></div><?php endif; ?></header>
