<?php
// admin/all-pending-dues.php
require_once "../db.php";
session_start();

if (!isset($_SESSION['admin'])) {
    header("Location: login.php");
    exit;
}

$success_msg = "";
$error_msg = "";

if (isset($_GET['action'])) {
    header('Allow: POST');
    http_response_code(405);
    exit('Use the reminder form.');
}

// Fetch all Due and Partial Bills
require_once __DIR__ . '/../backend/includes/accounting_reports.php';
$open_map=[];
foreach(accounting_open_items($conn) as $item) $open_map[$item['type'].':'.$item['id']]=$item['due_paise'];
$dues = [];
$res1 = mysqli_query($conn, "SELECT r.*, u.name, u.room_no, 'Rent' as type, 
    (SELECT IFNULL(SUM(paid_amount - IF(adjustment_type = 'extra', adjustment_amount, 0)), 0) FROM payments WHERE bill_type='rent' AND bill_id=r.id) as already_paid 
    FROM rent r JOIN users u ON r.user_id = u.id 
    WHERE u.status = 'active'");
while($row = mysqli_fetch_assoc($res1)) {
    $row_due = $open_map['rent:'.$row['id']] ?? 0;
    if ($row_due > 0) {
        $row['remaining_due'] = accounting_decimal($row_due);
        $rem = mysqli_query($conn, "SELECT sent_at FROM payment_reminders WHERE bill_id = {$row['id']} AND bill_type='Rent' ORDER BY sent_at DESC LIMIT 1");
        $row['last_reminder'] = mysqli_fetch_assoc($rem)['sent_at'] ?? 'Never';
        $dues[] = $row;
    }
}

$res2 = mysqli_query($conn, "SELECT e.*, u.name, u.room_no, 'Electricity' as type, 
    (SELECT IFNULL(SUM(paid_amount - IF(adjustment_type = 'extra', adjustment_amount, 0)), 0) FROM payments WHERE bill_type IN ('electricity', 'elec_rent') AND bill_id=e.id) as already_paid 
    FROM electricity e JOIN users u ON e.user_id = u.id 
    WHERE u.status = 'active'");
while($row = mysqli_fetch_assoc($res2)) {
    $row_due = $open_map['electricity:'.$row['id']] ?? 0;
    if ($row_due > 0) {
        $row['remaining_due'] = accounting_decimal($row_due);
        $rem = mysqli_query($conn, "SELECT sent_at FROM payment_reminders WHERE bill_id = {$row['id']} AND bill_type='Electricity' ORDER BY sent_at DESC LIMIT 1");
        $row['last_reminder'] = mysqli_fetch_assoc($rem)['sent_at'] ?? 'Never';
        $dues[] = $row;
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>All Pending Dues | MalikSync</title>
    <link rel="icon" type="image/png" href="../assets/img/favicon.png?v=maliksync">
    <link href="https://unpkg.com/boxicons@2.1.4/css/boxicons.min.css" rel="stylesheet">
    <link rel="stylesheet" href="../assets/css/admin-design-system.css?v=<?php echo time(); ?>">
    <style>
        .reminder-card {
            background: var(--white); 
            border-radius: 16px; 
            padding: 24px; 
            box-shadow: 0 4px 10px rgba(0,0,0,0.02); 
            border: 1px solid var(--border);
            transition: all 0.25s cubic-bezier(0.4, 0, 0.2, 1);
        }
        .reminder-card:hover {
            box-shadow: 0 12px 30px rgba(0,0,0,0.06);
            transform: translateY(-2px);
            border-color: var(--border);
        }
        .reminder-card.disabled { 
            background: var(--bg-main); 
            opacity: 0.8; 
            border-style: dashed;
        }
        .action-row {
            display: flex;
            align-items: center;
            justify-content: space-between;
            margin-top: 20px;
            padding-top: 20px;
            border-top: 1px solid #F1F5F9;
        }
        .dues-grid {
            display: grid;
            grid-template-columns: repeat(auto-fill, minmax(360px, 1fr));
            gap: 24px;
        }
    </style>
<link rel="stylesheet" href="../assets/css/scrollbars.css?v=1">
</head>
<body>

<?php include "sidebar.php"; ?>

<main class="main">
    <?php include 'header.php'; ?>

    <div class="welcome animate-up" style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 16px; margin-bottom: 24px;">
        <div style="display: flex; align-items: center; gap: 16px;">
            <a href="manage-reminders.php" style="width: 48px; height: 48px; border-radius: 12px; background: var(--white); border: 1px solid var(--border); color: var(--text-dark); display: flex; align-items: center; justify-content: center; font-size: 24px; text-decoration: none; transition: all 0.2s;">
                <i class='bx bx-arrow-back'></i>
            </a>
            <div style="width: 48px; height: 48px; border-radius: 12px; background: rgba(98, 75, 255, 0.1); color: var(--primary-purple); display: flex; align-items: center; justify-content: center; font-size: 24px;">
                <i class='bx bx-wallet'></i>
            </div>
            <div>
                <h1 style="margin-bottom: 2px;">All Pending Dues</h1>
                <p style="margin: 0; color: var(--text-gray); font-size: 14px; font-weight: 600;">Full list of residents with unpaid bills</p>
            </div>
        </div>
    </div>

    <?php if($success_msg): ?>
        <div class="animate-up" style="background: #F0FDF4; color: #10B981; padding: 16px; border-radius: 12px; margin-bottom: 24px; border: 1px solid #DCFCE7;">
            <i class='bx bx-check-circle'></i> <?php echo $success_msg; ?>
        </div>
    <?php endif; ?>
    <?php if($error_msg): ?>
        <div class="animate-up" style="background: #FEF2F2; color: #EF4444; padding: 16px; border-radius: 12px; margin-bottom: 24px; border: 1px solid #FEE2E2;">
            <i class='bx bx-error-circle'></i> <?php echo $error_msg; ?>
        </div>
    <?php endif; ?>

    <div class="dues-grid animate-up">
        <?php if(empty($dues)): ?>
            <div style="grid-column: 1 / -1; text-align: center; padding: 60px; background: var(--white); border-radius: 16px; border: 1px solid var(--border);">
                <i class='bx bx-smile' style="font-size: 48px; color: var(--text-gray); opacity: 0.3; margin-bottom: 16px;"></i>
                <h3 style="font-size: 18px; color: var(--text-dark); margin-bottom: 8px;">All Clear!</h3>
                <p style="font-size: 14px; color: var(--text-gray);">No pending dues found across all active residents.</p>
            </div>
        <?php else: foreach($dues as $d): 
            $isDisabled = ($d['reminder_status'] == 'Disabled');
            
            // True calendar days logic based on due_date
            $due_date_str = $d['due_date'] ?? null;
            $isOverdue = false;
            $days = 0;
            if (!empty($due_date_str) && $due_date_str !== '0000-00-00') {
                $diff = (strtotime(date('Y-m-d')) - strtotime($due_date_str)) / 86400;
                $diff = (int)round($diff);
                if ($diff > 0) {
                    $isOverdue = true;
                    $days = $diff;
                } else {
                    $isOverdue = false;
                    $days = abs($diff);
                }
            }
        ?>
            <div class="reminder-card <?php echo $isDisabled ? 'disabled' : ''; ?>" style="margin-bottom: 0;">
                <div style="display: flex; justify-content: space-between; align-items: flex-start; gap: 12px;">
                    <div style="display: flex; align-items: flex-start; gap: 12px; flex: 1; min-width: 0;">
                        <div style="width: 40px; height: 40px; border-radius: 10px; display: flex; align-items: center; justify-content: center; font-size: 20px; flex-shrink: 0; background: <?php echo $d['type'] == 'Rent' ? 'rgba(59,130,246,0.08); color: #3B82F6;' : 'rgba(245,158,11,0.08); color: #F59E0B;'; ?>">
                            <i class='bx <?php echo $d['type'] == 'Rent' ? 'bx-home-alt' : 'bx-bulb'; ?>'></i>
                        </div>
                        <div style="flex: 1; min-width: 0;">
                            <h3 style="font-size: 15px; font-weight: 800; color: var(--text-dark); margin: 0 0 2px 0; display: flex; align-items: center; gap: 6px; white-space: nowrap; overflow: hidden; text-overflow: ellipsis;">
                                <?php echo htmlspecialchars($d['name']); ?>
                                <span style="font-size: 8px; font-weight: 800; padding: 2px 6px; border-radius: 4px; letter-spacing: 0.5px; flex-shrink: 0; <?php echo $d['type'] == 'Rent' ? 'background: #EFF6FF; color: #3B82F6;' : 'background: #FFF7ED; color: #F59E0B;'; ?>">
                                    <?php echo strtoupper($d['type'] == 'Rent' ? 'Rent' : 'Combined Bill'); ?>
                                </span>
                            </h3>
                            <div style="color: var(--text-gray); font-size: 12px; font-weight: 600; margin-bottom: 6px; white-space: nowrap; overflow: hidden; text-overflow: ellipsis;">Room <?php echo htmlspecialchars($d['room_no']); ?> • <?php echo htmlspecialchars($d['month']); ?></div>
                            <?php if ($isOverdue): ?>
                                <span style="font-size: 10px; font-weight: 700; color: #EF4444; background: #FEF2F2; padding: 3px 8px; border-radius: 20px; display: inline-block;">Overdue <?php echo $days; ?> days</span>
                            <?php elseif ($days > 0): ?>
                                <span style="font-size: 10px; font-weight: 700; color: #F59E0B; background: #FFF7ED; padding: 3px 8px; border-radius: 20px; display: inline-block;">Due in <?php echo $days; ?> days</span>
                            <?php else: ?>
                                <span style="font-size: 10px; font-weight: 700; color: #3B82F6; background: #EFF6FF; padding: 3px 8px; border-radius: 20px; display: inline-block;">Due Today</span>
                            <?php endif; ?>
                        </div>
                    </div>
                    
                    <div style="text-align: right; background: <?php echo $isOverdue ? '#FEF2F2' : '#FFF1F2'; ?>; padding: 8px 12px; border-radius: 10px; flex-shrink: 0;">
                        <div style="font-size: 9px; color: <?php echo $isOverdue ? '#EF4444' : '#F43F5E'; ?>; font-weight: 700; margin-bottom: 2px; letter-spacing: 0.5px; opacity: 0.8;">REMAINING DUE</div>
                        <div style="font-size: 16px; font-weight: 800; color: <?php echo $isOverdue ? '#EF4444' : '#F43F5E'; ?>;">₹<?php echo format_inr($d['remaining_due'] ?? ($d['type'] == 'Rent' ? $d['rent_amount'] : $d['total_amount']), 2); ?></div>
                        <?php if (!empty($d['already_paid']) && (float)$d['already_paid'] > 0): ?>
                            <div style="font-size: 9px; color: #10B981; font-weight: 600; margin-top: 2px;">Paid: ₹<?php echo format_inr((float)$d['already_paid'], 2); ?></div>
                        <?php endif; ?>
                    </div>
                </div>

                <div class="action-row">
                    <div style="display: flex; align-items: center; gap: 6px; font-size: 11px; font-weight: 600; color: var(--text-gray); min-width: 0;">
                        <i class='bx bx-time-five' style="font-size: 14px; flex-shrink: 0;"></i>
                        <div style="white-space: nowrap; overflow: hidden; text-overflow: ellipsis;">
                            <?php if ($d['last_reminder'] != 'Never'): ?>
                                Last Reminded: <span style="color: var(--text-dark); font-weight: 700;"><?php echo date('M d, H:i A', strtotime($d['last_reminder'])); ?></span>
                            <?php else: ?>
                                Never Reminded
                            <?php endif; ?>
                        </div>
                    </div>
                    
                    <div style="display: flex; gap: 8px;">
                        <?php if ($isDisabled): ?>
                            <form method="post" action="manage-reminders.php" style="display:inline-flex;">
<input type="hidden" name="action" value="toggle">
<input type="hidden" name="csrf" value="<?= s(getCsrfToken()) ?>">
<input type="hidden" name="id" value="<?= (int)$d['id'] ?>">
<input type="hidden" name="type" value="<?= s($d['type']) ?>">
<input type="hidden" name="status" value="Enabled">
<button type="submit" class="btn-outline" style="padding: 6px 12px; font-size: 11px; border-radius: 8px; color: #10B981; border-color: #10B981; text-decoration: none; display: flex; align-items: center; gap: 4px; font-weight: 600;">
                                <i class='bx bx-play-circle' style="font-size: 16px;"></i> Resume
                            </button>
</form>
                        <?php else: ?>
                            <form method="post" action="manage-reminders.php" style="display:inline-flex;">
<input type="hidden" name="action" value="toggle">
<input type="hidden" name="csrf" value="<?= s(getCsrfToken()) ?>">
<input type="hidden" name="id" value="<?= (int)$d['id'] ?>">
<input type="hidden" name="type" value="<?= s($d['type']) ?>">
<input type="hidden" name="status" value="Disabled">
<button type="submit" class="btn-outline" style="padding: 6px 12px; font-size: 11px; border-radius: 8px; text-decoration: none; display: flex; align-items: center; gap: 4px; font-weight: 600;">
                                <i class='bx bx-pause-circle' style="font-size: 16px;"></i> Pause
                            </button>
</form>
                        <?php endif; ?>
                        
                        <form method="post" action="manage-reminders.php" style="display:inline-flex;">
<input type="hidden" name="action" value="remind">
<input type="hidden" name="csrf" value="<?= s(getCsrfToken()) ?>">
<input type="hidden" name="id" value="<?= (int)$d['id'] ?>">
<input type="hidden" name="type" value="<?= s($d['type']) ?>">
<button type="submit" class="btn-primary" style="padding: 6px 16px; font-size: 11px; border-radius: 8px; text-decoration: none; display: flex; align-items: center; gap: 4px; font-weight: 600; <?php echo $isDisabled ? 'opacity: 0.5; pointer-events: none;' : ''; ?>">
                            <i class='bx bx-send' style="font-size: 14px;"></i> Send Now
                        </button>
</form>
                    </div>
                </div>
            </div>
        <?php endforeach; endif; ?>
    </div>
</main>
<script>
    // Include active states for sidebar
    const currentUrl = 'manage-reminders.php'; // Keep sidebar active on Reminders
    document.querySelectorAll('.sidebar-menu a').forEach(link => {
        if (link.getAttribute('href') === currentUrl) {
            link.classList.add('active');
        }
    });
</script>
</body>
</html>
