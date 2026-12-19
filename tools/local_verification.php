<?php
if (PHP_SAPI !== 'cli-server' || getenv('RMS_ENV') !== 'development' || !getenv('RMS_LOCAL_OUTBOX')) {
    http_response_code(404);
    exit;
}
require_once __DIR__.'/../website/backend/includes/workspace_directory.php';

function local_challenge(string $email): string {
    $email = strtolower(trim($email));
    if (!filter_var($email,FILTER_VALIDATE_EMAIL) || strlen($email)>254) throw new InvalidArgumentException('Enter a valid email address.');
    $id = bin2hex(random_bytes(20));
    $code = sprintf('%06d',random_int(0,999999));
    $path = getenv('RMS_LOCAL_OUTBOX').DIRECTORY_SEPARATOR.$id.'.txt';
    workspace_registry_write(function ($db) use ($email,$id,$code,$path) {
        $check = $db->prepare('SELECT COUNT(*) FROM verification WHERE email=? AND issued>?');
        $check->execute([$email,time()-900]);
        if ($check->fetchColumn() >= 5) throw new InvalidArgumentException('Try again in 15 minutes.');
        $db->prepare('UPDATE verification SET attempts=5 WHERE email=?')->execute([$email]);
        $db->prepare('INSERT INTO verification(id,email,issued,digest) VALUES(?,?,?,?)')
            ->execute([$id,$email,time(),password_hash($code,PASSWORD_DEFAULT)]);
        if (file_put_contents($path,"To: $email\nMalikSync verification: $code\nExpires in 10 minutes.\n",LOCK_EX) === false) {
            throw new RuntimeException('Local delivery failed.');
        }
    });
    return $id;
}

function local_verify(string $id, string $code): array {
    $email = workspace_registry_write(function ($db) use ($id,$code) {
        $stmt = $db->prepare('SELECT * FROM verification WHERE id=? AND attempts<5 AND issued>?');
        $stmt->execute([$id,time()-600]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) return null;
        if (!password_verify($code,$row['digest'])) {
            $db->prepare('UPDATE verification SET attempts=attempts+1 WHERE id=?')->execute([$id]);
            return null;
        }
        $db->prepare('UPDATE verification SET attempts=5,digest=? WHERE id=?')->execute(['',$id]);
        $db->prepare("INSERT INTO provisioning(email,challenge,verified) VALUES(?,?,?)
            ON CONFLICT(email) DO UPDATE SET challenge=excluded.challenge,verified=excluded.verified,ready=0")
            ->execute([$row['email'],$id,time()]);
        return $row['email'];
    });
    if (!$email) throw new InvalidArgumentException('Invalid or expired code. Request a new code after five attempts.');
    $file = getenv('RMS_LOCAL_OUTBOX').DIRECTORY_SEPARATOR.$id.'.txt';
    if (is_file($file)) unlink($file);
    $db = workspace_registry();
    $query = $db->prepare('SELECT ready,activation FROM provisioning WHERE challenge=? AND email=?');
    for ($i=0;$i<120;$i++) {
        $query->execute([$id,$email]);
        $row = $query->fetch(PDO::FETCH_ASSOC);
        $query->closeCursor();
        if ($row && $row['ready']==1) return ['url'=>workspace_find_signup($row['activation']),'activation_code'=>$row['activation']];
        if ($row && $row['ready']==2) throw new InvalidArgumentException('Account already registered. Sign in with your Landlord ID.');
        usleep(100000);
    }
    throw new RuntimeException('Workspace is still being prepared. Request a new code to resume.');
}
