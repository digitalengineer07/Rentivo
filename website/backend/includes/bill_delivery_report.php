<?php
require_once __DIR__.'/bill_notifications.php';

// Only the latest event determines status. Always use the original envelope
// to identify the bill, even if its invoice or resident has since been removed.
function bill_delivery_report($conn, string $filter, string $search, int $page): array {
    $source = "FROM (
        SELECT user_id,reference,MIN(id) AS first_id,MAX(id) AS last_id,
               SUM(event_type='bill_email_sending') AS attempts
        FROM accounting_events
        WHERE event_type IN ('bill_email_queued','bill_email_retry','bill_email_sending',
            'bill_email_sent','bill_email_review','bill_email_failed','bill_email_cancelled')
        GROUP BY user_id,reference
    ) jobs
    JOIN accounting_events q ON q.id=jobs.first_id AND q.event_type='bill_email_queued'
    JOIN accounting_events e ON e.id=jobs.last_id
    LEFT JOIN users u ON u.id=jobs.user_id
    LEFT JOIN electricity b ON b.id=JSON_VALUE(q.detail,'$.bill_id') AND b.user_id=jobs.user_id
    WHERE (?='' OR LOCATE(?,u.name)>0 OR LOCATE(?,u.room_no)>0 OR LOCATE(?,JSON_VALUE(q.detail,'$.invoice'))>0)";
    $status = "CASE e.event_type
        WHEN 'bill_email_sent' THEN 'sent'
        WHEN 'bill_email_failed' THEN 'failed'
        WHEN 'bill_email_review' THEN 'review'
        WHEN 'bill_email_cancelled' THEN 'cancelled'
        ELSE 'pending' END";
    $params = array_fill(0,4,$search);
    $summary = $conn->prepare("SELECT $status AS delivery_state,COUNT(*) AS total $source GROUP BY delivery_state");
    if (!$summary || !$summary->execute($params) || !($totals = $summary->get_result())) {
        throw new RuntimeException('Could not read delivery counts.');
    }
    $counts = ['sent'=>0,'pending'=>0,'failed'=>0,'review'=>0,'cancelled'=>0];
    foreach ($totals as $row) $counts[$row['delivery_state']] = (int)$row['total'];
    $counts['all'] = array_sum($counts);
    $pages = max(1,(int)ceil($counts[$filter]/20));
    $page = max(1,min($pages,$page));
    $offset = ($page-1)*20;
    if ($filter !== 'all') {
        $source .= " AND ($status)=?";
        $params[] = $filter;
    }
    $list = $conn->prepare("SELECT e.id,e.event_type,e.detail,UNIX_TIMESTAMP(e.created_at) AS updated,
        $status AS delivery_state,jobs.attempts,u.name,u.room_no,u.email,q.detail AS original,
        b.bill_invoice_id,b.month
        $source ORDER BY e.id DESC LIMIT 20 OFFSET $offset");
    if (!$list || !$list->execute($params) || !($records = $list->get_result())) {
        throw new RuntimeException('Could not read bill email history.');
    }
    $rows = [];
    foreach ($records as $row) {
        $original = json_decode($row['original'],true,16,JSON_THROW_ON_ERROR);
        $state = json_decode($row['detail'],true,16,JSON_THROW_ON_ERROR);
        $email = trim((string)$row['email']);
        $same = hash_equals($original['recipient_hash'],hash('sha256',$email));
        $invoice = $original['invoice'];
        $valid = $same && $invoice !== null && $row['bill_invoice_id'] === $invoice;
        $row['recipient'] = $same && $email !== '' ? $email : 'Original address unavailable';
        $row['invoice'] = $invoice ?: 'Bill #'.$original['bill_id'];
        $row['period'] = $valid ? $row['month'] : '';
        $row['retryable'] = $row['delivery_state']==='failed' && $valid && filter_var($email,FILTER_VALIDATE_EMAIL);
        $row['note'] = match ($row['event_type']) {
            'bill_email_sent' => 'Accepted by mail server',
            'bill_email_retry' => ($state['retry_at'] ?? 0)>time()
                ? 'Next attempt '.date('d M, g:i a',$state['retry_at']) : 'Waiting for automatic retry',
            'bill_email_sending' => 'Sending in progress',
            'bill_email_review' => 'Confirmation missing. Check the mail log.',
            'bill_email_failed' => !$valid ? 'Bill or address changed. Retry blocked.'
                : (!$row['retryable'] ? 'Check the resident’s email address.' : 'Send failed. Check the mail settings.'),
            'bill_email_cancelled' => 'Bill or address changed',
            default => 'Waiting to send',
        };
        $row['attempts'] = max((int)$row['attempts'],(int)($state['attempt'] ?? 0));
        $rows[] = $row;
    }
    return compact('counts','rows','pages','page');
}
