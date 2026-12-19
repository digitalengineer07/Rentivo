<?php
// admin/api_reconcile.php
require_once "../db.php";
session_start();

header('Content-Type: application/json');

require_once __DIR__ . '/../backend/includes/accounting.php';
if (!isset($_SESSION['admin'])) { http_response_code(403); exit(json_encode(['error'=>'Unauthorized'])); }
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); exit; }
$file = $_FILES['bank_statement'] ?? [];
if (($file['error'] ?? null) !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name']) || filesize($file['tmp_name']) > 5*1024*1024) {
    http_response_code(400); exit(json_encode(['error'=>'Upload a CSV of at most 5 MB.']));
}
try {
    $handle = fopen($file['tmp_name'], 'rb');
    $header = fgetcsv($handle, 0, ',', '"', '');
    if (!$header) throw new InvalidArgumentException('Missing CSV header.');
    $columns = [];
    $aliases = ['credit'=>['credit','credit amount','deposit','deposit amount','deposits','credit inr'],
        'date'=>['date','transaction date','value date','txn date','posting date'],
        'reference'=>['utr','utr no','utr number','reference','reference number','transaction id','ref no','reference no','utr reference','utr ref no','transaction reference']];
    foreach ($header as $i=>$label) {
        $label = trim(preg_replace('/[^a-z0-9]+/', ' ', strtolower($label)));
        foreach ($aliases as $field=>$names) if (in_array($label,$names,true)) {
            if (isset($columns[$field])) throw new InvalidArgumentException("Ambiguous $field column.");
            $columns[$field]=$i;
        }
    }
    if (count($columns)!==3) throw new InvalidArgumentException('Named credit, date and UTR/reference columns are required.');
    $rows = $conn->query("SELECT p.id,u.name,u.room_no,p.amount,p.transaction_id,p.created_at FROM payment_notifications p
        JOIN users u ON u.id=p.user_id WHERE p.status='Pending'");
    if (!$rows) throw new RuntimeException('Pending claims unavailable.');
    $claims = [];
    foreach ($rows as $claim) $claims[strtoupper(trim($claim['transaction_id']))][] = $claim;
    $bank = $matches = $review = [];
    $count = 0;
    while (($row = fgetcsv($handle, 0, ',', '"', '')) !== false) {
        $index = ++$count + 1;
        $credit = trim($row[$columns['credit']] ?? '');
        if ($credit === '' || $credit === '-') continue;
        try {
            if (str_contains($credit, ',') && !preg_match('/^\d{1,3}(?:,\d{3})+(?:\.\d{1,2})?$|^\d{1,2}(?:,\d{2})*,\d{3}(?:\.\d{1,2})?$/D',$credit)) {
                throw new InvalidArgumentException('Invalid credit grouping.');
            }
            $paise = accounting_paise(str_replace(',', '', $credit));
        }
        catch (InvalidArgumentException $e) { $review[]=['csv_row'=>$index,'reason'=>'Invalid credit']; continue; }
        if ($paise <= 0) continue;
        $ref = strtoupper(trim($row[$columns['reference']] ?? ''));
        $rawDate = trim($row[$columns['date']] ?? '');
        $date = '';
        foreach (['Y-m-d','d/m/Y','d-m-Y','d-M-Y'] as $format) {
            $parsed = DateTimeImmutable::createFromFormat('!' . $format,$rawDate);
            if ($parsed && $parsed->format($format) === $rawDate) { $date = $parsed->format('Y-m-d'); break; }
        }
        $bank[$ref][] = ['csv_row'=>$index,'bank_amount'=>accounting_decimal($paise),'date'=>$date];
    }
    fclose($handle);
    foreach ($bank as $ref=>$entries) foreach ($entries as $entry) {
        $candidates = $claims[$ref] ?? [];
        if ($ref === '' || count($entries)!==1 || count($candidates)!==1 || $entry['date']==='' ||
            accounting_paise($candidates[0]['amount'])!==accounting_paise($entry['bank_amount'])) {
            $review[] = $entry + ['reference'=>(string)$ref,'reason'=>'Missing, differing or ambiguous payment evidence'];
            continue;
        }
        $p=$candidates[0];
        $matches[]=$entry + ['csv_desc'=>(string)$ref,'resident'=>$p['name'].' (Room '.$p['room_no'].')',
            'sys_amount'=>$p['amount'],'sys_ref'=>$p['transaction_id'],'notification_id'=>(int)$p['id'],'submitted_at'=>$p['created_at']];
    }
    echo json_encode(['success'=>true,'rows_scanned'=>$count,'matches_found'=>count($matches),'matches'=>$matches,'manual_review'=>$review]);
} catch (InvalidArgumentException $e) {
    http_response_code(400); echo json_encode(['error'=>$e->getMessage()]);
} catch (Throwable $e) {
    http_response_code(503); echo json_encode(['error'=>'Reconciliation is temporarily unavailable.']);
}
