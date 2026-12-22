<?php
require_once __DIR__.'/../config/database.php';
require_once __DIR__.'/../../includes/api_auth.php';
require_once __DIR__.'/../../includes/tenancies.php';
$identity = api_require_auth($conn,'admin');
header('Cache-Control: private, no-store');
try {
    if ($_SERVER['REQUEST_METHOD']==='POST') {
        $form = json_decode(file_get_contents('php://input',false,null,0,4097),true);
        if (!is_array($form)) throw new InvalidArgumentException('Invalid request.');
        $_SESSION['admin_id'] = (int)$identity['id'];
        tenancy_action($conn,$form,(int)$identity['id']);
        echo json_encode(['saved'=>true]);
        exit;
    }
    if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
        http_response_code(405);
        exit;
    }
    $propertySource = accounting_read_source($conn,'properties');
    $residents = accounting_read_source($conn,'users');
    $settlements = accounting_read_source($conn,'tenancy_settlements');
    $properties = accounting_query($conn,"SELECT id,name,deposit_policy FROM $propertySource AS p ORDER BY name")->fetch_all(MYSQLI_ASSOC);
    $departures = [];
    $rows = accounting_query($conn,"SELECT u.id,u.name,u.room_no,u.move_out_date,t.refunded,t.applied
        FROM $residents u LEFT JOIN $settlements t ON t.user_id=u.id WHERE u.status='inactive' ORDER BY u.move_out_date DESC");
    foreach ($rows as $row) {
        $id = (int)$row['id'];
        if ($row['refunded']===null) {
            $balance = accounting_balances($conn,$id);
            $deposit = accounting_deposit_paid($conn,$id);
            $last = accounting_query($conn,"SELECT month FROM electricity WHERE user_id=$id ORDER BY id DESC LIMIT 1")->fetch_assoc();
            $row['needs_bill'] = !$last || accounting_month($last['month']) !== substr($row['move_out_date'],0,7);
            $row['pending_claim'] = tenancy_pending_claim($conn,$id);
            $row['deposit'] = accounting_decimal($deposit);
            $row['wallet'] = accounting_decimal($balance['credit_paise']);
            $row['applied'] = accounting_decimal($balance['gross_paise']);
            $row['refund'] = accounting_decimal($deposit+$balance['credit_paise']-$balance['gross_paise']);
        }
        $departures[] = $row;
    }
    echo json_encode(['properties'=>$properties,'units'=>tenancy_units($conn),'departures'=>$departures]);
} catch (InvalidArgumentException $e) {
    http_response_code(400);
    echo json_encode(['message'=>$e->getMessage()]);
} catch (Throwable $e) {
    error_log($e->getMessage());
    http_response_code(503);
    echo json_encode(['message'=>'Unable to process tenancy. Refresh the statement.']);
}
