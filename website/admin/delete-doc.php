<?php
// admin/delete-doc.php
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
    die("Security validation failed. Access denied.");
}

$user_id = isset($_POST['user_id']) ? (int)$_POST['user_id'] : 0;
$type = isset($_POST['type']) ? $_POST['type'] : '';

if ($user_id <= 0 || !in_array($type, ['aadhaar', 'agreement', 'electricity'])) {
    die("Invalid request.");
}

// Removing the owner's pointer immediately revokes outstanding document grants.
$fields = [
    'aadhaar' => 'aadhaar_file=NULL',
    'agreement' => 'agreement_document=NULL, agreement_upload_date=NULL, agreement_expiry_date=NULL',
    'electricity' => 'electricity_document=NULL, electricity_upload_date=NULL',
];
$column = ['aadhaar'=>'aadhaar_file','agreement'=>'agreement_document','electricity'=>'electricity_document'][$type];
$category = ['aadhaar'=>'aadhaar','agreement'=>'agreements','electricity'=>'documents'][$type];
$old = accounting_atomic($conn,function () use ($conn,$column,$fields,$type,$user_id) {
    $row = accounting_query($conn,"SELECT $column FROM users WHERE id=$user_id FOR UPDATE")->fetch_row();
    accounting_query($conn,"UPDATE users SET {$fields[$type]} WHERE id=$user_id");
    return $row[0] ?? '';
});
if ($old !== '') {
    try { SecureDocumentAccess::purgeDetached($conn,$user_id,SecureDocumentAccess::logical($old,$category)); }
    catch (Throwable $error) { error_log('Detached document cleanup requires a retry for resident '.$user_id); }
}
header("Location: view-renter.php?id=" . $user_id . "&success=doc_deleted");
exit;
