<?php
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
$options = getopt('', ['database:', 'backup:']);
$target = $options['database'] ?? '';
$backup = $options['backup'] ?? '';
if (!preg_match('/^[A-Za-z0-9_]+$/D', $target) || !is_file($backup) || filesize($backup) === 0) {
    fwrite(STDERR, "Usage: php migrations/20261130_auth.php --database=NAME --backup=PATH\n");
    exit(1);
}
putenv('RMS_DB_NAME=' . $target);
require_once __DIR__ . '/../website/backend/includes/database_connection.php';
require_once __DIR__ . '/../website/backend/includes/auth_schema.php';
$conn = rms_database_connection();
if (mysqli_fetch_row(accounting_query($conn, 'SELECT DATABASE()'))[0] !== $target) throw new RuntimeException('Migration target mismatch.');
auth_migrate($conn);
echo "Auth tables created in $target.\n";
