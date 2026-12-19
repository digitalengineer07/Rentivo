<?php
require_once __DIR__ . '/../../../db.php';
require_once __DIR__ . '/../../includes/api_auth.php';
require_once __DIR__ . '/../../includes/accounting_store.php';

$identity = api_require_auth($conn, 'resident');
$user = (int)$identity['id'];
$method = $_SERVER['REQUEST_METHOD'];
try {
    if ($method === 'POST') {
        $data = json_decode(file_get_contents('php://input'), true);
        $utr = $data['utr'] ?? null;
        if (!is_string($utr) || !preg_match('/^\d{12}$/D', $utr)) {
            throw new InvalidArgumentException('Enter the 12-digit UPI transaction reference.');
        }
        $amount = accounting_paise($data['amount'] ?? '');
        $reference = accounting_atomic($conn, function () use ($conn, $user, $utr, $amount) {
            if (!mysqli_fetch_row(accounting_query($conn, "SELECT id FROM users WHERE id=$user AND status='active' FOR UPDATE"))) {
                throw new InvalidArgumentException('Resident account is unavailable.');
            }
            $existing = mysqli_fetch_assoc(accounting_query($conn, "SELECT user_id,amount,sys_tx_id FROM payment_notifications WHERE transaction_id='$utr' AND status IN ('Pending','Approved') LIMIT 1"));
            if ($existing) {
                if ((int)$existing['user_id'] === $user && accounting_paise($existing['amount']) === $amount) return $existing['sys_tx_id'];
                throw new InvalidArgumentException('This payment reference is already in use.');
            }
            if (accounting_query($conn, "SELECT id FROM payments WHERE transaction_id='$utr' LIMIT 1")->num_rows) {
                throw new InvalidArgumentException('This payment reference has already been posted.');
            }
            if ($amount <= 0 || $amount > accounting_balances($conn, $user)['net_paise']) {
                throw new InvalidArgumentException('Payment amount must be positive and within your current balance.');
            }
            $reference = 'APP-' . bin2hex(random_bytes(12));
            $decimal = accounting_decimal($amount);
            $stmt = mysqli_prepare($conn, "INSERT INTO payment_notifications (user_id,bill_type,bill_id,amount,transaction_id,month,payment_method,sys_tx_id,status) VALUES (?,'total',0,?,?,'Total Balance','UPI',?,'Pending')");
            mysqli_stmt_bind_param($stmt, 'isss', $user, $decimal, $utr, $reference);
            if (!mysqli_stmt_execute($stmt)) {
                if (mysqli_stmt_errno($stmt) === 1062) throw new InvalidArgumentException('This payment reference is already in use.');
                throw new RuntimeException('Unable to save claim.');
            }
            return $reference;
        });
        echo json_encode(['status'=>'success','reference'=>$reference]);
        exit;
    }
    if ($method !== 'GET') {
        header('Allow: GET, POST');
        http_response_code(405);
        exit;
    }
    $bills = [];
    foreach (['rent'=>'rent_amount', 'electricity'=>'total_amount'] as $table=>$column) {
        $rows = accounting_query($conn, "SELECT id,month,$column FROM $table WHERE user_id=$user");
        while ($row = mysqli_fetch_assoc($rows)) {
            $total = accounting_paise($row[$column]);
            $paid = accounting_bill_paid($conn, $user, $table, (int)$row['id']);
            $bills[] = ['id'=>(int)$row['id'], 'type'=>$table, 'month'=>$row['month'], 'period'=>accounting_month($row['month']),
                'amount'=>accounting_decimal($total), 'due'=>accounting_decimal(max(0,$total-$paid)), 'status'=>accounting_status($total,$paid)];
        }
    }
    usort($bills, fn($a,$b) => [$b['period'],$b['id']] <=> [$a['period'],$a['id']]);
    $claims = accounting_query($conn, "SELECT id,sys_tx_id,transaction_id,amount,status FROM payment_notifications WHERE user_id=$user AND bill_type='total' ORDER BY id DESC LIMIT 20");
    echo json_encode([
        'status'=>'success','bills'=>$bills,'claims'=>mysqli_fetch_all($claims,MYSQLI_ASSOC),
        'due'=>accounting_decimal(accounting_balances($conn,$user)['net_paise']),
        'payee'=>RMS_UPI_PAYEE,'payee_name'=>HOUSE_NAME,
    ]);
} catch (InvalidArgumentException $error) {
    http_response_code(422);
    echo json_encode(['status'=>'error','message'=>$error->getMessage()]);
} catch (Throwable $error) {
    error_log('Mobile ledger failed: ' . $error->getMessage());
    http_response_code(500);
    echo json_encode(['status'=>'error','message'=>'Unable to access your payment ledger.']);
}
