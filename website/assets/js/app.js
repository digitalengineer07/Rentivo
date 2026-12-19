/**
 * Global App Logic for MalikSync
 * Handles theme toggling and common UI interactions
 */
(function () {
if (typeof window.toggleTheme !== 'function') {
        window.toggleTheme = function() {
            const isDark = !document.documentElement.classList.contains('dark-theme');
            document.documentElement.classList.toggle('dark-theme', isDark);
            if (document.body) document.body.classList.toggle('dark-theme', isDark);
            localStorage.setItem('theme', isDark ? 'dark' : 'light');
            document.querySelectorAll('.bx-moon, .bx-sun').forEach(icon => {
                if (icon.closest('#themeToggle') || icon.closest('.icon-btn') || icon.id === 'themeToggle') {
                    icon.className = isDark ? 'bx bx-sun' : 'bx bx-moon';
                }
            });
        };
    }

    const isDark = localStorage.getItem('theme') === 'dark';
    document.documentElement.classList.toggle('dark-theme', isDark);
    if (document.body) document.body.classList.toggle('dark-theme', isDark);

    const themeToggle = document.getElementById('themeToggle');
    if (themeToggle && !themeToggle.getAttribute('onclick')) {
        themeToggle.addEventListener('click', window.toggleTheme);
    }

    // 2. Animate elements on scroll if needed (placeholder for future use)
    const animates = document.querySelectorAll('.animate-up');
    animates.forEach((el, i) => {
        el.style.animationDelay = (i * 0.05) + 's';
    });
})();


window.openMobileSidebar = function(e) {
    if (e && typeof e.stopPropagation === 'function') e.stopPropagation();
    const sidebar = document.querySelector('.sidebar');
    if (!sidebar) return;
    
    let overlay = document.getElementById('mobileSidebarOverlay');
    if (!overlay) {
        overlay = document.createElement('div');
        overlay.id = 'mobileSidebarOverlay';
        overlay.className = 'mobile-sidebar-overlay';
        overlay.addEventListener('click', window.closeMobileSidebar);
        document.body.appendChild(overlay);
    }
    
    overlay.style.display = 'block';
    setTimeout(() => { overlay.style.opacity = '1'; }, 10);
    
    sidebar.classList.add('mobile-drawer-open');
    
    // Hide mobile bottom nav to prevent overlap
    document.querySelectorAll('.mobile-bottom-nav').forEach(nav => {
        nav.dataset.originalDisplay = nav.style.getPropertyValue('display');
        nav.dataset.originalDisplayPriority = nav.style.getPropertyPriority('display');
        nav.style.setProperty('display', 'none', 'important');
    });
    
    // Auto-close when any nav link is clicked inside the drawer
    sidebar.querySelectorAll('.nav-item').forEach(item => {
        item.addEventListener('click', () => {
            if (window.innerWidth <= 768) window.closeMobileSidebar();
        });
    });
};

window.closeMobileSidebar = function(e) {
    if (e && typeof e.stopPropagation === 'function') e.stopPropagation();
    const sidebar = document.querySelector('.sidebar');
    if (sidebar) sidebar.classList.remove('mobile-drawer-open');
    const overlay = document.getElementById('mobileSidebarOverlay');
    if (overlay) {
        overlay.style.opacity = '0';
        setTimeout(() => { overlay.style.display = 'none'; }, 300);
    }
    
    // Restore mobile bottom nav visibility
    document.querySelectorAll('.mobile-bottom-nav').forEach(nav => {
        if (nav.dataset.originalDisplayPriority) {
            nav.style.setProperty('display', nav.dataset.originalDisplay || '', nav.dataset.originalDisplayPriority);
        } else {
            nav.style.setProperty('display', nav.dataset.originalDisplay || '');
        }
    });
};
