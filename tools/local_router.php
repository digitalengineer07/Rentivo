<?php
if (PHP_SAPI !== 'cli-server' || getenv('RMS_ENV') !== 'development' ||
    ($_SERVER['REMOTE_ADDR'] ?? '') !== '127.0.0.1' ||
    'http://'.($_SERVER['HTTP_HOST'] ?? '') !== getenv('RMS_APP_URL')) {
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
if ($directory && !in_array($path,['/api/workspaces/signup-directory.php','/api/workspaces/lookup.php'],true)
    && !str_starts_with($path,'/assets/')) {
    if ($path !== '/') { http_response_code(404); exit; }
    require __DIR__.'/local_signup.php';
    return true;
}
if (!$directory && $path === '/register') {
    require __DIR__.'/local_signup.php';
    return true;
}
return false;
