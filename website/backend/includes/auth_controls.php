<?php
require_once __DIR__ . '/accounting_store.php';
require_once __DIR__ . '/workspace_directory_client.php';

function auth_new_password(string $password): string {
    $classes = preg_match('/[a-z]/', $password) + preg_match('/[A-Z]/', $password)
        + preg_match('/[0-9]/', $password) + preg_match('/[^A-Za-z0-9\s]/', $password);
    if (strlen($password) < 12 || strlen($password) > 72 || strpos($password, "\0") !== false || $classes < 2) {
        throw new InvalidArgumentException('Use 12–72 password bytes with at least two character types.');
    }
    return password_hash($password, PASSWORD_BCRYPT, ['cost'=>12]);
}

function auth_verify_account($conn, string $username, string $password, string $role): ?array {
    if (!in_array($role, ['admin','resident'], true)) return null;
    $table = $role === 'admin' ? 'admin' : 'users';
    $status = $role === 'admin' ? '' : ',status';
    $stmt = mysqli_prepare($conn, "SELECT id,username,password$status FROM $table WHERE username=?");
    if (!$stmt) throw new RuntimeException('Unable to prepare login.');
    mysqli_stmt_bind_param($stmt, 's', $username);
    if (!mysqli_stmt_execute($stmt)) throw new RuntimeException('Unable to read account.');
    $rows = mysqli_stmt_get_result($stmt);
    $account = mysqli_num_rows($rows) === 1 ? mysqli_fetch_assoc($rows) : null;
    $hash = $account['password'] ?? '$2y$12$ZWN3WQxmLE6o6Ot8X46DtuYINbNSNsxXcxydFEdChHb/aHpYCTZZC';
    if (!password_verify($password, $hash) || !$account || ($role === 'resident' && $account['status'] !== 'active')) return null;
    return $account;
}

function auth_revoke_account($conn, string $role, int $id): void {
    if (!in_array($role, ['admin','resident'], true)) throw new InvalidArgumentException('Invalid role.');
    accounting_query($conn, "UPDATE auth_refresh_sessions SET consumed_at=COALESCE(consumed_at,NOW()) WHERE account_id=$id AND role='$role'");
    accounting_query($conn, "UPDATE api_sessions SET revoked_at=NOW() WHERE account_id=$id AND role='$role' AND revoked_at IS NULL");
}

function auth_change_password($conn, string $role, int $id, string $current, string $new): void {
    if (!in_array($role, ['admin','resident'], true)) throw new InvalidArgumentException('Invalid role.');
    $table = $role === 'admin' ? 'admin' : 'users';
    accounting_atomic($conn, function () use ($conn, $role, $id, $current, $new, $table) {
        $row = mysqli_fetch_assoc(accounting_query($conn, "SELECT password FROM $table WHERE id=$id FOR UPDATE"));
        if (!$row || !password_verify($current, $row['password'])) throw new InvalidArgumentException('Current password is incorrect.');
        $hash = auth_new_password($new);
        $extra = $role === 'resident' ? ',must_change_password=0' : '';
        $stmt = mysqli_prepare($conn, "UPDATE $table SET password=?$extra WHERE id=?");
        if (!$stmt) throw new RuntimeException('Unable to prepare password change.');
        mysqli_stmt_bind_param($stmt, 'si', $hash, $id);
        if (!mysqli_stmt_execute($stmt)) throw new RuntimeException('Unable to change password.');
        auth_revoke_account($conn, $role, $id);
        auth_audit($conn, 'PASSWORD_RESET', $role, $id);
    });
}

function auth_audit($conn, string $action, string $role, ?int $id): void {
    $ip = auth_peer_ip();
    $agent = preg_replace('/[^\x20-\x7e]/', '', substr($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 255));
    $stmt = mysqli_prepare($conn, 'INSERT INTO auth_audit_logs(action,role,user_id,ip_address,device_info) VALUES (?,?,?,?,?)');
    if (!$stmt) throw new RuntimeException('Authentication audit migration is required.');
    mysqli_stmt_bind_param($stmt, 'ssiss', $action, $role, $id, $ip, $agent);
    if (!mysqli_stmt_execute($stmt)) throw new RuntimeException('Unable to record authentication event.');
}

function auth_peer_ip(): string {
    $ip = $_SERVER['REMOTE_ADDR'] ?? '';
    return filter_var($ip, FILTER_VALIDATE_IP) ? $ip : '';
}

// The database stores only this verifier after OTP verification. Its scope includes
// the specific OTP issuance (the salted OTP hash fingerprint) and database expiry.
function auth_recovery_verifier(array $grant): string {
    return 'grant:' . hash('sha256', json_encode([
        $grant['workspace_slug'], $grant['resident_id'], $grant['request_id'],
        $grant['expires_at'], $grant['token'],
    ], JSON_THROW_ON_ERROR));
}

function auth_consume_recovery_grant($conn, array $grant, int $resident): void {
    if ($grant['workspace_slug'] !== TenantConnectionManager::workspaceSlug() ||
        $grant['resident_id'] !== $resident || $grant['expires_at'] <= time()) {
        throw new InvalidArgumentException('Invalid or expired recovery request.');
    }
    $verifier = auth_recovery_verifier($grant);
    $stmt = $conn->prepare('DELETE FROM resident_recovery_codes WHERE resident_id=?
        AND BINARY otp_hash=? AND attempts=5 AND expires_at>NOW() AND UNIX_TIMESTAMP(expires_at)=?');
    $stmt->bind_param('isi', $resident, $verifier, $grant['expires_at']);
    $stmt->execute();
    if ($stmt->affected_rows !== 1) throw new InvalidArgumentException('Invalid or expired recovery request.');
}

function auth_web_fingerprint(string $passwordHash): string {
    return hash('sha256', TenantConnectionManager::workspacePrefix() . ':' . $passwordHash);
}

function auth_web_guard($conn): void {
    $opened = session_status() !== PHP_SESSION_ACTIVE;
    if ($opened && (!isset($_COOKIE[session_name()]) || !session_start())) return;
    $role = isset($_SESSION['admin']) ? 'admin' : (isset($_SESSION['user_id']) ? 'resident' : null);
    if ($role !== null) {
        $table = $role === 'admin' ? 'admin' : 'users';
        $id = (int)($_SESSION[$role === 'admin' ? 'admin_id' : 'user_id'] ?? 0);
        $status = $role === 'admin' ? '' : ',status';
        $rows = mysqli_query($conn, "SELECT password$status FROM $table WHERE id=$id");
        $account = $rows ? mysqli_fetch_assoc($rows) : null;
        $sessionWorkspace = $_SESSION['workspace_slug'] ?? null;
        if (!is_string($sessionWorkspace) || !hash_equals(TenantConnectionManager::workspaceSlug(), $sessionWorkspace) ||
            !$account || ($role === 'resident' && $account['status'] !== 'active') ||
            !hash_equals(auth_web_fingerprint($account['password']), (string)($_SESSION['auth_fingerprint'] ?? ''))) {
            $_SESSION = [];
        }
    }
    if ($opened) session_write_close();
}

function auth_login_attempt($conn, string $username, string $role, callable $verify): array {
    $buckets = [hash('sha256', 'ip:' . auth_peer_ip()), hash('sha256', 'account:' . strtolower($username))];
    if (getenv('RMS_WORKSPACE')) {
        $response = workspace_directory_call('admit_login', ['ip_key'=>$buckets[0], 'account_key'=>$buckets[1]]);
        if (!array_key_exists('ticket', $response)) throw new RuntimeException('Invalid login admission response.');
        $ticket = $response['ticket'];
        if ($ticket === null) {
            auth_audit($conn, 'LOGIN_RATE_LIMITED', $role, null);
            return ['limited'=>true];
        }
        if (!is_string($ticket) || !preg_match('/^[a-f0-9]{48}$/D', $ticket)) {
            throw new RuntimeException('Invalid login admission ticket.');
        }
        $result = null;
        try {
            $result = accounting_atomic($conn, function () use ($conn, $role, $verify) {
                $account = $verify();
                if (!$account) {
                    auth_audit($conn, 'LOGIN_FAILED', $role, null);
                    return ['limited'=>false];
                }
                auth_audit($conn, 'LOGIN_SUCCESS', $role, (int)$account['user']['id']);
                return $account;
            });
            return $result;
        } finally {
            if ($result === null || isset($result['user'])) {
                try {
                    workspace_directory_call('release_login', ['ticket'=>$ticket]);
                } catch (Throwable $failure) {
                    error_log('Central login ticket will expire: ' . $failure->getMessage());
                }
            }
        }
    }
    sort($buckets, SORT_STRING);
    return accounting_atomic($conn, function () use ($conn, $buckets, $role, $verify) {
        foreach ($buckets as $bucket) {
            accounting_query($conn, "INSERT INTO login_rate_limits(bucket,expires_at) VALUES('$bucket',DATE_ADD(NOW(),INTERVAL 15 MINUTE))
                ON DUPLICATE KEY UPDATE failures=IF(expires_at<=NOW(),0,failures),
                expires_at=IF(expires_at<=NOW(),VALUES(expires_at),expires_at)");
            $row = mysqli_fetch_assoc(accounting_query($conn, "SELECT failures FROM login_rate_limits WHERE bucket='$bucket' FOR UPDATE"));
            if ((int)$row['failures'] >= 5) {
                auth_audit($conn, 'LOGIN_RATE_LIMITED', $role, null);
                return ['limited'=>true];
            }
        }
        $result = $verify();
        if (!$result) {
            foreach ($buckets as $bucket) {
                accounting_query($conn, "UPDATE login_rate_limits SET failures=failures+1 WHERE bucket='$bucket'");
            }
            auth_audit($conn, 'LOGIN_FAILED', $role, null);
            return ['limited'=>false];
        }
        auth_audit($conn, 'LOGIN_SUCCESS', $role, (int)$result['user']['id']);
        return $result;
    });
}
