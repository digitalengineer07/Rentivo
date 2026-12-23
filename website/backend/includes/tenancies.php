<?php
require_once __DIR__.'/billing.php';
require_once __DIR__.'/allocate_payment.php';
require_once __DIR__.'/AccountingReconciler.php';

function tenancy_units($conn): array {
    if (!accounting_query($conn, "SHOW TABLES LIKE 'property_units'")->num_rows) return [];
    $units = accounting_read_source($conn,'property_units');
    $properties = accounting_read_source($conn,'properties');
    $users = accounting_read_source($conn,'users');
    return accounting_query($conn, "SELECT u.id,u.room_no,p.name,p.deposit_policy,p.fixed_deposit,
        r.name AS occupant FROM $units u JOIN $properties p ON p.id=u.property_id
        LEFT JOIN $users r ON r.occupied_unit=u.id ORDER BY p.name,u.room_no")->fetch_all(MYSQLI_ASSOC);
}

function tenancy_deposit(array $unit, int $rent, int $maintenance): int {
    return match ($unit['deposit_policy'] ?? 'rent') {
        'double' => 2 * $rent,
        'combined' => $rent + $maintenance,
        'fixed' => accounting_paise($unit['fixed_deposit']),
        default => $rent
    };
}

function tenancy_final_invoice($conn, int $id, array $form): void {
    $billId = accounting_atomic($conn, function () use ($conn,$id,$form) {
        $resident = accounting_query($conn,"SELECT * FROM users WHERE id=$id FOR UPDATE")->fetch_assoc();
        if (!$resident || $resident['status'] !== 'inactive' || !$resident['move_out_date']) {
            throw new InvalidArgumentException('Record the move-out date first.');
        }
        $last = accounting_query($conn,"SELECT current_reading FROM electricity WHERE user_id=$id ORDER BY id DESC LIMIT 1")->fetch_assoc();
        $month = substr($resident['move_out_date'],0,7);
        $terms = billing_next($conn,$resident);
        $input = [
            'final_bill'=>1, 'bill_month'=>$month, 'bill_date'=>date('Y-m-d'),
            'rent_amount'=>$resident['rent_billing_mode']==='advance' ? '0' : $terms['rent'],
            'maintenance'=>$resident['fixed_maintenance'], 'previous_reading'=>$terms['previous'],
            'current_reading'=>$form['reading'], 'rate_per_unit'=>$form['rate'],
            'extra_charges'=>($form['charges'] ?? '') === '' ? 0 : $form['charges']
        ];
        $note = trim($form['reason']);
        if (accounting_paise($input['extra_charges']) && !$note) throw new InvalidArgumentException('Explain additional charges.');
        $validated = accounting_validate_bill($conn,$id,$input);
        return accounting_post_generated_bill($conn,$id,date('F Y',strtotime($month.'-01')),$input['bill_date'],
            (int)$input['previous_reading'],(int)$input['current_reading'],$validated,$note,'FINAL-'.bin2hex(random_bytes(8)));
    });
    bill_notice_send($conn,$id,$billId);
}

function tenancy_pending_claim($conn, int $id, bool $lock = false): bool {
    return accounting_query($conn,"SELECT id FROM payment_notifications WHERE user_id=$id AND status='Pending' LIMIT 1"
        . ($lock ? ' FOR UPDATE' : ''))->num_rows > 0;
}

function tenancy_settle($conn, int $id, int $actor, string $reference, int $expectedRefund, int $expectedApplied): void {
    accounting_atomic($conn, function () use ($conn,$id,$actor,$reference,$expectedRefund,$expectedApplied) {
        $user = accounting_query($conn,"SELECT * FROM users WHERE id=$id FOR UPDATE")->fetch_assoc();
        if (!$user || $user['status'] !== 'inactive' || !$user['move_out_date'] || !$actor) {
            throw new InvalidArgumentException('Only a former resident can be settled.');
        }
        if (accounting_query($conn,"SELECT 1 FROM tenancy_settlements WHERE user_id=$id FOR UPDATE")->num_rows) {
            throw new InvalidArgumentException('Already settled.');
        }
        $last = accounting_query($conn,"SELECT month FROM electricity WHERE user_id=$id ORDER BY id DESC LIMIT 1 FOR UPDATE")->fetch_assoc();
        if (!$last || accounting_month($last['month']) !== substr($user['move_out_date'],0,7)) {
            throw new InvalidArgumentException('Complete billing through the departure month first.');
        }
        if (tenancy_pending_claim($conn,$id,true)) {
            throw new InvalidArgumentException('Resolve pending payments before closing.');
        }
        $audit = AccountingReconciler::reconcileRenter($conn,$id);
        if (!$audit['is_balanced'] || $audit['legacy_deposit_paise']) throw new InvalidArgumentException('Reconcile the ledger first.');
        $balance = accounting_balances($conn,$id);
        $deposit = accounting_deposit_paid($conn,$id);
        $wallet = $balance['credit_paise'];
        $due = $balance['gross_paise'];
        $refund = $deposit + $wallet - $due;
        if ($refund < 0 || $refund !== $expectedRefund || $due !== $expectedApplied || $deposit < 0) {
            throw new InvalidArgumentException('Review updated balances and collect any shortfall before settlement.');
        }
        $reference = trim($reference);
        if ($refund && !preg_match('/^[a-zA-Z0-9_.-]{3,80}$/D',$reference)) throw new InvalidArgumentException('Enter the completed refund reference.');
        $ref = 'SET-'.bin2hex(random_bytes(12));
        if ($wallet) accounting_query($conn,"UPDATE users SET advance_payment=0 WHERE id=$id");
        foreach (['advance'=>$wallet,'security_deposit'=>$deposit] as $type=>$amount) {
            if ($amount) accounting_post($conn,$id,$type,0,'Settlement',-$amount,'Settlement',-$amount,$reference,$ref);
        }
        if ($due) allocate_bulk_payment($conn,$id,accounting_decimal($due),'Settlement',$ref,$ref.'-A');
        $stmt = $conn->prepare("INSERT INTO tenancy_settlements(user_id,deposit,wallet,applied,refunded,refund_reference,actor_id) VALUES(?,?,?,?,?,?,?)");
        [$d,$w,$a,$r] = array_map('accounting_decimal',[$deposit,$wallet,$due,$refund]);
        $bank = $refund ? $reference : null;
        $stmt->bind_param('isssssi',$id,$d,$w,$a,$r,$bank,$actor);
        try {
            if (!$stmt->execute()) {
                if ($stmt->errno === 1062) throw new InvalidArgumentException('This settlement or refund reference is already recorded.');
                throw new RuntimeException('Settlement could not be stored.');
            }
        } catch (mysqli_sql_exception $failure) {
            if ($failure->getCode() !== 1062) throw $failure;
            throw new InvalidArgumentException('This settlement or refund reference is already recorded.');
        }
        accounting_event($conn,'settlement',$id,$ref,['deposit'=>$d,'wallet'=>$w,'applied'=>$a,'refund'=>$r,'reference'=>$bank]);
        if (!AccountingReconciler::reconcileRenter($conn,$id)['is_balanced'] || accounting_balances($conn,$id)['gross_paise']) {
            throw new RuntimeException('Settlement reconciliation failed.');
        }
    });
}


function tenancy_action($conn, array $form, int $actor): void {
    $id = (int)($form['resident'] ?? 0);
    switch ($form['action'] ?? '') {
        case 'reading':
        case 'rent_schedule':
        case 'meter_change':
            billing_instruction($conn,$id,$form['action'],$form);
            break;
        case 'property':
            $name = trim($form['name']);
            $policy = $form['policy'];
            $fixed = $policy === 'fixed' ? accounting_paise($form['fixed']) : 0;
            if (!$name || strlen($name)>100 || !in_array($policy,['rent','combined','double','fixed'],true) ||
                $fixed<0 || $fixed>9999999999) throw new InvalidArgumentException('Check the property and deposit.');
            $amount = accounting_decimal($fixed);
            $stmt = $conn->prepare('INSERT INTO properties(name,deposit_policy,fixed_deposit) VALUES(?,?,?)');
            $stmt->bind_param('sss',$name,$policy,$amount);
            if (!$stmt->execute()) throw new InvalidArgumentException('Unable to add property. Check for a duplicate name.');
            break;
        case 'unit':
            $property = (int)$form['property'];
            $room = filter_var($form['room'],FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>2147483647]]);
            if (!$room) throw new InvalidArgumentException('Enter a positive room number.');
            $stmt = $conn->prepare('INSERT INTO property_units(property_id,room_no) VALUES(?,?)');
            $stmt->bind_param('ii',$property,$room);
            if (!$stmt->execute()) throw new InvalidArgumentException('Check the property and unit number for duplicates.');
            break;
        case 'final':
            tenancy_final_invoice($conn,$id,$form);
            break;
        case 'settle':
            if (!in_array($form['confirmed'] ?? null, [true, 1, '1', 'on'], true)) {
                throw new InvalidArgumentException('Confirm the settlement.');
            }
            tenancy_settle($conn,$id,$actor,$form['reference'] ?? '',
                accounting_paise($form['refund'] ?? ''),accounting_paise($form['applied'] ?? ''));
            break;
        default: throw new InvalidArgumentException('Choose an action.');
    }
}
