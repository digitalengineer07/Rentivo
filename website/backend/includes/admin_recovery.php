<?php
require_once __DIR__ . '/auth_controls.php';

function auth_recovery_admin($conn, string $username): ?int {
    $configured = getenv('RMS_ADMIN_RECOVERY_USERNAME');
    if (!$configured || $username !== $configured || !filter_var(getenv('RMS_ADMIN_RECOVERY_EMAIL'), FILTER_VALIDATE_EMAIL)) return null;
    $stmt = mysqli_prepare($conn, 'SELECT id FROM admin WHERE username=?');
    if (!$stmt) throw new RuntimeException('Recovery is unavailable.');
    mysqli_stmt_bind_param($stmt, 's', $username);
    if (!mysqli_stmt_execute($stmt)) throw new RuntimeException('Recovery is unavailable.');
    $rows = mysqli_stmt_get_result($stmt);
    return mysqli_num_rows($rows) === 1 ? (int)mysqli_fetch_row($rows)[0] : null;
}

function auth_issue_admin_reset($conn, int $id): ?string {
    return accounting_atomic($conn, function () use ($conn, $id) {
        if (!mysqli_fetch_row(accounting_query($conn, "SELECT id FROM admin WHERE id=$id FOR UPDATE"))) return null;
        $recent = mysqli_fetch_row(accounting_query($conn, "SELECT 1 FROM admin_password_resets
            WHERE admin_id=$id AND issued_at>DATE_SUB(NOW(), INTERVAL 1 MINUTE)"));
        if ($recent) return null;
        $secret = bin2hex(random_bytes(32));
        $hash = hash('sha256', $secret);
        accounting_query($conn, "INSERT INTO admin_password_resets(admin_id,secret_hash,issued_at,expires_at)
            VALUES($id,'$hash',NOW(),DATE_ADD(NOW(), INTERVAL 15 MINUTE))
            ON DUPLICATE KEY UPDATE secret_hash=VALUES(secret_hash),issued_at=VALUES(issued_at),expires_at=VALUES(expires_at)");
        return $secret;
    });
}

function auth_complete_admin_reset($conn, int $id, string $secret, string $password): void {
    $invalid = 'The recovery code is invalid or expired. Request a new code.';
    if (!preg_match('/^[a-f0-9]{64}$/D', $secret)) throw new InvalidArgumentException($invalid);
    $hash = hash('sha256', $secret);
    accounting_atomic($conn, function () use ($conn, $id, $hash, $password, $invalid) {
        if (!mysqli_fetch_row(accounting_query($conn, "SELECT id FROM admin WHERE id=$id FOR UPDATE"))) {
            throw new InvalidArgumentException($invalid);
        }
        accounting_query($conn, "DELETE FROM admin_password_resets WHERE admin_id=$id AND secret_hash='$hash' AND expires_at>NOW()");
        if (mysqli_affected_rows($conn) !== 1) throw new InvalidArgumentException($invalid);
        $digest = auth_new_password($password);
        $stmt = mysqli_prepare($conn, 'UPDATE admin SET password=? WHERE id=?');
        if (!$stmt) throw new RuntimeException('Recovery is unavailable.');
        mysqli_stmt_bind_param($stmt, 'si', $digest, $id);
        if (!mysqli_stmt_execute($stmt)) throw new RuntimeException('Recovery is unavailable.');
        auth_revoke_account($conn, 'admin', $id);
        auth_audit($conn, 'PASSWORD_RESET', 'admin', $id);
    });
}
