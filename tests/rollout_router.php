<?php
// Local test server only, locked to the restored database.
if (PHP_SAPI !== 'cli-server' || !preg_match('/^(?:renter_rollout_test|rms_rollout_test_[a-f0-9]{12})$/D', (string)getenv('RMS_DB_NAME'))) { http_response_code(503); exit; }
$path = rawurldecode(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH));
if (realpath($_SERVER['DOCUMENT_ROOT']) !== realpath(__DIR__ . '/../website')) { http_response_code(503); exit; }
if (preg_match('~(^|/)(\.|tests/|tools/|backend/|includes/|migrations/)|credentials\.php|/config\.php|/db\.php~', $path)) { http_response_code(403); exit; }
if (basename($path) === 'schema.json') { http_response_code(403); exit; }
if (preg_match('~^/uploads/(documents|aadhaar|agreements|bills|queries|meter_readings|profiles)(?:/|$)~i', $path)) {
    $_GET=[];
    require __DIR__.'/../website/view_document.php';
    return true;
}
return false;
