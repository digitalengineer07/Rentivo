<?php
// admin/save-bill.php - Save generated electricity bill
ob_start(); // Buffer output to prevent headers already sent issues
error_reporting(E_ALL & ~E_NOTICE & ~E_WARNING); 
require_once "../db.php";
session_start();

// Ensure output is ONLY JSON
if (ob_get_length()) ob_clean(); 
header('Content-Type: application/json');

if (!isset($_SESSION['admin'])) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Not authenticated']);
    exit;
}

if (!verifyCsrfToken($_POST['csrf'] ?? '')) {
    echo json_encode(['success' => false, 'message' => 'Security validation failed']);
    exit;
}

// Get POST data
$user_id = isset($_POST['user_id']) ? (int)$_POST['user_id'] : 0;
$bill_date = $_POST['bill_date'] ?? date('Y-m-d');
$bill_month = $_POST['bill_month'] ?? '';
$block_floor = $_POST['block_floor'] ?? '';
$previous_reading = (int)($_POST['previous_reading'] ?? 0);
$current_reading = (int)($_POST['current_reading'] ?? 0);
$extra_charges_desc = $_POST['extra_charges_desc'] ?? '';

// Validate
if ($user_id <= 0) {
    echo json_encode(['success' => false, 'message' => 'Invalid user ID']);
    exit;
}

if ($current_reading < 0) {
    echo json_encode(['success' => false, 'message' => 'Current reading is required']);
    exit;
}

// Ensure $bill_month is provided and valid before proceeding with advanced validations
if (empty($bill_month)) {
    echo json_encode(['success' => false, 'message' => 'Bill month is required']);
    exit;
}

$incoming_date = DateTime::createFromFormat('!Y-m', $bill_month);
if (!$incoming_date || $incoming_date->format('Y-m') !== $bill_month) {
    echo json_encode(['success' => false, 'message' => 'Invalid bill month format']);
    exit;
}

// Strict Protocol: Cannot generate bill for upcoming months relative to Invoice Issue Date or Current Calendar Date
$issue_date_obj = DateTime::createFromFormat('!Y-m-d', $bill_date) ?: new DateTime();
$issue_ts = (int)$issue_date_obj->format('Ym');
$incoming_ts = (int)$incoming_date->format('Ym');
$current_ts = (int)date('Ym');

if ($incoming_ts > $issue_ts) {
    $issue_month_name = $issue_date_obj->format('F Y');
    $incoming_month_name = $incoming_date->format('F Y');
    echo json_encode(['success' => false, 'message' => "Protocol Violation: Cannot generate a bill for upcoming month ($incoming_month_name) when invoice issue date is in $issue_month_name. Bills can only be generated for past or current consumption periods up to the issue date."]);
    exit;
}

if ($incoming_ts > $current_ts) {
    $incoming_month_name = $incoming_date->format('F Y');
    echo json_encode(['success' => false, 'message' => "Protocol Violation: Cannot generate a bill for an upcoming future month ($incoming_month_name) beyond the current calendar month."]);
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
            echo json_encode(['success' => false, 'message' => 'Bill generation for previous or current months is not allowed because newer bills already exist. Please generate bills in chronological order.']);
            exit;
        }
        
        // 2. Prevent Skipped Months
        $expected_next = clone $latest_date;
        $expected_next->modify('+1 month');
        $expected_ts = (int)$expected_next->format('Ym');
        
        if ($incoming_ts > $expected_ts) {
            $skipped_month_name = $expected_next->format('F Y');
            $incoming_month_name = $incoming_date->format('F Y');
            echo json_encode(['success' => false, 'message' => "The bill for $skipped_month_name has not been generated yet. Please generate the $skipped_month_name bill before creating the $incoming_month_name bill to prevent skipped months."]);
            exit;
        }
        
        // 3. Validate Meter Reading Sequence
        if ($current_reading < (int)$latest_bill['current_reading']) {
            echo json_encode(['success' => false, 'message' => 'Current meter reading cannot be less than the previous recorded reading (' . $latest_bill['current_reading'] . ' units).']);
            exit;
        }
    }
}

require_once __DIR__ . '/../backend/includes/billing.php';
try {
    accounting_query($conn, 'START TRANSACTION');
    $validated = accounting_validate_bill($conn, $user_id, $_POST);
    $total_amount = $validated['values']['total_amount'];
} catch (Throwable $failure) {
    mysqli_rollback($conn);
    http_response_code(400);
    echo json_encode(['success'=>false, 'status'=>'error', 'message'=>$failure instanceof InvalidArgumentException ? $failure->getMessage() : 'Unable to validate invoice.']);
    exit;
}

// Convert month to readable format (e.g., "2025-01" to "January 2025")
$month_display = $bill_month;
if ($bill_month) {
    $date_obj = DateTime::createFromFormat('!Y-m', $bill_month);
    if ($date_obj) {
        $month_display = $date_obj->format('F Y');
    }
}

// Handle file upload (supports Crop + Original)
$meter_screenshot = null; // This will store the cropped version for main display
$meter_screenshot_orig = null;
$meter_screenshot_thumb = null;

$bill_id_str = "BILL-" . date("Ymd") . "-" . strtoupper(substr(md5(uniqid('', true)), 0, 8));

$accounting_committed = false;
try {
    $images=[];
    foreach (['meter_original','meter_crop','meter_screenshot'] as $field) {
        if (($_FILES[$field]['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
            $images[$field]=basename(SecureDocumentAccess::upload($conn,$user_id,'meter_readings',$_FILES[$field],false));
        }
    }
    $meter_screenshot_orig=$images['meter_original'] ?? null;
    $meter_screenshot=$images['meter_crop'] ?? $images['meter_screenshot'] ?? $meter_screenshot_orig;
    if ($meter_screenshot !== null) {
        $original=SecureDocumentAccess::physical('meter_readings/'.$meter_screenshot);
        $meter_screenshot_thumb=basename(SecureDocumentAccess::save($conn,$user_id,'meter_readings',$original,false,true));
    }
    $bill_id = accounting_post_generated_bill($conn, $user_id, $month_display, $bill_date,
        $previous_reading, $current_reading, $validated, $extra_charges_desc, $bill_id_str,
        [$meter_screenshot, $meter_screenshot_orig, $meter_screenshot_thumb]);
    accounting_query($conn, 'COMMIT');
    $accounting_committed = true;
    // Legacy pending_adjustment logic removed to prevent debt wiping loophole
    
    // Fetch user details for email notification
    $user_query = mysqli_query($conn, "SELECT name, email FROM users WHERE id = $user_id LIMIT 1");
    if ($user_query && mysqli_num_rows($user_query) > 0) {
        $user_data = mysqli_fetch_assoc($user_query);
        if (!empty($user_data['email'])) {
            require_once "utils_mailer.php";
            send_new_bill_notification($user_data['email'], $user_data['name'], $month_display, $total_amount);
        }
    }

    // Insert App Notification
    $msg_safe = mysqli_real_escape_string($conn, "A new electricity bill for $month_display (₹" . format_inr($total_amount, 2) . ") has been assigned to you.");
    mysqli_query($conn, "INSERT INTO app_notifications (user_id, title, message, type) VALUES ($user_id, 'New Bill Assigned', '$msg_safe', 'bill')");

    // Clean buffer and send success
    if (ob_get_length()) ob_clean();
    echo json_encode([
        'success' => true,
        'message' => 'Bill generated successfully',
        'bill_id' => $bill_id,
        'total_amount' => $total_amount
    ]);
    exit;
} catch (Throwable $failure) {
    mysqli_rollback($conn);
    error_log($failure->getMessage());
    if (ob_get_length()) ob_clean();
    http_response_code(500);
    echo json_encode(['success'=>$accounting_committed ?? false, 'bill_id'=>$bill_id ?? null, 'message'=>!empty($accounting_committed) ? 'Bill saved, but notification delivery failed.' : 'Unable to save bill. No accounting changes were saved.']);
}
