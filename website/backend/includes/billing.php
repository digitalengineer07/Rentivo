<?php
require_once __DIR__ . '/accounting_store.php';
require_once __DIR__ . '/bill_notifications.php';

// Call within the invoice transaction; the resident row serializes bill creation.
function accounting_validate_bill($conn, int $user, array $input, ?array $invoice = null): array {
    $profile = mysqli_fetch_assoc(accounting_query($conn, "SELECT * FROM users WHERE id=$user FOR UPDATE"));
    if (!$profile) throw new InvalidArgumentException('Resident not found.');
    accounting_require_open_tenancy($conn,$user);
    $excludeId = (int)($invoice['id'] ?? 0);
    $mode = $profile['rent_billing_mode'] ?? null;
    $storedRentMonth = $invoice['rent_month'] ?? null;
    if (!$storedRentMonth && !in_array($mode, ['advance', 'arrears'], true)) throw new InvalidArgumentException('Set the resident rent billing mode (advance or arrears) before billing.');
    $month = accounting_month($input['bill_month']);
    billing_require_open_period($conn,$month);
    $final = $invoice === null && in_array($input['final_bill'] ?? null, [true, 1, '1'], true);
    $end = $profile['move_out_date'] ?? null;
    if ($final) {
        if ($profile['status'] !== 'inactive' || !$end || $month !== substr($end,0,7) || $input['bill_date'] < $end) {
            throw new InvalidArgumentException('A final bill must settle the recorded move-out month after departure.');
        }
    } elseif ($invoice === null && ($profile['status'] !== 'active' || ($end && (date('Y-m-d') > $end || $month > substr($end,0,7) ||
        $input['bill_date'] > $end)))) {
        throw new InvalidArgumentException('Regular billing is closed for this tenancy.');
    }
    if (!empty($profile['joining_date']) && $month < substr($profile['joining_date'], 0, 7)) throw new InvalidArgumentException('Cannot bill a period before the resident joined.');
    $issue = DateTimeImmutable::createFromFormat('!Y-m-d', $input['bill_date']);
    if (!$issue || $issue->format('Y-m-d') !== $input['bill_date']) throw new InvalidArgumentException('Invalid issue date.');
    if ($issue->format('Y-m-d') > date('Y-m-d')) throw new InvalidArgumentException('Issue date cannot be in the future.');
    if ($month > $issue->format('Y-m') || $month > date('Y-m')) throw new InvalidArgumentException('Cannot bill future electricity consumption.');
    $rows = accounting_query($conn, "SELECT month,previous_reading,current_reading FROM electricity WHERE user_id=$user AND id<>$excludeId FOR UPDATE");
    $latest = null;
    $next = null;
    while ($row = mysqli_fetch_assoc($rows)) {
        $period = accounting_month($row['month']);
        if ($period === $month || ($invoice === null && $period > $month)) throw new InvalidArgumentException('This month or a later month has already been billed.');
        if ($period > $month) {
            if ($next === null || $period < $next['period']) {
                $next = ['period'=>$period, 'opening'=>$row['previous_reading']];
            }
            continue;
        }
        if ($latest === null || $period > $latest['period']) $latest = ['period'=>$period, 'reading'=>(int)$row['current_reading']];
    }
    if ($invoice === null && !$latest && !empty($profile['joining_date']) &&
        $month !== substr($profile['joining_date'], 0, 7)) {
        throw new InvalidArgumentException('Start with the joining month before generating later bills.');
    }
    if ($invoice === null && $latest && (new DateTimeImmutable($latest['period'].'-01'))->modify('+1 month')->format('Y-m') !== $month) throw new InvalidArgumentException('Generate the missing month first.');
    $previous = $invoice !== null ? (int)$invoice['previous_reading'] : ($latest ? $latest['reading'] : (int)$profile['base_reading']);
    $terms = billing_terms($conn,$profile,$month,$previous);
    if ($invoice === null) {
        $previous = $terms['previous'];
        $profile['fixed_rent'] = $terms['rent'];
    }
    if (!preg_match('/^\d{1,10}$/D', (string)$input['current_reading']) || (float)$input['current_reading'] > 2147483647 || (int)$input['current_reading'] < $previous) throw new InvalidArgumentException('Current reading must be a valid meter value at least equal to the last reading.');
    if (!preg_match('/^\d{1,10}$/D', (string)($input['previous_reading'] ?? '')) || (int)$input['previous_reading'] !== $previous) throw new InvalidArgumentException('Previous reading has changed. Reload the resident before billing.');
    if ($next !== null && (int)$input['current_reading'] !== (int)$invoice['current_reading'] &&
        ($next['opening'] === null || (int)$input['current_reading'] !== (int)$next['opening'])) {
        throw new InvalidArgumentException('This correction would change the opening reading of a later invoice. Reconcile the two readings together.');
    }
    $units = (int)$input['current_reading'] - $previous;
    $values = [];
    foreach (['rate_per_unit','rent_amount','maintenance','extra_charges','dues'] as $field) {
        $raw = $input[$field] ?? 0;
        if (in_array($field,['dues','extra_charges'],true) && is_string($raw) && trim($raw)==='') $raw = 0;
        $values[$field] = accounting_paise($raw);
        if ($values[$field] < 0) throw new InvalidArgumentException('Charges cannot be negative.');
    }
    if ($excludeId === 0) {
        foreach (['rent_amount'=>'fixed_rent', 'maintenance'=>'fixed_maintenance'] as $charge => $profileField) {
            $agreed = $final && $mode === 'advance' && $charge === 'rent_amount' ? 0 : accounting_paise($profile[$profileField]);
            if ($values[$charge] !== $agreed) {
                throw new InvalidArgumentException('Rent or maintenance differs from the resident profile. Reload the billing form.');
            }
            $values[$charge] = $agreed;
        }
    }
    if ($values['dues'] !== 0) throw new InvalidArgumentException('Prior dues remain on their original invoices. Do not add them to a new bill.');
    if ($units > 0 && $values['rate_per_unit'] > intdiv(9999999999, $units)) {
        throw new InvalidArgumentException('Invoice exceeds the supported amount.');
    }
    $values['amount'] = $units * $values['rate_per_unit'];
    $values['total_amount'] = $values['amount'] + $values['rent_amount'] + $values['maintenance'] + $values['extra_charges'];
    if ($values['total_amount'] > 9999999999) throw new InvalidArgumentException('Invoice exceeds the supported amount.');
    $rentMonth = $storedRentMonth ? accounting_month($storedRentMonth) : (new DateTimeImmutable($month.'-01'))->modify($mode === 'advance' ? '+1 month' : '+0 month')->format('Y-m');
    if ($values['rent_amount'] > 0) {
        $combined = accounting_query($conn, "SELECT id FROM electricity WHERE user_id=$user AND id<>$excludeId AND rent_month='$rentMonth' AND rent_amount>0 LIMIT 1");
        if (mysqli_num_rows($combined)) throw new InvalidArgumentException('Rent for this period is already charged on another combined invoice.');
        $rents = accounting_query($conn, "SELECT month FROM rent WHERE user_id=$user");
        while ($r = mysqli_fetch_assoc($rents)) if (accounting_month($r['month']) === $rentMonth) throw new InvalidArgumentException('Rent for this period is already charged on a standalone invoice.');
    }
    return ['final_bill'=>$final,'units'=>$units, 'rent_month'=>$rentMonth, 'values'=>array_map('accounting_decimal', $values)];
}

// Called after validation, inside the bill-generation transaction.
function accounting_post_generated_bill($conn, int $user, string $month, string $issueDate,
    int $previous, int $current, array $validated, string $description, string $invoiceReference,
    array $meterScreenshots = [null, null, null]): int {
    require_once __DIR__ . '/allocate_payment.php';
    $units = $validated['units'];
    $values = $validated['values'];
    $rentMonth = accounting_month($validated['rent_month']);
    [$screenshot, $original, $thumbnail] = $meterScreenshots;
    $stmt = $conn->prepare("INSERT INTO electricity (
        user_id,month,payment_date,units,previous_reading,current_reading,
        units_consumed,rate_per_unit,amount,rent_amount,maintenance,dues,total_amount,
        meter_screenshot,meter_screenshot_orig,meter_screenshot_thumb,status,created_at,due_date,
        extra_charges,extra_charges_desc,bill_invoice_id,rent_month
    ) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,'Due',NOW(),DATE_ADD(?,INTERVAL 10 DAY),?,?,?,?)");
    if (!$stmt) throw new RuntimeException('Unable to prepare invoice.');
    mysqli_stmt_bind_param($stmt, 'issiiiissssssssssssss',
        $user, $month, $issueDate, $units, $previous, $current, $units,
        $values['rate_per_unit'], $values['amount'], $values['rent_amount'], $values['maintenance'],
        $values['dues'], $values['total_amount'], $screenshot, $original, $thumbnail, $issueDate,
        $values['extra_charges'], $description, $invoiceReference, $rentMonth);
    if (!mysqli_stmt_execute($stmt)) throw new RuntimeException('Unable to save invoice.');
    $bill = mysqli_insert_id($conn);
    mysqli_stmt_close($stmt);
    if ($validated['final_bill'] ?? false) {
        accounting_event($conn, 'final_invoice', $user, $invoiceReference, ['bill_id'=>$bill,'period'=>$month]);
    }
    recalculate_bill_status($conn, 'electricity', $bill);

    $wallet = mysqli_fetch_assoc(accounting_query($conn, "SELECT advance_payment FROM users WHERE id=$user"))['advance_payment'];
    if (accounting_paise($wallet) > 0) {
        $reference = 'SYS_ADV_' . strtoupper(bin2hex(random_bytes(6)));
        allocate_bulk_payment($conn, $user, $wallet, 'Advance Wallet Auto-Deduction', $reference, $reference, null, true);
    }
    bill_notice_queue($conn,$user,$bill);
    return $bill;
}

function accounting_update_bill($conn, int $id, int $user, array $input, ?string $file = null): void {
    require_once __DIR__ . '/allocate_payment.php';
    accounting_atomic($conn, function () use ($conn, $id, $user, $input, $file) {
        accounting_query($conn, "SELECT id FROM users WHERE id=$user FOR UPDATE");
        $old = mysqli_fetch_assoc(accounting_query($conn, "SELECT * FROM electricity WHERE id=$id AND user_id=$user FOR UPDATE"));
        if (!$old) throw new RuntimeException('Invoice not found for this resident.');
        if (mysqli_num_rows(accounting_query($conn, "SELECT id FROM payments WHERE user_id=$user AND bill_id=$id AND bill_type IN ('electricity','elec_rent') LIMIT 1"))) throw new RuntimeException('An invoice with receipt history cannot be edited. Reverse/correct its accounting through an adjustment.');
        if (accounting_paise($old['dues'] ?? 0) !== 0) throw new RuntimeException('Historical carried dues must be reconciled before this invoice can change.');
        $input['bill_month'] = accounting_month($input['month']);
        if ($input['bill_month'] !== accounting_month($old['month'])) throw new RuntimeException('Invoice period cannot change.');
        $input['bill_date'] = $old['payment_date'] ?: substr($old['created_at'], 0, 10);
        $input['dues'] = 0;
        $v = accounting_validate_bill($conn, $user, $input, $old);
        $fields = [];
        foreach (['amount','rent_amount','maintenance','extra_charges','total_amount','rate_per_unit'] as $key) $fields[] = "$key=" . $v['values'][$key];
        $fields[] = 'previous_reading=' . (int)$input['previous_reading'];
        $fields[] = 'current_reading=' . (int)$input['current_reading'];
        $fields[] = 'units=' . $v['units'];
        $fields[] = 'units_consumed=' . $v['units'];
        $fields[] = "rent_month='" . $v['rent_month'] . "'";
        $fields[] = "extra_charges_desc='" . mysqli_real_escape_string($conn, $input['extra_charges_desc'] ?? '') . "'";
        if ($file !== null) $fields[] = "bill_file='" . mysqli_real_escape_string($conn, $file) . "'";
        accounting_query($conn, 'UPDATE electricity SET ' . implode(',', $fields) . " WHERE id=$id");
        recalculate_bill_status($conn, 'electricity', $id);
        accounting_event($conn, 'invoice_edited', $user, 'bill-' . $id, ['before'=>$old,'after'=>$v]);
    });
}

function accounting_adjust_paid_bill($conn, int $user, string $table, int $id, string $component, int $delta, string $reason, string $key): void {
    require_once __DIR__ . '/allocate_payment.php';
    if (!in_array($table, ['rent', 'electricity'], true)
        || !in_array($component, $table === 'rent' ? ['rent_amount'] : ['rent_amount', 'maintenance', 'extra_charges', 'amount'], true)
        || $delta === 0 || abs($delta) > 9999999999 || trim($reason) === '' || strlen($reason) > 500
        || !preg_match('/^[a-f0-9]{32}$/D', $key)) {
        throw new InvalidArgumentException('Enter a valid adjustment amount, component, and reason.');
    }
    accounting_atomic($conn, function () use ($conn, $user, $table, $id, $component, $delta, $reason, $key) {
        accounting_query($conn, "SELECT id FROM users WHERE id=$user FOR UPDATE");
        accounting_require_open_tenancy($conn,$user);
        $bill = mysqli_fetch_assoc(accounting_query($conn, "SELECT * FROM $table WHERE id=$id AND user_id=$user FOR UPDATE"));
        if (!$bill) throw new InvalidArgumentException('Invoice not found for this resident.');
        billing_require_open_period($conn,$bill['month']);
        $reference = "adjust-$table-$id-$key";
        $request = ['component'=>$component, 'delta_paise'=>$delta, 'reason'=>$reason];
        $prior = mysqli_fetch_assoc(accounting_query($conn, "SELECT detail FROM accounting_events WHERE user_id=$user AND event_type='invoice_adjustment' AND reference='$reference' LIMIT 1"));
        if ($prior) {
            if ((json_decode($prior['detail'], true)['request'] ?? null) !== $request) {
                throw new InvalidArgumentException('This adjustment reference has already been used.');
            }
            return;
        }
        $types = $table === 'rent' ? "'rent'" : "'electricity','elec_rent'";
        if (!mysqli_num_rows(accounting_query($conn, "SELECT id FROM payments WHERE user_id=$user AND bill_id=$id AND bill_type IN ($types) LIMIT 1"))) {
            throw new InvalidArgumentException('Use the invoice editor for an invoice without payment history.');
        }
        if (accounting_paise($bill['dues'] ?? 0) !== 0) {
            throw new InvalidArgumentException('Reconcile historical carried dues before adjusting this invoice.');
        }
        $totalField = $table === 'rent' ? 'rent_amount' : 'total_amount';
        $oldTotal = accounting_paise($bill[$totalField]);
        $oldComponent = accounting_paise($bill[$component]);
        $total = $oldTotal + $delta;
        $newComponent = $oldComponent + $delta;
        if ($newComponent < 0 || $total > 9999999999) throw new InvalidArgumentException('Adjustment would put the charge outside its valid range.');
        if ($total < accounting_bill_paid($conn, $user, $table, $id)) {
            throw new InvalidArgumentException('Credit exceeds the outstanding balance. This requires a separate refund or credit transfer.');
        }
        $fields = [$component . '=' . accounting_decimal($newComponent)];
        if ($component !== $totalField) $fields[] = $totalField . '=' . accounting_decimal($total);
        accounting_query($conn, "UPDATE $table SET " . implode(',', $fields) . " WHERE id=$id AND user_id=$user");
        recalculate_bill_status($conn, $table, $id);
        accounting_event($conn, 'invoice_adjustment', $user, $reference, [
            'request'=>$request,
            'before'=>['total_paise'=>$oldTotal, 'component_paise'=>$oldComponent],
            'after'=>['total_paise'=>$total, 'component_paise'=>$newComponent],
        ]);
    });
}
