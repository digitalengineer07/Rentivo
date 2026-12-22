<?php
// Required by the hosted front controller only.
function hosted_registry_setup(): void {
    $db = workspace_registry();
    $db->exec("CREATE TABLE IF NOT EXISTS verification(id TEXT PRIMARY KEY,email TEXT,issued INTEGER,digest TEXT,attempts INTEGER DEFAULT 0);
        CREATE INDEX IF NOT EXISTS verification_email ON verification(email,issued);
        CREATE TABLE IF NOT EXISTS provisioning(email TEXT PRIMARY KEY,challenge TEXT UNIQUE,verified INTEGER,
            slot INTEGER UNIQUE,activation TEXT,ready INTEGER DEFAULT 0);
        CREATE TABLE IF NOT EXISTS workspace_routes(workspace TEXT PRIMARY KEY,url TEXT NOT NULL,
            activation_hash TEXT UNIQUE NOT NULL,publish_hash TEXT NOT NULL,expires_at INTEGER NOT NULL);
        CREATE TABLE IF NOT EXISTS hosted_keys(slot INTEGER PRIMARY KEY, config TEXT NOT NULL);
        CREATE TABLE IF NOT EXISTS otp_requests(peer TEXT,issued INTEGER);
        CREATE INDEX IF NOT EXISTS otp_peer ON otp_requests(peer,issued)");
}

function hosted_config(int $slot): ?array {
    $q = workspace_registry()->prepare('SELECT config FROM hosted_keys WHERE slot=?');
    $q->execute([$slot]);
    $value = $q->fetchColumn();
    return $value === false ? null : json_decode($value,true,8,JSON_THROW_ON_ERROR);
}

function hosted_provision(PDO $db, string $email, string $challenge): void {
    $query = $db->prepare('SELECT slot FROM provisioning WHERE email=? AND challenge=?');
    $query->execute([$email,$challenge]);
    $slot = (int)$query->fetchColumn();
    $query->closeCursor();
    if (!$slot) {
        $slot = (int)$db->query('SELECT COALESCE(MAX(slot),0)+1 FROM provisioning')->fetchColumn();
    }
    $slug = "dev-$slot";
    $check = $db->prepare('SELECT 1 FROM landlord_directory WHERE workspace=?');
    $check->execute([$slug]);
    if ($check->fetchColumn()) throw new InvalidArgumentException('This workspace is already registered.');
    $q = $db->prepare('SELECT config FROM hosted_keys WHERE slot=?');
    $q->execute([$slot]);
    $prior = $q->fetchColumn();
    $q->closeCursor();
    if ($prior === false) {
        $settings = json_decode(file_get_contents(getenv('RMS_LOCAL_SHARED').'/provision.json'),true,8,JSON_THROW_ON_ERROR);
        if (!preg_match('/^[a-f0-9]{64}$/D',$settings['secret'] ?? '')) throw new RuntimeException('Missing provisioning key');
        // A retry after a successful MariaDB insert derives the same private context.
        $config = ['context'=>hash_hmac('sha256',"workspace:$slot",$settings['secret'])];
        mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
        $registry = new mysqli(getenv('RMS_DB_HOST'),$settings['user'],$settings['password'],
            getenv('RMS_DB_NAME'),(int)(getenv('RMS_DB_PORT') ?: 3306));
        $insert = $registry->prepare('INSERT INTO tenants(tenant_id,db_user,context_hash) VALUES(?,?,UNHEX(?))');
        $hash = hash('sha256',$config['context']);
        $insert->bind_param('iss',$slot,$slug,$hash);
        try {
            $insert->execute();
        } catch (mysqli_sql_exception $error) {
            if ($error->getCode() !== 1062) throw $error;
        }
        $registry->close();
        require_once __DIR__.'/../website/backend/includes/LocalRentivoConnection.php';
        $probe = new LocalRentivoConnection(getenv('RMS_DB_HOST'),getenv('RMS_DB_USER'),getenv('RMS_DB_PASSWORD'),
            getenv('RMS_DB_NAME'),(int)(getenv('RMS_DB_PORT') ?: 3306),$slot,$config['context']);
        if ($probe->query('SELECT 1 FROM admin LIMIT 1')->num_rows) throw new RuntimeException('Occupied workspace');
        $probe->close();
        $config['signing'] = bin2hex(random_bytes(32));
        $config['publish'] = bin2hex(random_bytes(32));
    } else {
        $config = json_decode($prior,true,8,JSON_THROW_ON_ERROR);
    }
    $config['activation'] = bin2hex(random_bytes(24));
    $config['expires'] = time()+900;
    $db->prepare('INSERT OR REPLACE INTO hosted_keys VALUES(?,?)')->execute([$slot,json_encode($config,JSON_THROW_ON_ERROR)]);
    $db->prepare('INSERT OR REPLACE INTO workspace_routes VALUES(?,?,?,?,?)')->execute([
        $slug,getenv('RMS_APP_URL')."/t/$slot",hash('sha256',$config['activation']),
        hash('sha256',$config['publish']),$config['expires']]);
    $db->prepare('UPDATE provisioning SET slot=?,activation=?,ready=1 WHERE email=? AND challenge=?')
        ->execute([$slot,$config['activation'],$email,$challenge]);
}


function workspace_registry_owner($conn,$name,$phone,$dob,$property,$location,$floors,$count,$email,$payee): array {
    $slot = (int)getenv('RMS_TENANT_ID');
    $lock = fopen(getenv('RMS_LOCAL_SHARED')."/owner-$slot.lock",'c');
    if (!$lock || !flock($lock,LOCK_EX)) throw new RuntimeException('Registration unavailable');
    try {
        $config = hosted_config($slot);
        if (!$config || !hash_equals($config['activation'],$_SESSION['activation'] ?? '') ||
            $config['expires']<=time() || $conn->query('SELECT 1 FROM admin LIMIT 1')->num_rows) {
            throw new InvalidArgumentException('Verify your email again.');
        }
        $config['payee'] = $payee;
        $config['name'] = $property;
        workspace_registry()->prepare('UPDATE hosted_keys SET config=? WHERE slot=?')
            ->execute([json_encode($config,JSON_THROW_ON_ERROR),$slot]);
        return register_owner_record($conn,$name,$phone,$dob,$property,$location,$floors,$count,$email);
    } finally {
        fclose($lock);
    }
}
