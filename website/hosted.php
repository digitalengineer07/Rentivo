<?php
// Route all requests here through the private hPanel deployment rewrite.
if (!defined('RENTIVO_FRONT_CONTROLLER')) { http_response_code(404); exit; }
ini_set('display_errors','0');
ini_set('log_errors','1');
umask(0077);
set_exception_handler(static function(Throwable $e): void {
    error_log('MalikSync hosted request: '.get_class($e).' at '.basename($e->getFile()).' line '.$e->getLine());
    http_response_code(503);
    echo 'Service temporarily unavailable.';
});
$private = dirname(__DIR__).'/rentivo-private';
$settings = json_decode(file_get_contents($private.'/portal.json'),true,8,JSON_THROW_ON_ERROR);
$origin = $settings['origin'] ?? '';
if (!preg_match('~^https://[a-z0-9.-]+$~D',$origin) ||
    ($_SERVER['HTTPS'] ?? '') !== 'on' || 'https://'.strtolower($_SERVER['HTTP_HOST'] ?? '') !== $origin) {
    http_response_code(403);
    exit;
}
define('RENTIVO_HOSTED',true);
require_once dirname(__DIR__).'/tools/hosted_signup.php';
require_once __DIR__.'/backend/includes/workspace_directory.php';
foreach (['DB_HOST','DB_NAME','DB_USER','DB_PASSWORD'] as $key) {
    if (empty($settings[$key])) throw new RuntimeException('Missing database configuration');
    putenv("RMS_$key=".$settings[$key]);
}
unset($settings);
foreach (['ENV'=>'production','APP_URL'=>$origin,'DB_MODE'=>'shared','LOCAL_SHARED'=>$private,
    'LOCAL_OUTBOX'=>$private.'/disabled','DIRECTORY_REGISTRY_FILE'=>$private.'/directory.sqlite',
    'LOCAL_INDEXED_DIRECTORY'=>'1','UPLOAD_DIR'=>$private.'/uploads','INDEXED_READS'=>'1'] as $key=>$value) {
    putenv("RMS_$key=$value");
}
if (!is_file($private.'/directory.sqlite')) throw new RuntimeException('Directory missing');
ini_set('session.cookie_secure','1');
ini_set('session.cookie_httponly','1');
ini_set('session.use_strict_mode','1');
session_save_path($private.'/sessions');
session_name('MalikPortal');
hosted_registry_setup();
require dirname(__DIR__).'/tools/local_router.php';
