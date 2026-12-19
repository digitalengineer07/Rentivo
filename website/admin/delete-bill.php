<?php
// admin/delete-bill.php
require_once "../db.php";
session_start();

if (!isset($_SESSION['admin'])) {
    header("Location: login.php");
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    http_response_code(405);
    exit;
}

if (!verifyCsrfToken($_POST['csrf'] ?? '')) {
    http_response_code(403);
    die("<script>alert('Security validation failed. Access denied.'); window.history.back();</script>");
}

$type = $_POST['type'] ?? 'electricity';
$id = isset($_POST['id']) ? (int)$_POST['id'] : 0;

if ($id > 0) {
    require_once __DIR__ . '/../backend/includes/accounting_store.php';
    try {
        $table = $type === 'rent' ? 'rent' : 'electricity';
        $owner = accounting_query($conn, "SELECT user_id FROM $table WHERE id=$id")->fetch_row();
        if (!$owner) throw new RuntimeException('Bill not found.');
        $user = (int)$owner[0];
        accounting_atomic($conn, function () use ($conn, $id, $table, $user) {
            accounting_query($conn, "SELECT id FROM users WHERE id=$user FOR UPDATE");
            accounting_require_open_tenancy($conn,$user);
            $invoice = accounting_query($conn, "SELECT id,month FROM $table WHERE id=$id AND user_id=$user FOR UPDATE");
            if (!$invoice->num_rows) throw new RuntimeException('Bill not found.');
            $types = $table === 'rent' ? "'rent'" : "'electricity','elec_rent'";
            billing_require_open_period($conn,$invoice->fetch_assoc()['month']);
            if (mysqli_num_rows(accounting_query($conn, "SELECT id FROM payments WHERE user_id=$user AND bill_id=$id AND bill_type IN ($types) LIMIT 1 FOR UPDATE"))) throw new RuntimeException('Cannot delete an invoice with payment history.');
            if ($table === 'electricity' && mysqli_num_rows(accounting_query($conn, "SELECT id FROM electricity WHERE user_id=$user AND id>$id LIMIT 1 FOR UPDATE"))) throw new RuntimeException('Only the latest unpaid invoice can be removed; later meter readings depend on it.');
            accounting_query($conn, "DELETE FROM $table WHERE id=$id AND user_id=$user");
        });
    } catch (Throwable $failure) {
        http_response_code(409);
        exit(htmlspecialchars($failure->getMessage(), ENT_QUOTES, 'UTF-8'));
    }
}

// Redirect back to the previous page
$referrer = $_SERVER['HTTP_REFERER'] ?? 'dashboard.php';
header("Location: " . $referrer);
exit;
