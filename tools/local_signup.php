<?php
if (!defined('RENTIVO_HOSTED') && ((PHP_SAPI !== 'cli-server' && !defined('RENTIVO_LOCAL_APACHE')) || !isset($directory) || getenv('RMS_ENV') !== 'development')) {
    http_response_code(403);
    exit;
}
require_once __DIR__.'/../website/backend/includes/workspace_signup.php';
session_start(['cookie_httponly'=>true,'cookie_samesite'=>'Strict','use_strict_mode'=>true]);
header('Cache-Control: no-store');
$_SESSION['signup_csrf'] ??= bin2hex(random_bytes(32));
$error = '';
require_once __DIR__.'/local_accounts.php';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($_SESSION['signup_csrf'],(string)($_POST['csrf'] ?? ''))) {
        http_response_code(403);
        exit;
    }
    try {
        if ($directory) {
            require_once __DIR__.'/local_verification.php';
            if (isset($_POST['login'])) local_email_login();
            if (isset($_POST['recover'])) {
                $email = strtolower(trim($_POST['email'] ?? ''));
                $role = ($_POST['role'] ?? '') === 'resident' ? 'resident' : 'admin';
                $target = local_email_workspace($email,$role==='admin');
                $_SESSION['recovery_challenge'] = local_challenge($email,$delivery,true);
                $_SESSION['recovery_email'] = $email;
                $_SESSION['recovery_role'] = $role;
                $_SESSION['recovery_target'] = $target;
                $_SESSION['recovery_delivery'] = $delivery;
                unset($_SESSION['recovery_verified_until']);
                header('Location: /sign-in.php?mode=recover-verify',true,303);
                exit;
            }
            if (isset($_POST['recover_verify'])) {
                $verified = local_verify($_SESSION['recovery_challenge'] ?? '',trim($_POST['otp'] ?? ''),true,true);
                if (($verified['email'] ?? null)!==($_SESSION['recovery_email'] ?? '')) throw new InvalidArgumentException('Verification failed. Request a new code.');
                $_SESSION['recovery_verified_until'] = time()+600;
                unset($_SESSION['recovery_challenge']);
                header('Location: /sign-in.php?mode=recover-password',true,303);
                exit;
            }
            if (isset($_POST['recover_password'])) {
                if (($_SESSION['recovery_verified_until'] ?? 0)<=time()) throw new InvalidArgumentException('Verification expired. Request a new code.');
                if (($_POST['password'] ?? '')!==($_POST['confirm_password'] ?? '')) throw new InvalidArgumentException('Passwords do not match.');
                auth_new_password($_POST['password']);
                $target = $_SESSION['recovery_target'];
                $email = $_SESSION['recovery_email'];
                $role = $_SESSION['recovery_role'];
                unset($_SESSION['recovery_verified_until'],$_SESSION['recovery_target'],$_SESSION['recovery_email'],$_SESSION['recovery_role']);
                local_route($target,$role==='admin' ? '/reset-admin' : '/reset-resident',$email);
            }
            if (isset($_POST['create']) || isset($_POST['resend'])) {
                $email = isset($_POST['resend']) ? ($_SESSION['signup_email'] ?? '') : ($_POST['email'] ?? '');
                $_SESSION['challenge'] = local_challenge($email, $delivery);
                if (isset($_POST['create'])) $_SESSION['resident_signup'] = ($_POST['role'] ?? '') === 'resident';
                $_SESSION['signup_email'] = strtolower(trim($email));
                $_SESSION['delivery'] = $delivery;
                header('Location: /sign-in.php?mode=verify', true,303);
                exit;
            }
            if (isset($_POST['verify'])) {
                $resident = !empty($_SESSION['resident_signup']);
                $assignment = local_verify($_SESSION['challenge'] ?? '',trim($_POST['otp']),$resident);
                $email = $_SESSION['signup_email'];
                unset($_SESSION['challenge'], $_SESSION['signup_email'], $_SESSION['delivery']);
                if (!$resident) local_route($assignment['url'],'/register',$email);
                $_SESSION['join_email'] = $assignment['email'];
                $_SESSION['join_expiry'] = time()+900;
                header('Location: /sign-in.php?mode=details',true,303);
                exit;
            }
            if (isset($_POST['join']) && ($_SESSION['join_expiry'] ?? 0)>time()) {
                $match = workspace_lookup(trim($_POST['landlord'] ?? ''));
                if (!$match) throw new InvalidArgumentException('Landlord code not found. Check the code with your landlord and try again.');
                local_phone(trim($_POST['phone'] ?? ''));
                auth_new_password($_POST['password'] ?? '');
                local_route($match['url'],'/join',$_SESSION['join_email']);
            }
            throw new InvalidArgumentException('Please verify your email again.');
        } else {
        require_once __DIR__.'/../website/backend/includes/database_connection.php';
        $result = local_owner_signup(rms_database_connection());
        unset($_SESSION['activation'], $_SESSION['owner_email'], $_SESSION['owner_expiry']);
        $_SESSION['created_id'] = $result['id'];
        header('Location: '.getenv('RMS_APP_URL').'/register',true,303);
        exit;
        }
    } catch (InvalidArgumentException $e) {
        $error = $e->getMessage();
    } catch (mysqli_sql_exception $e) {
        $error = $e->getCode() === 30001 ? 'This email or phone number is already registered. Sign in or use different details.' : 'Account creation failed. Check your details.';
    } catch (Throwable $e) {
        error_log($e->getMessage());
        $error = 'Setup failed. Check the local server log.';
    }
}
$created = $_SESSION['created_id'] ?? null;
unset($_SESSION['created_id']);
define('LOCAL_ACCOUNT_PORTAL', true);
require __DIR__.'/../website/sign-in.php';
