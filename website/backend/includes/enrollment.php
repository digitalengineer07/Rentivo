<?php
require_once __DIR__ . '/accounting_store.php';
require_once __DIR__ . '/workspace_directory.php';
require_once __DIR__ . '/auth_controls.php';

function enrollment_install($conn): void {
    accounting_query($conn, "CREATE TABLE IF NOT EXISTS landlord_codes (
        admin_id INT NOT NULL PRIMARY KEY,
        code CHAR(13) CHARACTER SET ascii COLLATE ascii_bin NOT NULL UNIQUE
    ) ENGINE=InnoDB");
    accounting_query($conn, "CREATE TABLE IF NOT EXISTS resident_enrollment (
        resident_id INT NOT NULL PRIMARY KEY,
        initial_fingerprint CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
        invite_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL UNIQUE,
        issued_by INT NULL,
        expires_at DATETIME NULL,
        claimed_at DATETIME NULL
    ) ENGINE=InnoDB");
}

function enrollment_landlord_code($conn, int $admin): string {
    return accounting_atomic($conn, function () use ($conn, $admin) {
        if (!mysqli_fetch_assoc(accounting_query($conn, "SELECT id FROM admin WHERE id=$admin FOR UPDATE"))) {
            throw new InvalidArgumentException('Landlord account not found.');
        }
        $stored = mysqli_fetch_assoc(accounting_query($conn, "SELECT code FROM landlord_codes WHERE admin_id=$admin FOR UPDATE"));
        if ($stored) return $stored['code'];

        for ($attempt = 0; $attempt < 10; $attempt++) {
            $code = workspace_generate_landlord_id();
            accounting_query($conn, "INSERT INTO landlord_codes(admin_id,code) VALUES($admin,'$code')
                ON DUPLICATE KEY UPDATE code=code");
            if (mysqli_affected_rows($conn) === 1) return $code;
        }
        throw new RuntimeException('Unable to assign a unique Landlord ID.');
    });
}

function enrollment_prepare_resident($conn, int $resident, string $passwordHash): void {
    // Called in the same transaction as creation of a new invite-only profile.
    $fingerprint = hash('sha256', $passwordHash);
    accounting_query($conn, "INSERT INTO resident_enrollment(resident_id,initial_fingerprint) VALUES($resident,'$fingerprint')");
}

function enrollment_issue($conn, int $admin, int $resident): array {
    return accounting_atomic($conn, function () use ($conn, $admin, $resident) {
        $code = enrollment_landlord_code($conn, $admin);
        $account = mysqli_fetch_assoc(accounting_query($conn, "SELECT username,status,password FROM users WHERE id=$resident FOR UPDATE"));
        if (!$account || $account['status'] !== 'active') throw new InvalidArgumentException('Choose an active resident.');
        $token = bin2hex(random_bytes(24));
        $hash = hash('sha256', $token);
        $fingerprint = hash('sha256', $account['password']);
        accounting_query($conn, "UPDATE resident_enrollment SET invite_hash='$hash',issued_by=$admin,expires_at=DATE_ADD(NOW(), INTERVAL 48 HOUR)
            WHERE resident_id=$resident AND initial_fingerprint='$fingerprint' AND claimed_at IS NULL");
        if (mysqli_affected_rows($conn) !== 1) throw new InvalidArgumentException('This profile is not awaiting account setup.');
        return ['code'=>$code, 'token'=>$token, 'username'=>$account['username']];
    });
}

function enrollment_reset($conn, int $admin, int $resident): array {
    return accounting_atomic($conn, function () use ($conn, $admin, $resident) {
        // Same lock order as invite issuance.
        enrollment_landlord_code($conn, $admin);
        $account = mysqli_fetch_assoc(accounting_query($conn, "SELECT status FROM users WHERE id=$resident FOR UPDATE"));
        if (!$account || $account['status'] !== 'active') throw new InvalidArgumentException('Choose an active resident.');
        $placeholder = password_hash(bin2hex(random_bytes(32)), PASSWORD_BCRYPT, ['cost'=>12]);
        $stmt = mysqli_prepare($conn, 'UPDATE users SET password=?,must_change_password=1 WHERE id=?');
        if (!$stmt) throw new RuntimeException('Unable to prepare password reset.');
        mysqli_stmt_bind_param($stmt, 'si', $placeholder, $resident);
        if (!mysqli_stmt_execute($stmt)) throw new RuntimeException('Unable to reset this resident password.');
        $fingerprint = hash('sha256', $placeholder);
        accounting_query($conn, "INSERT INTO resident_enrollment(resident_id,initial_fingerprint) VALUES($resident,'$fingerprint')
            ON DUPLICATE KEY UPDATE initial_fingerprint=VALUES(initial_fingerprint),invite_hash=NULL,issued_by=NULL,expires_at=NULL,claimed_at=NULL");
        auth_revoke_account($conn, 'resident', $resident);
        auth_audit($conn, 'PASSWORD_RESET', 'resident', $resident);
        return enrollment_issue($conn, $admin, $resident);
    });
}

function enrollment_claim($conn, string $code, string $token, string $password, ?callable $onClaim = null) {
    $token = strtolower(trim($token));
    $invalid = 'The landlord ID or invite code is invalid, expired, or already used.';
    try {
        $code = workspace_landlord_id($code);
    } catch (InvalidArgumentException $error) {
        throw new InvalidArgumentException($invalid);
    }
    if (!preg_match('/^[a-f0-9]{48}$/D', $token)) {
        throw new InvalidArgumentException($invalid);
    }
    $hash = hash('sha256', $token);
    return accounting_atomic($conn, function () use ($conn, $code, $hash, $password, $invalid, $onClaim) {
        $candidate = mysqli_fetch_assoc(accounting_query($conn, "SELECT e.resident_id FROM resident_enrollment e
            JOIN landlord_codes l ON l.admin_id=e.issued_by WHERE e.invite_hash='$hash' AND l.code='$code'
            AND e.claimed_at IS NULL AND e.expires_at>NOW()"));
        if (!$candidate) throw new InvalidArgumentException($invalid);
        $id = (int)$candidate['resident_id'];
        $account = mysqli_fetch_assoc(accounting_query($conn, "SELECT username,status,password FROM users WHERE id=$id FOR UPDATE"));
        if (!$account || $account['status'] !== 'active') throw new InvalidArgumentException($invalid);
        $fingerprint = hash('sha256', $account['password']);
        accounting_query($conn, "UPDATE resident_enrollment e JOIN landlord_codes l ON l.admin_id=e.issued_by
            SET e.claimed_at=NOW(),e.invite_hash=NULL WHERE e.resident_id=$id AND e.invite_hash='$hash'
            AND l.code='$code' AND e.initial_fingerprint='$fingerprint' AND e.claimed_at IS NULL AND e.expires_at>NOW()");
        if (mysqli_affected_rows($conn) !== 1) throw new InvalidArgumentException($invalid);
        $passwordHash = auth_new_password($password);
        $stmt = mysqli_prepare($conn, 'UPDATE users SET password=?,must_change_password=0 WHERE id=?');
        if (!$stmt) throw new RuntimeException('Unable to prepare account setup.');
        mysqli_stmt_bind_param($stmt, 'si', $passwordHash, $id);
        if (!mysqli_stmt_execute($stmt)) throw new RuntimeException('Unable to complete account setup.');
        return $onClaim ? $onClaim($id, $account['username'], $passwordHash) : $account['username'];
    });
}
