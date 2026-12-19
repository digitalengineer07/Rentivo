<?php
// admin/get-last-reading.php - Fetch last meter reading for a renter
require_once "../db.php";
session_start();

header('Content-Type: application/json');

if (!isset($_SESSION['admin'])) {
    echo json_encode(['success' => false, 'message' => 'Not authenticated']);
    exit;
}

$user_id = isset($_GET['user_id']) ? (int)$_GET['user_id'] : 0;

if ($user_id <= 0) {
    echo json_encode(['success' => false, 'message' => 'Invalid user ID']);
    exit;
}

require_once __DIR__.'/../backend/includes/billing.php';
$user = accounting_query($conn,"SELECT * FROM users WHERE id=$user_id AND status='active'")->fetch_assoc();
if (!$user) {
    http_response_code(404);
    echo json_encode(['success'=>false,'message'=>'Active resident unavailable.']);
    exit;
}
$next = billing_next($conn,$user);
echo json_encode(['success'=>true,'last_reading'=>$next['previous'],'last_month'=>$next['last_month'],
    'bill_month'=>$next['month'],'rent_billing_mode'=>$user['rent_billing_mode'],'fixed_rent'=>$next['rent'],
    'fixed_maintenance'=>$user['fixed_maintenance'],'is_base'=>!$next['last_month'],'pending_adjustment'=>0]);
