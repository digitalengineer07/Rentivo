<?php
// Windows development only. No web entry point, migrations, provisioning or overdue reminders.
if (PHP_SAPI !== 'cli' || PHP_OS_FAMILY !== 'Windows' || getenv('RMS_ENV') === 'production') exit(1);
if ($argc !== 2 || !in_array($argv[1], ['--check','--run'], true)) exit(2);
ini_set('display_errors','0');
ini_set('zend.exception_ignore_args','1');
$check = $argv[1] === '--check';
$profile = getenv('LOCALAPPDATA');
if (!$profile) exit(3);
$dir = realpath($profile.'/MalikSync/development');
if (!$dir || !is_file($dir.'/backend.json') || !is_file($dir.'/smtp.json')) exit(3);
putenv('RMS_LOCAL_SHARED='.$dir);
putenv('RMS_ENV=development');
require_once __DIR__.'/../website/backend/includes/LocalRentivoConnection.php';
require_once __DIR__.'/../website/backend/includes/smtp_mailer.php';
require_once __DIR__.'/../website/backend/includes/bill_notifications.php';

try {
    $transport = rms_smtp_mailer($dir.'/smtp.json');
    $sender = $transport->From;
    if ($transport->Host !== 'smtp.hostinger.com' || $transport->Port !== 465 ||
        !$transport->SMTPAuth || $transport->Username !== $sender || !filter_var($sender,FILTER_VALIDATE_EMAIL)) {
        throw new RuntimeException('Unexpected development mail configuration.');
    }
    $service = json_decode(file_get_contents($dir.'/backend.json'),true,8,JSON_THROW_ON_ERROR);
    if (!preg_match('/^rentivo_app_[a-f0-9]{12}$/D',$service['user']) ||
        !preg_match('/^[a-f0-9]{48}$/D',$service['password'])) exit(3);
    $summary = ['workspaces'=>0,'eligible'=>0,'errors'=>0];
    foreach (glob($dir.'/rentivo-*.json') as $file) {
        if (!preg_match('/^rentivo-([1-9][0-9]{0,8})\.json$/D',basename($file),$match)) continue;
        $slot = (int)$match[1];
        $db = null;
        try {
            $cfg = json_decode(file_get_contents($file),true,8,JSON_THROW_ON_ERROR);
            if (empty($cfg['context'])) throw new RuntimeException('Missing context.');
            putenv("RMS_WORKSPACE=dev-$slot");
            putenv("RMS_APP_URL=http://127.0.0.1:8790/t/$slot");
            $db = new LocalRentivoConnection('127.0.0.1',$service['user'],$service['password'],'rentivo',3306,$slot,$cfg['context']);
            $db->set_charset('utf8mb4');
            ++$summary['workspaces'];
            if ($check) {
                $db->begin_transaction(MYSQLI_TRANS_START_READ_ONLY);
                $summary['eligible'] += bill_notice_pending($db,$sender)->num_rows;
                $db->rollback();
            } else {
                foreach (bill_notice_retries($db,$sender) as $status) {
                    ++$summary['eligible'];
                    $summary[$status] = ($summary[$status] ?? 0) + 1;
                }
            }
        } catch (Throwable $error) {
            ++$summary['errors'];
            fwrite(STDERR,"Workspace $slot check failed: ".get_class($error).PHP_EOL);
        } finally {
            if ($db) $db->close();
        }
    }
    echo json_encode($summary).PHP_EOL;
    exit($summary['errors'] || !$summary['workspaces'] || !empty($summary['failed']) ? 4 : 0);
} catch (Throwable $error) {
    fwrite(STDERR,'Local bill job unavailable: '.get_class($error).PHP_EOL);
    exit(5);
}
