<?php
if (!defined('RENTIVO_HOSTED') && ((PHP_SAPI !== 'cli-server' && !defined('RENTIVO_LOCAL_APACHE')) || getenv('RMS_ENV') !== 'development' || !getenv('RMS_LOCAL_OUTBOX'))) {
    http_response_code(404);
    exit;
}
require_once __DIR__.'/../website/backend/includes/workspace_directory.php';
require_once __DIR__.'/local_accounts.php';

function local_require_unregistered_email(string $email): void {
    // A completed activation is different from a reserved workspace whose
    // owner has not finished registration yet.
    $owner = workspace_registry()->prepare("SELECT 1 FROM provisioning p
        JOIN activation_codes a ON a.workspace='dev-'||p.slot
        WHERE LOWER(TRIM(p.email))=? AND a.redeemed_at IS NOT NULL LIMIT 1");
    $owner->execute([$email]);
    $registered = (bool)$owner->fetchColumn();
    $owner->closeCursor();

    $resident = local_routes()->prepare('SELECT 1 FROM resident_routes WHERE LOWER(TRIM(email))=? LIMIT 1');
    $resident->execute([$email]);
    $registered = $registered || (bool)$resident->fetchColumn();
    $resident->closeCursor();
    if ($registered) {
        throw new InvalidArgumentException('This email address is already registered. Please sign in with your existing account or use a different email address.');
    }
}

function local_mail_config(): string {
    return dirname(getenv('RMS_LOCAL_OUTBOX')).DIRECTORY_SEPARATOR.'smtp.json';
}

function local_send_code(string $email, string $code): void {
    require_once __DIR__.'/../website/libs/PHPMailer/Exception.php';
    require_once __DIR__.'/../website/libs/PHPMailer/SMTP.php';
    require_once __DIR__.'/../website/libs/PHPMailer/PHPMailer.php';
    $config = json_decode(file_get_contents(local_mail_config()), true, 8, JSON_THROW_ON_ERROR);
    $mail = new \PHPMailer\PHPMailer\PHPMailer(true);
    $mail->isSMTP();
    $mail->Timeout = 8;
    $mail->Host = $config['host'] ?? '';
    $mail->Port = (int)($config['port'] ?? 587);
    if (!filter_var($mail->Host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)) {
        throw new RuntimeException('Invalid SMTP host.');
    }
    if ($mail->Host === '127.0.0.1' && !defined('RENTIVO_HOSTED')) {
        $mail->SMTPAutoTLS = false;
    } else {
        if (!in_array($mail->Port,[465,587],true) || empty($config['username']) || empty($config['password'])) {
            throw new RuntimeException('Missing SMTP credentials.');
        }
        $mail->SMTPAuth = true;
        $mail->SMTPSecure = $mail->Port === 465 ? 'ssl' : 'tls';
        $mail->Username = $config['username'];
        $mail->Password = $config['password'];
    }
    $mail->setFrom($config['from'] ?? $mail->Username, 'MalikSync');
    $mail->addAddress($email);
    $mail->Subject = 'Verify your MalikSync email';
    $mail->Body = "Your MalikSync verification code is $code. It expires in 10 minutes.\n\nIf you did not request this code, ignore this email.";
    $mail->send();
}

function local_challenge(string $email, &$delivery = null, bool $recovery = false): string {
    $email = strtolower(trim($email));
    if (!filter_var($email,FILTER_VALIDATE_EMAIL) || strlen($email)>254) throw new InvalidArgumentException('Enter a valid email address.');
    if (!$recovery) local_require_unregistered_email($email);
    $id = bin2hex(random_bytes(20));
    $code = sprintf('%06d',random_int(0,999999));
    $path = getenv('RMS_LOCAL_OUTBOX').DIRECTORY_SEPARATOR.$id.'.txt';
    workspace_registry_write(function ($db) use ($email,$id,$code) {
        if (defined('RENTIVO_HOSTED')) {
            $peer = hash('sha256',$_SERVER['REMOTE_ADDR']);
            $db->prepare('DELETE FROM otp_requests WHERE issued<=?')->execute([time()-900]);
            $limit = $db->prepare('SELECT COUNT(*) FROM otp_requests WHERE peer=?');
            $limit->execute([$peer]);
            if ($limit->fetchColumn() >= 20) throw new InvalidArgumentException('Try again in 15 minutes.');
            $db->prepare('INSERT INTO otp_requests VALUES(?,?)')->execute([$peer,time()]);
        }
        $check = $db->prepare('SELECT COUNT(*) FROM verification WHERE email=? AND issued>?');
        $check->execute([$email,time()-900]);
        if ($check->fetchColumn() >= 5) throw new InvalidArgumentException('Try again in 15 minutes.');
        $db->prepare('DELETE FROM verification WHERE issued<=?')->execute([time()-900]);
        $db->prepare('UPDATE verification SET attempts=5 WHERE email=?')->execute([$email]);
        $db->prepare('INSERT INTO verification(id,email,issued,digest) VALUES(?,?,?,?)')
            ->execute([$id,$email,time(),password_hash($code,PASSWORD_DEFAULT)]);
    });
    $delivery = (defined('RENTIVO_HOSTED') || is_file(local_mail_config())) ? 'email' : 'outbox';
    try {
        if ($delivery === 'email') {
            local_send_code($email,$code);
        } elseif (file_put_contents($path,"To: $email\nMalikSync verification: $code\nExpires in 10 minutes.\n",LOCK_EX) === false) {
            throw new RuntimeException('Local delivery failed.');
        }
    } catch (Throwable $error) {
        workspace_registry_write(function ($db) use ($id) {
            $db->prepare("UPDATE verification SET attempts=5,digest='' WHERE id=?")->execute([$id]);
        });
        error_log('MalikSync verification delivery failed: '.get_class($error));
        throw new InvalidArgumentException('Code delivery failed. Please request a new code later.');
    }
    return $id;
}

function local_verify(string $id, string $code, bool $resident = false): array {
    $email = workspace_registry_write(function ($db) use ($id,$code,$resident) {
        $stmt = $db->prepare('SELECT * FROM verification WHERE id=? AND attempts<5 AND issued>?');
        $stmt->execute([$id,time()-600]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) return null;
        if (!password_verify($code,$row['digest'])) {
            $db->prepare('UPDATE verification SET attempts=attempts+1 WHERE id=?')->execute([$id]);
            return null;
        }
        $db->prepare('UPDATE verification SET attempts=5,digest=? WHERE id=?')->execute(['',$id]);
        if ($resident) return $row['email'];
        $db->prepare("INSERT INTO provisioning(email,challenge,verified) VALUES(?,?,?)
            ON CONFLICT(email) DO UPDATE SET challenge=excluded.challenge,verified=excluded.verified,ready=0")
            ->execute([$row['email'],$id,time()]);
        if (defined('RENTIVO_HOSTED')) hosted_provision($db,$row['email'],$id);
        return $row['email'];
    });
    if (!$email) throw new InvalidArgumentException('Invalid or expired code. Request a new code after five attempts.');
    $file = getenv('RMS_LOCAL_OUTBOX').DIRECTORY_SEPARATOR.$id.'.txt';
    if (is_file($file)) unlink($file);
    if ($resident) return ['email'=>$email];
    $db = workspace_registry();
    $query = $db->prepare('SELECT ready,activation FROM provisioning WHERE challenge=? AND email=?');
    if (!defined('RENTIVO_HOSTED')) set_time_limit(75);
    for ($i=0;$i<450;$i++) {
        $query->execute([$id,$email]);
        $row = $query->fetch(PDO::FETCH_ASSOC);
        $query->closeCursor();
        if ($row && $row['ready']==1) return ['url'=>workspace_find_signup($row['activation']),'activation_code'=>$row['activation']];
        if ($row && $row['ready']==2) throw new InvalidArgumentException('Account already registered. Sign in with your email and password.');
        usleep(100000);
    }
    throw new InvalidArgumentException('Workspace is still being prepared. Request a new verification code to resume.');
}
