<?php
require_once __DIR__.'/../db.php';
session_start();
if (!isset($_SESSION['admin'],$_SESSION['admin_id'])) {
    http_response_code(403);
    exit;
}
require_once __DIR__.'/../backend/includes/resident_billing_setup.php';
header('Cache-Control: private, no-store');
$id = (int)($_GET['id'] ?? 0);
$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrfToken($_POST['csrf'] ?? null)) { http_response_code(403); exit; }
    try {
        resident_billing_setup($conn,$id,$_POST,(int)$_SESSION['admin_id']);
        header('Location: resident-billing-setup.php?saved=1',true,303);
        exit;
    } catch (InvalidArgumentException $e) {
        $error = $e->getMessage();
    } catch (Throwable $e) {
        error_log('Resident billing setup failed: '.$e->getMessage());
        $error = 'Billing setup could not be saved. Review the receipt and try again.';
    }
}
$pending = accounting_query($conn,"SELECT id,name,room_no,email FROM users WHERE status='active'
    AND billing_mode_source='self registration' AND rent_billing_mode IS NULL ORDER BY id DESC")->fetch_all(MYSQLI_ASSOC);
$selected = null;
foreach ($pending as $resident) if ((int)$resident['id'] === $id) $selected = $resident;
$value = static fn($key,$default='') => s($_POST[$key] ?? $default);
?>
<!doctype html><html lang="en"><head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Resident billing setup | MalikSync</title>
<link rel="stylesheet" href="../assets/css/admin-design-system.css">
<link rel="stylesheet" href="../assets/css/scrollbars.css">
<link href="https://unpkg.com/boxicons@2.1.4/css/boxicons.min.css" rel="stylesheet">
<style>
.setup-page{display:grid;gap:20px}
.setup-fields{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:18px;margin:20px 0}
.setup-fields label{display:grid;gap:7px;font-weight:600}
.setup-fields :is(input,select){min-width:0;width:100%;padding:12px;border:1px solid var(--border);background:var(--bg-main);color:var(--text-dark);border-radius:10px;font:inherit}
.setup-list{display:grid;gap:12px}.setup-row{display:flex;gap:16px;justify-content:space-between;align-items:center;padding:14px 0;border-bottom:1px solid var(--border)}
.setup-page p{color:var(--text-gray);margin:8px 0}
@media(max-width:620px){.setup-fields{grid-template-columns:1fr}.setup-row{align-items:flex-start;flex-direction:column}}
</style></head><body>
<?php include __DIR__.'/sidebar.php'; ?>
<main class="main setup-page">
<?php include __DIR__.'/header.php'; ?>
<section class="welcome"><h1>Resident billing setup</h1><p style="color:inherit">Confirm tenancy details for newly registered residents.</p></section>
<?php if ($error): ?><p role="alert" style="color:#dc2626"><?= s($error) ?></p><?php endif; ?>
<?php if (isset($_GET['saved'])): ?><p role="status">Billing setup saved successfully.</p><?php endif; ?>
<?php if ($selected): ?>
<section class="panel">
<h2><?= s($selected['name']) ?> · Flat <?= s($selected['room_no']) ?></h2>
<p><?= s($selected['email']) ?></p>
<form method="post">
<input type="hidden" name="csrf" value="<?= s(getCsrfToken()) ?>">
<div class="setup-fields">
<label>Monthly rent (₹)<input name="rent" type="number" min=".01" step=".01" required value="<?= $value('rent') ?>"></label>
<label>Maintenance (₹)<input name="maintenance" type="number" min="0" step=".01" required value="<?= $value('maintenance','0') ?>"></label>
<label>Security deposit target (₹)<input name="deposit" type="number" min="0" step=".01" required value="<?= $value('deposit') ?>"></label>
<label>Joining date<input name="joining" type="date" max="<?= date('Y-m-d') ?>" required value="<?= $value('joining') ?>"></label>
<label>Opening electricity meter reading<input name="meter" type="number" min="0" max="2147483647" step="1" required value="<?= $value('meter') ?>"></label>
<label>Joining payment actually received (₹)<input name="received" type="number" min="0" step=".01" required value="<?= $value('received','0') ?>"></label>
<label>Payment method<select name="method"><?php foreach (['Cash','UPI','Bank Transfer'] as $method): ?><option <?= ($_POST['method'] ?? '')===$method ? 'selected' : '' ?>><?= s($method) ?></option><?php endforeach; ?></select></label>
<label>Original receipt / transaction reference<input name="receipt" maxlength="100" value="<?= $value('receipt') ?>"></label>
</div>
<p>Enter only payment actually received. Deposit payments are saved as a liability. A full deposit plus first-month rent sets advance billing. Otherwise rent is payable in arrears.</p>
<button class="btn-primary" type="submit">Save billing setup</button>
</form></section>
<?php endif; ?>
<section class="panel"><h2>New residents awaiting setup (<?= count($pending) ?>)</h2>
<div class="setup-list">
<?php foreach ($pending as $resident): ?>
<article class="setup-row"><div><strong><?= s($resident['name']) ?></strong><p>Flat <?= s($resident['room_no']) ?> · <?= s($resident['email']) ?></p></div>
<a class="btn-primary" href="?id=<?= (int)$resident['id'] ?>">Set up billing</a></article>
<?php endforeach; ?>
<?php if (!$pending): ?><p>All new resident billing setups are complete.</p><?php endif; ?>
</div></section></main></body></html>
