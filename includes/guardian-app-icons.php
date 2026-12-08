<?php
function guardianAppIcon(string $name): string
{
    $paths = [
        'house' => 'M3 11l9-8 9 8v9H3zM10 20v-6h4v6',
        'clock-rotate-left' => 'M3 11a9 9 0 1 1 2.5 7M3 5v6h6m3-5v6l4 2',
        'rectangle-list' => 'M4 5h16v14H4zM8 9h1m3 0h5m-9 3h1m3 0h5m-9 3h1m3 0h5',
        'video' => 'M3 6h13v12H3zM16 10l5-3v10l-5-3',
        'grip' => 'M4 4h6v6H4zm10 0h6v6h-6zM4 14h6v6H4zm10 0h6v6h-6z',
        'gear' => 'M9 3h6l1 4 4 1v7l-4 1-1 5H9l-1-5-4-1V8l4-1zM15 12a3 3 0 1 1-6 0 3 3 0 0 1 6 0z',
        'arrow-right' => 'M4 12h15m-6-6 6 6-6 6',
        'arrow-left' => 'M20 12H5m6-6-6 6 6 6',
        'chevron-right' => 'm9 5 7 7-7 7',
        'file-circle-check' => 'M12 20H5V3h10l4 4v4m-4 7 2 2 4-5',
        'file-shield' => 'M12 21H5V3h10l4 4v3m-2 12c3-2 4-4 4-7l-4-2-4 2c0 3 1 5 4 7z',
        'file-lines' => 'M6 3h9l4 4v14H6zM9 11h6m-6 4h6',
        'phone' => 'M20 16v3a2 2 0 0 1-2 2A17 17 0 0 1 3 6a2 2 0 0 1 2-2h3l2 5-2 2a12 12 0 0 0 5 5l2-2z',
        'wallet' => 'M4 5h17v14H4zM21 10h-5a2 2 0 0 0 0 4h5',
        'door-open' => 'M4 21h16M7 21V4h9v17m-4-8h1',
        'calendar-days' => 'M4 6h16v15H4zM8 3v6m8-6v6M4 11h16m-12 5h2m4 0h2',
        'bullhorn' => 'M4 9h5l10-4v14l-10-4H4zM7 15l2 5',
        'graduation-cap' => 'm3 9 9-5 9 5-9 5zM7 11v5c3 3 7 3 10 0v-5',
        'id-card' => 'M3 5h18v14H3zm4 9h4m3-4h4m-4 4h4M10 10a1.5 1.5 0 1 1-3 0 1.5 1.5 0 0 1 3 0z',
        'right-to-bracket' => 'M14 4h6v16h-6M3 12h12m-4-4 4 4-4 4',
        'headset' => 'M4 14v-2a8 8 0 0 1 16 0v2m-16 0h4v5H4zm12 0h4v5h-4zm4 5v2h-7',
        'rotate-right' => 'M4 10a8 8 0 1 1 1 8m14-14v6h-6',
        'wifi' => 'M3 8a15 15 0 0 1 18 0M6 12a10 10 0 0 1 12 0m-9 4a5 5 0 0 1 6 0m-3 4h.01',
    ];
    return '<svg class="gp-app-icon" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="'
        . $paths[$name] . '"/></svg>';
}
