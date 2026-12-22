<?php
require_once __DIR__ . '/../db.php';
require_once __DIR__ . '/../backend/includes/admin_recovery.php';
if (session_status() !== PHP_SESSION_ACTIVE) session_start();
header('Cache-Control: no-store');
$message = '';
$error = '';
$verify = false;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $verify = isset($_POST['complete']);
    try {
        if (!verifyCsrfToken($_POST['csrf'] ?? null)) throw new InvalidArgumentException('Reload the page and try again.');
        $username = is_string($_POST['username'] ?? null) ? trim($_POST['username']) : '';
        $id = auth_recovery_admin($conn, $username);
        if ($verify) {
            if (!$id) throw new InvalidArgumentException('The recovery code is invalid or expired. Request a new code.');
            $secret = is_string($_POST['code'] ?? null) ? strtolower(trim($_POST['code'])) : '';
            $password = is_string($_POST['password'] ?? null) ? $_POST['password'] : '';
            auth_complete_admin_reset($conn, $id, $secret, $password);
            $_SESSION = [];
            session_destroy();
            header('Location: login.php', true, 303);
            exit;
        }
        if ($id && ($secret = auth_issue_admin_reset($conn, $id))) {
            require_once __DIR__ . '/utils_mailer.php';
            send_password_reset_otp(getenv('RMS_ADMIN_RECOVERY_EMAIL'), $username, $secret);
        }
        $message = 'If recovery is configured for this account, a code will arrive by email.';
        $verify = true;
    } catch (InvalidArgumentException $failure) {
        $error = $failure->getMessage();
    } catch (Throwable $failure) {
        error_log('Admin recovery failed: ' . $failure->getMessage());
        $error = 'Recovery is temporarily unavailable.';
    }
}
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Admin password recovery</title>
    <link rel="icon" type="image/png" href="../assets/img/favicon.png?v=maliksync">
    <link rel="stylesheet" href="../assets/css/admin-design-system.css">
<link rel="stylesheet" href="../assets/css/scrollbars.css?v=1">
<link rel="stylesheet" href="../assets/css/admin-curves.css?v=2">
</head>
<body>
<main style="padding: 24px; max-width: 32rem; margin: auto">
    <img src="../assets/img/logo.png?v=maliksync" alt="MalikSync" width="48" height="48" style="display:block; width:48px; height:48px; object-fit:contain; border-radius:12px;">
    <h1>Admin password recovery</h1>
    <?php if ($message): ?><p role="status"><?= s($message) ?></p><?php endif; ?>
    <?php if ($error): ?><p role="alert"><?= s($error) ?></p><?php endif; ?>
    <form method="post">
        <input type="hidden" name="csrf" value="<?= s(getCsrfToken()) ?>">
        <p><label>Username <input name="username" autocomplete="username" required maxlength="50" value="<?= s($username ?? '') ?>"></label></p>
        <?php if ($verify): ?>
            <p><label>Recovery code <input name="code" autocomplete="one-time-code" maxlength="64" required></label></p>
            <p><label>New password <input type="password" name="password" autocomplete="new-password" minlength="12" required></label></p>
            <button name="complete" value="1" class="btn-primary" type="submit">Reset password</button>
        <?php else: ?>
            <button class="btn-primary" type="submit">Send recovery code</button>
        <?php endif; ?>
    </form>
    <p><a href="<?= $verify ? 'recover-password.php' : 'login.php' ?>"><?= $verify ? 'Request a new code' : 'Back to sign-in' ?></a></p>
</main>
</body>
</html>
