<?php
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
if (!getenv('RMS_WORKSPACE') || !getenv('RMS_DB_NAME')) {
    fwrite(STDERR, "Set the workspace database and directory environment before reconciling activation.\n");
    exit(1);
}
require_once __DIR__ . '/../website/backend/includes/database_connection.php';
require_once __DIR__ . '/../website/backend/includes/accounting_store.php';
require_once __DIR__ . '/../website/backend/includes/workspace_directory_client.php';
$conn = rms_database_connection();
$receipts = accounting_query($conn, 'SELECT code_hash FROM workspace_activation_receipts');
$count = 0;
while ($receipt = mysqli_fetch_assoc($receipts)) {
    workspace_directory_call('confirm_activation', ['code_hash'=>$receipt['code_hash']]);
    $count++;
}
echo "Confirmed $count workspace activation receipt(s).\n";
