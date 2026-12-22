<?php
require_once __DIR__ . '/auth_controls.php';
require_once __DIR__ . '/database_connection.php';
// Opaque bearer sessions. Only a hash is stored; never trust client identity claims.
function api_workspace_prefix(): string {
    return TenantConnectionManager::workspacePrefix();
}

function api_foreign_token(string $token): bool {
    return preg_match('/^([a-f0-9]{24}\.)[a-f0-9]{64}$/D', $token, $parts)
        && $parts[1] !== api_workspace_prefix();
}

function api_issue_token($conn, int $id, string $role, string $passwordHash): string {
    if (!in_array($role, ['admin','resident'], true)) throw new InvalidArgumentException('Invalid role.');
    $token = api_workspace_prefix() . bin2hex(random_bytes(32));
    $hash = hash('sha256', $token);
    $fingerprint = hash('sha256', $passwordHash);
    $stmt = $conn->prepare('INSERT INTO api_sessions(token_hash,account_id,role,password_fingerprint,expires_at) VALUES(?,?,?,?,DATE_ADD(NOW(),INTERVAL 20 MINUTE))');
    if (!$stmt) throw new RuntimeException('Authentication migration required.');
    mysqli_stmt_bind_param($stmt, 'siss', $hash, $id, $role, $fingerprint);
    if (!mysqli_stmt_execute($stmt)) throw new RuntimeException('Unable to establish session.');
    return $token;
}

function api_issue_session($conn, int $id, string $role, string $passwordHash, ?string $expiry = null, ?string $family = null): array {
    return accounting_atomic($conn, function () use ($conn, $id, $role, $passwordHash, $expiry, $family) {
        $token = api_issue_token($conn, $id, $role, $passwordHash);
        $refresh = api_workspace_prefix() . bin2hex(random_bytes(32));
        $hash = hash('sha256', $refresh);
        $accessHash = hash('sha256', $token);
        $fingerprint = hash('sha256', $passwordHash);
        $family ??= $hash;
        $stmt = $conn->prepare('INSERT INTO auth_refresh_sessions(refresh_hash,access_hash,account_id,role,password_fingerprint,family_id,expires_at)
            VALUES(?,?,?,?,?,?,COALESCE(?,DATE_ADD(NOW(),INTERVAL 30 DAY)))');
        if (!$stmt) throw new RuntimeException('Authentication migration required.');
        mysqli_stmt_bind_param($stmt, 'ssissss', $hash, $accessHash, $id, $role, $fingerprint, $family, $expiry);
        if (!mysqli_stmt_execute($stmt)) throw new RuntimeException('Unable to establish refresh session.');
        return ['token'=>$token, 'refresh_token'=>$refresh, 'expires_in'=>1200];
    });
}

// Lock the original refresh row first on every rotation/logout for this family.
function api_lock_refresh($conn, string $hash, bool $byAccess = false): ?array {
    $field = $byAccess ? 'access_hash' : 'refresh_hash';
    $row = accounting_query($conn, "SELECT family_id FROM auth_refresh_sessions WHERE $field='$hash'")->fetch_assoc();
    if (!$row) return null;
    $family = $row['family_id'];
    if (!preg_match('/^[0-9a-f]{64}$/D', (string)$family)) throw new RuntimeException('Refresh migration required.');
    accounting_query($conn, "SELECT refresh_hash FROM auth_refresh_sessions WHERE refresh_hash='$family' FOR UPDATE");
    return accounting_query($conn, "SELECT * FROM auth_refresh_sessions WHERE $field='$hash' AND expires_at>NOW() FOR UPDATE")->fetch_assoc();
}

function api_revoke_family($conn, string $family): void {
    accounting_query($conn, "UPDATE api_sessions a JOIN auth_refresh_sessions r ON r.access_hash=a.token_hash
        SET a.revoked_at=COALESCE(a.revoked_at,NOW()) WHERE r.family_id='$family'");
    accounting_query($conn, "UPDATE auth_refresh_sessions SET consumed_at=COALESCE(consumed_at,NOW()) WHERE family_id='$family'");
}

function api_rotate_session($conn, string $refresh): ?array {
    $hash = hash('sha256', $refresh);
    return accounting_atomic($conn, function () use ($conn, $hash) {
        $session = api_lock_refresh($conn, $hash);
        if (!$session) return null;
        if ($session['consumed_at'] !== null) {
            api_revoke_family($conn, $session['family_id']);
            return null;
        }
        $table = $session['role'] === 'admin' ? 'admin' : 'users';
        $id = (int)$session['account_id'];
        $account = mysqli_fetch_assoc(accounting_query($conn, "SELECT * FROM $table WHERE id=$id"));
        if (!$account || ($table === 'users' && $account['status'] !== 'active') ||
            !hash_equals($session['password_fingerprint'], hash('sha256', $account['password']))) return null;
        $access = $session['access_hash'];
        accounting_query($conn, "UPDATE api_sessions SET revoked_at=NOW() WHERE token_hash='$access'");
        accounting_query($conn, "UPDATE auth_refresh_sessions SET consumed_at=NOW() WHERE refresh_hash='$hash'");
        return api_issue_session($conn, $id, $session['role'], $account['password'], $session['expires_at'], $session['family_id']);
    });
}

function api_validate_token($conn, string $token, ?string $role = null): ?array {
    if (!preg_match('/^' . preg_quote(api_workspace_prefix(), '/') . '[a-f0-9]{64}$/D', $token)) return null;
    $hash = hash('sha256', $token);
    $sessions = accounting_read_source($conn,'api_sessions');
    $stmt = $conn->prepare("SELECT account_id,role,password_fingerprint FROM $sessions AS s WHERE token_hash=? AND expires_at>NOW() AND revoked_at IS NULL");
    if (!$stmt) return null;
    mysqli_stmt_bind_param($stmt, 's', $hash);
    mysqli_stmt_execute($stmt);
    $session = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
    if (!$session || ($role !== null && $session['role'] !== $role)) return null;
    $table = $session['role'] === 'admin' ? 'admin' : 'users';
    $id = (int)$session['account_id'];
    $source = accounting_read_source($conn,$table);
    $result = $conn->query("SELECT id,username,password".($table==='users' ? ",status" : "")." FROM $source AS a WHERE id=$id");
    $account = $result ? mysqli_fetch_assoc($result) : null;
    if (!$account || !hash_equals($session['password_fingerprint'], hash('sha256', $account['password']))) return null;
    if ($table === 'users' && ($account['status'] ?? 'active') !== 'active') return null;
    return ['id'=>$id, 'role'=>$session['role'], 'username'=>$account['username'],
        'workspace_slug'=>TenantConnectionManager::workspaceSlug()];
}

function api_request_token(): string {
    $header = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? $_SERVER['Authorization'] ?? '';
    if (!$header && function_exists('getallheaders')) {
        foreach (getallheaders() as $key=>$value) if (strcasecmp($key, 'Authorization') === 0) $header = $value;
    }
    if (preg_match('/^Bearer\s+(\S+)$/i', trim($header), $match)) return $match[1];
    // Older uploads can supply a token in the request body. URLs never authenticate.
    $token = $_POST['token'] ?? '';
    return is_string($token) ? trim($token) : '';
}

function api_require_auth($conn, string $role): array {
    header('Content-Type: application/json; charset=UTF-8');
    header('Cache-Control: no-store');
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') { http_response_code(204); exit; }
    $token = api_request_token();
    if (api_foreign_token($token)) {
        http_response_code(403);
        echo json_encode(['status'=>'error','message'=>'Session belongs to a different workspace.']);
        exit;
    }
    $identity = api_validate_token($conn, $token, $role);
    if (!$identity) {
        http_response_code(401);
        echo json_encode(['status'=>'error','message'=>'Session expired or invalid. Please sign in again.']);
        exit;
    }
    return $identity;
}

function api_handle_password_change($conn, string $role): void {
    $account = api_require_auth($conn, $role);
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); return; }
    $data = json_decode(file_get_contents('php://input', false, null, 0, 2049), true);
    try {
        if (!is_string($data['current_password'] ?? null) || !is_string($data['new_password'] ?? null)) {
            throw new InvalidArgumentException('Enter the current and new passwords.');
        }
        auth_change_password($conn, $role, $account['id'], $data['current_password'], $data['new_password']);
        echo json_encode(['status'=>'success','message'=>'Password updated. Sign in again.']);
    } catch (InvalidArgumentException $error) {
        http_response_code(400);
        echo json_encode(['status'=>'error','message'=>$error->getMessage()]);
    } catch (Throwable $error) {
        error_log('Password change failed: ' . $error->getMessage());
        http_response_code(503);
        echo json_encode(['status'=>'error','message'=>'Password change is temporarily unavailable.']);
    }
}
