<?php
// renter/change-password.php
require_once "../db.php";
session_start();

header('Content-Type: application/json');

if (!isset($_SESSION['user_id'])) {
    echo json_encode(['status' => 'error', 'message' => 'Not authenticated']);
    exit;
}

$user_id = (int) $_SESSION['user_id'];

if (!verifyCsrfToken($_POST['csrf'] ?? null)) {
    echo json_encode(['status' => 'error', 'message' => 'Invalid request']);
    exit;
}

$current_password = $_POST['current_password'] ?? '';
$new_password = $_POST['new_password'] ?? '';
$confirm_password = $_POST['confirm_password'] ?? '';

// Validate inputs
if (empty($current_password) || empty($new_password) || empty($confirm_password)) {
    echo json_encode(['status' => 'error', 'message' => 'All fields are required']);
    exit;
}

if ($new_password !== $confirm_password) {
    echo json_encode(['status' => 'error', 'message' => 'New passwords do not match']);
    exit;
}

try {
    auth_change_password($conn, 'resident', $user_id, $current_password, $new_password);
    $_SESSION = [];
    session_destroy();
    echo json_encode(['status'=>'success','message'=>'Password changed. Sign in again.']);
} catch (InvalidArgumentException $error) {
    echo json_encode(['status'=>'error','message'=>$error->getMessage()]);
} catch (Throwable $error) {
    error_log('Web password change failed: ' . $error->getMessage());
    echo json_encode(['status'=>'error','message'=>'Unable to change password.']);
}
