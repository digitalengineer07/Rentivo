<?php
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
$options = getopt('', ['database:', 'backup:', 'check']);
$target = $options['database'] ?? '';
$backup = $options['backup'] ?? '';
if (!preg_match('/^[A-Za-z0-9_]+$/D', $target) || !is_file($backup) || !filesize($backup)) {
    fwrite(STDERR, "Usage: php migrations/20261203_tenancies.php --database=NAME --backup=PATH\n");
    exit(1);
}
putenv('RMS_DB_NAME=' . $target);
require_once __DIR__ . '/../website/backend/includes/database_connection.php';
require_once __DIR__ . '/../website/backend/includes/accounting_store.php';
$conn = rms_database_connection();
if (accounting_query($conn, 'SELECT DATABASE()')->fetch_row()[0] !== $target) {
    throw new RuntimeException('Migration target mismatch.');
}

if (isset($options['check'])) exit;
accounting_query($conn, "CREATE TABLE IF NOT EXISTS properties (
    id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(100) NOT NULL UNIQUE,
    deposit_policy ENUM('rent','double','combined','fixed') NOT NULL DEFAULT 'rent',
    fixed_deposit DECIMAL(10,2) NOT NULL DEFAULT 0
) ENGINE=InnoDB");
accounting_query($conn, "CREATE TABLE IF NOT EXISTS property_units (
    id INT AUTO_INCREMENT PRIMARY KEY, property_id INT NOT NULL,
    room_no INT NOT NULL, UNIQUE KEY unit_number(property_id,room_no),
    FOREIGN KEY(property_id) REFERENCES properties(id)
) ENGINE=InnoDB");
accounting_query($conn, "ALTER TABLE users ADD COLUMN IF NOT EXISTS unit_id INT NULL,
    ADD COLUMN IF NOT EXISTS occupied_unit INT AS (IF(status='active',unit_id,NULL)) PERSISTENT,
    ADD UNIQUE INDEX IF NOT EXISTS one_active_tenancy(occupied_unit)");
accounting_query($conn, "CREATE TABLE IF NOT EXISTS tenancy_settlements (
    user_id INT PRIMARY KEY, deposit DECIMAL(10,2) NOT NULL, wallet DECIMAL(10,2) NOT NULL,
    applied DECIMAL(10,2) NOT NULL, refunded DECIMAL(10,2) NOT NULL,
    refund_reference VARCHAR(100) NULL UNIQUE, actor_id INT NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB");
echo "Tenancy tables ready in $target.\n";
