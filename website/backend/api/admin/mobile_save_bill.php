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
$latest_query = mysqli_query($conn, "SELECT month, current_reading FROM electricity WHERE user_id = $user_id ORDER BY id DESC LIMIT 1");
if ($latest_query && mysqli_num_rows($latest_query) > 0) {
    $latest_bill = mysqli_fetch_assoc($latest_query);
    $latest_month_str = $latest_bill['month'];
    $latest_date = DateTime::createFromFormat('!F Y', $latest_month_str) ?: DateTime::createFromFormat('!Y-m', $latest_month_str);
    
    if ($latest_date) {
        $latest_ts = (int)$latest_date->format('Ym');
        $incoming_ts = (int)$incoming_date->format('Ym');
        
        // 1. Prevent Past or Current Month Generation
        if ($incoming_ts <= $latest_ts) {
            http_response_code(400);
            echo json_encode(['status' => 'error', 'message' => 'Bill generation for previous or current months is not allowed because newer bills already exist. Please generate bills in chronological order.']);
            exit;
        }
        
        // 2. Prevent Skipped Months
        $expected_next = clone $latest_date;
        $expected_next->modify('+1 month');
        $expected_ts = (int)$expected_next->format('Ym');
        
        if ($incoming_ts > $expected_ts) {
            $skipped_month_name = $expected_next->format('F Y');
            $incoming_month_name = $incoming_date->format('F');
            http_response_code(400);
            echo json_encode(['status' => 'error', 'message' => "The bill for $skipped_month_name has not been generated yet. Please generate the $skipped_month_name bill before creating the $incoming_month_name bill to maintain accurate billing records."]);
            exit;
        }
        
        // 3. Validate Meter Reading Sequence
        if ($current_reading < (int)$latest_bill['current_reading']) {
            http_response_code(400);
            echo json_encode(['status' => 'error', 'message' => 'Current meter reading cannot be less than the previous recorded reading (' . $latest_bill['current_reading'] . ' units).']);
            exit;
        }
    }
}

require_once __DIR__ . '/../../includes/billing.php';
try {
    accounting_query($conn, 'START TRANSACTION');
    $validated = accounting_validate_bill($conn, $user_id, (array)$data + ['bill_date' => $bill_date]);
    $month_display = DateTimeImmutable::createFromFormat('!Y-m', $bill_month)->format('F Y');
    $bill_id = accounting_post_generated_bill($conn, $user_id, $month_display, $bill_date, $previous_reading,
        $current_reading, $validated, $extra_charges_desc, 'BILL-' . strtoupper(bin2hex(random_bytes(8))));
    $total_amount = $validated['values']['total_amount'];
    mysqli_commit($conn);
} catch (Throwable $failure) {
    mysqli_rollback($conn);
    http_response_code(400);
    $message = $failure instanceof InvalidArgumentException ? $failure->getMessage() : 'Unable to validate invoice.';
    echo json_encode(['success'=>false, 'status'=>'error', 'message'=>$message]);
    exit;
}

    http_response_code(200);
    echo json_encode([
        'status' => 'success',
        'message' => 'Bill generated successfully',
        'bill_id' => $bill_id,
        'total_amount' => $total_amount
    ]);

?>
