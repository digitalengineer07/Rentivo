<?php
require_once __DIR__ . '/enrollment.php';
require_once __DIR__ . '/workspace_directory_client.php';

function workspace_create_first_admin($conn, string $username, string $password, ?callable $assignId = null, ?callable $onCreated = null) {
    if (!preg_match('/^[A-Za-z0-9_.-]{3,50}$/D', $username)) {
        throw new InvalidArgumentException('Enter a username of 3–50 letters, numbers, periods, underscores or hyphens.');
    }
    if (strlen($password) < 12 || strlen($password) > 72 || strpos($password, "\0") !== false) {
        throw new InvalidArgumentException('Choose a password between 12 and 72 bytes.');
    }
    $database = mysqli_fetch_row(accounting_query($conn, 'SELECT DATABASE()'))[0];
    if (!$database || $database !== getenv('RMS_DB_NAME') || !getenv('RMS_WORKSPACE')) {
        throw new RuntimeException('Workspace database target mismatch.');
    }
    $lock = 'landlord-bootstrap-' . substr(hash('sha256', $database), 0, 32);
    if ((int)mysqli_fetch_row(accounting_query($conn, "SELECT GET_LOCK('$lock', 5)"))[0] !== 1) {
        throw new RuntimeException('Workspace setup is already running.');
    }
    try {
        return accounting_atomic($conn, function () use ($conn, $username, $password, $assignId, $onCreated) {
            // Public signup must never attach a new owner to existing records.
            foreach (['admin', 'users', 'rent', 'electricity', 'payments', 'api_sessions', 'landlord_codes', 'resident_enrollment'] as $table) {
                if (mysqli_num_rows(accounting_query($conn, "SELECT 1 FROM $table LIMIT 1 FOR UPDATE"))) {
                    throw new InvalidArgumentException('This workspace is already in use. Sign in or contact support.');
                }
            }
            $hash = auth_new_password($password);
            $stmt = mysqli_prepare($conn, 'INSERT INTO admin(username,password) VALUES(?,?)');
            if (!$stmt) throw new RuntimeException('Unable to prepare landlord creation.');
            mysqli_stmt_bind_param($stmt, 'ss', $username, $hash);
            if (!mysqli_stmt_execute($stmt)) throw new RuntimeException('Unable to create landlord account.');
            $admin = mysqli_insert_id($conn);
            if ($assignId === null) {
                $id = enrollment_landlord_code($conn, $admin);
            } else {
                $id = workspace_landlord_id($assignId($admin));
                accounting_query($conn, "INSERT INTO landlord_codes(admin_id,code) VALUES($admin,'$id')");
            }
            return $onCreated ? $onCreated($admin, $hash, $id) : $id;
        });
    } finally {
        accounting_query($conn, "SELECT RELEASE_LOCK('$lock')");
    }
}

function workspace_signup($conn, string $activationCode, string $username, string $password, callable $onCreated, ?callable $saveContacts = null): array {
    $workspace = getenv('RMS_WORKSPACE');
    $activationHash = getenv('RMS_WORKSPACE_ACTIVATION_HASH');
    $expiry = filter_var(getenv('RMS_WORKSPACE_ACTIVATION_EXPIRES_AT'), FILTER_VALIDATE_INT);
    if (!$workspace || !$activationHash || !preg_match('/^[a-f0-9]{64}$/D', $activationHash)) {
        throw new InvalidArgumentException('Landlord signup is unavailable for this workspace.');
    }
    if (!preg_match('/^[a-f0-9]{48}$/D', $activationCode) ||
        !hash_equals($activationHash, hash('sha256', $activationCode))) {
        throw new InvalidArgumentException('The activation code is invalid.');
    }
    // A receipt proves the tenant commit happened, even if the central confirmation was interrupted.
    if (mysqli_fetch_row(accounting_query($conn, "SELECT 1 FROM workspace_activation_receipts WHERE code_hash='$activationHash'"))) {
        workspace_directory_call('confirm_activation', ['code_hash'=>$activationHash]);
        throw new InvalidArgumentException('This activation code has already been used.');
    }
    if (!workspace_activation_current($expiry)) throw new InvalidArgumentException('The activation code has expired.');
    $result = workspace_create_first_admin($conn, $username, $password, function (int $admin) use ($activationHash, $expiry, $saveContacts) {
        // Reject duplicate contacts inside the tenant transaction before publishing a code.
        if ($saveContacts) $saveContacts($admin);
        if (!workspace_activation_current($expiry)) throw new InvalidArgumentException('The activation code has expired.');
        $assignment = workspace_directory_call('reserve_activation', ['code_hash'=>$activationHash]);
        $id = $assignment['id'] ?? null;
        if (!is_string($id) || strlen($id) !== 6) throw new RuntimeException('Invalid landlord ID assignment.');
        return workspace_landlord_id($id);
    }, function (int $admin, string $hash, string $id) use ($conn, $onCreated, $activationHash) {
        accounting_query($conn, "INSERT INTO workspace_activation_receipts(code_hash) VALUES('$activationHash')");
        return $onCreated($admin, $hash, $id);
    });
    try {
        workspace_directory_call('confirm_activation', ['code_hash'=>$activationHash]);
    } catch (Throwable $failure) {
        error_log('Activation committed locally. Central confirmation will be retried: ' . $failure->getMessage());
    }
    return $result;
}
