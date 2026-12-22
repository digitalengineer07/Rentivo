<?php
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../../includes/api_auth.php';
header('Cache-Control: no-store');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); exit; }
$data = json_decode(file_get_contents('php://input', false, null, 0, 4097), true);
$emailLogin = isset($data['email']) && (defined('RENTIVO_HOSTED') || (PHP_SAPI === 'cli-server' || defined('RENTIVO_LOCAL_APACHE')) && getenv('RMS_LOCAL_PAYEE_FILE') && getenv('RMS_ENV')==='development');
$username = $emailLogin ? strtolower(trim($data['email'])) : (is_string($data['username'] ?? null) ? trim($data['username']) : '');
$password = is_string($data['password'] ?? null) ? $data['password'] : '';
$role = $data['role'] ?? null;
if ($username === '' || strlen($username) > 150 || $password === '' || strlen($password) > 1024 ||
    !in_array($role, ['admin','resident'], true)) {
    http_response_code(400);
    echo json_encode(['status'=>'error','message'=>'Invalid Landlord ID or credentials']);
    exit;
}
try {
    $login = $username;
    if ($emailLogin) {
        require_once __DIR__.'/../../../../tools/local_accounts.php';
        $login = local_auth_username($conn,$username,$role) ?? '';
    }
    // Web and mobile attempts for a known account share its existing throttle bucket.
    $result = auth_login_attempt($conn, $login ?: $username, $role, function () use ($conn, $role, $login, $password) {
        $account = auth_verify_account($conn, $login, $password, $role);
        if (!$account) return null;
        $id = (int)$account['id'];
        if ($role === 'resident') accounting_query($conn, "UPDATE users SET last_login=NOW() WHERE id=$id");
        return api_issue_session($conn, $id, $role, $account['password']) +
            ['status'=>'success','user'=>['id'=>$id,'username'=>$account['username'],'role'=>$role]];
    });
    if (!isset($result['token'])) {
        http_response_code($result['limited'] ? 429 : 401);
        echo json_encode(['status'=>'error','message'=>$result['limited'] ? 'Too many sign-in attempts. Try again in 15 minutes.' : 'Check your email or username and password.']);
        exit;
    }
    echo json_encode($result);
} catch (Throwable $error) {
    error_log('Login failed internally: ' . $error->getMessage());
    http_response_code(503);
    echo json_encode(['status'=>'error','message'=>'Sign-in is temporarily unavailable.']);
}
