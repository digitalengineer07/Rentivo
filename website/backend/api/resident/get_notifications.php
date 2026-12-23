<?php
require_once __DIR__.'/../../../db.php';
require_once __DIR__.'/../../includes/api_auth.php';
$identity = api_require_auth($conn,'resident');
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: private, no-store');
$user = (int)$identity['id'];
$result = $conn->query("SELECT id,title,message,type,created_at AS date FROM app_notifications
    WHERE user_id=$user ORDER BY id DESC LIMIT 50");
if (!$result) {
    http_response_code(500);
    echo json_encode(['status'=>'error','message'=>'Unable to load notifications.']);
    exit;
}
$data = [];
while ($row = $result->fetch_assoc()) {
    $row['icon'] = $row['type']==='bill' ? 'receipt-outline' : 'notifications-outline';
    $row['color'] = '#5B4CF0';
    $row['date'] = date(DATE_ATOM,strtotime($row['date']));
    $data[] = $row;
}
echo json_encode(['status'=>'success','data'=>$data]);
