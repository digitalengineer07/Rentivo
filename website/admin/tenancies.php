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
            case 'property':
                $name = trim($_POST['name']);
                $policy = $_POST['policy'];
                $fixed = $policy === 'fixed' ? accounting_paise($_POST['fixed']) : 0;
                if (!$name || strlen($name)>100 || !in_array($policy,['rent','combined','double','fixed'],true) ||
                    $fixed<0 || $fixed>9999999999) throw new InvalidArgumentException('Check the property and deposit.');
                $amount = accounting_decimal($fixed);
                $stmt = $conn->prepare('INSERT INTO properties(name,deposit_policy,fixed_deposit) VALUES(?,?,?)');
                $stmt->bind_param('sss',$name,$policy,$amount);
                if (!$stmt->execute()) throw new InvalidArgumentException('Unable to add property. Check for a duplicate name.');
                break;
            case 'unit':
                $property = (int)$_POST['property'];
                $room = filter_var($_POST['room'],FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>2147483647]]);
                if (!$room) throw new InvalidArgumentException('Enter a positive room number.');
                $stmt = $conn->prepare('INSERT INTO property_units(property_id,room_no) VALUES(?,?)');
                $stmt->bind_param('ii',$property,$room);
                if (!$stmt->execute()) throw new InvalidArgumentException('Check the property and unit number for duplicates.');
                break;
            case 'final':
                tenancy_final_invoice($conn,$id,$_POST);
                break;
            case 'collect':
                $receipt = payment_form_reference('EXIT-');
                accounting_atomic($conn, function () use ($conn,$id,$receipt) {
                    $resident = accounting_query($conn,"SELECT status FROM users WHERE id=$id FOR UPDATE")->fetch_assoc();
                    if (!$resident || $resident['status'] !== 'inactive') throw new InvalidArgumentException('Check the former resident.');
                    $due = accounting_balances($conn,$id)['net_paise'] - accounting_deposit_paid($conn,$id);
                    if ($due <= 0 || $due !== accounting_paise($_POST['received'])) {
                        throw new InvalidArgumentException('Balance changed. Review the statement first.');
                    }
                    allocate_bulk_payment($conn,$id,accounting_decimal($due),'Cash',$receipt,$receipt);
                });
                break;
            case 'settle':
                if (empty($_POST['confirmed'])) throw new InvalidArgumentException('Confirm the settlement.');
                tenancy_settle($conn,$id,(int)$_SESSION['admin_id'],$_POST['reference'],
                    accounting_paise($_POST['refund']),accounting_paise($_POST['applied']));
                break;
            default: throw new InvalidArgumentException('Choose an action.');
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
<link href="https://unpkg.com/boxicons@2.1.4/css/boxicons.min.css" rel="stylesheet">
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
<?php elseif ($refund < 0): ?>
<form method="post"><?= $csrf ?><input type="hidden" name="resident" value="<?= $id ?>">
<input type="hidden" name="payment_request_id" value="<?= payment_form_nonce() ?>">
<input type="hidden" name="received" value="<?= accounting_decimal(-$refund) ?>">
<label><input type="checkbox" required>Received ₹<?= accounting_decimal(-$refund) ?> in cash</label>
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
