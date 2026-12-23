<?php
// renter/fetch_notifications.php
// Shared notification logic across all renter portal pages

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

$notif_user_id = (int)($_SESSION['user_id'] ?? 0);
if ($notif_user_id <= 0) return;

// Ensure $conn is available
if (!isset($conn)) {
    if (file_exists("../db.php")) require_once "../db.php";
    elseif (file_exists("db.php")) require_once "db.php";
}

if (!isset($conn) || !$conn) return;

$unread_notifications = [];
$dismissed_cookie = $_COOKIE['dismissed_notifs'] ?? '';
$dismissed_ids = $dismissed_cookie ? explode(',', $dismissed_cookie) : [];

// 1. Unread Announcements
$ann_q = @$conn->query("SELECT id, title, created_at FROM announcements WHERE created_at >= NOW() - INTERVAL 7 DAY ORDER BY created_at DESC");
if ($ann_q) {
    while($a = mysqli_fetch_assoc($ann_q)) {
        $nid = 'ann_' . $a['id'];
        if (in_array($nid, $dismissed_ids)) continue;
        $unread_notifications[] = [
            'id' => $nid,
            'type' => 'announcement',
            'title' => 'New Announcement',
            'message' => $a['title'],
            'time' => $a['created_at'],
            'icon' => 'bx-speaker',
            'color' => '#3B82F6'
        ];
    }
}

// 2. Rejected Payments
try { @$conn->query("ALTER TABLE payment_notifications ADD COLUMN is_dismissed TINYINT(1) DEFAULT 0"); } catch (Exception $e) {}
$rej_notif_q = @$conn->query("SELECT id, transaction_id, admin_note, amount, created_at FROM payment_notifications WHERE user_id = $notif_user_id AND status = 'Rejected' AND IFNULL(is_dismissed, 0) = 0 ORDER BY id DESC");
if ($rej_notif_q) {
    while($r = mysqli_fetch_assoc($rej_notif_q)) {
        $nid = 'rej_' . $r['id'];
        if (in_array($nid, $dismissed_ids)) continue;
        $unread_notifications[] = [
            'id' => $nid,
            'type' => 'rejection',
            'title' => 'Payment Rejected',
            'message' => '₹' . format_inr($r['amount']) . ' (UTR: ' . $r['transaction_id'] . ') ' . (!empty($r['admin_note']) ? '- ' . $r['admin_note'] : ''),
            'time' => $r['created_at'],
            'icon' => 'bx-x-circle',
            'color' => '#EF4444'
        ];
    }
}

// 3. Use the same open invoices and credit as the resident ledger.
require_once __DIR__.'/../backend/includes/accounting_store.php';
$notif_due_paise = accounting_balances($conn,$notif_user_id)['net_paise'];
if ($notif_due_paise > 0) {
    $notif_total_due = accounting_decimal($notif_due_paise);
    $nid = 'due_' . date('Y_m');
    if (!in_array($nid, $dismissed_ids)) {
        $unread_notifications[] = [
            'id' => $nid,
            'type' => 'due',
            'title' => 'Payment Due',
            'message' => 'You have an outstanding balance of ₹' . format_inr($notif_total_due),
            'time' => date('Y-m-d H:i:s'),
            'icon' => 'bx-wallet',
            'color' => '#F59E0B'
        ];
    }
}

// 4. App Notifications
$app_n_q = @$conn->query("SELECT id, title, message, type, created_at FROM app_notifications WHERE user_id = $notif_user_id ORDER BY created_at DESC LIMIT 20");
if ($app_n_q) {
    while($n = mysqli_fetch_assoc($app_n_q)) {
        $nid = 'app_' . $n['id'];
        if (in_array($nid, $dismissed_ids)) continue;
        
        $icon = 'bx-bell';
        $color = '#6366f1';
        if ($n['type'] == 'bill') { $icon = 'bx-receipt'; $color = '#EC4899'; }
        elseif ($n['type'] == 'payment_verified') { $icon = 'bx-check-circle'; $color = '#10B981'; }

        $unread_notifications[] = [
            'id' => $nid,
            'type' => $n['type'],
            'title' => $n['title'],
            'message' => $n['message'],
            'time' => $n['created_at'],
            'icon' => $icon,
            'color' => $color
        ];
    }
}

// Sort by time descending
usort($unread_notifications, function($a, $b) {
    return strtotime($b['time']) - strtotime($a['time']);
});

$unread_count = count($unread_notifications);
?>
