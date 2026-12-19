<?php
if (PHP_SAPI !== 'cli') exit;
$simpleLogins = in_array('--simple-logins', $argv, true);
if ($simpleLogins) {
    putenv('RMS_DB_HOST=127.0.0.1');
    putenv('RMS_DB_PORT=3308');
}
$testDb = getenv('RMS_ROLLOUT_TEST_DB') ?: 'renter_rollout_test';
if (!preg_match('/^(?:renter_rollout_test|rms_rollout_test_[a-f0-9]{12})$/D', $testDb)) exit(2);
putenv('RMS_DB_NAME=' . $testDb);
require_once __DIR__ . '/../website/db.php';
require_once __DIR__ . '/../website/admin/allocate_payment.php';
if (mysqli_fetch_row(accounting_query($conn,'SELECT DATABASE()'))[0] !== $testDb) throw new RuntimeException('Test target mismatch.');
$suffix = bin2hex(random_bytes(5));
$password = $simpleLogins ? 'password' : bin2hex(random_bytes(20));
$hash = password_hash($password,PASSWORD_DEFAULT);
$admin = $simpleLogins ? 'testadmin' : 'rollout_admin_' . $suffix;
$stmt=mysqli_prepare($conn,'INSERT INTO admin(username,password) VALUES(?,?)');
mysqli_stmt_bind_param($stmt,'ss',$admin,$hash); mysqli_stmt_execute($stmt);
$residents=[];
foreach (['advance'=>'20000','arrears'=>'10000'] as $mode=>$amount) {
    $username = $simpleLogins
        ? ($mode === 'advance' ? 'testresident' : 'testarrears')
        : 'rollout_' . $mode . '_' . $suffix;
    $room = $mode === 'advance' ? 9901 : 9902;
    $stmt=mysqli_prepare($conn,"INSERT INTO users(username,password,name,room_no,fixed_rent,fixed_maintenance,security_deposit,joining_date,base_reading,status,must_change_password) VALUES(?,?,'Rollout Test',?,10000,500,10000,'2026-01-01',0,'active',0)");
    mysqli_stmt_bind_param($stmt,'ssi',$username,$hash,$room); mysqli_stmt_execute($stmt);
    $id=mysqli_insert_id($conn);
    accounting_onboarding($conn,$id,$amount,'Cash','fixture-'.$username,'fixture-'.$username);
    $residents[$mode]=['id'=>$id,'username'=>$username];
}
$paymentUsername = 'rollout_balance_' . $suffix;
$stmt = $conn->prepare("INSERT INTO users(username,password,name,room_no,fixed_rent,fixed_maintenance,security_deposit,
    joining_date,base_reading,status,must_change_password,rent_billing_mode)
    VALUES(?,?,'Payment Fixture',9903,100,0,0,'2026-01-01',0,'active',0,'arrears')");
$stmt->bind_param('ss', $paymentUsername, $hash);
if (!$stmt->execute()) throw new RuntimeException('Cannot create payment fixture.');
$paymentId = $conn->insert_id;
$formulaName = '=fixture';
$formulaStmt = $conn->prepare('UPDATE users SET name=? WHERE username=?');
$formulaStmt->bind_param('ss', $formulaName, $paymentUsername);
$formulaStmt->execute();
$paymentResident = ['username'=>$paymentUsername, 'id'=>$paymentId];
$securityResident = $residents['arrears']['id'];
$profileFile = "rms-test-$suffix.png";
$profiles = __DIR__ . '/../website/uploads/profiles';
if (!is_dir($profiles) && !mkdir($profiles, 0770, true)) throw new RuntimeException('Cannot create test profile folder.');
file_put_contents($profiles . '/' . $profileFile, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAACklEQVQIHWP4DwABAQEAG7buVgAAAABJRU5ErkJggg=='));
accounting_query($conn, "UPDATE users SET profile_pic='uploads/profiles/$profileFile', electricity_document='uploads/profiles/$profileFile' WHERE id=$securityResident");
accounting_query($conn, "INSERT INTO payment_notifications(user_id,bill_type,bill_id,amount,transaction_id,month,payment_method,sys_tx_id,status)
    VALUES($securityResident,'total',0,'1.00','test-rejected-$suffix','Total Balance','UPI','test-rejected-$suffix','Rejected')");
$security = ['profile'=>$profileFile,'dismiss_id'=>mysqli_insert_id($conn)];
file_put_contents(getenv('RMS_HTTP_FIXTURE_FILE') ?: __DIR__.'/../.rollout-backups/http-fixture.json',json_encode(['payment_resident'=>$paymentResident,'admin'=>$admin,'password'=>$password,'residents'=>$residents,'security'=>$security]));
echo "Synthetic HTTP fixtures created only in $testDb.\n";
