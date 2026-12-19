<?php
require_once __DIR__ . "/../config/database.php";
require_once __DIR__ . '/../../includes/api_auth.php';
$api_identity = api_require_auth($conn, 'admin');

header("Access-Control-Allow-Origin: *");
header("Content-Type: application/json; charset=UTF-8");

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit();
}

$headers = ['Authorization' => 'Bearer ' . api_request_token()];
$authHeader = isset($headers['Authorization']) ? $headers['Authorization'] : '';
if (!$authHeader && isset($_GET['token'])) {
    $authHeader = "Bearer " . trim($_GET['token']);
}
$token = '';
if (preg_match('/Bearer\s(\S+)/', $authHeader, $matches)) {
    $token = $matches[1];
} else if (isset($_POST['token'])) {
    $token = trim($_POST['token']);
}
if (!$token) {
    http_response_code(401);
    echo json_encode(["status" => "error", "message" => "Unauthorized access. No token provided."]);
    exit;
}
$decoded = api_validate_token($conn, $token);
if (!$decoded || !isset($decoded['id']) || $decoded['role'] !== 'admin') {
    http_response_code(401);
    echo json_encode(["status" => "error", "message" => "Unauthorized access. Invalid token or role."]);
    exit;
}

try {
    $query = "
        SELECT 
            u.id, 
            u.name, 
            u.room_no, 
            u.phone, 
            u.fixed_rent, 
            u.fixed_maintenance, u.rent_billing_mode, 
            u.pending_adjustment, 
            COALESCE(
                (SELECT current_reading FROM electricity e WHERE e.user_id = u.id ORDER BY id DESC LIMIT 1), 
                u.base_reading, 
                0
            ) as last_reading
        FROM users u 
        WHERE u.status = 'active'
        ORDER BY u.name ASC
    ";

    $result = mysqli_query($conn, $query);
    $renters = [];

    if ($result) {
        while ($row = mysqli_fetch_assoc($result)) {
            $renters[] = [
                'id' => (int)$row['id'],
                'name' => $row['name'],
                'room_no' => $row['room_no'],
                'phone' => $row['phone'],
                'fixed_rent' => (float)$row['fixed_rent'],
                'fixed_maintenance' => (float)$row['fixed_maintenance'],
                'pending_adjustment' => 0,
                'rent_billing_mode' => $row['rent_billing_mode'], // Dues
                'last_reading' => (int)$row['last_reading']
            ];
        }
    }

    http_response_code(200);
    echo json_encode([
        "status" => "success",
        "data" => $renters
    ]);

} catch (Exception $e) {
    http_response_code(500);
    echo json_encode(["status" => "error", "message" => "Failed to fetch renters"]);
}
?>
