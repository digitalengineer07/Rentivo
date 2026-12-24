<?php
require_once __DIR__.'/../db.php';
session_start();
header('Cache-Control: private, no-store');
if (!isset($_SESSION['admin'],$_SESSION['admin_id']) || (int)$_SESSION['admin_id'] <= 0) {
    http_response_code(403);
    exit;
}
require_once __DIR__.'/../backend/includes/bill_delivery_report.php';

$deliveryIcons = ['sent'=>'check-double','pending'=>'time-five','failed'=>'error-circle','review'=>'show','cancelled'=>'block'];
$deliveryFilter = is_string($_GET['status'] ?? null) && isset($deliveryIcons[$_GET['status']]) ? $_GET['status'] : 'all';
$deliverySearch = is_string($_GET['q'] ?? null) ? trim($_GET['q']) : '';
if (strlen($deliverySearch)>400) { http_response_code(400); exit; }
$deliveryPage = max(1,(int)($_GET['page'] ?? 1));
$deliveryUrl = static function ($status,$page=1) use ($deliverySearch) {
    return 'email-delivery.php?'.http_build_query(array_filter(['status'=>$status,'q'=>$deliverySearch,'page'=>$page],
        static fn($value) => $value !== ''));
};
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrfToken($_POST['csrf'] ?? null)) { http_response_code(403); exit; }
    $failureId = filter_var($_POST['failure_id'] ?? null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
    if (!$failureId || ($_POST['confirm'] ?? '') !== 'retry') { http_response_code(400); exit; }
    try {
        $outcome = bill_notice_retry_failed($conn,$failureId);
    } catch (Throwable $failure) {
        error_log('Bill email retry unavailable: '.get_class($failure));
        $outcome = 'unknown';
    }
    $_SESSION['delivery_result'] = match ($outcome) {
        'sent' => 'The mail server accepted the bill email.',
        'failed' => 'Delivery failed again. Check the address and mail settings before retrying.',
        'review' => 'Delivery is uncertain. Check the mail log to avoid a duplicate.',
        'cancelled' => 'The invoice or recipient changed. No email was sent.',
        'stale' => 'This failure is no longer available to retry. No new email was sent.',
        default => 'Could not confirm delivery. Refresh the list before trying again.',
    };
    header('Location: '.$deliveryUrl($deliveryFilter,$deliveryPage),true,303);
    exit;
}
$deliveryFlash = $_SESSION['delivery_result'] ?? null;
unset($_SESSION['delivery_result']);
try {
    $delivery = bill_delivery_report($conn,$deliveryFilter,$deliverySearch,$deliveryPage);
    $deliveryPage = $delivery['page'];
} catch (Throwable $failure) {
    error_log('Bill email report unavailable: '.$failure->getMessage());
    http_response_code(503);
    $delivery = null;
}
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Email Delivery | MalikSync</title>
<link rel="stylesheet" href="../assets/css/admin-design-system.css">
<link rel="stylesheet" href="../assets/css/scrollbars.css">
<link rel="stylesheet" href="../assets/css/email-delivery.css">
</head>
<body>
<?php include __DIR__.'/sidebar.php'; ?>
<main class="main">
<?php include __DIR__.'/header.php'; ?>
<section class="owner-banner mail-banner">
    <div><h1>Email Delivery</h1><p>Track resident bill emails. Sent means the mail server accepted the message.</p></div>
    <a class="btn-outline" href="<?= s($deliveryUrl($deliveryFilter,$deliveryPage)) ?>"><i class="bx bx-revision"></i> Refresh</a>
</section>
<div class="bill-mail">
<?php if ($deliveryFlash): ?><p class="mail-flash" role="status"><?= s($deliveryFlash) ?></p><?php endif; ?>
<?php if (!$delivery): ?>
    <section class="panel" role="alert">The delivery history is unavailable. <a href="email-delivery.php">Try again</a></section>
<?php else: ?>
<nav aria-label="Filter by delivery status" class="mail-stats">
    <?php foreach ($deliveryIcons as $key=>$icon):
        if ($key==='cancelled' && !$delivery['counts'][$key] && $deliveryFilter!==$key) continue; ?>
        <a class="mail-<?= $key ?>" href="<?= s($deliveryUrl($key)) ?>" <?= $deliveryFilter===$key?'aria-current="page"':'' ?>>
            <i aria-hidden="true" class="bx bx-<?= $icon ?>"></i>
            <span><?= ucfirst($key) ?></span><strong><?= number_format($delivery['counts'][$key]) ?></strong>
        </a>
    <?php endforeach; ?>
</nav>
<section class="panel">
    <div class="mail-tools">
        <div><h2>Bill emails</h2>
            <a href="<?= s($deliveryUrl('all')) ?>" <?= $deliveryFilter==='all'?'aria-current="page"':'' ?>>All statuses (<?= number_format($delivery['counts']['all']) ?>)</a>
        </div>
        <form method="get" role="search">
            <input type="hidden" name="status" value="<?= $deliveryFilter ?>">
            <input type="search" name="q" aria-label="Search by resident, flat or invoice" placeholder="Name, flat or bill" maxlength="100" value="<?= s($deliverySearch) ?>">
            <button type="submit" class="mail-button">Search</button>
            <?php if ($deliverySearch!==''): ?><a href="email-delivery.php?status=<?= $deliveryFilter ?>">Clear</a><?php endif; ?>
        </form>
    </div>
    <?php if ($deliveryFilter==='review'): ?>
        <p class="mail-flash">The server may have received these emails. Retries are blocked to prevent duplicates.</p>
    <?php endif; ?>
    <?php if (!$delivery['rows']): ?>
        <div class="mail-empty">
            <i class="bx bx-envelope" aria-hidden="true"></i>
            <?php if ($deliveryFilter!=='all' || $deliverySearch!==''): ?>
                <h3>No matching emails</h3><a href="email-delivery.php">Show all bill emails</a>
            <?php else: ?>
                <h3>No bill emails yet</h3><p>Tracked emails appear here when you generate bills for residents.</p>
                <a href="bill-generator.php">Open bill generator</a>
            <?php endif; ?>
        </div>
    <?php else: ?>
    <div class="mail-grid mail-head" aria-hidden="true"><span>Resident</span><span>Invoice</span><span>Delivery</span><span>Last update</span><span></span></div>
    <?php foreach ($delivery['rows'] as $mail): ?>
        <article class="mail-grid mail-row">
            <div><strong><?= s($mail['name'] ?: 'Resident unavailable') ?></strong>
                <?php if ($mail['room_no']!==null): ?> · Flat <?= s($mail['room_no']) ?><?php endif; ?>
                <small><?= s($mail['recipient']) ?></small>
            </div>
            <div><strong><?= s($mail['invoice']) ?></strong><small><?= s($mail['period']) ?></small></div>
            <div><span class="mail-state mail-<?= $mail['delivery_state'] ?>"><?= ucfirst($mail['delivery_state']) ?></span>
                <small><?= s($mail['note']) ?></small>
            </div>
            <div><time datetime="<?= date('c',$mail['updated']) ?>"><?= date('d M Y, g:i a',$mail['updated']) ?></time>
                <small><?= $mail['attempts'] ?> attempt<?= $mail['attempts']===1?'':'s' ?></small>
            </div>
            <?php if ($mail['retryable']): ?>
                <button type="button" class="mail-button" data-failure="<?= (int)$mail['id'] ?>"
                    data-description="<?= s('Send '.$mail['invoice'].' to '.$mail['name'].' ('.$mail['recipient'].') using the current balance?') ?>">
                    <i class="bx bx-revision" aria-hidden="true"></i> Retry
                </button>
            <?php endif; ?>
        </article>
    <?php endforeach; ?>
    <nav class="mail-pages" aria-label="Delivery history pages">
        <?php if ($deliveryPage>1): ?><a rel="prev" href="<?= s($deliveryUrl($deliveryFilter,$deliveryPage-1)) ?>">Previous</a><?php endif; ?>
        <span>Page <?= $deliveryPage ?> of <?= $delivery['pages'] ?></span>
        <?php if ($deliveryPage<$delivery['pages']): ?><a rel="next" href="<?= s($deliveryUrl($deliveryFilter,$deliveryPage+1)) ?>">Next</a><?php endif; ?>
    </nav>
    <?php endif; ?>
</section>
<dialog id="retry-mail" aria-labelledby="retry-title" aria-describedby="retry-details">
    <h2 id="retry-title">Retry bill email?</h2>
    <p id="retry-details"></p>
    <form method="post">
        <input type="hidden" name="csrf" value="<?= s(getCsrfToken()) ?>">
        <input type="hidden" name="failure_id">
        <input type="hidden" name="confirm" value="retry">
        <button type="button" class="mail-button mail-cancel" autofocus>Cancel</button>
        <button type="submit" class="mail-button">Retry email</button>
    </form>
</dialog>
<script>
(() => {
    const dialog = document.getElementById('retry-mail');
    const form = dialog.querySelector('form');
    const submit = form.querySelector('[type=submit]');
    document.querySelectorAll('[data-failure]').forEach(button => button.addEventListener('click', () => {
        form.elements.failure_id.value = button.dataset.failure;
        document.getElementById('retry-details').textContent = button.dataset.description;
        dialog.showModal();
    }));
    dialog.querySelector('.mail-cancel').addEventListener('click', () => dialog.close());
    form.addEventListener('submit', () => {
        submit.disabled = true;
        submit.textContent = 'Sending…';
    });
})();
</script>
<?php endif; ?>
</div>
</main>
</body>
</html>
