<?php
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/backend/includes/enrollment.php';
session_start();
header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');
$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        if (!verifyCsrfToken($_POST['csrf'] ?? null)) throw new InvalidArgumentException('Reload the page and try again.');
        $fields = ['landlord_code', 'invite_code', 'password', 'confirm_password'];
        foreach ($fields as $field) {
            if (!is_string($_POST[$field] ?? null)) throw new InvalidArgumentException('Complete all fields.');
        }
        if ($_POST['password'] !== $_POST['confirm_password']) throw new InvalidArgumentException('Passwords must match.');
        enrollment_claim($conn, $_POST['landlord_code'], $_POST['invite_code'], $_POST['password'],
            function (int $id) use ($conn) {
                auth_audit($conn, 'INVITE_REDEEMED', 'resident', $id);
            });
        header('Location: activate-account.php?complete=1', true, 303);
        $_SESSION['resident_activation_completed'] = true;
        exit;
    } catch (InvalidArgumentException $failure) {
        $error = $failure->getMessage();
    } catch (Throwable $failure) {
        error_log('Account setup failed: ' . $failure->getMessage());
        $error = 'Account setup is unavailable. Contact your landlord.';
    }
}
$complete = !empty($_SESSION['resident_activation_completed']) && isset($_GET['complete']);
unset($_SESSION['resident_activation_completed']);
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Set up resident account</title>
    <link rel="icon" type="image/png" href="assets/img/favicon.png?v=maliksync">
    <link rel="stylesheet" href="assets/css/admin-design-system.css">
    <style>
        main { max-width: 32rem; margin: 2rem auto; padding: 1rem; }
        label, input { display: block; width: 100%; }
        input { margin: .35rem 0 1rem; padding: .7rem; box-sizing: border-box; }
    </style>
<link rel="stylesheet" href="assets/css/scrollbars.css?v=1">
</head>
<body>
<main>
    <img src="assets/img/logo.png?v=maliksync" alt="MalikSync" width="48" height="48" style="display:block; width:48px; height:48px; object-fit:contain; border-radius:12px;">
    <h1>Set up your resident account</h1>
    <?php if ($complete): ?>
        <p>Your password is ready. Sign in with the username your landlord shared.</p>
        <a href="login.php">Resident sign-in</a>
    <?php else: ?>
        <p>Enter the landlord ID and one-time invite code your landlord sent you.</p>
        <?php if ($error): ?><p role="alert"><?= s($error) ?></p><?php endif; ?>
        <form method="post">
            <input type="hidden" name="csrf" value="<?= s(getCsrfToken()) ?>">
            <label for="landlord_code">Landlord ID</label>
            <input id="landlord_code" name="landlord_code" placeholder="7K4M2Q" maxlength="13" autocapitalize="characters" spellcheck="false" required>
            <label for="invite_code">One-time invite code</label>
            <input id="invite_code" name="invite_code" maxlength="48" autocomplete="off" spellcheck="false" required>
            <label for="password">Choose a password</label>
            <input id="password" name="password" type="password" autocomplete="new-password" minlength="12" required>
            <label for="confirm_password">Confirm password</label>
            <input id="confirm_password" name="confirm_password" type="password" autocomplete="new-password" minlength="12" required>
            <button type="submit" class="btn-primary">Set password</button>
        </form>
        <p><a href="login.php">Back to resident sign-in</a></p>
    <?php endif; ?>
</main>
</body>
</html>
