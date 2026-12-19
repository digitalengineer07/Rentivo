<?php
// admin/upload-electricity-doc.php - Secure Medium for uploading Electricity Bill Copy
require_once "../db.php";
session_start();

if (!isset($_SESSION['admin'])) {
    header("Location: login.php");
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrfToken($_POST['csrf'] ?? '')) { die('Security validation failed.'); }
    $user_id = (int)$_POST['user_id'];

    if (isset($_FILES['electricity_file']) && $_FILES['electricity_file']['error'] === UPLOAD_ERR_OK) {
        try {
            $full_path_for_db = SecureDocumentAccess::upload($conn,$user_id,'documents',$_FILES['electricity_file'],true,200);
            $stmt = mysqli_prepare($conn, "UPDATE users SET electricity_document = ?, electricity_upload_date = NOW() WHERE id = ?");
            mysqli_stmt_bind_param($stmt, "si", $full_path_for_db, $user_id);
            if (!mysqli_stmt_execute($stmt) || !mysqli_stmt_affected_rows($stmt)) throw new RuntimeException('Document update failed.');
            mysqli_stmt_close($stmt);
            
            header("Location: view-renter.php?id=" . $user_id . "&success=electricity_uploaded");
            exit;
        } catch (Throwable $e) {
            http_response_code($e instanceof InvalidArgumentException ? 400 : 503);
            exit('Unable to store document.');
        }
    } else {
        die("Upload error code: " . ($_FILES['electricity_file']['error'] ?? 'No file provided'));
    }
}
header("Location: manage-renters.php");
exit;
?>
