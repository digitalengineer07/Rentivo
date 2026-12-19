<?php
// admin/auto-reminders.php
require_once "../db.php";
require_once "utils_mailer.php";
require_once __DIR__ . '/../backend/includes/accounting_store.php';
$cli = PHP_SAPI === 'cli';
if (!$cli) session_start();
$provided = $cli ? getenv('RMS_CRON_REQUEST_KEY') : ($_SERVER['HTTP_X_RMS_CRON_KEY'] ?? '');
$is_cron = CRON_KEY !== '' && is_string($provided) && hash_equals(CRON_KEY, $provided);
$isAdmin = isset($_SESSION['admin'], $_SESSION['admin_id']);
if (!$cli && $_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    exit;
}
if (CRON_KEY === '' || (!$is_cron && (!$isAdmin || !verifyCsrfToken($_POST['csrf'] ?? null)))) {
    http_response_code(403);
    exit;
}
$is_force = isset($_POST['force']);
$error_msg = "";
$sent_count = 0;
$process_done = false;

// 1. Process Rent Reminders
$rent_q = mysqli_query($conn, "SELECT r.*, u.name, u.email FROM rent r JOIN users u ON r.user_id = u.id WHERE r.status IN ('Due', 'Partial') AND r.reminder_status = 'Enabled' AND r.due_date < CURDATE()");
while ($r = mysqli_fetch_assoc($rent_q)) {
    $balance = accounting_invoice_due($conn, (int)$r['user_id'], 'rent', (int)$r['id'], $r['rent_amount']);
    if ($balance === 0) continue;
    $rem_due = accounting_decimal($balance);

    $check = mysqli_query($conn, "SELECT id FROM payment_reminders WHERE bill_id = {$r['id']} AND bill_type='Rent' AND sent_at > DATE_SUB(NOW(), INTERVAL 3 DAY)");
    if (mysqli_num_rows($check) == 0 && !empty($r['email'])) {
        $details = ["Rent for " . $r['month']];
        if (send_payment_reminder_email($r['email'], $r['name'], $details, $rem_due)) {
            log_reminder($conn, $r['user_id'], $r['id'], 'Rent', $r['month'], 'Auto', 'Sent');
            
            // Add to user panel notification
            $msg_safe = mysqli_real_escape_string($conn, "Your rent for " . $r['month'] . " (Remaining Due: ₹" . format_inr($rem_due, 2) . ") is overdue. Please pay at your earliest convenience.");
            mysqli_query($conn, "INSERT INTO app_notifications (user_id, title, message, type) VALUES ({$r['user_id']}, 'Payment Overdue', '$msg_safe', 'alert')");

            $sent_count++;
        }
    }
}

// 2. Process Electricity Reminders
$elec_q = mysqli_query($conn, "SELECT e.*, u.name, u.email FROM electricity e JOIN users u ON e.user_id = u.id WHERE e.status IN ('Due', 'Partial') AND e.reminder_status = 'Enabled' AND e.due_date < CURDATE()");
while ($e = mysqli_fetch_assoc($elec_q)) {
    $balance = accounting_invoice_due($conn, (int)$e['user_id'], 'electricity', (int)$e['id'], $e['total_amount']);
    if ($balance === 0) continue;
    $rem_due = accounting_decimal($balance);

    $check = mysqli_query($conn, "SELECT id FROM payment_reminders WHERE bill_id = {$e['id']} AND bill_type='Electricity' AND sent_at > DATE_SUB(NOW(), INTERVAL 3 DAY)");
    if (mysqli_num_rows($check) == 0 && !empty($e['email'])) {
        $details = ["Monthly Rent & Electricity Bill for " . $e['month']];
        $pdf_path = !empty($e['bill_file']) ? $e['bill_file'] : null;
        if (send_payment_reminder_email($e['email'], $e['name'], $details, $rem_due, $pdf_path)) {
            log_reminder($conn, $e['user_id'], $e['id'], 'Electricity', $e['month'], 'Auto', 'Sent');
            
            // Add to user panel notification
            $msg_safe = mysqli_real_escape_string($conn, "Your bill for " . $e['month'] . " (Remaining Due: ₹" . format_inr($rem_due, 2) . ") is overdue. Please pay at your earliest convenience.");
            mysqli_query($conn, "INSERT INTO app_notifications (user_id, title, message, type) VALUES ({$e['user_id']}, 'Payment Overdue', '$msg_safe', 'alert')");

            $sent_count++;
        }
    }
}
$process_done = true;

if ($cli || $is_cron || isset($_POST['api'])) {
    header('Content-Type: application/json');
    echo json_encode(['success' => true, 'count' => $sent_count]);
    exit;
}

$admin_user = htmlspecialchars($_SESSION['admin'], ENT_QUOTES, 'UTF-8');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Auto-Reminders Process | MalikSync</title>
    <link rel="icon" type="image/png" href="../assets/img/favicon.png?v=maliksync">
    <link href="https://unpkg.com/boxicons@2.1.4/css/boxicons.min.css" rel="stylesheet">
    <link rel="stylesheet" href="../assets/css/admin-design-system.css?v=<?php echo time(); ?>">
</head>
<body>

<?php include "sidebar.php"; ?>

<main class="main">
    <header class="header hide-desktop" style="height: 60px;"></header> <!-- Spacer for mobile toggle -->
    <div style="min-height: calc(100vh - 100px); display: flex; align-items: center; justify-content: center; padding: 20px;">
        <div class="panel animate-up" style="max-width: 500px; width: 100%; text-align: center; padding: 40px; margin: 0 auto;">
            <?php if($error_msg): ?>
                <div style="background: rgba(245, 158, 11, 0.1); width: 80px; height: 80px; border-radius: 20px; display: flex; align-items: center; justify-content: center; margin: 0 auto 24px;">
                    <i class='bx bx-time-five' style="font-size: 40px; color: #F59E0B;"></i>
                </div>
                <h2 style="font-size: 24px; font-weight: 800; margin-bottom: 12px;">Not Yet Scheduled</h2>
                <p style="color: var(--text-gray); margin-bottom: 30px; line-height: 1.6;"><?php echo $error_msg; ?></p>
                <div style="display: flex; flex-direction: column; gap: 12px;">
                    <form method="post"><input type="hidden" name="csrf" value="<?= s(getCsrfToken()) ?>"><button name="force" value="1" class="btn-primary" style="justify-content: center; background: #624BFF;">
                        <i class='bx bx-play-circle'></i> Run Anyway (Force)
                    </button></form>
                    <a href="manage-reminders.php" class="btn-outline" style="justify-content: center;">
                        <i class='bx bx-arrow-back'></i> Cancel & Go Back
                    </a>
                </div>
            <?php else: ?>
                <div style="background: rgba(16, 185, 129, 0.1); width: 80px; height: 80px; border-radius: 20px; display: flex; align-items: center; justify-content: center; margin: 0 auto 24px;">
                    <i class='bx bx-check-double' style="font-size: 40px; color: #10B981;"></i>
                </div>
                <h2 style="font-size: 24px; font-weight: 800; margin-bottom: 12px;">Process Complete</h2>
                <p style="color: var(--text-gray); margin-bottom: 30px; line-height: 1.6;">
                    Successfully scanned the database and deployed notifications.
                </p>
                <div style="background: var(--bg-main); padding: 20px; border-radius: 16px; margin-bottom: 30px;">
                    <div style="font-size: 32px; font-weight: 800; color: var(--primary-purple);"><?php echo $sent_count; ?></div>
                    <div style="font-size: 13px; color: var(--text-gray); text-transform: uppercase; letter-spacing: 1px;">Reminders Sent</div>
                </div>
                <a href="manage-reminders.php" class="btn-primary" style="width: 100%; justify-content: center;">
                    <i class='bx bx-arrow-back'></i> Back to Reminders
                </a>
            <?php endif; ?>
        </div>
    </div>
</main>

<script>
    if (localStorage.getItem('theme') === 'dark') {
        document.documentElement.classList.add('dark-theme');
    }
</script>

</body>
</html>
