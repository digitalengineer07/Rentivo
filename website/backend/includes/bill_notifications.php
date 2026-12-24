<?php
require_once __DIR__.'/accounting_store.php';
require_once __DIR__.'/../../config.php';

// The application connection exposes only the current workspace's rows.
// Insert the resident alert and durable mail job in the invoice transaction.
function bill_notice_queue($conn, int $user, int $bill): void {
    $row = bill_notice_invoice($conn, $user, $bill);
    if (!$row) throw new RuntimeException('Missing invoice owner.');
    $due = accounting_invoice_due($conn, $user, 'electricity', $bill, $row['total_amount']);
    $message = 'Bill for '.$row['month'].'. Balance at issue: ₹'.format_inr(accounting_decimal($due)).'.';
    $stmt = $conn->prepare("INSERT INTO app_notifications (user_id,title,message,type) VALUES (?,'New Bill Assigned',?,'bill')");
    $stmt->bind_param('is', $user, $message);
    if (!$stmt->execute()) throw new RuntimeException('Could not record the bill notification.');
    accounting_event($conn, 'bill_email_queued', $user, "bill-email-$bill", [
        'bill_id'=>$bill, 'invoice'=>$row['bill_invoice_id'], 'notification_id'=>$stmt->insert_id,
        'recipient_hash'=>hash('sha256', trim((string)$row['email'])), 'due_paise'=>$due,
    ]);
}

function bill_notice_invoice($conn, int $user, int $bill): ?array {
    return accounting_query($conn, "SELECT b.bill_invoice_id,b.month,b.total_amount,u.name,u.email
        FROM electricity b JOIN users u ON u.id=b.user_id
        WHERE b.id=$bill AND b.user_id=$user")->fetch_assoc();
}

// The browser supplies only the failure it saw. Resolve the job in this workspace
// and check that exact failure again under lock before granting one extra send.
function bill_notice_retry_failed($conn, int $eventId): string {
    $failure = accounting_query($conn, "SELECT user_id,reference FROM accounting_events
        WHERE id=$eventId AND event_type='bill_email_failed'")->fetch_assoc();
    if (!$failure || !preg_match('/^bill-email-([1-9][0-9]*)$/D',$failure['reference'],$match)) {
        return 'stale';
    }
    return bill_notice_send($conn,(int)$failure['user_id'],(int)$match[1],null,$eventId);
}

// Each reference has an append-only history. Serialize claims on its first row,
// then release the database lock before calling SMTP. An interrupted send
// may already have reached the mailbox. Flag it instead of sending blindly.
function bill_notice_send($conn, int $user, int $bill, ?string $onlyRecipient = null, ?int $failedEventId = null): string {
    $ref = "bill-email-$bill";
    $manual = $failedEventId === null ? [] : ['manual_retry_of'=>$failedEventId];
    try {
        if ((int)accounting_query($conn,'SELECT @@in_transaction')->fetch_row()[0]) return 'queued';
        $job = accounting_atomic($conn, function () use ($conn,$user,$bill,$ref,$onlyRecipient,$failedEventId,$manual) {
            $events = accounting_query($conn, "SELECT id,event_type,detail FROM accounting_events
                WHERE reference='$ref' AND user_id=$user ORDER BY id FOR UPDATE");
            $first = $events->fetch_assoc();
            if (!$first || $first['event_type'] !== 'bill_email_queued') return 'missing';
            $original = json_decode($first['detail'],true,16,JSON_THROW_ON_ERROR);
            if ($onlyRecipient !== null && !hash_equals(hash('sha256',$onlyRecipient),$original['recipient_hash'])) {
                return 'skipped';
            }
            $last = $first;
            $attempts = 0;
            while ($next = $events->fetch_assoc()) {
                if ($next['event_type'] === 'bill_email_sending') $attempts++;
                $last = $next;
            }
            $state = json_decode($last['detail'],true,16,JSON_THROW_ON_ERROR);
            if ($manual) {
                if ($last['event_type'] !== 'bill_email_failed' || (int)$last['id'] !== $failedEventId) return 'stale';
            } elseif (!in_array($last['event_type'],['bill_email_queued','bill_email_retry','bill_email_sending'],true)) {
                return substr($last['event_type'],11);
            }
            if (($state['retry_at'] ?? 0) > time()) return 'queued';
            if ($last['event_type'] === 'bill_email_sending') {
                accounting_event($conn,'bill_email_review',$user,$ref,[
                    'attempt'=>$state['attempt'] ?? 0, 'reason'=>'interrupted_send',
                ]);
                return 'review';
            }
            $attempt = 1 + max($attempts, (int)($state['attempt'] ?? 0));
            $row = bill_notice_invoice($conn,$user,$bill);
            if (!$row || $bill !== $original['bill_id'] || $row['bill_invoice_id'] !== $original['invoice'] ||
                !hash_equals($original['recipient_hash'], hash('sha256',trim((string)$row['email'])))) {
                accounting_event($conn,'bill_email_cancelled',$user,$ref,$manual + ['reason'=>'invoice_or_recipient_changed']);
                return 'cancelled';
            }
            if ((!$manual && $attempt > 5) || !filter_var(trim((string)$row['email']),FILTER_VALIDATE_EMAIL)) {
                accounting_event($conn,'bill_email_failed',$user,$ref,$manual + [
                    'attempt'=>$attempt-1,'reason'=>!$manual && $attempt>5?'attempt_limit':'invalid_email'
                ]);
                return 'failed';
            }
            $due = accounting_invoice_due($conn,$user,'electricity',$bill,$row['total_amount']);
            accounting_event($conn,'bill_email_sending',$user,$ref,$manual + ['attempt'=>$attempt,'retry_at'=>time()+600,'due_paise'=>$due]);
            return [$row, $attempt, accounting_decimal($due)];
        });
        if (is_string($job)) return $job;
        [$row,$attempt,$amount] = $job;
        try {
            require_once __DIR__.'/../../admin/utils_mailer.php';
            $sent = send_new_bill_notification(trim($row['email']),$row['name'],$row['month'],$amount);
        } catch (Throwable $failure) {
            error_log('Bill mail transport failed: '.get_class($failure));
            $sent = false;
        }
        $status = $sent === null ? 'review' : ($sent ? 'sent' : (!$manual && $attempt < 5 ? 'retry' : 'failed'));
        $detail = $manual + ['attempt'=>$attempt];
        if ($sent === null) $detail['reason'] = 'smtp_confirmation_missing';
        if ($sent === false) $detail['reason'] = 'mail_transport_failed';
        if ($status === 'retry') $detail['retry_at'] = time() + 60 * (2 ** ($attempt-1));
        accounting_event($conn,'bill_email_'.$status,$user,$ref,$detail);
        return $status;
    } catch (Throwable $failure) {
        error_log("Bill mail pending for invoice $bill: ".get_class($failure));
        return 'queued';
    }
}

function bill_notice_pending($conn, ?string $onlyRecipient = null): mysqli_result {
    // Restrict local testing before LIMIT, so unrelated residents cannot block the test mailbox.
    $filter = '';
    if ($onlyRecipient !== null) {
        if (!filter_var($onlyRecipient,FILTER_VALIDATE_EMAIL)) throw new InvalidArgumentException('Invalid retry destination.');
        $digest = hash('sha256',$onlyRecipient);
        $filter = " AND EXISTS (SELECT 1 FROM accounting_events original
            WHERE original.user_id=e.user_id AND original.reference=e.reference
              AND original.event_type='bill_email_queued'
              AND JSON_VALUE(original.detail,'$.recipient_hash')='$digest')";
    }
    return accounting_query($conn, "SELECT e.reference,e.user_id FROM accounting_events e
        WHERE e.event_type IN ('bill_email_queued','bill_email_retry','bill_email_sending')
          AND COALESCE(JSON_VALUE(e.detail,'$.retry_at'),0) <= UNIX_TIMESTAMP()
          AND NOT EXISTS (SELECT 1 FROM accounting_events later WHERE later.reference=e.reference
              AND later.user_id=e.user_id AND later.id>e.id)
        $filter ORDER BY e.id LIMIT 20");
}

function bill_notice_retries($conn, ?string $onlyRecipient = null): array {
    $pending = bill_notice_pending($conn,$onlyRecipient);
    $results = [];
    while ($item = $pending->fetch_assoc()) {
        if (preg_match('/^bill-email-([0-9]+)$/D',$item['reference'],$m)) {
            $results[] = bill_notice_send($conn,(int)$item['user_id'],(int)$m[1],$onlyRecipient);
        }
    }
    return $results;
}
