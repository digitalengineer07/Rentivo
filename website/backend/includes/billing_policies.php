<?php
require_once __DIR__.'/accounting_store.php';

function billing_require_open_period($conn, string $month): void {
    $month = accounting_month($month);
    if (accounting_query($conn,"SELECT id FROM accounting_events WHERE event_type='period_close'
        AND reference>='$month' LIMIT 1 LOCK IN SHARE MODE")->num_rows) {
        throw new InvalidArgumentException('This period has been closed.');
    }
}

function billing_close_period($conn, string $month): void {
    require_once __DIR__.'/AccountingReconciler.php';
    $month = accounting_month($month);
    if ($month >= date('Y-m')) throw new InvalidArgumentException('Only completed months can be closed.');
    accounting_atomic($conn, function () use ($conn,$month) {
        $users = accounting_query($conn,"SELECT id,joining_date,move_out_date,status,billing_mode_source,rent_billing_mode FROM users ORDER BY id FOR UPDATE");
        billing_require_open_period($conn,$month);
        if (accounting_query($conn,"SELECT id FROM payment_notifications WHERE status='Pending' LIMIT 1 FOR UPDATE")->num_rows) {
            throw new InvalidArgumentException('Resolve pending claims before closing.');
        }
        $count = 0;
        foreach ($users as $user) {
            $id = (int)$user['id'];
            if ($user['status']==='active' && $user['billing_mode_source']==='self registration' && empty($user['rent_billing_mode'])) {
                throw new InvalidArgumentException("Complete billing setup for resident $id before closing the period.");
            }
            $start = substr($user['joining_date'] ?? '',0,7);
            $end = min($month,substr($user['move_out_date'] ?: $month,0,7));
            if ($start && $start <= $end) {
                $bills = accounting_query($conn,"SELECT month FROM electricity WHERE user_id=$id");
                $seen = [];
                foreach ($bills as $bill) $seen[accounting_month($bill['month'])] = true;
                for ($date = new DateTimeImmutable($start.'-01'); $date->format('Y-m') <= $end; $date=$date->modify('+1 month')) {
                    if (!isset($seen[$date->format('Y-m')])) throw new InvalidArgumentException("Complete billing for resident $id first.");
                }
            }
            if (!AccountingReconciler::reconcileRenter($conn,$id)['is_balanced']) throw new InvalidArgumentException("Reconcile resident $id first.");
            $count++;
        }
        accounting_event($conn,'period_close',0,$month,['residents'=>$count]);
    });
}

function billing_prorate(int $rent, string $joining): int {
    $date = new DateTimeImmutable($joining);
    $days = (int)$date->format('t');
    $occupied = $days - (int)$date->format('j') + 1;
    return intdiv($rent * $occupied + intdiv($days,2),$days);
}

function billing_terms($conn, array $user, string $month, int $previous): array {
    $month = accounting_month($month);
    $id = (int)$user['id'];
    $rentMonth = $user['rent_billing_mode']==='advance'
        ? (new DateTimeImmutable($month.'-01'))->modify('+1 month')->format('Y-m') : $month;
    $rent = accounting_paise($user['fixed_rent']);
    $events = accounting_query($conn,"SELECT event_type,reference,detail FROM accounting_events WHERE user_id=$id
        AND event_type IN ('rent_schedule','meter_change','joining_proration') ORDER BY reference,id");
    foreach ($events as $event) {
        $detail = json_decode($event['detail'],true,512,JSON_THROW_ON_ERROR);
        if ($event['event_type']==='meter_change' && $event['reference']===$month) $previous = $detail['opening'];
        if ($event['event_type']==='rent_schedule' && $event['reference'] <= $rentMonth) $rent = $detail['paise'];
        if ($event['event_type']==='joining_proration' && $event['reference']===$rentMonth) $rent = $detail['paise'];
    }
    return ['rent'=>accounting_decimal($rent),'previous'=>$previous,'month'=>$month,'rent_month'=>$rentMonth];
}

function billing_next($conn, array $user): array {
    $id = (int)$user['id'];
    $last = accounting_query($conn,"SELECT month,current_reading FROM electricity WHERE user_id=$id ORDER BY id DESC LIMIT 1")->fetch_assoc();
    $month = $last ? (new DateTimeImmutable(accounting_month($last['month']).'-01'))->modify('+1 month')->format('Y-m')
        : substr($user['joining_date'] ?: date('Y-m-d'),0,7);
    return billing_terms($conn,$user,$month,(int)($last['current_reading'] ?? $user['base_reading'])) + ['last_month'=>$last['month'] ?? null];
}

function billing_instruction($conn, int $id, string $action, array $input): void {
    require_once __DIR__.'/billing.php';
    $billId = accounting_atomic($conn,function () use ($conn,$id,$action,$input) {
        $user = accounting_query($conn,"SELECT * FROM users WHERE id=$id FOR UPDATE")->fetch_assoc();
        if (!$user || $user['status']!=='active' || !$user['rent_billing_mode']) throw new InvalidArgumentException('Choose an active resident with a billing mode.');
        $next = billing_next($conn,$user);
        $period = accounting_month($input['period'] ?? '');
        billing_require_open_period($conn,$period);
        if ($action==='rent_schedule') {
            $amount = accounting_paise($input['rent']);
            if ($amount < 1 || $amount > 9999999999 || $period < $next['rent_month'] || $period <= substr($user['joining_date'],0,7)) {
                throw new InvalidArgumentException('Choose a valid rent and an unbilled rent month after joining.');
            }
            accounting_event($conn,$action,$id,$period,['paise'=>$amount]);
            return;
        }
        if ($period !== $next['month']) throw new InvalidArgumentException('Next utilities period is '.$next['month'].'.');
        if ($action==='meter_change') {
            $opening = filter_var($input['opening'],FILTER_VALIDATE_INT,['options'=>['min_range'=>0,'max_range'=>2147483647]]);
            if ($opening===false || !$next['last_month'] || (string)$next['previous'] !== trim($input['closing'])) {
                throw new InvalidArgumentException('Bill the old meter through its closing reading first.');
            }
            if (accounting_query($conn,"SELECT id FROM accounting_events WHERE user_id=$id AND event_type='meter_change' AND reference='$period'")->num_rows) {
                throw new InvalidArgumentException('Meter replacement already recorded.');
            }
            accounting_event($conn,$action,$id,$period,['closing'=>$next['previous'],'opening'=>$opening]);
            return;
        }
        if ($action!=='reading' || $period >= date('Y-m') || accounting_paise($input['rate'])<=0) {
            throw new InvalidArgumentException('Enter a positive rate for a completed month.');
        }
        $bill = ['bill_month'=>$period,'bill_date'=>date('Y-m-d'),'current_reading'=>$input['reading'],
            'previous_reading'=>$next['previous'],'rate_per_unit'=>$input['rate'],'rent_amount'=>$next['rent'],
            'maintenance'=>$user['fixed_maintenance']];
        $validated = accounting_validate_bill($conn,$id,$bill);
        return accounting_post_generated_bill($conn,$id,date('F Y',strtotime($period.'-01')),$bill['bill_date'],
            $next['previous'],(int)$input['reading'],$validated,'','AUTO-'.bin2hex(random_bytes(10)));
    });
    if ($billId) bill_notice_send($conn,$id,$billId);
}
