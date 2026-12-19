<?php
if (PHP_SAPI !== 'cli-server' || !isset($directory) || getenv('RMS_ENV') !== 'development') {
    http_response_code(403);
    exit;
}
require_once __DIR__.'/../website/backend/includes/workspace_signup.php';
session_start(['cookie_httponly'=>true,'cookie_samesite'=>'Strict','use_strict_mode'=>true]);
header('Cache-Control: no-store');
$_SESSION['signup_csrf'] ??= bin2hex(random_bytes(32));
$error = '';
if (!$directory && isset($_POST['handoff'])) {
    if (($_SERVER['HTTP_ORIGIN'] ?? '') !== getenv('RMS_WORKSPACE_DIRECTORY_URL') ||
        !hash_equals(getenv('RMS_WORKSPACE_ACTIVATION_HASH'),hash('sha256',$_POST['activation'] ?? ''))) {
        http_response_code(403);
        exit;
    }
    $_SESSION['activation'] = $_POST['activation'];
    header('Location: /register',true,303);
    exit;
}
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($_SESSION['signup_csrf'],(string)($_POST['csrf'] ?? ''))) {
        http_response_code(403);
        exit;
    }
    try {
        if ($directory) {
            require_once __DIR__.'/local_verification.php';
            if (isset($_POST['create']) || isset($_POST['resend'])) {
                $email = isset($_POST['resend']) ? ($_SESSION['signup_email'] ?? '') : ($_POST['email'] ?? '');
                $_SESSION['challenge'] = local_challenge($email, $delivery);
                $_SESSION['signup_email'] = $email;
                $_SESSION['delivery'] = $delivery;
                header('Location: /sign-in.php?mode=verify', true,303);
                exit;
            }
            if (isset($_POST['verify'])) {
                $assignment = local_verify($_SESSION['challenge'] ?? '',trim($_POST['otp']));
                unset($_SESSION['challenge'], $_SESSION['signup_email'], $_SESSION['delivery']);
            } elseif (isset($_POST['restart'])) {
                unset($_SESSION['challenge'], $_SESSION['signup_email'], $_SESSION['delivery']);
                header('Location: /sign-in.php?mode=create',true,303);
                exit;
            } else {
            $match = workspace_lookup(trim($_POST['landlord'] ?? ''));
            if (!$match) throw new InvalidArgumentException('Check your Landlord ID.');
            header('Location: '.$match['url'].(isset($_POST['join']) ? '/activate-account.php' : '/sign-in.php'),true,303);
            exit;
            }
        } else {
        require_once __DIR__.'/../website/backend/includes/database_connection.php';
        $result = workspace_signup(rms_database_connection(),$_SESSION['activation'] ?? '',
            trim($_POST['username']),$_POST['password'],fn($admin,$hash,$code)=>['id'=>$code]);
        unset($_SESSION['activation']);
        $_SESSION['created_id'] = $result['id'];
        header('Location: /register',true,303);
        exit;
        }
    } catch (InvalidArgumentException $e) {
        $error = $e->getMessage();
    } catch (Throwable $e) {
        error_log($e->getMessage());
        $error = 'Setup failed. Check the local server log.';
    }
}
$created = $_SESSION['created_id'] ?? null;
unset($_SESSION['created_id']);
define('LOCAL_ACCOUNT_PORTAL', true);
require __DIR__.'/../website/sign-in.php';
