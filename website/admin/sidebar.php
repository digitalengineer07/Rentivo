<?php
// admin/sidebar.php - Unified Sidebar for Admin Panel
if (!isset($current_page)) {
    $current_page = basename($_SERVER['PHP_SELF']);
}
?>
<!-- Immediate Theme Setter to prevent flashes -->
<script>
    (function() {
        const savedTheme = localStorage.getItem('theme');
        if (savedTheme === 'dark') {
            document.documentElement.classList.add('dark-theme');
        } else {
            document.documentElement.classList.remove('dark-theme');
        }
    })();
</script>

<link rel="stylesheet" href="../assets/css/admin-panel.css?v=curves2">
<link rel="stylesheet" href="../assets/css/admin-curves.css?v=2">
<script defer src="../assets/js/admin-curves.js?v=2"></script>
<div class="mobile-toggle" id="sidebarToggle" role="button" tabindex="0" aria-label="Open navigation" aria-controls="mainSidebar">
    <i class='bx bx-menu'></i>
</div>

<aside class="sidebar" id="mainSidebar">
    <div class="brand">
        <div class="brand-icon-wrapper">
            <img src="../assets/img/logo.png?v=maliksync" alt="MalikSync" width="36" height="36" style="display:block; width:36px; height:36px; object-fit:contain; border-radius:10px;">
        </div>
        <div class="brand-text">
            <h3><?= htmlspecialchars(SYSTEM_NAME, ENT_QUOTES, "UTF-8") ?></h3>
            <p>Utility Management</p>
        </div>
    </div>
    
    <button type="button" id="railSize" aria-label="Collapse navigation"><i class="bx bx-chevron-left"></i></button>
    <nav class="nav" aria-label="Landlord navigation">
        <a href="dashboard.php" class="nav-item <?php echo $current_page == 'dashboard.php' ? 'active' : ''; ?>">
            <i class='bx bx-grid-alt'></i> Dashboard
        </a>
        <a href="profile.php" class="nav-item <?= $current_page === 'profile.php' ? 'active' : '' ?>">
            <i class='bx bx-user-circle'></i> Admin Profile
        </a>
        <a href="resident-billing-setup.php" class="nav-item <?= $current_page === 'resident-billing-setup.php' ? 'active' : '' ?>">
            <i class='bx bx-user-plus'></i> Billing Setup
        </a>
        <a href="bill-generator.php" class="nav-item <?php echo $current_page == 'bill-generator.php' ? 'active' : ''; ?>">
            <i class='bx bx-bolt-circle'></i> Bill Generator
        </a>
        <a href="manage-renters.php" class="nav-item <?php echo (in_array($current_page, ['manage-renters.php', 'view-renter.php', 'edit-renter.php', 'payment-history.php', 'user-history.php'])) ? 'active' : ''; ?>">
            <i class='bx bx-user'></i> Manage Residents
        </a>
        <a href="tenancies.php" class="nav-item <?= $current_page === 'tenancies.php' ? 'active' : '' ?>">
            <i class="bx bx-buildings"></i> Properties &amp; Settlements
        </a>
        <a href="resident-invites.php" class="nav-item <?= $current_page === 'resident-invites.php' ? 'active' : '' ?>">
            <i class='bx bx-envelope'></i> Resident Invites
        </a>
        <a href="electricity-list.php" class="nav-item <?php echo in_array($current_page, ['electricity-list.php', 'update-electricity.php', 'manage-recharges.php']) ? 'active' : ''; ?>">
            <i class='bx bxs-bolt'></i> <span>Electricity Record</span>
        </a>
        <a href="visitor-logs.php" class="nav-item <?php echo $current_page == 'visitor-logs.php' ? 'active' : ''; ?>">
            <i class='bx bx-timer'></i> <span>Visitor Logs</span>
        </a>
        <a href="manage-reminders.php" class="nav-item <?php echo in_array($current_page, ['manage-reminders.php', 'all-pending-dues.php', 'all-reminder-history.php', 'auto-reminders.php']) ? 'active' : ''; ?>">
            <i class='bx bx-bell'></i> <span>Reminders</span>
        </a>
        <a href="email-delivery.php" class="nav-item <?= $current_page === 'email-delivery.php' ? 'active' : '' ?>">
            <i class='bx bx-mail-send'></i> <span>Email Delivery</span>
        </a>
        <a href="reports.php" class="nav-item <?php echo $current_page == 'reports.php' || $current_page == 'monthly-report.php' ? 'active' : ''; ?>">
            <i class='bx bx-bar-chart-alt-2'></i> <span>Analytics & Reports</span>
        </a>
        <?php
            $pending_pay_q = $conn->query("SELECT COUNT(id) as total FROM payment_notifications WHERE status = 'Pending'");
            $pending_pay_count = mysqli_fetch_assoc($pending_pay_q)['total'] ?? 0;
            
            $pending_queries_q = $conn->query("SELECT COUNT(id) as total FROM queries WHERE status = 'Pending'");
            $pending_queries_count = mysqli_fetch_assoc($pending_queries_q)['total'] ?? 0;
        ?>
        <a href="payment-verifications.php" class="nav-item <?php echo $current_page == 'payment-verifications.php' ? 'active' : ''; ?>" style="position: relative;">
            <i class='bx bx-check-shield'></i> <span>Verifications</span>
            <?php if ($pending_pay_count > 0): ?>
                <span style="position: absolute; right: 15px; top: 50%; transform: translateY(-50%); background: #624BFF; color: white; width: 20px; height: 20px; border-radius: 50%; font-size: 11px; display: flex; align-items: center; justify-content: center; font-weight: 700; border: 2px solid var(--white);"><?php echo $pending_pay_count; ?></span>
            <?php endif; ?>
        </a>
        <a href="master-ledger.php" class="nav-item <?php echo in_array($current_page, ['master-ledger.php', 'transactions-log.php', 'manage-payments.php']) ? 'active' : ''; ?>">
            <i class='bx bx-book-open'></i> <span>Master Ledger</span>
        </a>
        <a href="manage-announcements.php" class="nav-item <?php echo $current_page == 'manage-announcements.php' ? 'active' : ''; ?>">
            <i class='bx bxs-megaphone'></i> <span>Announcements</span>
        </a>
        <a href="manage-queries.php" class="nav-item <?php echo $current_page == 'manage-queries.php' ? 'active' : ''; ?>" style="position: relative;">
            <i class='bx bx-message-square-detail'></i> <span>Support Queries</span>
            <?php if ($pending_queries_count > 0): ?>
                <span style="position: absolute; right: 15px; top: 50%; transform: translateY(-50%); background: #624BFF; color: white; width: 20px; height: 20px; border-radius: 50%; font-size: 11px; display: flex; align-items: center; justify-content: center; font-weight: 700; border: 2px solid var(--white);"><?php echo $pending_queries_count; ?></span>
            <?php endif; ?>
        </a>
        <a href="about-dev.php" class="nav-item <?php echo $current_page == 'about-dev.php' ? 'active' : ''; ?>">
            <i class='bx bx-info-circle'></i> About Developer
        </a>
    </nav>
    

    <div class="sidebar-footer">
        <a href="#" class="nav-item" id="themeToggleSidebar" style="display: flex; align-items: center; gap: 12px;">
            <i class='bx bx-sun'></i> <span class="theme-text">Light Mode</span>
        </a>
        <a href="logout.php" class="nav-item" style="display: flex; align-items: center; gap: 12px; color: #EF4444;">
            <i class='bx bx-log-out'></i> <span>Logout</span>
        </a>
    </div>
</aside>

<nav class="owner-dock" aria-label="Quick links">
    <a href="dashboard.php"><i class="bx bx-grid-alt"></i>Home</a>
    <a href="manage-renters.php"><i class="bx bx-group"></i>Residents</a>
    <a href="bill-generator.php"><i class="bx bx-plus"></i>Bill</a>
    <a href="payment-verifications.php"><i class="bx bx-check-shield"></i>Verify</a>
    <button type="button" aria-controls="mainSidebar"><i class="bx bx-menu"></i>More</button>
</nav>
<div class="sidebar-overlay" id="sidebarOverlay"></div>

<style>
.sidebar-overlay {
    display: none;
    position: fixed;
    top: 0;
    left: 0;
    right: 0;
    bottom: 0;
    background: rgba(0, 0, 0, 0.5);
    z-index: 1050;
    backdrop-filter: blur(4px);
}
@media (max-width: 1024px) {
    .sidebar-overlay.show {
        display: block;
    }
}

@media (max-width: 1024px) {
    .mobile-toggle {
        position: fixed;
        top: 20px;
        left: 20px;
        display: flex;
    }
}
</style>

<script>
document.addEventListener('DOMContentLoaded', function() {
    const themeToggle = document.getElementById('themeToggleSidebar');
    const sidebar = document.querySelector('.sidebar');
    const sidebarOverlay = document.getElementById('sidebarOverlay');
    const mobileToggle = document.getElementById('sidebarToggle');

    function toggleTheme() {
        const isDark = document.documentElement.classList.toggle('dark-theme');
        document.body.classList.toggle('dark-theme');
        localStorage.setItem('theme', isDark ? 'dark' : 'light');
        updateThemeUI(isDark);
    }

    function updateThemeUI(isDark) {
        if (isDark) {
            document.documentElement.classList.add('dark-theme');
            document.body.classList.add('dark-theme');
            if (themeToggle) {
                themeToggle.innerHTML = "<i class='bx bx-sun'></i> <span class='theme-text'>Light Mode</span>";
            }
            const dashToggleIcon = document.querySelector('#themeToggle i');
            if (dashToggleIcon) {
                dashToggleIcon.classList.replace('bx-moon', 'bx-sun');
            }
        } else {
            document.documentElement.classList.remove('dark-theme');
            document.body.classList.remove('dark-theme');
            if (themeToggle) {
                themeToggle.innerHTML = "<i class='bx bx-moon'></i> <span class='theme-text'>Dark Mode</span>";
            }
            const dashToggleIcon = document.querySelector('#themeToggle i');
            if (dashToggleIcon) {
                dashToggleIcon.classList.replace('bx-sun', 'bx-moon');
            }
        }
    }

    // Initialize UI based on current theme
    updateThemeUI(document.documentElement.classList.contains('dark-theme'));

    themeToggle?.addEventListener('click', function(e) {
        e.preventDefault();
        toggleTheme();
    });

    // Also handle the potential header toggle (id="themeToggle")
    document.addEventListener('click', function(e) {
        if (e.target.id === 'themeToggle' || e.target.closest('#themeToggle')) {
            toggleTheme();
        }
    });

    // Mobile Sidebar Toggle
    mobileToggle?.addEventListener('click', function() {
        sidebar.classList.toggle('open');
        sidebarOverlay.classList.toggle('show');
    });

    sidebarOverlay?.addEventListener('click', function() {
        sidebar.classList.remove('open');
        this.classList.remove('show');
    });

    // Auto scroll to active sidebar item
    const activeNavItem = document.querySelector('.nav-item.active');
    if (activeNavItem) {
        // Delay slightly to ensure layout is complete
        setTimeout(() => {
            activeNavItem.scrollIntoView({ behavior: 'smooth', block: 'center' });
        }, 100);
    }


});
</script>
