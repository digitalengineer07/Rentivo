<?php
require_once 'db.php';
require_once __DIR__ . '/backend/includes/auth_controls.php';
if (session_status() !== PHP_SESSION_ACTIVE) session_start();
getCsrfToken();
if (isset($_SESSION['user_id'])) {
    header('Location: renter/dashboard.php');
    exit;
}

$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        if (!verifyCsrfToken($_POST['csrf'] ?? null)) throw new InvalidArgumentException('Reload the page and try again.');
        $username = is_string($_POST['username'] ?? null) ? trim($_POST['username']) : '';
        $password = is_string($_POST['password'] ?? null) ? $_POST['password'] : '';
        if ($username === '' || strlen($username) > 150 || $password === '' || strlen($password) > 1024) {
            throw new InvalidArgumentException('Invalid Landlord ID or credentials');
        }
        $result = auth_login_attempt($conn, $username, 'resident', function () use ($conn, $username, $password) {
            $account = auth_verify_account($conn, $username, $password, 'resident');
            return $account ? ['user'=>$account] : null;
        });
        if (isset($result['user'])) {
            $account = $result['user'];
            $id = (int)$account['id'];
            session_regenerate_id(true);
            $_SESSION = ['csrf'=>bin2hex(random_bytes(32)), 'auth_fingerprint'=>auth_web_fingerprint($account['password'])];
            $_SESSION['username'] = $account['username'];
            $_SESSION['user_id'] = $id;
            $_SESSION['workspace_slug'] = TenantConnectionManager::workspaceSlug();
            $ip = mysqli_real_escape_string($conn, auth_peer_ip());
            if ($conn->query("INSERT INTO login_logs (user_id,user_type,ip_address,login_time) VALUES ($id,'renter','$ip',NOW())")) {
                $_SESSION['login_log_id'] = mysqli_insert_id($conn);
            }
            $conn->query("UPDATE users SET last_login=NOW() WHERE id=$id");
            $forced = mysqli_fetch_assoc(accounting_query($conn, "SELECT must_change_password FROM users WHERE id=$id"));
            if (!empty($forced['must_change_password'])) {
                $_SESSION['must_change_password'] = true;
                header('Location: renter/force-password.php');
                exit;
            }
            header('Location: renter/dashboard.php');
            exit;
        }
        if ($result['limited']) http_response_code(429);
        $error = 'Invalid Landlord ID or credentials';
    } catch (InvalidArgumentException $failure) {
        $error = $failure->getMessage();
    } catch (Throwable $failure) {
        error_log('Web sign-in failed: ' . $failure->getMessage());
        $error = 'Sign-in is temporarily unavailable.';
    }
}
if (defined('LOCAL_EMAIL_LOGIN')) {
    header('Location: '.getenv('RMS_WORKSPACE_DIRECTORY_URL').'/sign-in.php?mode='.(!empty($result['limited'])?'locked':'failed').'&role=resident',true,303);
    exit;
}
$isAdminLogin = false;
require __DIR__ . "/backend/includes/login_page.php";
