<?php
require_once __DIR__.'/allocate_payment.php';

function resident_needs_billing_setup(array $resident): bool {
    return ($resident['status'] ?? '') === 'active'
        && ($resident['billing_mode_source'] ?? '') === 'self registration'
        && empty($resident['rent_billing_mode']);
}

function resident_billing_setup($conn, int $id, array $input, int $admin): void {
    $rent = accounting_paise($input['rent'] ?? '');
    $maintenance = accounting_paise($input['maintenance'] ?? '');
    $deposit = accounting_paise($input['deposit'] ?? '');
    $received = accounting_paise($input['received'] ?? '');
    $joining = $input['joining'] ?? '';
    $meter = $input['meter'] ?? '';
    $date = DateTimeImmutable::createFromFormat('!Y-m-d',$joining);
    if ($rent <= 0 || min($maintenance,$deposit,$received)<0 ||
        max($rent,$maintenance,$deposit)>9999999999 ||
        ($received>$deposit && $received!==$deposit+$rent)) {
        throw new InvalidArgumentException('Enter positive rent, valid charges and a payment covering up to the deposit or the deposit plus first-month rent.');
    }
    if (!$date || $date->format('Y-m-d')!==$joining || $joining>date('Y-m-d')) {
        throw new InvalidArgumentException('Enter a valid joining date on or before today.');
    }
    if (!preg_match('/^[0-9]{1,10}$/D',(string)$meter) || (int)$meter>2147483647) {
        throw new InvalidArgumentException('Enter a valid opening meter reading.');
    }
    $method = $input['method'] ?? '';
    $transaction = trim($input['receipt'] ?? '');
    if ($received>0 && (!in_array($method,['Cash','UPI','Bank Transfer'],true) || $transaction==='' || strlen($transaction)>100)) {
        throw new InvalidArgumentException('Select the payment method and enter the original receipt reference.');
    }
    accounting_atomic($conn,function () use ($conn,$id,$admin,$rent,$maintenance,$deposit,$received,$joining,$meter,$method,$transaction) {
        $resident = accounting_query($conn,"SELECT * FROM users WHERE id=$id FOR UPDATE")->fetch_assoc();
        if (!$resident || !resident_needs_billing_setup($resident)) throw new InvalidArgumentException('Billing setup is already complete or this resident is unavailable.');
        accounting_require_open_tenancy($conn,$id);
        billing_require_open_period($conn,substr($joining,0,7));
        foreach (['payments','rent','electricity'] as $table) {
            if (accounting_query($conn,"SELECT id FROM $table WHERE user_id=$id LIMIT 1 FOR UPDATE")->num_rows) {
                throw new InvalidArgumentException('This resident already has ledger records. Review them before setting up billing.');
            }
        }
        $rentDecimal = accounting_decimal($rent);
        $maintenanceDecimal = accounting_decimal($maintenance);
        $depositDecimal = accounting_decimal($deposit);
        $meterReading = (int)$meter;
        $stmt = $conn->prepare('UPDATE users SET fixed_rent=?,fixed_maintenance=?,security_deposit=?,joining_date=?,base_reading=?,rent_maint_updated_by=?,rent_maint_updated_at=NOW() WHERE id=?');
        $stmt->bind_param('ssssiii',$rentDecimal,$maintenanceDecimal,$depositDecimal,$joining,$meterReading,$admin,$id);
        if (!$stmt->execute()) throw new RuntimeException('Unable to save billing terms.');
        $reference = 'JOIN-SETUP-'.$id.'-'.bin2hex(random_bytes(12));
        if ($received>0) accounting_onboarding($conn,$id,accounting_decimal($received),$method,$transaction,$reference);
        // If the full first month was not received, rent is payable in arrears.
        accounting_query($conn,"UPDATE users SET rent_billing_mode=COALESCE(rent_billing_mode,'arrears'),
            billing_mode_source='resident billing setup', onboarding_completed=IF($received >= $deposit,1,0) WHERE id=$id");
        accounting_event($conn,'billing_setup',$id,$reference,[
            'rent'=>$rentDecimal,'maintenance'=>$maintenanceDecimal,'deposit'=>$depositDecimal,
            'joining'=>$joining,'meter'=>$meterReading,'received'=>accounting_decimal($received)
        ]);
    });
}
