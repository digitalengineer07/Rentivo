<?php
require_once __DIR__ . '/../db.php';
require_once __DIR__ . '/../backend/includes/enrollment.php';
session_start();
$admin = (int)($_SESSION['admin_id'] ?? 0);
if (!$admin || !isset($_SESSION['admin'])) {
    header('Location: login.php');
    exit;
}
header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');
$error = '';
$invite = null;
$code = null;
$residents = [];
try {
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (!verifyCsrfToken($_POST['csrf'] ?? null)) throw new InvalidArgumentException('Reload the page and try again.');
        $residentId = (int)($_POST['resident'] ?? 0);
        $invite = isset($_POST['reset_resident']) ? enrollment_reset($conn, $admin, $residentId) : enrollment_issue($conn, $admin, $residentId);
    }
    $code = enrollment_landlord_code($conn, $admin);
    $residents = mysqli_fetch_all(accounting_query($conn, "SELECT u.id,u.name,u.username FROM users u
        JOIN resident_enrollment e ON e.resident_id=u.id
        WHERE u.status='active' AND e.claimed_at IS NULL AND e.initial_fingerprint=SHA2(u.password,256)
        ORDER BY u.name,u.id"), MYSQLI_ASSOC);
    $activeResidents = mysqli_fetch_all(accounting_query($conn, "SELECT id,name,username FROM users WHERE status='active' ORDER BY name,id"), MYSQLI_ASSOC);
} catch (InvalidArgumentException $failure) {
    $error = $failure->getMessage();
} catch (Throwable $failure) {
    error_log('Resident invites unavailable: ' . $failure->getMessage());
    $error = 'Resident invites are unavailable. Check that the enrollment migration has been applied.';
}
$selected = (int)($_GET['resident'] ?? 0);
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Resident invites</title>
    <link rel="icon" type="image/png" href="../assets/img/favicon.png?v=maliksync">
    <link rel="stylesheet" href="../assets/css/admin-design-system.css">
<link rel="stylesheet" href="../assets/css/scrollbars.css?v=1">
</head>
<body>
<?php include __DIR__ . '/sidebar.php'; ?>
<main class="main">
    <h1>Resident invites</h1>
    <?php if ($error): ?><p role="alert"><?= s($error) ?></p><?php endif; ?>
    <?php if ($code): ?><p>Landlord ID <strong><?= s($code) ?></strong></p><?php endif; ?>
    <?php if ($invite): ?>
        <section>
            <h2>Share privately with <?= s($invite['username']) ?></h2>
            <p>Landlord ID <strong><?= s($invite['code']) ?></strong></p>
            <p>One-time invite code <code style="overflow-wrap:anywhere"><?= s($invite['token']) ?></code></p>
            <p>Send the resident your <a href="../activate-account.php">account setup page</a> and their sign-in username. The invite expires in 48 hours. Issuing a new invite replaces the previous one.</p>
        </section>
    <?php endif; ?>
    <?php if ($residents): ?>
        <form method="post">
            <input type="hidden" name="csrf" value="<?= s(getCsrfToken()) ?>">
            <label for="resident">Resident awaiting setup</label>
            <select name="resident" id="resident" required>
                <option value="">Choose a resident</option>
                <?php foreach ($residents as $resident): ?>
                    <option value="<?= (int)$resident['id'] ?>" <?= $selected === (int)$resident['id'] ? 'selected' : '' ?>>
                        <?= s($resident['name']) ?> (<?= s($resident['username']) ?>)
                    </option>
                <?php endforeach; ?>
            </select>
            <button type="submit" class="btn-primary">Issue invite</button>
        </form>
    <?php elseif (!$error): ?>
        <p>When adding a resident, choose the option to let them set their password using a private invite.</p>
    <?php endif; ?>
    <?php if (!empty($activeResidents)): ?>
        <form method="post">
            <h2>Reset resident access</h2>
            <p>Issuing a reset invite signs the resident out and disables the old password.</p>
            <input type="hidden" name="csrf" value="<?= s(getCsrfToken()) ?>">
            <label for="reset-resident">Resident</label>
            <select name="resident" id="reset-resident" required>
                <option value="">Choose a resident</option>
                <?php foreach ($activeResidents as $resident): ?>
                    <option value="<?= (int)$resident['id'] ?>"><?= s($resident['name']) ?> (<?= s($resident['username']) ?>)</option>
                <?php endforeach; ?>
            </select>
            <button type="submit" name="reset_resident" value="1" class="btn-primary">Issue reset invite</button>
        </form>
    <?php endif; ?>
</main>
</body>
</html>
