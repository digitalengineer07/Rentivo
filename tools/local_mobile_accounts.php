<?php
require_once __DIR__.'/local_accounts.php';
header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store');
try {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !str_starts_with($_SERVER['CONTENT_TYPE'] ?? '', 'application/json')) {
        http_response_code(405);
        exit;
    }
    $data = json_decode(file_get_contents('php://input',false,null,0,8193),true,16,JSON_THROW_ON_ERROR);
    $role = $data['role'] ?? '';
    if (!in_array($role,['admin','resident'],true)) throw new InvalidArgumentException('Choose an account type.');
    if ($directory) {
        $email = strtolower(trim($data['email'] ?? ''));
        echo json_encode(['url'=>local_email_workspace($email,$role==='admin')]);
        return;
    }
    require_once __DIR__.'/../website/backend/includes/database_connection.php';
    $conn = rms_database_connection();
    mysqli_report(MYSQLI_REPORT_ERROR|MYSQLI_REPORT_STRICT);
    $_POST = $data;
    if ($role==='admin') {
        $activation = $data['activation_code'] ?? '';
        $registry = new PDO('sqlite:'.dirname(getenv('RMS_LOCAL_PAYEE_FILE')).'/directory.sqlite');
        $stmt = $registry->prepare("SELECT email FROM provisioning WHERE 'dev-'||slot=? AND ready=1 AND activation=? AND verified>?");
        $stmt->execute([getenv('RMS_WORKSPACE'),$activation,time()-900]);
        $email = $stmt->fetchColumn();
        $stmt->closeCursor();
        if (!$email) throw new InvalidArgumentException('Verify your email first.');
        $_SESSION = ['owner_email'=>$email,'owner_expiry'=>time()+60,'activation'=>$activation];
        $result = local_owner_signup($conn);
    } else {
        $grant = $data['grant'] ?? '';
        if (!preg_match('/^[a-f0-9]{64}$/D',$grant)) throw new InvalidArgumentException('Verify your email first.');
        $db = local_routes();
        $stmt = $db->prepare('SELECT email FROM mobile_signup_grants WHERE digest=? AND expires>?');
        $stmt->execute([hash('sha256',$grant),time()]);
        $email = $stmt->fetchColumn();
        $stmt->closeCursor();
        if (!$email) throw new InvalidArgumentException('Verification expired. Request a new code.');
        local_join_resident($conn,$db,$email,getenv('RMS_WORKSPACE'),$grant);
        $result = ['status'=>'success'];
    }
    http_response_code(201);
    echo json_encode($result);
} catch (InvalidArgumentException $e) {
    http_response_code(400);
    echo json_encode(['message'=>$e->getMessage()]);
} catch (mysqli_sql_exception $e) {
    http_response_code($e->getCode()===30001 ? 409 : 503);
    echo json_encode(['message'=>$e->getCode()===30001 ? 'This email or phone number is already registered.' : 'Account setup unavailable. Please try again.']);
} catch (Throwable $e) {
    error_log('Mobile account setup failed: '.get_class($e));
    http_response_code(503);
    echo json_encode(['message'=>'Account setup unavailable. Please try again.']);
}
