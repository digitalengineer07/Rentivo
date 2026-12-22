<?php
if (PHP_SAPI === 'apache2handler' && getenv('RMS_LOCAL_SHARED') && getenv('RMS_ENV') === 'development') {
    define('RENTIVO_LOCAL_APACHE', true);
}

function local_request_setting(string $key, string $value): void {
    if (defined('RENTIVO_LOCAL_APACHE')) {
        if (!apache_setenv($key,$value)) throw new RuntimeException('Request setup failed');
        return;
    }
    putenv("$key=$value");
}

// Canonicalize the browser hostname before a session is created. The directory
// and tenant handoffs share cookies on 127.0.0.1.
$appUrl = getenv('RMS_APP_URL') ?: '';
if ((PHP_SAPI === 'cli-server' || defined('RENTIVO_LOCAL_APACHE')) && getenv('RMS_ENV') === 'development' &&
    ($_SERVER['REMOTE_ADDR'] ?? '') === '127.0.0.1' &&
    $_SERVER['REQUEST_METHOD'] === 'GET' &&
    'http://'.($_SERVER['HTTP_HOST'] ?? '') === str_replace('127.0.0.1','localhost',$appUrl) &&
    preg_match('~^http://127\.0\.0\.1:[0-9]+$~D',$appUrl) &&
    str_starts_with($_SERVER['REQUEST_URI'] ?? '', '/') &&
    !preg_match('/[\r\n]/',$_SERVER['REQUEST_URI'])) {
    header('Location: '.$appUrl.$_SERVER['REQUEST_URI'],true,302);
    exit;
}
if (!defined('RENTIVO_HOSTED') && ((PHP_SAPI !== 'cli-server' && !defined('RENTIVO_LOCAL_APACHE')) || getenv('RMS_ENV') !== 'development' ||
    ($_SERVER['REMOTE_ADDR'] ?? '') !== '127.0.0.1' ||
    !in_array('http://'.($_SERVER['HTTP_HOST'] ?? ''), [
        getenv('RMS_APP_URL'), str_replace('127.0.0.1', '10.0.2.2', getenv('RMS_APP_URL'))
    ], true))) {
    http_response_code(403);
    exit;
}
$path = rawurldecode(parse_url($_SERVER['REQUEST_URI'],PHP_URL_PATH));
if (!preg_match('~^/[a-zA-Z0-9_./-]*$~D',$path) || str_contains($path,'/.') ||
    preg_match('~^/(backend|uploads|libs)/|credentials|^/(db|config|developer-photo-config)\.php|schema\.json~i',$path)) {
    http_response_code(403);
    exit;
}
function local_select_workspace(string $prefix): void {
    if (!preg_match('~^/t/([1-9][0-9]{0,8})$~D',$prefix,$parts)) {
        http_response_code(404);
        exit;
    }
    $slot = $parts[1];
    $base = getenv('RMS_LOCAL_SHARED');
    $file = "$base/rentivo-$slot.json";
    $hosted = defined('RENTIVO_HOSTED');
    $config = $hosted ? hosted_config((int)$slot) : null;
    if (!$base || ($hosted ? !$config : !is_file($file))) {
        http_response_code(404);
        exit;
    }
    $config ??= json_decode(file_get_contents($file),true,8,JSON_THROW_ON_ERROR);
    $root = getenv('RMS_APP_URL');
    $values = [
        'WORKSPACE'=>"dev-$slot", 'APP_URL'=>$root.$prefix, 'WORKSPACE_DIRECTORY_URL'=>$root,
        'DB_CONTEXT'=>$config['context'], 'WORKSPACE_PUBLISH_KEY'=>$config['publish'],
        'WORKSPACE_ACTIVATION_HASH'=>hash('sha256',$config['activation']),
        'WORKSPACE_ACTIVATION_EXPIRES_AT'=>$config['expires'],
        'LOCAL_ACTIVATION'=>$config['activation'], 'PAYMENT_SECRET'=>$config['signing'],
        'UPI_PAYEE'=>"development$slot@invalid", 'LOCAL_PAYEE_FILE'=>"$base/payee-$slot.json",
        'PROPERTY_NAME'=>"Local workspace $slot",
    ];
    if ($hosted) {
        $values['TENANT_ID'] = $slot;
        $values['UPI_PAYEE'] = $config['payee'] ?? '';
        $values['PROPERTY_NAME'] = $config['name'] ?? 'MalikSync';
    }
    foreach ($values as $key=>$value) local_request_setting("RMS_$key",$value);
}
$directory = !preg_match('~^(/t/([1-9][0-9]{0,8}))(/.*)$~D',$path,$route);
if (!$directory) {
    $prefix = $route[1];
    $path = $route[3];
    if (str_contains($path,'//') || preg_match('~^/(backend|uploads|libs)/|^/(db|config|developer-photo-config)\.php~i',$path)) {
        http_response_code(403);
        exit;
    }
    local_select_workspace($prefix);
    if (defined('RENTIVO_HOSTED') && in_array($path,['/register','/api/workspaces/mobile-signup.php'],true)) {
        define('RENTIVO_OWNER_SETUP',true);
    }
    if (defined('RENTIVO_HOSTED') && strcasecmp($path,'/api/workspaces/signup.php')===0) {
        http_response_code(404);
        exit;
    }
    if (!in_array($path, ['/api/admin/tenancies.php','/api/resident/ledger.php'], true)) {
        $sessionDir = getenv('RMS_LOCAL_SHARED').'/sessions-'.$route[2];
        if (!is_dir($sessionDir) && !mkdir($sessionDir,0700) && !is_dir($sessionDir)) {
            http_response_code(503);
            exit;
        }
        session_save_path($sessionDir);
        session_name('MalikDev'.$route[2]);
        session_set_cookie_params(['secure'=>defined('RENTIVO_HOSTED'),'path'=>$prefix.'/','httponly'=>true,'samesite'=>'Strict']);
    }
    $_SERVER['SCRIPT_NAME'] = $prefix.$path;
    $_SERVER['PHP_SELF'] = $prefix.$path;
}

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
if (!$directory && in_array($path, ['/login.php','/admin/login.php','/join','/register','/reset-admin','/reset-resident'], true) && isset($_POST['portal']) && ($path !== '/register' || isset($_POST['verify']))) {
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
    local_request_setting('RMS_UPI_PAYEE',$settings['payee']);
    local_request_setting('RMS_PROPERTY_NAME',$settings['name']);
}
if ($directory && !defined('RENTIVO_HOSTED') && !defined('RENTIVO_LOCAL_APACHE')) return false;
if ($path === '/hosted.php') { http_response_code(404); exit; }
if ($path === '/') $path = '/index.php';
$root = realpath(__DIR__.'/../website');
$target = realpath($root.$path);
if (!$target || !is_file($target) || !str_starts_with($target,$root.DIRECTORY_SEPARATOR)) {
    http_response_code(404);
    exit;
}
$ext = strtolower(pathinfo($target, PATHINFO_EXTENSION));
if ($ext === 'php') {
    $_SERVER['SCRIPT_FILENAME'] = $target;
    chdir(dirname($target));
    require $target;
    return true;
}
$types = ['js'=>'text/javascript','css'=>'text/css','png'=>'image/png','jpg'=>'image/jpeg',
    'jpeg'=>'image/jpeg','svg'=>'image/svg+xml','webp'=>'image/webp','ico'=>'image/x-icon',
    'woff2'=>'font/woff2','woff'=>'font/woff','ttf'=>'font/ttf','webmanifest'=>'application/manifest+json'];
if (!isset($types[$ext])) { http_response_code(404); exit; }
header('Content-Type: '.$types[$ext]);
readfile($target);
return true;
