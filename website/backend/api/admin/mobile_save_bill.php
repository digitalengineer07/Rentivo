<?php
require_once __DIR__ . "/../config/database.php";
require_once __DIR__ . '/../../includes/api_auth.php';
$api_identity = api_require_auth($conn, 'admin');

header("Access-Control-Allow-Origin: *");
header("Content-Type: application/json; charset=UTF-8");
header("Access-Control-Allow-Methods: POST");
header("Access-Control-Allow-Headers: Content-Type, Access-Control-Allow-Headers, Authorization, X-Requested-With");

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit();
}

// Basic Authentication via Headers
$headers = ['Authorization' => 'Bearer ' . api_request_token()];
$authHeader = $headers['Authorization'] ?? $headers['authorization'] ?? '';
if (empty($authHeader)) {
    http_response_code(401);
    echo json_encode(["status" => "error", "message" => "Unauthorized access. No token provided."]);
    exit;
}

$data = json_decode(file_get_contents("php://input"));

if (!$data) {
    http_response_code(400);
    echo json_encode(["status" => "error", "message" => "Invalid JSON payload"]);
    exit;
}

$user_id = isset($data->user_id) ? (int)$data->user_id : 0;
$bill_date = $data->bill_date ?? date('Y-m-d');
$bill_month = $data->bill_month ?? '';
$previous_reading = (int)($data->previous_reading ?? 0);
$current_reading = (int)($data->current_reading ?? 0);
$extra_charges_desc = $data->extra_charges_desc ?? '';

if ($user_id <= 0) {
    http_response_code(400);
    echo json_encode(["status" => "error", "message" => "Invalid user ID"]);
    exit;
}

if ($current_reading < 0) {
    http_response_code(400);
    echo json_encode(["status" => "error", "message" => "Current reading must be greater than 0"]);
    exit;
}

if ($current_reading < $previous_reading) {
    http_response_code(400);
    echo json_encode(["status" => "error", "message" => "Current reading cannot be less than previous reading"]);
    exit;
}

// Ensure $bill_month is provided and valid before proceeding with advanced validations
if (empty($bill_month)) {
    http_response_code(400);
    echo json_encode(['status' => 'error', 'message' => 'Bill month is required']);
    exit;
}

$incoming_date = DateTime::createFromFormat('!Y-m', $bill_month);
if (!$incoming_date || $incoming_date->format('Y-m') !== $bill_month) {
    http_response_code(400);
    echo json_encode(['status' => 'error', 'message' => 'Invalid bill month format']);
    exit;
}

// Fetch the latest bill for chronological validation
// Sequence and meter checks use the locked resident in accounting_validate_bill.
require_once __DIR__ . '/../../includes/billing.php';
try {
    accounting_query($conn, 'START TRANSACTION');
    $validated = accounting_validate_bill($conn, $user_id, (array)$data + ['bill_date' => $bill_date]);
    $month_display = DateTimeImmutable::createFromFormat('!Y-m', $bill_month)->format('F Y');
    $bill_id = accounting_post_generated_bill($conn, $user_id, $month_display, $bill_date, $previous_reading,
        $current_reading, $validated, $extra_charges_desc, 'BILL-' . strtoupper(bin2hex(random_bytes(8))));
    $total_amount = $validated['values']['total_amount'];
    accounting_query($conn,'COMMIT');
} catch (Throwable $failure) {
    mysqli_rollback($conn);
    http_response_code(400);
    $message = $failure instanceof InvalidArgumentException ? $failure->getMessage() : 'Unable to validate invoice.';
    echo json_encode(['success'=>false, 'status'=>'error', 'message'=>$message]);
    exit;
}

    $mailStatus = bill_notice_send($conn,$user_id,$bill_id);
    http_response_code(200);
    echo json_encode([
        'status' => 'success',
        'message' => $mailStatus === 'sent' ? 'Bill generated successfully.' : 'Bill saved and posted to the resident account. Email delivery is unconfirmed.',
        'email_status' => $mailStatus,
        'bill_id' => $bill_id,
        'total_amount' => $total_amount
    ]);

?>
