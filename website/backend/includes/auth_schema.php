<?php
require_once __DIR__ . '/accounting_store.php';

function auth_migrate($conn): void {
    foreach (auth_schema_statements() as $sql) accounting_query($conn, $sql);
    foreach (['UPDATE','DELETE'] as $operation) {
        $name = 'protect_auth_audit_' . strtolower($operation);
        accounting_query($conn, "CREATE TRIGGER IF NOT EXISTS $name BEFORE $operation ON auth_audit_logs
            FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Authentication audit records are append-only'");
    }
}

function auth_schema_statements(): array {
    return [
        "CREATE TABLE IF NOT EXISTS auth_audit_logs (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, occurred_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            user_id INT NULL, role VARCHAR(20) NOT NULL, action VARCHAR(32) NOT NULL,
            ip_address VARCHAR(45) NOT NULL, device_info VARCHAR(255) NOT NULL, INDEX(user_id,role,occurred_at)
        ) ENGINE=InnoDB",
        "CREATE TABLE IF NOT EXISTS login_rate_limits (
            bucket CHAR(64) PRIMARY KEY, failures SMALLINT UNSIGNED NOT NULL DEFAULT 0,
            expires_at DATETIME NOT NULL, INDEX(expires_at)
        ) ENGINE=InnoDB",
        "CREATE TABLE IF NOT EXISTS auth_refresh_sessions (
            refresh_hash CHAR(64) PRIMARY KEY, access_hash CHAR(64) NOT NULL UNIQUE,
            account_id INT NOT NULL, role VARCHAR(20) NOT NULL, password_fingerprint CHAR(64) NOT NULL,
            family_id CHAR(64) NOT NULL, consumed_at DATETIME NULL, INDEX ix_refresh_family(family_id),
            expires_at DATETIME NOT NULL, INDEX(account_id,role), INDEX(expires_at)
        ) ENGINE=InnoDB",
        "CREATE TABLE IF NOT EXISTS admin_password_resets (
            admin_id INT PRIMARY KEY, secret_hash CHAR(64) NOT NULL,
            issued_at DATETIME NOT NULL, expires_at DATETIME NOT NULL
        ) ENGINE=InnoDB",
        "CREATE TABLE IF NOT EXISTS resident_recovery_codes (
            resident_id INT PRIMARY KEY, otp_hash VARCHAR(255) NOT NULL, attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
            expires_at DATETIME NOT NULL
        ) ENGINE=InnoDB",
        "CREATE TABLE IF NOT EXISTS workspace_activation_receipts (
            code_hash CHAR(64) PRIMARY KEY, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB",
    ];
}
