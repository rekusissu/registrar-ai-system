<?php
$header_title = $workspaceTitle;
$header_subtitle = $workspaceKicker;
$header_description = $workspaceDescription;
$header_icon = 'fa-' . $workspaceIcon;
$header_actions = '';
if (isset($workspaceActionUrl, $workspaceActionLabel)) {
    $actionUrl = htmlspecialchars($workspaceActionUrl, ENT_QUOTES, 'UTF-8');
    $actionLabel = htmlspecialchars($workspaceActionLabel, ENT_QUOTES, 'UTF-8');
    $header_actions = '<a class="btn btn-primary uw-add" href="' . $actionUrl . '">'
        . '<i class="fas fa-plus" aria-hidden="true"></i> ' . $actionLabel . '</a>';
}
require __DIR__ . '/page-header.php';
