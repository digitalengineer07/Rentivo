<?php
if (PHP_SAPI !== 'cli-server' || getenv('RMS_ENV') !== 'development' ||
    ($_SERVER['REMOTE_ADDR'] ?? '') !== '127.0.0.1' ||
    !in_array('http://'.($_SERVER['HTTP_HOST'] ?? ''), [
        getenv('RMS_APP_URL'), str_replace('127.0.0.1', '10.0.2.2', getenv('RMS_APP_URL'))
    ], true)) {
    http_response_code(403);
    exit;
}
$path = rawurldecode(parse_url($_SERVER['REQUEST_URI'],PHP_URL_PATH));
if (!preg_match('~^/[a-zA-Z0-9_./-]*$~D',$path) || str_contains($path,'/.') ||
    preg_match('~^/(backend|uploads|libs)/|credentials|^/(db|config|developer-photo-config)\.php|schema\.json~i',$path)) {
    http_response_code(403);
    exit;
}
$directory = !getenv('RMS_WORKSPACE');
if ($path === '/api/workspaces/landlord-preview.php') {
    require __DIR__.'/local_landlord_preview.php';
    return true;
}
if ($directory && $path === '/api/workspaces/verify.php') {
    require_once __DIR__.'/local_verification.php';
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !str_starts_with($_SERVER['CONTENT_TYPE'] ?? '', 'application/json')) {
        http_response_code(405);
        exit;
    }
    try {
        $input = json_decode(file_get_contents('php://input',false,null,0,2048),true);
        $value = isset($input['email']) ? ['challenge'=>local_challenge($input['email'], $delivery), 'delivery'=>$delivery]
            : local_verify($input['challenge'] ?? '', $input['otp'] ?? '', ($input['role'] ?? '')==='resident');
        if (isset($value['email'])) {
            $grant = bin2hex(random_bytes(32));
            local_routes()->prepare('INSERT INTO mobile_signup_grants VALUES(?,?,?)')->execute([hash('sha256',$grant),$value['email'],time()+900]);
            $value = ['grant'=>$grant];
        }
        echo json_encode($value);
    } catch (Throwable $error) {
        http_response_code(400);
        echo json_encode(['message'=>$error instanceof InvalidArgumentException ? $error->getMessage() : 'Verification unavailable.']);
    }
    return true;
}
if (($directory && $path === '/api/workspaces/email-lookup.php') ||
    (!$directory && $path === '/api/workspaces/mobile-signup.php')) {
    require __DIR__.'/local_mobile_accounts.php';
    return true;
}
if ($directory && !in_array($path,['/api/workspaces/signup-directory.php','/api/workspaces/lookup.php'],true)
    && !str_starts_with($path,'/assets/')) {
    if (in_array($path, ['/', '/index.php'], true)) {
        if (isset($_GET['mode'])) {
            header('Location: /sign-in.php?mode='.rawurlencode((string)$_GET['mode']), true, 303);
            exit;
        }
        require __DIR__.'/../website/index.php';
        return true;
    }
    if ($path !== '/sign-in.php') { http_response_code(404); exit; }
    require __DIR__.'/local_signup.php';
    return true;
}
if (!$directory && in_array($path, ['/login.php','/admin/login.php','/join','/register'], true) && isset($_POST['portal']) && ($path !== '/register' || isset($_POST['verify']))) {
    require_once __DIR__.'/local_accounts.php';
    local_accept_route($path);
    chdir(dirname(__DIR__.'/../website'.$path));
    require __DIR__.'/../website'.$path;
    return true;
}
if (!$directory && $path === '/register') {
    require __DIR__.'/local_signup.php';
    return true;
}
$file = getenv('RMS_LOCAL_PAYEE_FILE');
if ($file && is_file($file)) {
    $settings = json_decode(file_get_contents($file),true,512,JSON_THROW_ON_ERROR);
    putenv('RMS_UPI_PAYEE='.$settings['payee']);
    putenv('RMS_PROPERTY_NAME='.$settings['name']);
}
return false;
