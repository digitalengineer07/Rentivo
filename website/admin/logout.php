<?php
require_once '../db.php';
if (session_status() !== PHP_SESSION_ACTIVE) session_start();
$id = (int)($_SESSION['admin_id'] ?? 0);
if ($id) {
    try { auth_audit($conn, 'LOGOUT', 'admin', $id); }
    catch (Throwable $error) { error_log('Web logout audit failed: ' . $error->getMessage()); }
}
if (isset($_SESSION['login_log_id'])) {
    require_once "../db.php";
    $log_id = (int)$_SESSION['login_log_id'];
    @mysqli_query($conn, "UPDATE login_logs SET logout_time = NOW() WHERE id = $log_id");
}
$_SESSION = [];
session_destroy();
header("Location: login.php");
exit;
