<?php
// admin/upload-agreement.php
require_once "../db.php";
session_start();

if (!isset($_SESSION['admin'])) {
    header("Location: login.php");
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrfToken($_POST['csrf'] ?? '')) { die('Security validation failed.'); }
    $user_id = (int)$_POST['user_id'];
    $expiry_date = !empty($_POST['expiry_date']) ? $_POST['expiry_date'] : null;

    if (isset($_FILES['agreement_file']) && $_FILES['agreement_file']['error'] === UPLOAD_ERR_OK) {
        try {
            $full_path_for_db = SecureDocumentAccess::upload($conn,$user_id,'agreements',$_FILES['agreement_file'],true,200);
            $stmt = mysqli_prepare($conn, "UPDATE users SET agreement_document = ?, agreement_upload_date = NOW(), agreement_expiry_date = ? WHERE id = ?");
            mysqli_stmt_bind_param($stmt, "ssi", $full_path_for_db, $expiry_date, $user_id);
            if (!mysqli_stmt_execute($stmt) || !mysqli_stmt_affected_rows($stmt)) throw new RuntimeException('Document update failed.');
            mysqli_stmt_close($stmt);
            
            header("Location: view-renter.php?id=" . $user_id . "&success=agreement_uploaded");
            exit;
        } catch (Throwable $e) {
            http_response_code($e instanceof InvalidArgumentException ? 400 : 503);
            exit('Unable to store document.');
        }
    } else {
        die("Upload error code: " . ($_FILES['agreement_file']['error'] ?? 'No file'));
    }
}
header("Location: manage-renters.php");
exit;
?>
