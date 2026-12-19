<?php
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
$username = $argv[1] ?? '';
if (!getenv('RMS_WORKSPACE') || !getenv('RMS_DB_NAME') || $username === '') {
    fwrite(STDERR, "Set the dedicated workspace environment and pass its first admin username. Supply the password on standard input.\n");
    exit(1);
}
require_once __DIR__ . '/../website/backend/includes/database_connection.php';
require_once __DIR__ . '/../website/backend/includes/workspace_signup.php';
$conn = rms_database_connection();
$password = rtrim(stream_get_line(STDIN, 128, "\n") ?: '', "\r");
$reserved = getenv('RMS_WORKSPACE_LANDLORD_ID');
$id = workspace_create_first_admin($conn, $username, $password, $reserved ? static fn() => $reserved : null);
echo "Administrator created. Landlord ID: $id\n";
