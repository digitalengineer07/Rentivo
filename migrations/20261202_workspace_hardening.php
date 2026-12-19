<?php
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
$options = getopt('', ['database:', 'backup:', 'check']);
$target = $options['database'] ?? '';
$backup = $options['backup'] ?? '';
if (!preg_match('/^[A-Za-z0-9_]+$/D', $target) || !is_file($backup) || !filesize($backup)) {
    fwrite(STDERR, "Usage: php migrations/20261202_workspace_hardening.php --database=NAME --backup=PATH\n");
    exit(1);
}
putenv('RMS_DB_NAME=' . $target);
require_once __DIR__ . '/../website/backend/includes/database_connection.php';
require_once __DIR__ . '/../website/backend/includes/accounting_store.php';
$conn = rms_database_connection();
if (accounting_query($conn, 'SELECT DATABASE()')->fetch_row()[0] !== $target) {
    throw new RuntimeException('Migration target mismatch.');
}
// Preflight every constraint before the first implicit DDL commit. Never merge ledger history.
$monthNames = [];
foreach (range(1,12) as $number) {
    $date = DateTimeImmutable::createFromFormat('!n', (string)$number);
    foreach (array_unique([$date->format('F'),$date->format('M')]) as $name) {
        $monthNames[] = "WHEN '$name' THEN '" . $date->format('m') . "'";
    }
}
$period = "CASE WHEN month REGEXP '^[0-9]{4}-(0[1-9]|1[0-2])$' THEN month
    WHEN month REGEXP '^[A-Za-z]+ [0-9]{4}$' THEN CONCAT(RIGHT(month,4),'-',
    CASE SUBSTRING_INDEX(month,' ',1) " . implode(' ', $monthNames) . " END) END";
foreach (['rent','electricity'] as $table) {
    $bad = accounting_query($conn, "SELECT user_id, MIN(id) first_id, $period period, COUNT(*) n FROM $table
        GROUP BY user_id,period HAVING period IS NULL OR n>1 LIMIT 1")->fetch_assoc();
    if ($bad) throw new RuntimeException("Resolve invalid or duplicate $table period before migration: " . json_encode($bad));
}
$activeRef = "CASE WHEN status IN ('Pending','Approved','Verified') THEN NULLIF(UPPER(TRIM(transaction_id)),'') END";
$bad = accounting_query($conn, "SELECT MIN(id) first_id, COUNT(*) n FROM payment_notifications
    WHERE status IN ('Pending','Approved','Verified') GROUP BY $activeRef HAVING COUNT(*)>1 OR COALESCE(MIN(TRIM(transaction_id)),'')='' LIMIT 1")->fetch_assoc();
if ($bad) throw new RuntimeException('Review historical claim references before migration: ' . json_encode($bad));
if (isset($options['check'])) { echo "Preflight passed for $target.\n"; exit; }
foreach (['rent','electricity'] as $table) {
    accounting_query($conn, "ALTER TABLE $table ADD COLUMN IF NOT EXISTS billing_month CHAR(7) AS ($period) PERSISTENT,
        ADD UNIQUE INDEX IF NOT EXISTS uq_renter_billing_month(user_id,billing_month)");
    // MariaDB does not support ADD CONSTRAINT IF NOT EXISTS consistently across versions.
    $name = 'ck_' . $table . '_billing_period';
    if (!accounting_query($conn, "SELECT 1 FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA=DATABASE()
        AND TABLE_NAME='$table' AND CONSTRAINT_NAME='$name'")->num_rows) {
        accounting_query($conn, "ALTER TABLE $table ADD CONSTRAINT $name CHECK (billing_month IS NOT NULL)");
    }
}
accounting_query($conn, "ALTER TABLE payment_notifications ADD COLUMN IF NOT EXISTS active_reference VARCHAR(100)
    AS ($activeRef) PERSISTENT, ADD UNIQUE INDEX IF NOT EXISTS uq_active_claim_reference(active_reference)");
if (!accounting_query($conn, "SELECT 1 FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA=DATABASE()
    AND TABLE_NAME='payment_notifications' AND CONSTRAINT_NAME='ck_active_claim_reference'")->num_rows) {
    accounting_query($conn, "ALTER TABLE payment_notifications ADD CONSTRAINT ck_active_claim_reference
        CHECK (status NOT IN ('Pending','Approved','Verified') OR active_reference IS NOT NULL)");
}
accounting_query($conn, "ALTER TABLE auth_refresh_sessions ADD COLUMN IF NOT EXISTS family_id CHAR(64) NULL,
    ADD COLUMN IF NOT EXISTS consumed_at DATETIME NULL, ADD INDEX IF NOT EXISTS ix_refresh_family(family_id)");
accounting_query($conn, "UPDATE auth_refresh_sessions SET family_id=refresh_hash WHERE family_id IS NULL");
accounting_query($conn, "ALTER TABLE auth_refresh_sessions MODIFY family_id CHAR(64) NOT NULL");
accounting_query($conn, "CREATE TABLE IF NOT EXISTS shared_reports (id INT AUTO_INCREMENT PRIMARY KEY,
    token VARCHAR(64) NOT NULL UNIQUE, created_by VARCHAR(255), expires_at DATETIME NOT NULL) ENGINE=InnoDB");
accounting_query($conn, "ALTER TABLE shared_reports ADD COLUMN IF NOT EXISTS report_type VARCHAR(32) NULL,
    ADD COLUMN IF NOT EXISTS billing_period CHAR(7) NULL, ADD COLUMN IF NOT EXISTS revoked_at DATETIME NULL");
echo "Workspace hardening ready in $target.\n";
