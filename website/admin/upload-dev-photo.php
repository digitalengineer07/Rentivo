<?php
ob_start();
require_once "../db.php";
session_start();

function outputJson($data) {
    ob_clean();
    header('Content-Type: application/json');
    echo json_encode($data);
    exit;
}

if (!isset($_SESSION['admin'])) {
    outputJson(['success' => false, 'message' => 'Unauthorized']);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    outputJson(['success' => false, 'message' => 'Invalid request']);
}

if (!verifyCsrfToken($_POST['csrf'] ?? null)) {
    http_response_code(403); outputJson(['success'=>false,'message'=>'Invalid request token.']);
}
if (!isset($_FILES['photo']) || $_FILES['photo']['error'] !== UPLOAD_ERR_OK) {
    outputJson(['success' => false, 'message' => 'No file uploaded or upload error occurred. PHP Error Code: ' . ($_FILES['photo']['error'] ?? 'None')]);
}

$file = $_FILES['photo'];
require_once __DIR__ . '/../backend/includes/workspace_images.php';
try {
    if (!is_uploaded_file($file['tmp_name']) || filesize($file['tmp_name']) > 5*1024*1024) throw new InvalidArgumentException('Invalid image size.');
    workspace_save_image(file_get_contents($file['tmp_name']), 'developer.png');
    outputJson(['success'=>true,'url'=>'../developer-photo.php?v=' . time()]);
} catch (Throwable $e) {
    http_response_code($e instanceof InvalidArgumentException ? 400 : 503);
    outputJson(['success'=>false,'message'=>$e instanceof InvalidArgumentException ? $e->getMessage() : 'Image processing unavailable.']);
}
