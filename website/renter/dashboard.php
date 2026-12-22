<?php
// renter/dashboard.php - Redesigned with Unified SaaS UI
session_start();
require_once "../db.php";

if (!isset($_SESSION['user_id'])) {
    header("Location: ../login.php");
    exit;
}

$user_id = (int) $_SESSION['user_id'];
require_once "fetch_notifications.php";
if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(32));

/* Fetch profile */
$stmt = $conn->prepare("SELECT username, name, phone, whatsapp, room_no, profile_pic, must_change_password, pending_adjustment, advance_payment, security_deposit, advance_updated_at, fixed_rent, fixed_maintenance, rent_maint_updated_at, block, floor, parking, joining_date, rent_billing_mode, billing_mode_source FROM users WHERE id = ?");
mysqli_stmt_bind_param($stmt, "i", $user_id);
mysqli_stmt_execute($stmt);
$res = mysqli_stmt_get_result($stmt);
$user = mysqli_fetch_assoc($res);
mysqli_stmt_close($stmt);

$display_name = $user['name'] ?: $user['username'];
$profile_pic = $user['profile_pic'] ?: "assets/img/default-avatar.png";
$room_no = $user['room_no'];

/* Calculate totals from invoice postings across all months. */
require_once __DIR__ . '/../backend/includes/accounting_store.php';
$balance = accounting_balances($conn, $user_id);
$elec_due = $balance['components']['amount'] / 100;
$rent_due = ($balance['gross_paise'] - $balance['components']['amount']) / 100;
$unbilled_adj = 0;
$total_due = accounting_decimal($balance['net_paise']);

/* Calculate the deposit balance from posted receipts. */
require_once __DIR__ . '/../backend/includes/accounting_store.php';
$depositTarget = accounting_paise($user['security_deposit'] ?? 0);
$onboarding_due = accounting_decimal(max(0, $depositTarget - accounting_deposit_paid($conn, $user_id)));
/* Last payment */
$stmt = $conn->prepare("SELECT payment_date, paid_amount AS total_amount, month FROM payments WHERE user_id = ? ORDER BY id DESC LIMIT 1");
mysqli_stmt_bind_param($stmt, "i", $user_id);
mysqli_stmt_execute($stmt);
$lastp = mysqli_stmt_get_result($stmt);
$last_payment = mysqli_fetch_assoc($lastp);
mysqli_stmt_close($stmt);

/* Fetch Billing Lists */
// Get pure rents
$stmt = $conn->prepare("
    SELECT r.id, r.month, r.rent_amount as amount, r.status, p.adjustment_amount, p.adjustment_type, COALESCE(p.payment_date, r.paid_date, (SELECT DATE(verified_at) FROM payment_notifications WHERE user_id = r.user_id AND status = 'Approved' ORDER BY id DESC LIMIT 1)) as payment_date 
    FROM rent r 
    LEFT JOIN (SELECT bill_id, MAX(adjustment_amount) as adjustment_amount, MAX(adjustment_type) as adjustment_type, MAX(payment_date) as payment_date FROM payments WHERE bill_type = 'rent' GROUP BY bill_id) p ON p.bill_id = r.id 
    WHERE r.user_id = ? 
    ORDER BY r.id DESC LIMIT 10
");
mysqli_stmt_bind_param($stmt, "i", $user_id);
mysqli_stmt_execute($stmt);
$rent_res = mysqli_stmt_get_result($stmt);
$merged_rents = []; 
while ($row = mysqli_fetch_assoc($rent_res)) {
    $row['source'] = 'rent_table';
    $merged_rents[] = $row;
}
mysqli_stmt_close($stmt);

// Get rent portions from electricity bills (slips)
$stmt = $conn->prepare("
    SELECT e.id, e.month, (e.rent_amount + e.maintenance + e.dues) as amount, COALESCE(NULLIF(e.rent_status, ''), e.status) as status, p.adjustment_amount, p.adjustment_type, COALESCE(p.payment_date, e.paid_date, (SELECT DATE(verified_at) FROM payment_notifications WHERE user_id = e.user_id AND status = 'Approved' ORDER BY id DESC LIMIT 1)) as payment_date 
    FROM electricity e 
    LEFT JOIN (SELECT bill_id, MAX(adjustment_amount) as adjustment_amount, MAX(adjustment_type) as adjustment_type, MAX(payment_date) as payment_date FROM payments WHERE bill_type = 'electricity' GROUP BY bill_id) p ON p.bill_id = e.id 
    WHERE e.user_id = ? AND (e.rent_amount > 0 OR e.maintenance > 0 OR e.dues > 0) 
    ORDER BY e.id DESC LIMIT 10
");
mysqli_stmt_bind_param($stmt, "i", $user_id);
mysqli_stmt_execute($stmt);
$elec_rent_res = mysqli_stmt_get_result($stmt);
while ($row = mysqli_fetch_assoc($elec_rent_res)) {
    $row['source'] = 'elec_table';
    $merged_rents[] = $row;
}
mysqli_stmt_close($stmt);

// Get advance payments 
$stmt = $conn->prepare("
    SELECT p.id, p.month, p.paid_amount as amount, 'Paid' as status, p.adjustment_amount, p.adjustment_type, p.payment_date 
    FROM payments p 
    WHERE p.user_id = ? AND p.bill_type = 'advance'
    ORDER BY p.id DESC LIMIT 10
");
mysqli_stmt_bind_param($stmt, "i", $user_id);
mysqli_stmt_execute($stmt);
$adv_res = mysqli_stmt_get_result($stmt);
while ($row = mysqli_fetch_assoc($adv_res)) {
    $row['source'] = 'advance';
    $merged_rents[] = $row;
}
mysqli_stmt_close($stmt);

// Sort merged_rents by ID descending to show latest first
usort($merged_rents, function($a, $b) {
    return $b['id'] - $a['id'];
});
// Limit to top 10 after merge
$merged_rents = array_slice($merged_rents, 0, 10);

// Electricity list (only the usage part)
$stmt = $conn->prepare("
    SELECT e.id, e.month, e.units_consumed, e.amount, e.total_amount, COALESCE(NULLIF(e.elec_status, ''), e.status) as status, p.adjustment_amount, p.adjustment_type, COALESCE(p.payment_date, e.paid_date, (SELECT DATE(verified_at) FROM payment_notifications WHERE user_id = e.user_id AND status = 'Approved' ORDER BY id DESC LIMIT 1)) as payment_date,
           (SELECT SUM(paid_amount - IF(adjustment_type = 'extra', adjustment_amount, 0)) FROM payments WHERE bill_type IN ('electricity', 'elec_rent') AND bill_id=e.id) as total_paid
    FROM electricity e 
    LEFT JOIN (SELECT bill_id, MAX(adjustment_amount) as adjustment_amount, MAX(adjustment_type) as adjustment_type, MAX(payment_date) as payment_date FROM payments WHERE bill_type = 'electricity' GROUP BY bill_id) p ON p.bill_id = e.id 
    WHERE e.user_id = ? 
    ORDER BY e.id DESC LIMIT 10
");
mysqli_stmt_bind_param($stmt, "i", $user_id);
mysqli_stmt_execute($stmt);
$elec_res = mysqli_stmt_get_result($stmt);
$elecs = []; 
while ($row = mysqli_fetch_assoc($elec_res)) {
    $rem = max(0, (float)$row['amount'] - (float)$row['total_paid']);
    if ($row['status'] == 'Paid') {
        $rem = 0;
    }
    $row['remaining_amount'] = $rem;
    $elecs[] = $row;
}
mysqli_stmt_close($stmt);

  // (Obsolete advance calculations removed as advance_payment is now a floating wallet)

// Check for recent announcements (last 24h)
$dismissed_cookie_val = $_COOKIE['dismissed_notifs'] ?? '';
$dismissed_ids_arr = $dismissed_cookie_val ? explode(',', $dismissed_cookie_val) : [];
$has_new_notice = false;
$ann_check_q = $conn->query("SELECT id FROM announcements WHERE created_at >= NOW() - INTERVAL 1 DAY");
if ($ann_check_q) {
    while($ac = mysqli_fetch_assoc($ann_check_q)) {
        if (!in_array('ann_' . $ac['id'], $dismissed_ids_arr)) {
            $has_new_notice = true;
            break;
        }
    }
}

// Handle Rejection Dismissal
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['dismiss_rejection'])) {
    if (!verifyCsrfToken($_POST['csrf'] ?? null)) {
        http_response_code(403);
        exit;
    }
    $dismiss_id = (int)$_POST['dismiss_id'];
    try { @$conn->query("ALTER TABLE payment_notifications ADD COLUMN is_dismissed TINYINT(1) DEFAULT 0"); } catch (Exception $e) {}
    $owned = $conn->query("SELECT 1 FROM payment_notifications WHERE id=$dismiss_id AND user_id=$user_id AND status='Rejected'");
    if (!$owned || !mysqli_num_rows($owned)) { http_response_code(404); exit; }
    $conn->query("UPDATE payment_notifications SET is_dismissed=1 WHERE id=$dismiss_id AND user_id=$user_id AND status='Rejected'");
    header("Location: dashboard.php");
    exit;
}

$payment_success = "";
$payment_error = "";
if (isset($_SESSION['payment_success'])) {
    $payment_success = $_SESSION['payment_success'];
    unset($_SESSION['payment_success']);
}
function money($v) { return '₹' . format_inr((float)$v); }

// Reminder System Logic
$current_day = (int)date('d');
$is_late = ($current_day >= 20);
$overdue_list = [];

if ($total_due > 0) {
    // Collect months that are unpaid
    $due_q = $conn->query("SELECT month FROM rent WHERE user_id = $user_id AND status = 'Due' UNION SELECT month FROM electricity WHERE user_id = $user_id AND status = 'Due'");
    while($dq = mysqli_fetch_assoc($due_q)) {
        $overdue_list[] = $dq['month'];
    }
}
$show_banner = ($is_late && !empty($overdue_list));


?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>Dashboard | MalikSync</title>
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    
    <!-- Immediate Theme Setter to prevent flashes -->
    <script>
        window.HOUSE_NAME = <?php echo json_encode(HOUSE_NAME); ?>;
        (function() {
            if (localStorage.getItem('theme') === 'dark') {
                document.documentElement.classList.add('dark-theme');
            }
        })();
    </script>
    
    <!-- Fonts & Icons -->
    <link rel="icon" type="image/png" href="../assets/img/favicon.png?v=maliksync">
    <link rel="manifest" href="../manifest.json">
    <link rel="stylesheet" href="../assets/css/admin-design-system.css?v=<?php echo time(); ?>">
    <script>
      if ('serviceWorker' in navigator) {
        window.addEventListener('load', () => {
          navigator.serviceWorker.register('../sw.js').then(reg => {
            console.log('SW registered');
          }).catch(err => {
            console.log('SW failed', err);
          });
        });
      }
    </script>
    <script src="../assets/js/pwa.js" defer></script>
    
    <style>
        /* New Sidebar Dashboard CSS */
        /* Emergency Override for Logout Buttons */
        a[href*="logout.php"], 
        a[href*="logout.php"] *,
        a[href*="logout.php"] i,
        a[href*="logout.php"] span,
        .nav-item[href*="logout.php"],
        .nav-item[href*="logout.php"] * {
            color: #FF4B6B !important;
        }

        :root {
            --bg-main: #FAFBFC;
            --sidebar-bg: #FFFFFF;
            --text-dark: #0F172A;
            --text-gray: #64748B;
            --primary-purple: #624BFF;
            --primary-hover: #5039E6;
            --border: #F1F5F9;
            --white: #FFFFFF;
            --card-shadow: 0 4px 24px rgba(0, 0, 0, 0.03);
            
            /* Neons/Accents */
            --accent-red: #FF4B6B;
            --accent-yellow: #F59E0B;
            --accent-purple: #8B5CF6;
            --accent-green: #10B981;
        }

        .dark-theme {
            --bg-main: #0B0F19;
            --sidebar-bg: #111827;
            --text-dark: #F8FAFC;
            --text-gray: #94A3B8;
            --border: #1E293B;
            --white: #111827;
            --card-shadow: 0 4px 24px rgba(0, 0, 0, 0.35);
        }

        body {
            font-family: 'Outfit', sans-serif !important;
            background-color: var(--bg-main);
            margin: 0;
            padding: 0;
            min-height: 100vh;
            color: var(--text-dark);
            display: block !important;
        }

        .app-container {
            display: flex;
            min-height: 100vh;
        }

        /* Sidebar Styles */
        .sidebar {
            width: 230px;
            background: var(--sidebar-bg);
            border-right: 1px solid var(--border);
            display: flex;
            flex-direction: column;
            padding: 24px 20px;
            position: fixed;
            height: 100vh;
            left: 0;
            top: 0;
            z-index: 100;
        }

        .sidebar-header {
            display: flex;
            align-items: center;
            gap: 12px;
            margin-bottom: 40px;
        }
        .sidebar-logo {
            width: 40px; height: 40px;
            background: #1E293B; border-radius: 12px;
            display: flex; align-items: center; justify-content: center;
            color: white; font-size: 20px; font-weight: 800;
        }
        .sidebar-brand h2 { font-size: 18px; font-weight: 800; margin: 0; line-height: 1.2; letter-spacing: -0.5px; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; max-width: 140px; }
        .sidebar-brand p { font-size: 12px; color: var(--text-gray); margin: 0; font-weight: 500; }

        .nav-menu { display: flex; flex-direction: column; gap: 8px; flex: 1;  overflow-y: auto;}
        .nav-menu::-webkit-scrollbar { width: 4px; }
        .nav-menu::-webkit-scrollbar-thumb { background: rgba(0,0,0,0.1); border-radius: 10px; }


        .nav-item {
            display: flex; align-items: center; gap: 12px;
            padding: 10px 16px; border-radius: 12px;
            color: var(--text-gray); text-decoration: none; font-weight: 600; font-size: 13px;
            transition: all 0.2s ease;
        }
        .nav-item i { font-size: 18px; opacity: 0.8; }
        .nav-item:hover { background: rgba(98, 75, 255, 0.03); color: var(--primary-purple); }
        .nav-item.active { background: var(--primary-purple); color: white; box-shadow: 0 4px 12px rgba(98, 75, 255, 0.25); }
        .nav-item.active i { opacity: 1; }

        .go-mobile-widget {
            background: rgba(98, 75, 255, 0.03); border: 1px solid rgba(98, 75, 255, 0.05);
            border-radius: 16px; padding: 16px; text-align: left;
            margin-top: auto;
        }
        .go-mobile-widget h4 { font-size: 15px; font-weight: 800; margin-bottom: 4px; color: var(--text-dark); }
        .go-mobile-widget p { font-size: 12px; color: var(--text-gray); margin-bottom: 12px; line-height: 1.4; }
        .go-mobile-imgs { display: flex; align-items: center; gap: 12px; margin-bottom: 12px; }
        .go-mobile-imgs .mock-phone { width: 50px; height: 80px; background: #333; border-radius: 8px; border: 2px solid #111; display: flex; align-items: center; justify-content: center; }
        .go-mobile-imgs .mock-qr { width: 60px; height: 60px; background: white; padding: 4px; border-radius: 6px; box-shadow: 0 2px 8px rgba(0,0,0,0.05); }
        .btn-download {
            width: 100%; display: flex; align-items: center; justify-content: center; gap: 2px;
            background: var(--primary-purple); color: white; border: none; padding: 10px;
            border-radius: 10px; font-weight: 600; font-size: 13px; cursor: pointer; text-decoration: none; transition: 0.2s;
        }
        .btn-download:hover { background: var(--primary-hover); transform: translateY(-1px); }

        .main-content {
            flex: 1;
            margin-left: 230px;
            padding: 32px 40px;
            max-width: calc(100% - 230px);
            box-sizing: border-box;
        }

        /* Top Header */
        .top-header {
            display: flex; justify-content: space-between; align-items: center; margin-bottom: 32px;
        }
        .header-greeting h1 { font-size: 28px; font-weight: 800; margin-bottom: 4px; color: var(--text-dark); display: flex; align-items: center; gap: 2px; letter-spacing: -1px; }
        .header-greeting p { font-size: 13px; color: var(--text-gray); font-weight: 500; margin: 0;}
        .header-greeting p span { background: rgba(98, 75, 255, 0.08); color: var(--primary-purple); padding: 2px 8px; border-radius: 6px; font-weight: 600; font-size: 12px; border: 1px solid rgba(98,75,255,0.1); }

        .header-actions { display: flex; align-items: center; gap: 16px; }
        .header-actions .icon-btn {
            width: 44px; height: 44px; border-radius: 50%; border: 1px solid var(--border); background: white;
            display: flex; align-items: center; justify-content: center; color: var(--text-dark); font-size: 20px;
            position: relative; cursor: pointer; text-decoration: none; transition: 0.2s; box-shadow: 0 2px 8px rgba(0,0,0,0.02);
        }
        .header-actions .icon-btn:hover { background: #f8fafc; transform: translateY(-1px); }
        .btn-outline-support {
            border: 1px solid rgba(98, 75, 255, 0.15); background: white; color: var(--primary-purple);
            padding: 10px 14px; border-radius: 20px; font-weight: 600; font-size: 13px; display: flex; align-items: center; gap: 2px; text-decoration: none; transition: 0.2s; box-shadow: 0 2px 8px rgba(0,0,0,0.02);
            white-space: nowrap;
        }
        .btn-outline-support:hover { background: rgba(98, 75, 255, 0.02); }

        /* Red Reminder Banner */
        .reminder-banner {
            background: linear-gradient(135deg, #FF6B6B, #FF4B6B);
            border-radius: 20px; padding: 24px 32px; color: white;
            display: flex; align-items: center; justify-content: space-between; margin-bottom: 32px;
            position: relative; overflow: hidden; box-shadow: 0 10px 30px rgba(255, 75, 107, 0.2); border: 1px solid rgba(255,255,255,0.2);
        }
        .reminder-content { display: flex; align-items: center; gap: 20px; z-index: 2; }
        .reminder-icon { width: 56px; height: 56px; background: rgba(255,255,255,0.2); backdrop-filter: blur(4px); border-radius: 16px; display: flex; align-items: center; justify-content: center; color: white; font-size: 28px; flex-shrink: 0; border: 1px solid rgba(255,255,255,0.3); }
        .reminder-text h3 { font-size: 18px; font-weight: 800; margin: 0 0 4px 0; }
        .reminder-text p { font-size: 13px; opacity: 0.95; margin: 0; font-weight: 500; }
        .reminder-banner .btn-pay-now { background: white; color: #FF4B6B; padding: 12px 24px; border-radius: 14px; font-weight: 700; font-size: 15px; border: none; cursor: pointer; display: flex; align-items: center; gap: 2px; z-index: 2; transition: all 0.2s; text-decoration: none; box-shadow: 0 4px 15px rgba(0,0,0,0.1);}
        .reminder-banner .btn-pay-now:hover { transform: translateY(-2px); box-shadow: 0 8px 20px rgba(0,0,0,0.15); }
        .reminder-bg-art { position: absolute; right: 15%; top: 50%; transform: translateY(-50%); opacity: 0.1; font-size: 160px; z-index: 1; pointer-events: none; }

        /* 3-Col KPI Cards */
        .kpi-grid { display: grid; grid-template-columns: repeat(3, 1fr); gap: 24px; margin-bottom: 32px; }
        .kpi-card { background: white; border-radius: 20px; padding: 24px; border: 1px solid var(--border); box-shadow: var(--card-shadow); display: flex; flex-direction: column; position: relative; overflow: hidden; transition: all 0.3s ease; }
        .kpi-card:hover { transform: translateY(-3px); box-shadow: 0 12px 30px rgba(0,0,0,0.06); }
        .kpi-top { display: flex; align-items: center; gap: 12px; margin-bottom: 12px; }
        .kpi-icon-box { width: 44px; height: 44px; border-radius: 12px; display: flex; align-items: center; justify-content: center; font-size: 22px; }
        .kpi-icon-box.red { background: rgba(255, 75, 107, 0.08); color: #FF4B6B; }
        .kpi-icon-box.yellow { background: rgba(245, 158, 11, 0.08); color: #F59E0B; }
        .kpi-icon-box.purple { background: rgba(139, 92, 246, 0.08); color: #8B5CF6; }
        .kpi-icon-box.green { background: rgba(16, 185, 129, 0.08); color: #10B981; }
        .kpi-title { font-size: 13px; font-weight: 600; color: var(--text-gray); }
        .kpi-amount { font-size: 32px; font-weight: 800; color: var(--text-dark); letter-spacing: -1px; margin-bottom: 24px; }
        .kpi-bottom { display: flex; align-items: center; justify-content: space-between; margin-top: auto; z-index: 2; }
        .kpi-tag { font-size: 11px; font-weight: 700; padding: 6px 12px; border-radius: 20px; display: flex; align-items: center; gap: 6px; }
        .kpi-tag.alert { background: rgba(255, 75, 107, 0.08); color: #FF4B6B; }
        .kpi-tag.success { background: rgba(16, 185, 129, 0.08); color: #10B981; }
        .kpi-due-date { font-size: 12px; font-weight: 600; color: var(--text-gray); display: flex; align-items: center; gap: 6px; }
        
        /* New Sparkline Styling */
        .kpi-sparkline { position: absolute; right: -5%; bottom: -5%; width: 70%; height: 60%; opacity: 0.9; z-index: 1; pointer-events: none; }

        /* 3-Col Main Grid */
        .dashboard-2col { display: grid; grid-template-columns: 1fr 1fr; gap: 24px; margin-bottom: 32px; align-items: stretch; }
        .dash-panel { background: white; border-radius: 20px; padding: 24px; border: 1px solid var(--border); box-shadow: var(--card-shadow); display: flex; flex-direction: column; }
        .panel-head { display: flex; justify-content: space-between; align-items: center; margin-bottom: 24px; }
        .panel-title { display: flex; align-items: center; gap: 2px; font-size: 16px; font-weight: 800; margin: 0; color: var(--text-dark); }
        .panel-link { font-size: 13px; font-weight: 700; color: var(--primary-purple); text-decoration: none; transition: 0.2s; }
        .panel-link:hover { text-decoration: underline; }

        /* Upcoming Bills List */
        .bill-item { border: 1px solid var(--border); border-radius: 16px; padding: 16px; margin-bottom: 12px; display: flex; align-items: center; justify-content: space-between; background: #FAFBFC; transition: 0.2s; }
        .bill-item:hover { border-color: rgba(98,75,255,0.2); background: white; box-shadow: 0 4px 12px rgba(0,0,0,0.02); }
        .bill-left { display: flex; align-items: center; gap: 14px; }
        .bill-icon { width: 42px; height: 42px; border-radius: 12px; background: rgba(255, 75, 107, 0.08); color: #FF4B6B; display: flex; align-items: center; justify-content: center; font-size: 20px; flex-shrink:0; }
        .bill-icon.yellow { background: rgba(245, 158, 11, 0.08); color: #F59E0B; }
        .bill-icon.green { background: rgba(16, 185, 129, 0.08); color: #10B981; }
        .bill-info h4 { font-size: 13px; font-weight: 700; margin: 0 0 4px 0; color: var(--text-dark); }
        .bill-info p { font-size: 12px; color: var(--text-gray); margin: 0; font-weight: 500; }
        .bill-right { text-align: right; }
        .bill-right h4 { font-size: 15px; font-weight: 800; color: #FF4B6B; margin: 0 0 6px 0; }
        .bill-right p { font-size: 11px; font-weight: 700; color: #FF4B6B; margin: 0; background: rgba(255,75,107,0.08); padding: 4px 8px; border-radius: 10px; display: inline-block;}
        .btn-view-all { width: 100%; padding: 12px; background: white; border: 1px solid rgba(98,75,255,0.3); color: var(--primary-purple); border-radius: 12px; font-weight: 700; font-size: 13px; cursor: pointer; margin-top: auto; text-decoration: none; display: flex; justify-content: center; transition: 0.2s; box-shadow: 0 2px 8px rgba(98,75,255,0.05); }
        .btn-view-all:hover { background: rgba(98,75,255,0.02); border-color: var(--primary-purple); }

        /* Quick Actions */
        .quick-actions-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 14px; flex: 1; }
        .action-card { border: 1px solid var(--border); border-radius: 16px; padding: 20px 16px; text-align: center; text-decoration: none; color: var(--text-dark); transition: all 0.2s; display: flex; flex-direction: column; justify-content: center; align-items: center; background: white; }
        .action-card:hover { border-color: rgba(98,75,255,0.2); transform: translateY(-2px); box-shadow: 0 8px 20px rgba(0,0,0,0.03); }
        .action-icon { width: 48px; height: 48px; border-radius: 14px; display: flex; align-items: center; justify-content: center; font-size: 24px; margin-bottom: 12px; }
        .action-card:nth-child(1) .action-icon { background: rgba(98, 75, 255, 0.1); color: var(--primary-purple); }
        .action-card:nth-child(2) .action-icon { background: rgba(16, 185, 129, 0.1); color: #10B981; }
        .action-card:nth-child(3) .action-icon { background: rgba(59, 130, 246, 0.1); color: #3B82F6; }
        .action-card:nth-child(4) .action-icon { background: rgba(245, 158, 11, 0.1); color: #F59E0B; }
        .action-card h4 { font-size: 13px; font-weight: 800; margin: 0 0 4px 0; }
        .action-card p { font-size: 11px; color: var(--text-gray); margin: 0; font-weight: 500; }

        /* Recent Transactions */
        .transaction-list { display: flex; flex-direction: column; gap: 16px; -ms-overflow-style: none; scrollbar-width: none; }
        .transaction-list::-webkit-scrollbar { display: none; }
        .transaction-item { display: flex; align-items: center; justify-content: space-between; border-bottom: 1px solid var(--border); padding-bottom: 16px; }
        .transaction-item:last-child { border-bottom: none; padding-bottom: 0; }
        .tx-left { display: flex; align-items: center; gap: 14px; }
        .tx-icon { width: 38px; height: 38px; border-radius: 12px; background: rgba(16, 185, 129, 0.1); color: #10B981; display: flex; align-items: center; justify-content: center; font-size: 20px; flex-shrink: 0; }
        .tx-icon.up { transform: rotate(45deg); }
        .tx-icon.elec { background: rgba(245, 158, 11, 0.1); color: #F59E0B; }
        .tx-icon.adv { background: rgba(59, 130, 246, 0.1); color: #3B82F6; }
        .tx-icon.maint { background: rgba(139, 92, 246, 0.1); color: #8B5CF6; }
        .tx-info h4 { font-size: 13px; font-weight: 700; margin: 0 0 4px 0; color: var(--text-dark); }
        .tx-info p { font-size: 12px; color: var(--text-gray); margin: 0; font-weight: 500; }
        .tx-right { display: flex; align-items: center; justify-content: flex-end; gap: 16px; }
        .tx-amount { font-size: 13px; font-weight: 800; color: #10B981; width: 75px; text-align: right; }
        .tx-amount.pending { color: #FF4B6B; }
        .tx-status { font-size: 11px; font-weight: 700; padding: 4px 10px; border-radius: 8px; width: 60px; text-align: center; }
        .tx-status.paid { background: rgba(16, 185, 129, 0.1); color: #10B981; }
        .tx-status.pending { background: rgba(255, 75, 107, 0.1); color: #FF4B6B; }
        .tx-date { font-size: 12px; color: var(--text-gray); font-weight: 600; width: 85px; text-align: right; }

        /* Footer Widgets */
        .footer-widgets { display: grid; grid-template-columns: 1fr 1fr; gap: 24px; margin-bottom: 24px; }
        .footer-widget { background: white; border: 1px solid var(--border); border-radius: 20px; padding: 24px; display: flex; align-items: center; justify-content: space-between; box-shadow: var(--card-shadow); transition: 0.2s; }
        .footer-widget:hover { transform: translateY(-2px); box-shadow: 0 8px 30px rgba(0,0,0,0.05); }
        .fw-left { display: flex; align-items: center; gap: 16px; }
        .fw-icon { width: 48px; height: 48px; border-radius: 14px; display: flex; align-items: center; justify-content: center; font-size: 24px; background: rgba(98, 75, 255, 0.08); }
        .fw-icon.help { color: var(--primary-purple); }
        .fw-icon.bell { color: var(--primary-purple); }
        .fw-info h4 { font-size: 15px; font-weight: 800; margin: 0 0 4px 0; color: var(--text-dark); }
        .fw-info p { font-size: 12px; color: var(--text-gray); margin: 0; font-weight: 500; }
        .btn-fw { border: 1px solid rgba(98, 75, 255, 0.2); background: transparent; color: var(--primary-purple); padding: 10px 14px; border-radius: 12px; font-weight: 700; font-size: 13px; cursor: pointer; transition: 0.2s; box-shadow: 0 2px 8px rgba(98,75,255,0.03); white-space: nowrap; display: inline-flex; align-items: center; justify-content: center; gap: 6px; }
        .btn-fw:hover { background: rgba(98, 75, 255, 0.03); border-color: var(--primary-purple); }

        /* App Footer */
        .app-footer { display: flex; justify-content: space-between; align-items: center; padding-top: 24px; border-top: 1px solid var(--border); margin-top: 20px; }
        .app-footer p { font-size: 12px; color: var(--text-gray); font-weight: 500; margin: 0; }

        /* Mobile overrides */
        @media (max-width: 1400px) {
            .dashboard-2col { grid-template-columns: 1fr 1fr; }
            .dash-panel:nth-child(3) { grid-column: 1 / -1; }
        }
        @media (max-width: 992px) {
            .kpi-grid { grid-template-columns: 1fr 1fr; }
            .sidebar { width: 80px; padding: 24px 10px; }
            .sidebar-brand p, .sidebar-brand h2, .nav-item span, .go-mobile-widget { display: none; }
            .nav-item { justify-content: center; padding: 10px 16px; }
            .nav-item i { font-size: 24px; }
            .main-content { margin-left: 80px; max-width: calc(100% - 80px); }
        }
        @media (max-width: 768px) {
            .sidebar { display: none; }
            .main-content { margin-left: 0; max-width: 100%; padding: 20px; }
            .kpi-grid { grid-template-columns: 1fr; }
            .dashboard-2col { grid-template-columns: 1fr; }
            .dash-panel:nth-child(3) { grid-column: auto; }
            .footer-widgets { grid-template-columns: 1fr; }
            .tx-right { gap: 12px; }
            .tx-date { display: none; }
            .top-header { flex-direction: column; align-items: flex-start; gap: 16px; }
            .header-actions { width: 100%; justify-content: space-between; }
        }
        
        
        
                    .user-profile-pill { display: flex; align-items: center; gap: 12px; cursor: pointer; padding-left: 12px; border-left: 1px solid var(--border); white-space: nowrap; }
        .user-avatar { width: 40px; height: 40px; background: var(--primary-purple); color: white; border-radius: 50%; display: flex; align-items: center; justify-content: center; font-weight: 700; font-size: 16px; box-shadow: 0 4px 10px rgba(98,75,255,0.2); }
        .user-info h4 { font-size: 13px; font-weight: 700; margin: 0; color: var(--text-dark); }
        .user-info p { font-size: 12px; color: var(--text-gray); margin: 0; }
    
        /* EXCLUSIVE MOBILE VIEW MODE STYLES - ZERO IMPACT ON DESKTOP */
        @media screen and (max-width: 991px) {
            .kpi-grid { grid-template-columns: repeat(2, 1fr) !important; gap: 14px !important; }
            .grid-2-1, .dashboard-2col { grid-template-columns: 1fr !important; gap: 20px !important; }
            .sidebar { width: 80px !important; padding: 24px 10px !important; }
            .sidebar-brand p, .sidebar-brand h2, .nav-item span, .go-mobile-widget { display: none !important; }
            .nav-item { justify-content: center !important; padding: 10px 16px; }
            .nav-item i { font-size: 24px !important; }
            .main-content { margin-left: 80px !important; max-width: calc(100% - 80px) !important; }
        }

        @media screen and (max-width: 768px) {
            .app-container { min-height: auto !important; }
            .sidebar { display: none !important; }
            .main-content { 
                margin-left: 0 !important; 
                max-width: 100% !important; 
                padding: 16px !important; 
                padding-bottom: 0 !important; /* Zero padding at the bottom */
                display: flex !important;
                flex-direction: column !important;
            }
            .desktop-view-wrapper {
                display: flex !important;
                flex-direction: column !important;
                flex: 1 !important;
            }
            .kpi-grid { grid-template-columns: 1fr !important; gap: 12px !important; }
            .grid-2-1, .dashboard-2col, .cmd-grid { grid-template-columns: 1fr !important; gap: 16px !important; }
            .header-renter, .top-header { 
                flex-direction: column !important; 
                align-items: flex-start !important; 
                gap: 16px !important; 
            }
            .header-actions { width: 100% !important; justify-content: space-between !important; }
            .table-responsive { 
                overflow-x: auto !important; 
                -webkit-overflow-scrolling: touch !important; 
                width: 100% !important;
            }
            .payment-tabs { 
                display: flex !important; 
                overflow-x: auto !important; 
                padding-bottom: 6px !important; 
                gap: 8px !important; 
            }
            .tab-btn { white-space: nowrap !important; flex-shrink: 0 !important; }
            .table-header { flex-direction: column !important; align-items: stretch !important; gap: 12px !important; }
            .table-header > div { width: 100% !important; justify-content: space-between !important; }
            .footer-widgets { grid-template-columns: 1fr !important; gap: 16px !important; margin-bottom: 8px !important; }
            .footer-widget { flex-direction: column !important; align-items: flex-start !important; gap: 16px !important; }
            .footer-widget .btn-fw { width: 100% !important; justify-content: center !important; }
            .tx-right { gap: 12px !important; }
            .tx-date { display: none !important; }
            
            .app-footer { flex-direction: column !important; gap: 4px !important; padding-top: 12px !important; margin-top: auto !important; text-align: center; }
            
            /* Show Universal Mobile Bottom Navigation */
            .mobile-bottom-nav { display: flex !important; }
        }

        /* Mobile Bottom Nav Bar Default (Hidden on Desktop) */
        .mobile-bottom-nav {
            display: none;
            position: fixed;
            bottom: 0;
            left: 0;
            right: 0;
            height: 68px;
            background: var(--white, #FFFFFF);
            border-top: 1px solid var(--border, #F1F5F9);
            box-shadow: 0 -4px 20px rgba(0, 0, 0, 0.06);
            z-index: 9999;
            justify-content: space-around;
            align-items: center;
            padding: 0 8px;
        }
        .dark-theme .mobile-bottom-nav {
            background: #111827;
            border-top-color: #1E293B;
            box-shadow: 0 -4px 20px rgba(0, 0, 0, 0.4);
        }
        .mb-nav-item {
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: center;
            text-decoration: none;
            color: var(--text-gray, #64748B);
            font-size: 11px;
            font-weight: 600;
            gap: 2px;
            transition: all 0.2s ease;
            padding: 6px 12px;
            border-radius: 12px;
        }
        .mb-nav-item i { font-size: 22px; }
        .mb-nav-item.active {
            color: var(--primary-purple, #624BFF);
        }

</style>
<link rel="stylesheet" href="../assets/css/scrollbars.css?v=1">
<link rel="stylesheet" href="../assets/css/resident-curves.css?v=1">
<script defer src="../assets/js/resident-curves.js?v=1"></script>
</head>
<body style="display: block;"> <!-- Overriding body:flex from design-system -->

<div class="app-container">
    <!-- Sidebar -->
    <?php include_once __DIR__ . '/shared_sidebar.php'; ?>

    <!-- Main Content -->
    <main class="main-content">
        <?php
        $rcBilled = $balance['paid_paise'] + $balance['gross_paise'];
        $rcPercent = $rcBilled > 0 ? min(100, max(0, round(100 * $balance['paid_paise'] / $rcBilled))) : 0;
        ?>
        <section class="rc-summary" aria-label="Billing summary">
            <div class="rc-hero">
                <div>
                    <b>Amount due</b>
                    <strong><?= money($total_due) ?></strong>
                    <?php if ($balance['net_paise'] > 0): ?>
                    <button type="button" onclick="openPaymentModal('<?= $total_due ?>', 'Total Outstanding Balance', 'total')">Pay now &rarr;</button>
                    <?php endif; ?>
                    <a href="my-bills.php">View bills</a>
                </div>
                <?php if ($rcBilled > 0): ?>
                <div class="rc-ring" style="--progress:<?= $rcPercent ?>%"><b><?= $rcPercent ?>%<small>paid</small></b></div>
                <?php endif; ?>
            </div>
            <div class="rc-next">
                <i class="bx bx-calendar"></i>
                <b><?= $show_banner ? 'Overdue bills' : 'Next due' ?></b>
                <strong><?= $balance['net_paise'] > 0 ? htmlspecialchars(implode(', ', $overdue_list) ?: 'Payment pending') : 'No bills due' ?></strong>
                <a href="payment-history.php">Payment history &rarr;</a>
            </div>
        </section>
        <?php if ($user['billing_mode_source'] === 'self registration' && empty($user['rent_billing_mode'])): ?>
            <div role="status" style="margin:12px 0 20px;padding:16px;border-radius:14px;background:#eeeaff;color:#36258c;font-weight:600;">
                Your account is connected. Your landlord will confirm your flat and set your rent, maintenance, deposit and meter details before billing begins.
            </div>
        <?php endif; ?>
        <!-- 1. EXCLUSIVE MOBILE VIEW CODE (Isolated in views/mobile/dashboard_mobile.php) -->
        <div class="mobile-view-wrapper">
            <?php include __DIR__ . '/views/mobile/dashboard_mobile.php'; ?>
        </div>

        <!-- 2. EXCLUSIVE DESKTOP VIEW CODE (Isolated in views/desktop/dashboard_desktop.php) -->
        <div class="desktop-view-wrapper">
            <?php include __DIR__ . '/views/desktop/dashboard_desktop.php'; ?>
        </div>
</main>
</div>

    <!-- Intro.js for the guide -->
    <link rel="stylesheet" href="https://unpkg.com/intro.js/minified/introjs.min.css">
    <script src="https://unpkg.com/intro.js/minified/intro.min.js"></script>
    <style>
        .introjs-tooltip { 
            border-radius: 20px; 
            padding: 24px; 
            box-shadow: 0 20px 40px rgba(0,0,0,0.15); 
            border: 1px solid rgba(255,255,255,0.6);
            background: rgba(255, 255, 255, 0.85);
            backdrop-filter: blur(16px);
            -webkit-backdrop-filter: blur(16px);
            color: #1E293B;
            font-family: 'Inter', system-ui, sans-serif;
            animation: introjs-pulse 0.4s cubic-bezier(0.16, 1, 0.3, 1) forwards;
        }
        @keyframes introjs-pulse {
            0% { transform: scale(0.9) translateY(10px); opacity: 0; }
            100% { transform: scale(1) translateY(0); opacity: 1; }
        }
        .dark-theme .introjs-tooltip {
            background: rgba(30, 41, 59, 0.85);
            color: #F8FAFC;
            border-color: rgba(255,255,255,0.1);
        }
        .introjs-tooltiptext { color: inherit; font-size: 13px; line-height: 1.6; opacity: 0.9; }
        .introjs-tooltip-header { padding-bottom: 12px; }
        .introjs-tooltip-title { color: #624BFF; font-weight: 800; font-size: 18px; letter-spacing: -0.5px; }
        .dark-theme .introjs-tooltip-title { color: #A5B4FC; }
        
        .introjs-button { border-radius: 12px; text-shadow: none; box-shadow: none; font-weight: 600; padding: 10px 20px; transition: all 0.2s ease; cursor: pointer; font-size: 13px; }
        .introjs-nextbutton { background: linear-gradient(135deg, #624BFF, #5039E6); color: white; border: none; box-shadow: 0 4px 12px rgba(98, 75, 255, 0.25); }
        .introjs-nextbutton:hover { background: linear-gradient(135deg, #5039E6, #412bd4); box-shadow: 0 6px 16px rgba(98, 75, 255, 0.35); transform: translateY(-1px); color: white; }
        .introjs-prevbutton { background: transparent; color: #64748B; border: 1px solid #E2E8F0; }
        .introjs-prevbutton:hover { background: #F8FAFC; color: #1E293B; }
        .introjs-skipbutton { color: #94A3B8; font-weight: 500; }
        .dark-theme .introjs-button { border: none; }
        .dark-theme .introjs-prevbutton { background: rgba(255,255,255,0.05); color: #CBD5E1; border: 1px solid rgba(255,255,255,0.1); }
        .dark-theme .introjs-prevbutton:hover { background: rgba(255,255,255,0.1); color: #FFF; }
        .dark-theme .introjs-nextbutton { background: linear-gradient(135deg, #624BFF, #412bd4); color: white; }
        
        .introjs-bullets ul li a { background: #CBD5E1; border-radius: 6px; width: 8px; height: 8px; transition: all 0.3s cubic-bezier(0.16, 1, 0.3, 1); }
        .introjs-bullets ul li a.active { background: #624BFF; width: 24px; }
        .dark-theme .introjs-bullets ul li a { background: #475569; }
        .dark-theme .introjs-bullets ul li a.active { background: #818CF8; }
        
        .introjs-helperLayer { background: rgba(255, 255, 255, 0.05); backdrop-filter: blur(2px); -webkit-backdrop-filter: blur(2px); border: 2px solid #624BFF; border-radius: 20px; box-shadow: 0 0 0 9999px rgba(15, 23, 42, 0.4); }
        .dark-theme .introjs-helperLayer { background: rgba(0, 0, 0, 0.1); border-color: #818CF8; box-shadow: 0 0 0 9999px rgba(0, 0, 0, 0.7); }
                    .user-profile-pill { display: flex; align-items: center; gap: 12px; cursor: pointer; padding-left: 12px; border-left: 1px solid var(--border); white-space: nowrap; }
        .user-avatar { width: 40px; height: 40px; background: var(--primary-purple); color: white; border-radius: 50%; display: flex; align-items: center; justify-content: center; font-weight: 700; font-size: 16px; box-shadow: 0 4px 10px rgba(98,75,255,0.2); }
        .user-info h4 { font-size: 13px; font-weight: 700; margin: 0; color: var(--text-dark); }
        .user-info p { font-size: 12px; color: var(--text-gray); margin: 0; }
    
    /* Standardized Notification Dropdown CSS */
    .notification-wrapper { position: relative; }
    #notifDropdown { 
        position: absolute; 
        top: 110%; 
        right: 0; 
        width: 340px; 
        background: white; 
        border-radius: 16px; 
        box-shadow: 0 10px 40px rgba(0,0,0,0.15); 
        border: 1px solid var(--border); 
        z-index: 99999; 
        overflow: hidden; 
        text-align: left;
    }


        /* EXCLUSIVE MOBILE VIEW MODE CSS - ZERO IMPACT ON DESKTOP */
        .mobile-only-header,
        .mobile-only-dashboard {
            display: none !important;
        }

        @media screen and (max-width: 768px) {
            /* Hide desktop dashboard sections on mobile */
            .top-header,
            .reminder-banner,
            .kpi-grid,
            .dashboard-2col {
                display: none !important;
            }

            /* Show mobile header and dashboard */
            .mobile-only-header {
                display: flex !important;
                justify-content: space-between;
                align-items: center;
                padding: 4px 4px 18px 4px;
                background: transparent;
            }
            .m-header-left {
                font-size: 28px;
                color: var(--text-dark);
                cursor: pointer;
            }
            .m-header-brand {
                display: flex;
                align-items: center;
                gap: 2px;
                font-weight: 800;
                font-size: 18px;
                color: var(--text-dark);
            }
            .m-header-brand img {
                width: 28px;
                height: 28px;
                border-radius: 6px;
            }
            .m-bell-icon {
                position: relative;
                width: 40px;
                height: 40px;
                border-radius: 50%;
                background: var(--white);
                border: 1px solid var(--border);
                display: flex;
                align-items: center;
                justify-content: center;
                font-size: 20px;
                color: var(--text-dark);
                cursor: pointer;
            }
            .m-notif-badge {
                position: absolute;
                top: -2px;
                right: -2px;
                background: #FF4B6B;
                color: white;
                font-size: 10px;
                font-weight: 800;
                width: 18px;
                height: 18px;
                border-radius: 50%;
                display: flex;
                align-items: center;
                justify-content: center;
                border: 2px solid white;
            }

            .mobile-only-dashboard {
                display: block !important;
            }

            /* Greeting Banner */
            .m-greeting-banner {
                position: relative;
                background: linear-gradient(135deg, #F8FAFC 0%, #EEF2FF 100%);
                border-radius: 20px;
                padding: 20px;
                display: flex;
                justify-content: space-between;
                align-items: center;
                overflow: hidden;
                margin-bottom: 20px;
                border: 1px solid rgba(98, 75, 255, 0.08);
            }
            .dark-theme .m-greeting-banner {
                background: linear-gradient(135deg, #1E293B 0%, #111827 100%);
                border-color: rgba(255, 255, 255, 0.05);
            }
            .m-greeting-text h2 {
                font-size: 20px;
                font-weight: 800;
                color: var(--text-dark);
                margin: 0 0 6px 0;
            }
            .m-greeting-text p {
                font-size: 12px;
                color: var(--text-gray);
                margin: 0 0 10px 0;
            }
            .m-room-pill {
                display: inline-block;
                background: #ECE9FF;
                color: #624BFF;
                font-size: 11px;
                font-weight: 700;
                padding: 4px 12px;
                border-radius: 20px;
            }
            .dark-theme .m-room-pill {
                background: rgba(98, 75, 255, 0.2);
                color: #A594FF;
            }
            .m-greeting-text {
                position: relative;
                z-index: 2;
                max-width: 58%;
            }
            .m-greeting-img {
                position: absolute;
                right: -6px;
                bottom: -5px;
                width: 180px;
                height: 115%;
                display: flex;
                align-items: flex-end;
                justify-content: flex-end;
                pointer-events: none;
                z-index: 1;
            }
            .m-greeting-img img {
                width: 100%;
                max-height: 150px;
                object-fit: contain;
                object-position: bottom right;
                filter: drop-shadow(0 8px 16px rgba(0,0,0,0.25));
            }

            /* Reminder Card */
            .m-reminder-card {
                background: linear-gradient(135deg, #FF6B6B 0%, #FF3D77 50%, #FF5E3A 100%);
                border-radius: 20px;
                padding: 20px;
                color: white;
                box-shadow: 0 10px 25px rgba(255, 61, 119, 0.3);
                margin-bottom: 24px;
                position: relative;
                overflow: hidden;
            }
            .m-reminder-left {
                float: left;
                margin-right: 14px;
            }
            .m-remind-icon {
                width: 44px;
                height: 44px;
                border-radius: 50%;
                background: white;
                color: #FF3D77;
                display: flex;
                align-items: center;
                justify-content: center;
                font-size: 24px;
                box-shadow: 0 4px 10px rgba(0, 0, 0, 0.1);
            }
            .m-reminder-body h4 {
                margin: 0 0 6px 0;
                font-size: 16px;
                font-weight: 800;
            }
            .m-reminder-body p {
                margin: 0 0 16px 0;
                font-size: 12px;
                line-height: 1.5;
                opacity: 0.95;
            }
            .m-reminder-action {
                text-align: right;
                clear: both;
            }
            .m-pay-btn {
                background: white;
                color: #FF3D77;
                border: none;
                padding: 8px 18px;
                border-radius: 20px;
                font-size: 12px;
                font-weight: 800;
                display: inline-flex;
                align-items: center;
                gap: 6px;
                box-shadow: 0 4px 12px rgba(0, 0, 0, 0.15);
                cursor: pointer;
            }

            /* Section Headers */
            .m-section-header {
                display: flex;
                justify-content: space-between;
                align-items: center;
                margin-bottom: 14px;
            }
            .m-section-header h3 {
                font-size: 16px;
                font-weight: 800;
                color: var(--text-dark);
                margin: 0;
            }
            .m-section-header a {
                font-size: 12px;
                font-weight: 700;
                color: var(--primary-purple);
                text-decoration: none;
            }

            /* Overview Cards */
            .m-overview-list {
                display: flex;
                flex-direction: column;
                gap: 14px;
            }
            .m-overview-card {
                background: var(--white);
                border: 1px solid var(--border);
                border-radius: 20px;
                padding: 16px 18px;
                box-shadow: 0 4px 15px rgba(0, 0, 0, 0.02);
            }
            .m-oc-top {
                display: flex;
                align-items: flex-start;
                justify-content: space-between;
                margin-bottom: 16px;
            }
            .m-oc-icon {
                width: 44px;
                height: 44px;
                border-radius: 12px;
                display: flex;
                align-items: center;
                justify-content: center;
                font-size: 22px;
                margin-right: 12px;
            }
            .m-oc-icon.red { background: rgba(255, 75, 107, 0.1); color: #FF4B6B; }
            .m-oc-icon.yellow { background: rgba(245, 158, 11, 0.1); color: #F59E0B; }
            .m-oc-icon.purple { background: rgba(98, 75, 255, 0.1); color: #624BFF; }
            
            .m-oc-title {
                flex: 1;
            }
            .m-oc-title span {
                font-size: 12px;
                color: var(--text-gray);
                font-weight: 600;
                display: block;
                margin-bottom: 2px;
            }
            .m-oc-title h4 {
                font-size: 20px;
                font-weight: 800;
                color: var(--text-dark);
                margin: 0;
            }
            .m-oc-badge {
                font-size: 10px;
                font-weight: 700;
                padding: 4px 10px;
                border-radius: 20px;
                display: flex;
                align-items: center;
                gap: 2px;
            }
            .m-oc-badge.red { background: rgba(255, 75, 107, 0.1); color: #FF4B6B; border: 1px solid rgba(255, 75, 107, 0.2); }
            
            .m-oc-bottom {
                display: flex;
                justify-content: space-between;
                align-items: center;
                padding-top: 12px;
                border-top: 1px dashed var(--border);
            }
            .m-oc-date {
                font-size: 11px;
                color: var(--text-gray);
                font-weight: 600;
                display: flex;
                align-items: center;
                gap: 6px;
            }

            /* Quick Actions Grid */
            .m-quick-actions-grid {
                display: grid;
                grid-template-columns: repeat(3, 1fr);
                gap: 12px;
                margin-bottom: 20px;
            }
            .m-qa-card {
                background: var(--white);
                border: 1px solid var(--border);
                border-radius: 16px;
                padding: 16px 10px;
                text-align: center;
                text-decoration: none;
                color: var(--text-dark);
                display: flex;
                flex-direction: column;
                align-items: center;
                transition: transform 0.2s;
                cursor: pointer;
            }
            .m-qa-icon {
                width: 44px;
                height: 44px;
                border-radius: 14px;
                display: flex;
                align-items: center;
                justify-content: center;
                font-size: 22px;
                margin-bottom: 10px;
            }
            .m-qa-icon.purple { background: #624BFF; color: white; box-shadow: 0 4px 12px rgba(98, 75, 255, 0.3); }
            .m-qa-icon.green { background: #10B981; color: white; box-shadow: 0 4px 12px rgba(16, 185, 129, 0.3); }
            .m-qa-icon.blue { background: #3B82F6; color: white; box-shadow: 0 4px 12px rgba(59, 130, 246, 0.3); }
            .m-qa-icon.orange { background: #F97316; color: white; box-shadow: 0 4px 12px rgba(249, 115, 22, 0.3); }
            .m-qa-icon.pink { background: #EC4899; color: white; box-shadow: 0 4px 12px rgba(236, 72, 153, 0.3); }
            .m-qa-icon.teal { background: #14B8A6; color: white; box-shadow: 0 4px 12px rgba(20, 184, 166, 0.3); }
            
            .m-qa-card h4 {
                font-size: 12px;
                font-weight: 700;
                margin: 0 0 4px 0;
                color: var(--text-dark);
            }
            .m-qa-card p {
                font-size: 10px;
                color: var(--text-gray);
                margin: 0;
                line-height: 1.2;
            }
        }


        .mb-nav-center {
            width: 52px;
            height: 52px;
            border-radius: 50%;
            background: #624BFF;
            color: white;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 28px;
            box-shadow: 0 6px 16px rgba(98, 75, 255, 0.4);
            cursor: pointer;
            margin-top: -24px;
            border: 4px solid var(--white, #FFFFFF);
            transition: transform 0.2s;
        }
        .dark-theme .mb-nav-center {
            border-color: #111827;
        }


</style>

    <?php $dashboardPaymentModal = true; include 'payment_modal.php'; ?>


</main>

    <script>
        // Close notification dropdown when clicking outside
        document.addEventListener('click', function(event) {
            const dropdown = document.getElementById('notifDropdown');
            const bell = document.querySelector('.bell-icon');
            if (dropdown && dropdown.style.display === 'block') {
                if (!dropdown.contains(event.target) && !bell.contains(event.target)) {
                    dropdown.style.display = 'none';
                }
            }
        });

        // Notification Dismissal & Swipe Logic
        function setCookie(name, value, days) {
            let expires = "";
            if (days) {
                let date = new Date();
                date.setTime(date.getTime() + (days * 24 * 60 * 60 * 1000));
                expires = "; expires=" + date.toUTCString();
            }
            document.cookie = name + "=" + (value || "")  + expires + "; path=/";
        }

        function getCookie(name) {
            let nameEQ = name + "=";
            let ca = document.cookie.split(';');
            for(let i=0;i < ca.length;i++) {
                let c = ca[i];
                while (c.charAt(0)==' ') c = c.substring(1,c.length);
                if (c.indexOf(nameEQ) == 0) return c.substring(nameEQ.length,c.length);
            }
            return null;
        }

        function dismissNotification(id, el) {
            const rejected = /^rej_([0-9]+)$/.exec(id);
            if (rejected) {
                const body = new URLSearchParams({
                    dismiss_rejection: '1',
                    dismiss_id: rejected[1],
                    csrf: <?= json_encode(getCsrfToken()) ?>
                });
                fetch(window.location.pathname, { method: 'POST', body }).catch(() => {});
            }

            let item = el.closest('.notif-item');
            if (item) {
                item.style.height = item.offsetHeight + 'px';
                item.style.transition = 'all 0.3s';
                item.style.transform = 'translateX(-100%)';
                
                setTimeout(() => {
                    item.style.height = '0px';
                    item.style.padding = '0px';
                    item.style.border = 'none';
                    setTimeout(() => item.remove(), 300);
                }, 300);
            }
            
            // Save to cookie
            let currentStr = getCookie('dismissed_notifs');
            let currentIds = currentStr ? currentStr.split(',') : [];
            if (!currentIds.includes(id)) {
                currentIds.push(id);
                setCookie('dismissed_notifs', currentIds.join(','), 30);
            }
            
            // Update badge
            let badge = document.querySelector('.bell-icon span');
            if (badge) {
                let count = parseInt(badge.innerText) - 1;
                if (count <= 0) {
                    badge.remove();
                    // show empty state if all removed
                    let container = document.querySelector('#notifDropdown > div:nth-child(2)');
                    if (container && document.querySelectorAll('.notif-item').length <= 1) {
                        setTimeout(() => {
                            container.innerHTML = `<div style="padding: 30px; text-align: center; color: var(--text-gray);">
                                <i class='bx bx-bell-off' style="font-size: 40px; opacity: 0.5; margin-bottom: 10px;"></i>
                                <p style="margin: 0; font-size: 13px;">You're all caught up!</p>
                            </div>`;
                        }, 600);
                    }
                } else {
                    badge.innerText = count;
                }
            }
            
            let countLabel = document.querySelector('#notifDropdown span[style*="background: rgba(239, 68, 68, 0.1)"]');
            if (countLabel) {
                let count = parseInt(countLabel.innerText) - 1;
                if (count <= 0) countLabel.remove();
                else countLabel.innerText = count + ' New';
            }
            
            // Hide Help & Support red dot if all announcements are dismissed
            if (id.startsWith('ann_')) {
                let remainingAnns = Array.from(document.querySelectorAll('.notif-item')).filter(el => el.getAttribute('data-id') && el.getAttribute('data-id').startsWith('ann_'));
                if (remainingAnns.length <= 1) {
                    let redDot = document.getElementById('helpSupportRedDot');
                    if (redDot) redDot.style.display = 'none';
                }
            }
        }

        // Swipe to delete logic
        document.querySelectorAll('.notif-item').forEach(item => {
            let startX = 0;
            let currentX = 0;
            let content = item.querySelector('.notif-content');
            
            item.addEventListener('touchstart', e => {
                startX = e.touches[0].clientX;
                content.style.transition = 'none';
            }, {passive: true});
            
            item.addEventListener('touchmove', e => {
                currentX = e.touches[0].clientX;
                let diff = currentX - startX;
                if (diff < 0) { // Only allow swiping left
                    content.style.transform = `translateX(${diff}px)`;
                }
            }, {passive: true});
            
            item.addEventListener('touchend', e => {
                let diff = currentX - startX;
                content.style.transition = 'transform 0.2s ease-out';
                if (diff < -80) { // threshold
                    content.style.transform = `translateX(-100%)`;
                    setTimeout(() => {
                        dismissNotification(item.getAttribute('data-id'), item);
                    }, 200);
                } else {
                    content.style.transform = `translateX(0)`;
                }
            });
        });
    </script>
    <script src="../assets/js/renter.js?v=<?php echo time(); ?>"></script>

<script>
        // Close dropdown when clicking outside
        document.addEventListener('click', function(e) {
            let profileDropdown = document.getElementById('profileDropdown');
            if (profileDropdown && profileDropdown.style.display === 'block') {
                profileDropdown.style.display = 'none';
            }
        });
</script>

<!-- Universal Mobile Bottom Navigation Bar (Visible only on mobile <= 768px) -->
<!-- Universal Mobile Bottom Navigation Bar (Visible only on mobile <= 768px) -->
<!-- Universal Mobile Bottom Navigation Bar (Visible only on mobile <= 768px) -->
<?php include_once __DIR__ . '/views/mobile/mobile_bottom_nav.php'; ?>

</body>
</html>
