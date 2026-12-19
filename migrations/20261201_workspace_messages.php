<?php
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
$options = getopt('', ['database:', 'backup:']);
$target = $options['database'] ?? '';
$backup = $options['backup'] ?? '';
if (!preg_match('/^[A-Za-z0-9_]+$/D', $target) || !is_file($backup) || !filesize($backup)) {
    fwrite(STDERR, "Usage: php migrations/20261201_workspace_messages.php --database=NAME --backup=PATH\n");
    exit(1);
}
putenv('RMS_DB_NAME=' . $target);
require_once __DIR__ . '/../website/backend/includes/database_connection.php';
require_once __DIR__ . '/../website/backend/includes/accounting_store.php';
$conn = rms_database_connection();
if (accounting_query($conn, 'SELECT DATABASE()')->fetch_row()[0] !== $target) {
    throw new RuntimeException('Migration target mismatch.');
}
accounting_query($conn, "CREATE TABLE IF NOT EXISTS workspace_messages (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    workspace_slug VARCHAR(63) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    admin_id INT NOT NULL, renter_id INT NOT NULL, sender_role ENUM('admin','renter') NOT NULL,
    message_body TEXT NOT NULL, created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    read_at DATETIME(6) NULL,
    INDEX workspace_renter_thread (workspace_slug, renter_id, created_at, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
echo "Workspace messages ready in $target.\n";
