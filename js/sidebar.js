// ============================================================
//  SIDEBAR.JS
//  Handles sidebar toggle, collapse, and mobile overlay
// ============================================================

(function() {
    'use strict';

    // â”€â”€ DOM Elements â”€â”€
    const sidebar = document.getElementById('sidebar');
    const sidebarToggle = document.getElementById('sidebarToggle');
    const sidebarOverlay = document.getElementById('sidebarOverlay');
    const sidebarCollapse = document.getElementById('sidebarCollapse');

    // â”€â”€ Toggle Sidebar (Mobile) â”€â”€
    function toggleSidebar() {
        if (sidebar) {
            sidebar.classList.toggle('open');
            document.body.style.overflow=sidebar.classList.contains('open')?'hidden':'';
        }
        if (sidebarOverlay) {
            sidebarOverlay.classList.toggle('show');
        }
    }

    // â”€â”€ Close Sidebar â”€â”€
    function closeSidebar() {
        if (sidebar) {
            sidebar.classList.remove('open');
            document.body.style.overflow='';
        }
        if (sidebarOverlay) {
            sidebarOverlay.classList.remove('show');
        }
    }

    // â”€â”€ Toggle Collapse (Desktop) â”€â”€
    function toggleCollapse() {
        if (!sidebar) return;
        sidebar.classList.toggle('collapsed');

        // Update CSS variables for main content
        const isCollapsed = sidebar.classList.contains('collapsed');
        const root = document.documentElement;
        if (isCollapsed) {
            root.style.setProperty('--sidebar-width', '76px');
        } else {
            root.style.setProperty('--sidebar-width', '285px');
        }

        // Store preference
        try {
            localStorage.setItem('sidebarCollapsed', isCollapsed ? '1' : '0');
        } catch (e) {
            // ignore
        }
    }

    // â”€â”€ Restore Collapse State â”€â”€
    function restoreCollapseState() {
        if (!sidebar) return;
        try {
            const collapsed = localStorage.getItem('sidebarCollapsed');
            if (collapsed === '1') {
                sidebar.classList.add('collapsed');
                document.documentElement.style.setProperty('--sidebar-width', '76px');
            }
        } catch (e) {
            // ignore
        }
    }

    // â”€â”€ Event Listeners â”€â”€

    // Sidebar Toggle Button (Mobile)
    if (sidebarToggle) {
        sidebarToggle.addEventListener('click', function(e) {
            e.stopPropagation();
            toggleSidebar();
        });
    }

    // Sidebar Overlay (close on click)
    if (sidebarOverlay) {
        sidebarOverlay.addEventListener('click', closeSidebar);
    }

    // Collapse Button (Desktop)
    if (sidebarCollapse) {
        sidebarCollapse.addEventListener('click', function(e) {
            e.preventDefault();
            e.stopPropagation();
            toggleCollapse();
        });
    }

    // Close sidebar on resize to desktop
    let lastWidth = window.innerWidth;
    window.addEventListener('resize', function() {
        const currentWidth = window.innerWidth;
        if (currentWidth > 768 && lastWidth <= 768) {
            closeSidebar();
        }
        lastWidth = currentWidth;
    });

    // â”€â”€ Keyboard shortcut: Ctrl+B to toggle sidebar â”€â”€
    document.addEventListener('keydown', function(e) {
        if ((e.ctrlKey || e.metaKey) && e.key === 'b') {
            e.preventDefault();
            if (window.innerWidth <= 768) {
                toggleSidebar();
            } else {
                toggleCollapse();
            }
        }
    });

    // â”€â”€ Initialize â”€â”€
    restoreCollapseState();

})();
