<?php
require_once __DIR__ . "/../../../db.php";
require_once __DIR__ . '/../../includes/api_auth.php';
$api_identity = api_require_auth($conn, 'resident');

header("Access-Control-Allow-Origin: *");
header("Content-Type: application/json; charset=UTF-8");
header("Access-Control-Allow-Methods: POST, OPTIONS");
header("Access-Control-Allow-Headers: Authorization, Content-Type");

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit();
}

require_once __DIR__ . '/../../includes/upload_validation.php';
$user_id = (int)$api_identity['id'];

// Check if file is uploaded
if (!isset($_FILES['document']) || $_FILES['document']['error'] !== UPLOAD_ERR_OK) {
    http_response_code(400);
    echo json_encode(["status" => "error", "message" => "No file uploaded or upload error occurred."]);
    exit;
}

$file = $_FILES['document'];
$fileTmpName = $file['tmp_name'];
$fileExt = validated_upload_extension($file, true);
if ($fileExt === null) {
    http_response_code(400);
    echo json_encode(["status" => "error", "message" => "Invalid file format. Only JPG, PNG, and PDF are allowed."]);
    exit;
}

try {
    $dbPath = SecureDocumentAccess::upload($conn,$user_id,'aadhaar',$file);
    $stmt=$conn->prepare('UPDATE users SET aadhaar_file=? WHERE id=?');
    $stmt->bind_param('si',$dbPath,$user_id);
    if (!$stmt->execute()) throw new RuntimeException();
    echo json_encode(['status'=>'success','message'=>'Document uploaded successfully.',
        'file_path'=>SecureDocumentAccess::url($conn,$dbPath,$user_id)]);
} catch (Throwable $e) {
    http_response_code($e instanceof InvalidArgumentException ? 400 : 503);
    echo json_encode(['status'=>'error','message'=>'Unable to store document.']);
}
