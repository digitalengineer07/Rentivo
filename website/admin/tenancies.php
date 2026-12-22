<?php
require_once __DIR__.'/../db.php';
session_start();
if (!isset($_SESSION['admin'], $_SESSION['admin_id'])) {
    http_response_code(403);
    exit;
}
require_once __DIR__.'/../backend/includes/tenancies.php';
header('Cache-Control: private, no-store');
$error = '';
try {
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (!verifyCsrfToken($_POST['csrf'] ?? null)) {
            http_response_code(403);
            exit;
        }
        $id = (int)($_POST['resident'] ?? 0);
        switch ($_POST['action'] ?? '') {
            case 'close':
                if (empty($_POST['confirmed'])) throw new InvalidArgumentException('Confirm period closing.');
                billing_close_period($conn,$_POST['period']);
                break;
            case 'payee':
                $file = getenv('RMS_LOCAL_PAYEE_FILE');
                $name = trim($_POST['display_name']);
                $payee = trim($_POST['payee']);
                if (!$file || (PHP_SAPI !== 'cli-server' && !defined('RENTIVO_LOCAL_APACHE')) || getenv('RMS_ENV')!=='development' ||
                    !preg_match('/^[a-zA-Z0-9._-]{2,60}@invalid$/D',$payee) ||
                    !preg_match('/^[a-zA-Z0-9 ._-]{2,80}$/D',$name)) {
                    throw new InvalidArgumentException('Use a test address ending in @invalid and a valid display name.');
                }
                $temp = $file.'.'.bin2hex(random_bytes(8));
                if (!file_put_contents($temp,json_encode(['payee'=>$payee,'name'=>$name])) || !rename($temp,$file)) {
                    throw new RuntimeException('Unable to save payment settings.');
                }
                break;
            case 'collect':
                if (($_POST['confirmed'] ?? '') !== '1') throw new InvalidArgumentException('Confirm cash was received.');
                $receipt = payment_form_reference('EXIT-');
                accounting_atomic($conn, function () use ($conn,$id,$receipt) {
                    $resident = accounting_query($conn,"SELECT status,move_out_date FROM users WHERE id=$id FOR UPDATE")->fetch_assoc();
                    if (!$resident || $resident['status'] !== 'inactive') throw new InvalidArgumentException('Check the former resident.');
                    if (tenancy_pending_claim($conn,$id,true)) throw new InvalidArgumentException('Resolve pending payments before collecting a shortfall.');
                    $last = accounting_query($conn,"SELECT month FROM electricity WHERE user_id=$id ORDER BY id DESC LIMIT 1 FOR UPDATE")->fetch_assoc();
                    if (!$last || accounting_month($last['month']) !== substr($resident['move_out_date'],0,7)) {
                        throw new InvalidArgumentException('Complete departure billing before collecting a shortfall.');
                    }
                    $due = accounting_balances($conn,$id)['net_paise'] - accounting_deposit_paid($conn,$id);
                    if ($due <= 0 || $due !== accounting_paise($_POST['received'])) {
                        throw new InvalidArgumentException('Balance changed. Review the statement first.');
                    }
                    allocate_bulk_payment($conn,$id,accounting_decimal($due),'Cash',$receipt,$receipt);
                });
                break;
            default:
                tenancy_action($conn,$_POST,(int)$_SESSION['admin_id']);
        }
        header('Location: tenancies.php',true,303);
        exit;
    }
} catch (InvalidArgumentException $e) {
    $error = $e->getMessage();
} catch (Throwable $e) {
    error_log($e->getMessage());
    $error = 'Unable to save. Review the ledger and workspace configuration.';
}
$csrf = '<input type="hidden" name="csrf" value="'.s(getCsrfToken()).'">';
$properties = accounting_query($conn,'SELECT * FROM properties ORDER BY name');
$units = tenancy_units($conn);
$former = accounting_query($conn,"SELECT u.id,u.name,u.room_no,u.move_out_date,p.name property_name,
    t.refunded,t.applied,t.refund_reference,t.created_at FROM users u
    LEFT JOIN property_units x ON x.id=u.unit_id LEFT JOIN properties p ON p.id=x.property_id
    LEFT JOIN tenancy_settlements t ON t.user_id=u.id WHERE u.status='inactive' ORDER BY u.move_out_date DESC");
?>
<!doctype html>
<html lang="en"><head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Properties &amp; Settlements | MalikSync</title>
<link rel="stylesheet" href="../assets/css/admin-design-system.css">
<link rel="stylesheet" href="../assets/css/scrollbars.css">
<style>
.portfolio {display:grid;gap:20px;align-content:start}
.portfolio form {display:flex;gap:14px;flex-wrap:wrap;align-items:end;margin-block:16px}
.portfolio label {display:grid;gap:6px;font-size:14px;max-width:100%}
.portfolio :is(input,select) {padding:10px;border:1px solid var(--border);border-radius:10px;color:var(--text-dark);background:var(--bg-main);max-width:100%}
.portfolio article {padding-block:18px;border-bottom:1px solid var(--border)}
.portfolio summary {cursor:pointer;font-weight:700;margin-block:12px}
</style></head><body>
<?php include __DIR__.'/sidebar.php'; ?>
<main class="main portfolio">
<h1>Properties &amp; settlements</h1>
<?php if ($error): ?><p role="alert"><?= s($error) ?></p><?php endif; ?>
<section class="panel">
<h2>Properties</h2>
<form method="post"><?= $csrf ?>
<label>Property name<input name="name" maxlength="100" required></label>
<label>Default deposit<select name="policy">
<option value="rent">One month of rent</option><option value="double">Two months of rent</option>
<option value="combined">Rent plus maintenance</option><option value="fixed">Fixed amount</option></select></label>
<label>Fixed amount (₹)<input name="fixed" type="number" min="0" step=".01" value="0"></label>
<button class="btn-primary" name="action" value="property">Add property</button>
</form>
<?php if ($properties->num_rows): ?>
<form method="post"><?= $csrf ?>
<label>Property<select name="property"><?php foreach ($properties as $p): ?>
<option value="<?= (int)$p['id'] ?>"><?= s($p['name']) ?></option><?php endforeach; ?></select></label>
<label>Flat number<input required type="number" min="1" name="room"></label>
<button class="btn-primary" name="action" value="unit">Add unit</button>
<a class="btn-outline" href="add-renter.php">Add resident</a>
</form>
<?php endif; ?>
<div class="table-responsive"><table><thead><tr><th>Property</th><th>Unit</th><th>Current resident</th></tr></thead>
<tbody><?php foreach ($units as $unit): ?><tr><td><?= s($unit['name']) ?></td><td><?= (int)$unit['room_no'] ?></td><td><?= s($unit['occupant'] ?? 'Available') ?></td></tr><?php endforeach; ?></tbody></table></div>
</section>
<section class="panel"><h2>Billing controls</h2>
<?php $active = accounting_query($conn,"SELECT * FROM users WHERE status='active' ORDER BY name"); ?>
<?php foreach ($active as $person): $next=billing_next($conn,$person); ?>
<details><summary><?= s($person['name'].' · '.$person['room_no'].' · '.$next['month'].' · Rent ₹'.$next['rent']) ?></summary>
<?php $identity = $csrf.'<input type="hidden" name="resident" value="'.(int)$person['id'].'">'; ?>
<form method="post"><?= $identity ?>
<label>Effective rent month<input type="month" name="period" required value="<?= s($next['rent_month']) ?>"></label>
<label>New rent (₹)<input type="number" min=".01" step=".01" required name="rent"></label>
<button class="btn-primary" name="action" value="rent_schedule">Schedule rent</button></form>
<form method="post"><?= $identity ?>
<input type="hidden" name="period" value="<?= s($next['month']) ?>">
<label>Old meter closing<input name="closing" readonly value="<?= $next['previous'] ?>"></label>
<label>New meter opening<input name="opening" type="number" min="0" required></label>
<button class="btn-primary" name="action" value="meter_change">Record replacement</button></form>
<form method="post"><?= $identity ?>
<input type="hidden" name="period" value="<?= s($next['month']) ?>">
<label>Closing reading<input name="reading" type="number" min="<?= $next['previous'] ?>" required></label>
<label>Rate (₹)<input name="rate" type="number" min=".01" value="8" step=".01" required></label>
<button class="btn-primary" name="action" value="reading">Save reading &amp; bill <?= s($next['month']) ?></button></form>
</details><?php endforeach; ?>
<form method="post"><?= $csrf ?>
<label>Close through<input name="period" type="month" required></label>
<label><input type="checkbox" name="confirmed" required>Lock invoices and dated postings through this month permanently</label>
<button class="btn-outline" name="action" value="close">Reconcile &amp; close</button></form>
<?php if (getenv('RMS_LOCAL_PAYEE_FILE')): ?>
<form method="post"><?= $csrf ?>
<label>Workspace name<input name="display_name" required value="<?= s(HOUSE_NAME) ?>"></label>
<label>Test UPI ID<input name="payee" required value="<?= s(RMS_UPI_PAYEE) ?>"></label>
<button name="action" value="payee" class="btn-primary">Save test payee</button></form>
<?php endif; ?></section>
<section class="panel"><h2>Move-out statements</h2>
<?php if (!$former->num_rows): ?><p>No former residents.</p><?php endif; ?>
<?php foreach ($former as $row):
    $id = (int)$row['id']; ?>
<article><h3><?= s($row['name'].' · '.$row['property_name'].' / '.$row['room_no'].' · '.$row['move_out_date']) ?></h3>
<?php if ($row['created_at']): ?>
<p>Settled <?= s($row['created_at']) ?> · Applied ₹<?= s($row['applied']) ?> · Refunded ₹<?= s($row['refunded']) ?> <?= s($row['refund_reference']) ?></p>
<?php else:
    $balance = accounting_balances($conn,$id);
    $deposit = accounting_deposit_paid($conn,$id);
    $due = $balance['gross_paise'];
    $refund = $deposit + $balance['credit_paise'] - $due;
    $last = accounting_query($conn,"SELECT month FROM electricity WHERE user_id=$id ORDER BY id DESC LIMIT 1")->fetch_assoc();
?>
<p>Deposit ₹<?= accounting_decimal($deposit) ?> · Wallet ₹<?= accounting_decimal($balance['credit_paise']) ?> · Open invoices ₹<?= accounting_decimal($due) ?></p>
<?php if (!$last || accounting_month($last['month']) !== substr($row['move_out_date'],0,7)): ?>
<details><summary>Generate departure-month invoice</summary>
<form method="post"><?= $csrf ?><input type="hidden" name="resident" value="<?= $id ?>">
<label>Closing meter<input name="reading" type="number" required min="0"></label>
<label>Rate (₹)<input name="rate" type="number" min="0" step=".01" value="8" required></label>
<label>Agreed deductions (₹)<input type="number" name="charges" value="0" min="0" step=".01" required></label>
<label>Reason<input name="reason" maxlength="200"></label>
<button name="action" value="final" class="btn-primary">Issue final bill</button></form></details>
<?php elseif (tenancy_pending_claim($conn,$id)): ?>
<p><a href="payment-verifications.php">Review pending payments</a> before collecting or refunding money.</p>
<?php elseif ($refund < 0): ?>
<form method="post"><?= $csrf ?><input type="hidden" name="resident" value="<?= $id ?>">
<input type="hidden" name="payment_request_id" value="<?= payment_form_nonce() ?>">
<input type="hidden" name="received" value="<?= accounting_decimal(-$refund) ?>">
<label><input type="checkbox" name="confirmed" value="1" required>Received ₹<?= accounting_decimal(-$refund) ?> in cash</label>
<button class="btn-primary" name="action" value="collect">Record shortfall payment</button></form>
<?php else: ?>
<form method="post"><?= $csrf ?><input type="hidden" name="resident" value="<?= $id ?>">
<input type="hidden" name="applied" value="<?= accounting_decimal($due) ?>">
<input type="hidden" name="refund" value="<?= accounting_decimal($refund) ?>">
<label>Refund reference<input name="reference" <?= $refund ? 'required' : '' ?> maxlength="80"></label>
<label><input type="checkbox" name="confirmed" required>Apply ₹<?= accounting_decimal($due) ?> and confirm ₹<?= accounting_decimal($refund) ?> already refunded externally.</label>
<button class="btn-primary" name="action" value="settle">Record settlement</button></form>
<?php endif; endif; ?></article>
<?php endforeach; ?></section></main></body></html>
