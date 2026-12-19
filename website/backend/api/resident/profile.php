<?php
require_once __DIR__ . "/../../../db.php";
require_once __DIR__ . '/../../includes/api_auth.php';
$api_identity = api_require_auth($conn, 'resident');

header("Access-Control-Allow-Origin: *");
header("Content-Type: application/json; charset=UTF-8");
header("Access-Control-Allow-Headers: Authorization, Content-Type");

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit();
}

$user_id = (int)$api_identity['id'];
if (isset($_GET['user_id']) && (string)$user_id !== $_GET['user_id']) {
    http_response_code(404);
    echo json_encode(['status'=>'error','message'=>'Profile not found.']);
    exit;
}

try {
    $stmt = mysqli_prepare($conn, "SELECT * FROM users WHERE id = ?");
    mysqli_stmt_bind_param($stmt, "i", $user_id);
    mysqli_stmt_execute($stmt);
    $result = mysqli_stmt_get_result($stmt);
    $user = mysqli_fetch_assoc($result);
    mysqli_stmt_close($stmt);

    if (!$user) {
        http_response_code(404);
        echo json_encode(["status" => "error", "message" => "User not found."]);
        exit;
    }

    // Clean up sensitive data before sending
    unset($user['password']);

    foreach (['profile_pic'=>'profiles','aadhaar_file'=>'aadhaar','agreement_document'=>'agreements','electricity_document'=>'documents'] as $field=>$category) {
        if (array_key_exists($field,$user)) $user[$field] = SecureDocumentAccess::url($conn,(string)$user[$field],$user_id,$category);
    }

    // Construct Response
    echo json_encode([
        "status" => "success",
        "data" => $user
    ]);

} catch (Exception $e) {
    http_response_code(500);
    echo json_encode(["status" => "error", "message" => "Failed to fetch profile"]);
}
?>
