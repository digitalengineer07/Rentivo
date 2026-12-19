<?php
// admin/reset-password.php
require_once "../db.php";
session_start();

if (!isset($_SESSION['admin'])) {
    header("Content-Type: application/json");
    echo json_encode(['success' => false, 'message' => 'Unauthorized']);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrfToken($_POST['csrf'] ?? '')) {
        echo json_encode(['success' => false, 'message' => 'Security validation failed']);
        exit;
    }
    
    $id = (int)($_POST['id'] ?? 0);
    $new_pass = $_POST['new_password'] ?? '';

    if ($id <= 0 || empty($new_pass)) {
        echo json_encode(['success' => false, 'message' => 'Invalid data']);
        exit;
    }

    try {
        $hashed = auth_new_password($new_pass);
        accounting_atomic($conn, function () use ($conn, $hashed, $id) {
            $stmt = mysqli_prepare($conn, "UPDATE users SET password=?,must_change_password=1 WHERE id=? AND status='active'");
            if (!$stmt) throw new RuntimeException('Unable to prepare password reset.');
            mysqli_stmt_bind_param($stmt, 'si', $hashed, $id);
            if (!mysqli_stmt_execute($stmt) || mysqli_stmt_affected_rows($stmt) !== 1) {
                throw new InvalidArgumentException('Choose an active resident.');
            }
            accounting_query($conn, "UPDATE resident_enrollment SET invite_hash=NULL,claimed_at=NOW() WHERE resident_id=$id AND claimed_at IS NULL");
            auth_revoke_account($conn, 'resident', $id);
            auth_audit($conn, 'PASSWORD_RESET', 'resident', $id);
        });
        echo json_encode(['success'=>true,'message'=>'Password reset successfully.']);
    } catch (InvalidArgumentException $error) {
        echo json_encode(['success'=>false,'message'=>$error->getMessage()]);
    } catch (Throwable $error) {
        error_log('Admin password reset failed: ' . $error->getMessage());
        echo json_encode(['success'=>false,'message'=>'Unable to reset password.']);
    }
}
