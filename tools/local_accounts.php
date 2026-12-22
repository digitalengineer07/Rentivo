<?php
if (!defined('RENTIVO_HOSTED') && ((PHP_SAPI !== 'cli-server' && !defined('RENTIVO_LOCAL_APACHE')) || getenv('RMS_ENV') !== 'development')) {
    http_response_code(403);
    exit;
}
require_once __DIR__.'/../website/backend/includes/workspace_signup.php';

// Local servers have separate session stores. A one-use ticket carries only routing
// metadata. Passwords go straight through the browser's same-host POST redirect.
function local_routes(): PDO {
    $base = dirname(getenv('RMS_LOCAL_OUTBOX') ?: getenv('RMS_LOCAL_PAYEE_FILE'));
    $db = new PDO('sqlite:'.$base.'/routes.sqlite',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    $db->exec('CREATE TABLE IF NOT EXISTS tickets (
        digest TEXT PRIMARY KEY, target TEXT, path TEXT, email TEXT, expires INTEGER);
        CREATE TABLE IF NOT EXISTS resident_routes (
        email TEXT PRIMARY KEY, workspace TEXT NOT NULL, resident INTEGER NOT NULL);
        CREATE TABLE IF NOT EXISTS mobile_signup_grants (
        digest TEXT PRIMARY KEY, email TEXT NOT NULL, expires INTEGER NOT NULL)');
    return $db;
}

function local_route(string $url, string $path, string $email): void {
    if (defined('RENTIVO_HOSTED')) {
        if (!preg_match('~^'.preg_quote(getenv('RMS_APP_URL'),'~').'/t/[1-9][0-9]*$~D',$url)) throw new RuntimeException('Invalid workspace');
    } elseif (!preg_match('~^http://127\.0\.0\.1:[0-9]+/t/[1-9][0-9]*$~D',$url)) throw new RuntimeException('Invalid workspace');
    $ticket = bin2hex(random_bytes(32));
    $db = local_routes();
    $db->prepare('DELETE FROM tickets WHERE expires<=?')->execute([time()]);
    $db->prepare('INSERT INTO tickets VALUES(?,?,?,?,?)')->execute([
        hash('sha256',$ticket.$_POST['csrf']),$url,$path,$email,time()+60
    ]);
    setcookie('MalikRoute',$ticket,['path'=>'/','secure'=>defined('RENTIVO_HOSTED'),'httponly'=>true,'samesite'=>'Strict','expires'=>time()+60]);
    header('Location: '.$url.$path,true,307);
    exit;
}

function local_email_workspace(string $email, bool $admin): string {
    if ($admin) {
        $q = workspace_registry()->prepare("SELECT d.workspace FROM provisioning p
            JOIN landlord_directory d ON d.workspace='dev-'||p.slot WHERE p.email=?");
    } else {
        $q = local_routes()->prepare('SELECT workspace FROM resident_routes WHERE email=?');
    }
    $q->execute([$email]);
    $slug = $q->fetchColumn();
    $q->closeCursor();
    $entry = $slug === false ? null : workspace_signup_entry($slug);
    if (!$entry || !filter_var($email,FILTER_VALIDATE_EMAIL)) {
        workspace_admit_login('portal',hash('sha256','ip:'.auth_peer_ip()),hash('sha256','account:'.$email));
        throw new InvalidArgumentException('Check your email, password and account type.');
    }
    return workspace_directory_entry_url($entry);
}

function local_email_login(): void {
    $email = strtolower(trim($_POST['email'] ?? ''));
    $admin = ($_POST['role'] ?? '') === 'admin';
    local_route(local_email_workspace($email,$admin),$admin ? '/admin/login.php' : '/login.php',$email);
}

function local_resident_login_email(int $id): ?string {
    $stmt = local_routes()->prepare('SELECT email FROM resident_routes WHERE workspace=? AND resident=?');
    $stmt->execute([getenv('RMS_WORKSPACE'),$id]);
    $email = $stmt->fetchColumn();
    return $email === false ? null : $email;
}

function local_auth_username($conn, string $email, string $role): ?string {
    if ($role === 'admin') {
        $stmt = $conn->prepare('SELECT a.username FROM admin a
            LEFT JOIN landlord_profiles p ON p.admin_id=a.id
            LEFT JOIN mobile_owner_contacts m ON m.admin_id=a.id
            WHERE BINARY LOWER(TRIM(p.email))=BINARY ? OR
                (p.admin_id IS NULL AND BINARY LOWER(TRIM(m.email))=BINARY ?)');
        $stmt->bind_param('ss',$email,$email);
    } else {
        $route = local_routes()->prepare('SELECT resident FROM resident_routes WHERE email=? AND workspace=?');
        $route->execute([$email,getenv('RMS_WORKSPACE')]);
        $id = (int)$route->fetchColumn();
        $stmt = $conn->prepare('SELECT username FROM users WHERE id=? AND LOWER(TRIM(email))=?');
        $stmt->bind_param('is',$id,$email);
    }
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    return $row['username'] ?? null;
}

function local_accept_route(string $path): void {
    $db = local_routes();
    $digest = hash('sha256',($_COOKIE['MalikRoute'] ?? '').($_POST['csrf'] ?? ''));
    $q = $db->prepare('DELETE FROM tickets WHERE digest=? AND target=? AND path=? AND expires>? RETURNING email');
    $q->execute([$digest,getenv('RMS_APP_URL'),$path,time()]);
    $email = $q->fetchColumn();
    $q->closeCursor();
    if (!$email) { http_response_code(403); exit; }
    if ($path === '/register') {
        session_start(['cookie_httponly'=>true,'cookie_samesite'=>'Strict','use_strict_mode'=>true]);
        session_regenerate_id(true);
        $_SESSION['owner_email'] = $email;
        $_SESSION['owner_expiry'] = time()+900;
        $_SESSION['activation'] = getenv('RMS_LOCAL_ACTIVATION');
        header('Location: '.getenv('RMS_APP_URL').'/register',true,303);
        exit;
    }
    global $conn;
    require_once __DIR__.'/../website/db.php';
    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
    $workspace = getenv('RMS_WORKSPACE');
    if (in_array($path,['/reset-admin','/reset-resident'],true)) {
        $role = $path==='/reset-admin' ? 'admin' : 'resident';
        $username = local_auth_username($conn,$email,$role);
        $result = 'reset-failed';
        if ($username) {
            try {
                $hash = auth_new_password($_POST['password'] ?? '');
                $table = $role==='admin' ? 'admin' : 'users';
                accounting_atomic($conn,function () use ($conn,$username,$table,$role,$hash) {
                    $stmt = $conn->prepare("SELECT id FROM $table WHERE username=? FOR UPDATE");
                    $stmt->bind_param('s',$username);
                    $stmt->execute();
                    $row = $stmt->get_result()->fetch_assoc();
                    if (!$row) throw new InvalidArgumentException('Account unavailable.');
                    $id = (int)$row['id'];
                    $extra = $role==='resident' ? ',must_change_password=0' : '';
                    $stmt = $conn->prepare("UPDATE $table SET password=?$extra WHERE id=?");
                    $stmt->bind_param('si',$hash,$id);
                    $stmt->execute();
                    auth_revoke_account($conn,$role,$id);
                    auth_audit($conn,'PASSWORD_RESET',$role,$id);
                });
                $registry = new PDO('sqlite:'.dirname(getenv('RMS_LOCAL_PAYEE_FILE')).'/directory.sqlite');
                $registry->prepare('DELETE FROM login_attempts WHERE workspace=? AND account_key=?')->execute([$workspace,hash('sha256','account:'.strtolower($username))]);
                $result = 'reset-complete';
            } catch (Throwable $failure) {
                error_log('Local password recovery failed: '.get_class($failure));
            }
        }
        header('Location: '.getenv('RMS_WORKSPACE_DIRECTORY_URL').'/sign-in.php?mode='.$result.($role==='resident'?'&role=resident':''),true,303);
        exit;
    }
    if ($path === '/join') {
        try {
            local_join_resident($conn,$db,$email,$workspace);
            $result = 'joined';
        } catch (InvalidArgumentException $e) {
            error_log('Resident enrollment validation failed');
            $result = 'unmatched';
        } catch (mysqli_sql_exception $e) {
            $result = $e->getCode() === 30001 ? 'duplicate-contact' : 'join-unavailable';
        } catch (Throwable $e) {
            error_log('Resident enrollment failed: '.get_class($e).' '.$e->getCode());
            $result = 'join-unavailable';
        }
        header('Location: '.getenv('RMS_WORKSPACE_DIRECTORY_URL').'/sign-in.php?mode='.$result,true,303);
        exit;
    }
    $username = local_auth_username($conn,$email,$path === '/admin/login.php' ? 'admin' : 'resident');
    if (!$username) {
        header('Location: '.getenv('RMS_WORKSPACE_DIRECTORY_URL').'/sign-in.php?mode=failed'.($path==='/login.php'?'&role=resident':''),true,303);
        exit;
    }
    if (session_status() !== PHP_SESSION_ACTIVE) session_start();
    // Switching accounts must not inherit the previous dashboard session.
    $_SESSION = [];
    session_regenerate_id(true);
    $_POST['username'] = $username;
    $_POST['csrf'] = getCsrfToken();
    define('LOCAL_EMAIL_LOGIN',true);
}

function local_join_resident($conn, PDO $db, string $email, string $workspace, ?string $grant = null): int {
    $code = workspace_landlord_id($_POST['landlord']);
    $phone = local_phone($_POST['phone']);
    $name = trim($_POST['name']);
    $room = trim($_POST['room']);
    $hash = auth_new_password($_POST['password']);
    if ($name === '' || mb_strlen($name)>100 || !preg_match('/^[0-9]{1,9}$/D',$room) || (int)$room < 1) {
        throw new InvalidArgumentException('Enter a full name and valid flat number.');
    }
    $db->beginTransaction();
    try {
        if ($grant !== null) {
            $consume = $db->prepare('DELETE FROM mobile_signup_grants WHERE digest=? AND email=? AND expires>?');
            $consume->execute([hash('sha256',$grant),$email,time()]);
            if ($consume->rowCount()!==1) throw new InvalidArgumentException('Verification expired. Request a new code.');
        }
        $id = accounting_atomic($conn,function () use ($conn,$db,$workspace,$email,$code,$name,$room,$phone,$hash) {
            $landlord = $conn->prepare('SELECT admin_id FROM landlord_codes WHERE BINARY code=? FOR UPDATE');
            $landlord->bind_param('s',$code);
            $landlord->execute();
            $owner = $landlord->get_result()->fetch_assoc();
            if (!$owner) throw new InvalidArgumentException('Landlord code not found.');
            $stmt = $conn->prepare("SELECT u.id,u.phone FROM users u JOIN resident_enrollment e ON e.resident_id=u.id
                WHERE LOWER(TRIM(u.email))=? AND u.room_no=? AND TRIM(u.name)=? AND u.status='active'
                AND e.claimed_at IS NULL AND BINARY e.initial_fingerprint=BINARY SHA2(u.password,256)
                AND (e.issued_by IS NULL OR e.expires_at>NOW())
                AND EXISTS (SELECT 1 FROM landlord_codes WHERE BINARY code=?) FOR UPDATE");
            $stmt->bind_param('ssss',$email,$room,$name,$code);
            $stmt->execute();
            $rows = $stmt->get_result();
            if ($rows->num_rows === 1 && local_phone(($row=$rows->fetch_assoc())['phone']) === $phone) {
                // Preserve the existing invite-based enrollment flow.
                $id = (int)$row['id'];
                $conn->query("UPDATE resident_enrollment SET claimed_at=NOW(),invite_hash=NULL WHERE resident_id=$id");
                $stmt = $conn->prepare('UPDATE users SET password=?,must_change_password=0 WHERE id=?');
                $stmt->bind_param('si',$hash,$id);
                $stmt->execute();
            } else {
                // A new account has its own identity and no existing tenancy or ledger.
                // The landlord sets billing terms after registration.
                $username = 'resident_'.bin2hex(random_bytes(12));
                $stmt = $conn->prepare("INSERT INTO users
                    (username,password,name,room_no,phone,email,status,must_change_password,
                    fixed_rent,fixed_maintenance,security_deposit,advance_payment,base_reading,
                    onboarding_completed,rent_billing_mode,billing_mode_source)
                    VALUES(?,?,?,?,?,?,'active',0,0,0,0,0,0,0,NULL,'self registration')");
                $stmt->bind_param('ssssss',$username,$hash,$name,$room,$phone,$email);
                $stmt->execute();
                $id = (int)$conn->insert_id;
                $admin = (int)$owner['admin_id'];
                $fingerprint = hash('sha256',$hash);
                $stmt = $conn->prepare('INSERT INTO resident_enrollment(resident_id,initial_fingerprint,issued_by,claimed_at) VALUES(?,?,?,NOW())');
                $stmt->bind_param('isi',$id,$fingerprint,$admin);
                $stmt->execute();
            }
            $db->prepare('INSERT INTO resident_routes VALUES(?,?,?)')->execute([$email,$workspace,$id]);
            auth_audit($conn,'EMAIL_ENROLLED','resident',$id);
            return $id;
        });
        $db->commit();
        return $id;
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
}

function local_phone(string $value): string {
    $phone = preg_replace('/[\s()-]/','',trim($value));
    if (!preg_match('/^(?:\+?91|0)?([0-9]{10})$/D',$phone,$m)) throw new InvalidArgumentException('Enter a ten-digit phone number.');
    return $m[1];
}

function local_owner_signup($conn): array {
    $email = $_SESSION['owner_email'] ?? '';
    $name = trim($_POST['name'] ?? '');
    $phone = local_phone($_POST['phone'] ?? '');
    $dob = $_POST['dob'] ?? '';
    $property = trim($_POST['property'] ?? '');
    $location = trim($_POST['location'] ?? '');
    $floors = filter_var($_POST['floors'] ?? '',FILTER_VALIDATE_INT);
    $count = filter_var($_POST['residents'] ?? '',FILTER_VALIDATE_INT);
    $date = DateTimeImmutable::createFromFormat('!Y-m-d',$dob);
    if (!filter_var($email,FILTER_VALIDATE_EMAIL) || ($_SESSION['owner_expiry'] ?? 0)<time()
        || !$date || $date->format('Y-m-d')!==$dob || $dob>=date('Y-m-d') || $dob<'1900-01-01'
        || !$name || !$property || !$location || strlen($name)>100 || strlen($property)>100 || strlen($location)>180
        || !$floors || $floors<1 || $floors>999 || $count===false || $count<0 || $count>1000000) {
        throw new InvalidArgumentException('Check your profile and property details. If verification expired, verify your email again.');
    }
    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
    if (defined('RENTIVO_HOSTED')) {
        $payee = trim($_POST['payee'] ?? '');
        if (!preg_match('/^[A-Za-z0-9._-]+@[A-Za-z0-9._-]+$/D',$payee) || strlen($payee)>100) {
            throw new InvalidArgumentException('Enter a valid UPI ID for rent payments.');
        }
        return workspace_registry_owner($conn,$name,$phone,$dob,$property,$location,$floors,$count,$email,$payee);
    }
    return register_owner_record($conn,$name,$phone,$dob,$property,$location,$floors,$count,$email);
}

function register_owner_record($conn,$name,$phone,$dob,$property,$location,$floors,$count,$email): array {
    return workspace_signup($conn,$_SESSION['activation'] ?? '', 'owner_'.bin2hex(random_bytes(8)),$_POST['password'],
        fn($admin,$hash,$code) => ['id'=>$code],
        function ($admin) use ($conn,$email,$name,$phone,$dob,$property,$location,$floors,$count) {
            $stmt = $conn->prepare('INSERT INTO properties(name) VALUES(?)');
            $stmt->bind_param('s',$property);
            $stmt->execute();
            $id = $conn->insert_id;
            $stmt = $conn->prepare('INSERT INTO landlord_profiles(admin_id,email,full_name,phone,birth_date,property_id,location,floors,resident_count) VALUES(?,?,?,?,?,?,?,?,?)');
            $stmt->bind_param('issssisii',$admin,$email,$name,$phone,$dob,$id,$location,$floors,$count);
            $stmt->execute();
        });
}
