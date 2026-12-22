<?php
if (PHP_SAPI!=='cli' || getenv('RMS_DB_HOST')!=='127.0.0.1' || (int)getenv('RMS_DB_PORT')<=3306) exit(1);
define('RENTIVO_HOSTED',true);
define('RENTIVO_OWNER_SETUP',true);
require 'tools/hosted_signup.php';
require 'tools/local_verification.php';
require_once 'website/backend/includes/database_connection.php';
hosted_registry_setup();
$db=workspace_registry();
$db->exec("INSERT INTO provisioning(email,slot) VALUES('reserved@example.test',1)");
$_SERVER['REMOTE_ADDR']='127.0.0.1';
foreach ([2,3] as $slot) {
    putenv('RMS_APP_URL=https://portal.example.test');
    $email="owner$slot@example.test";
    $id=bin2hex(random_bytes(20));
    $db->prepare('INSERT INTO verification(id,email,issued,digest) VALUES(?,?,?,?)')
        ->execute([$id,$email,time(),password_hash('123456',PASSWORD_DEFAULT)]);
    $verified=local_verify($id,'123456');
    assert($verified['url']==="https://portal.example.test/t/$slot");
    try { local_verify($id,'123456'); assert(false); } catch (InvalidArgumentException $e) {}
    $cfg=hosted_config($slot);
    foreach (['APP_URL'=>$verified['url'],'WORKSPACE'=>"dev-$slot",'TENANT_ID'=>$slot,'DB_CONTEXT'=>$cfg['context'],
        'WORKSPACE_DIRECTORY_URL'=>'https://portal.example.test','WORKSPACE_PUBLISH_KEY'=>$cfg['publish'],
        'WORKSPACE_ACTIVATION_HASH'=>hash('sha256',$cfg['activation']),'WORKSPACE_ACTIVATION_EXPIRES_AT'=>$cfg['expires'],
        'PAYMENT_SECRET'=>$cfg['signing'],'UPI_PAYEE'=>''] as $key=>$value) putenv("RMS_$key=$value");
    $path='/register';
    $conn=rms_database_connection();
    $_SESSION=['owner_email'=>$email,'owner_expiry'=>time()+900,'activation'=>$verified['activation_code']];
    $_POST=['name'=>'Example','property'=>"Court $slot",'location'=>'Delhi','phone'=>"987654321$slot",
        'dob'=>'1990-01-02','floors'=>3,'residents'=>8,'password'=>'Temporary-Test-42','payee'=>"owner$slot@upi"];
    $result=local_owner_signup($conn);
    assert(preg_match('/^[0-9]{6}$/D',$result['id']));
    assert(workspace_lookup($result['id'])['url']===$verified['url']);
    assert(local_email_workspace($email,true)===$verified['url']);
    assert(hosted_config($slot)['payee']==="owner$slot@upi");
    assert($conn->query('SELECT COUNT(*) FROM admin')->fetch_row()[0]==='1');
    try { local_owner_signup($conn); assert(false); } catch (InvalidArgumentException $e) {}
}
echo "Hosted OTP consumption, two automatic workspace registrations, code lookup and replay checks passed.\n";
