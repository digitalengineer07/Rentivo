<?php
// Run on a verified workspace after taking a private database backup.
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
$options = getopt('', ['database:', 'backup:']);
$target = $options['database'] ?? '';
$backup = $options['backup'] ?? '';
if (!preg_match('/^[A-Za-z0-9_]+$/D', $target) || !is_file($backup) || filesize($backup) === 0) {
    fwrite(STDERR, "Usage: php migrations/20261130_enrollment.php --database=NAME --backup=PATH\n");
    exit(1);
}
putenv('RMS_DB_NAME=' . $target);
require_once __DIR__ . '/../website/backend/includes/database_connection.php';
require_once __DIR__ . '/../website/backend/includes/enrollment.php';
$conn = rms_database_connection();
if (mysqli_fetch_row(accounting_query($conn, 'SELECT DATABASE()'))[0] !== $target) {
    throw new RuntimeException('Migration target mismatch.');
}
enrollment_install($conn);
echo "Enrollment tables created in $target.\n";
