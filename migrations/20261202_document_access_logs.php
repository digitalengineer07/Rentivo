<?php
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
$options = getopt('', ['database:', 'backup:']);
$target = $options['database'] ?? '';
$backup = $options['backup'] ?? '';
if (!preg_match('/^[A-Za-z0-9_]+$/D', $target) || !is_file($backup) || !filesize($backup)) {
    fwrite(STDERR, "Usage: php migrations/20261202_document_access_logs.php --database=NAME --backup=PATH\n");
    exit(1);
}
putenv('RMS_DB_NAME=' . $target);
require_once __DIR__ . '/../website/backend/includes/database_connection.php';
require_once __DIR__ . '/../website/backend/includes/accounting_store.php';
$conn = rms_database_connection();
if (accounting_query($conn, 'SELECT DATABASE()')->fetch_row()[0] !== $target) {
    throw new RuntimeException('Migration target mismatch.');
}

accounting_query($conn, "CREATE TABLE IF NOT EXISTS document_access_logs (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, workspace_slug VARCHAR(64) NOT NULL,
    actor_id INT UNSIGNED NOT NULL, actor_role ENUM('admin','renter') NOT NULL, renter_id INT UNSIGNED NOT NULL,
    document_path VARCHAR(255) NOT NULL, action ENUM('UPLOAD','VIEW','DOWNLOAD','DENIED') NOT NULL,
    ip_address VARCHAR(45) NOT NULL, created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_ws_renter_time(workspace_slug,renter_id,created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
accounting_query($conn, "CREATE TABLE IF NOT EXISTS private_documents (
    workspace_slug VARCHAR(64) CHARACTER SET ascii NOT NULL, renter_id INT UNSIGNED NOT NULL,
    source_path VARBINARY(512) NOT NULL, relative_path VARCHAR(100) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    sha256 CHAR(64) CHARACTER SET ascii NOT NULL,
    PRIMARY KEY(workspace_slug,renter_id,source_path), UNIQUE KEY(workspace_slug,relative_path)
) ENGINE=InnoDB");
echo "Document access tables ready in $target.\n";
