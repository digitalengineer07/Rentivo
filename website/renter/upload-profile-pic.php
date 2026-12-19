<?php
// renter/upload-profile-pic.php
require_once "../db.php";
session_start();

header('Content-Type: application/json');

if (!isset($_SESSION['user_id'])) {
    echo json_encode(['status' => 'error', 'message' => 'Not authenticated']);
    exit;
}

$user_id = (int) $_SESSION['user_id'];

if (!verifyCsrfToken($_POST['csrf'] ?? null)) {
    http_response_code(403);
    echo json_encode(['status' => 'error', 'message' => 'Invalid request']);
    exit;
}

if (!isset($_FILES['profile_pic']) || $_FILES['profile_pic']['error'] !== UPLOAD_ERR_OK) {
    echo json_encode(['status' => 'error', 'message' => 'No file uploaded']);
    exit;
}

$file = $_FILES['profile_pic'];

try {
    $path=SecureDocumentAccess::upload($conn,$user_id,'profiles',$file,false);
    $stmt=$conn->prepare('UPDATE users SET profile_pic=? WHERE id=?');
    $stmt->bind_param('si',$path,$user_id);
    if (!$stmt->execute()) throw new RuntimeException();
    echo json_encode(['status'=>'success','message'=>'Profile picture updated successfully',
        'profile_pic'=>SecureDocumentAccess::url($conn,$path,$user_id)]);
} catch (Throwable $e) {
    http_response_code($e instanceof InvalidArgumentException ? 400 : 503);
    echo json_encode(['status'=>'error','message'=>'Unable to save profile picture.']);
}
