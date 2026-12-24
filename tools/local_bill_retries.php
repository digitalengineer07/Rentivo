<?php
// Windows development only. No web entry point, migrations, provisioning or overdue reminders.
if (PHP_SAPI !== 'cli' || PHP_OS_FAMILY !== 'Windows' || getenv('RMS_ENV') === 'production') exit(1);
if ($argc !== 2 || !in_array($argv[1], ['--check','--run','--fixture-run','--fixture-check'], true)) exit(2);
ini_set('display_errors','0');
ini_set('zend.exception_ignore_args','1');
$check = str_ends_with($argv[1],'check');
$fixture = str_starts_with($argv[1],'--fixture-');
$port = 3306;
$webPort = 8790;
if ($fixture) {
    // Tests must supply a disposable backend, never fall back to development.
    $port = (int)getenv('ACCOUNTING_TEST_PORT');
    $webPort = 18790;
    $temp = getenv('RMS_RETRY_FIXTURE_DIR');
    if (!$temp || $port < 1025 || $port > 65535 || in_array($port,[3306,3308],true)) exit(3);
    $dir = realpath($temp);
} else {
    $profile = getenv('LOCALAPPDATA');
    if (!$profile) exit(3);
    $dir = realpath($profile.'/MalikSync/development');
}
if (!$dir || !is_file($dir.'/backend.json') || !is_file($dir.'/smtp.json')) exit(3);
putenv('RMS_LOCAL_SHARED='.$dir);
putenv('RMS_ENV=development');
require_once __DIR__.'/../website/backend/includes/LocalRentivoConnection.php';
require_once __DIR__.'/../website/backend/includes/smtp_mailer.php';
require_once __DIR__.'/../website/backend/includes/bill_notifications.php';

try {
    $transport = rms_smtp_mailer($dir.'/smtp.json');
    if ($fixture) {
        if ($transport->Host !== '127.0.0.1' || $transport->SMTPAuth || $transport->From !== 'sender@example.test') exit(3);
    } elseif ($transport->Host !== 'smtp.hostinger.com' || $transport->Port !== 465 ||
        !$transport->SMTPAuth || $transport->Username !== $transport->From || !filter_var($transport->From,FILTER_VALIDATE_EMAIL)) {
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
            putenv("RMS_APP_URL=http://127.0.0.1:$webPort/t/$slot");
            $db = new LocalRentivoConnection('127.0.0.1',$service['user'],$service['password'],'rentivo',$port,$slot,$cfg['context']);
            $db->set_charset('utf8mb4');
            ++$summary['workspaces'];
            if ($check) {
                $db->begin_transaction(MYSQLI_TRANS_START_READ_ONLY);
                $summary['eligible'] += bill_notice_pending($db)->num_rows;
                $db->rollback();
            } else {
                foreach (bill_notice_retries($db) as $status) {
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
    exit($summary['errors'] || !$summary['workspaces'] || !empty($summary['failed']) || !empty($summary['review']) ? 4 : 0);
} catch (Throwable $error) {
    fwrite(STDERR,'Local bill job unavailable: '.get_class($error).PHP_EOL);
    exit(5);
}
