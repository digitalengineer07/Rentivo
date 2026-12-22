<?php
// admin/delete-renter.php
require_once "../db.php";
session_start();

header('Content-Type: application/json');

if (!isset($_SESSION['admin'])) {
    echo json_encode(['success' => false, 'message' => 'Not authenticated']);
    exit;
}

if (!verifyCsrfToken($_POST['csrf'] ?? '')) {
    echo json_encode(['success' => false, 'message' => 'Security validation failed']);
    exit;
}

$id = isset($_POST['id']) ? (int)$_POST['id'] : 0;

if ($id <= 0) {
    echo json_encode(['success' => false, 'message' => 'Invalid ID']);
    exit;
}

// Removed accounting integrity block to allow admin to force-delete test records.

// Start transaction for full cascaded purge
mysqli_begin_transaction($conn);

function deleteIfExists($conn, $table, $id) {
    // Attempt delete, ignore errors if table doesn't exist
    try {
        $conn->query("DELETE FROM `$table` WHERE user_id = $id");
    } catch (Throwable $e) {
        // Ignore missing table error
    }
}

try {
    require_once __DIR__ . '/../backend/includes/accounting_store.php';
    accounting_query($conn, "SELECT id FROM users WHERE id=$id FOR UPDATE");
    foreach (['payments', 'rent', 'electricity'] as $ledgerTable) {
        if (mysqli_num_rows(accounting_query($conn, "SELECT id FROM $ledgerTable WHERE user_id=$id LIMIT 1"))) {
            throw new RuntimeException('This resident has accounting history. Mark the resident inactive instead of deleting the ledger.');
        }
    }
    // 1. Delete bills and payments
    deleteIfExists($conn, 'electricity', $id);
    deleteIfExists($conn, 'rent', $id);
    deleteIfExists($conn, 'payments', $id);
    deleteIfExists($conn, 'payment_requests', $id);
    deleteIfExists($conn, 'payment_reminders', $id);
    
    // 2. Delete non-financial traces
    deleteIfExists($conn, 'payment_notifications', $id);
    deleteIfExists($conn, 'app_notifications', $id);
    deleteIfExists($conn, 'welcome_logs', $id);
    
    deleteIfExists($conn, 'queries', $id);
    deleteIfExists($conn, 'documents', $id);

    if (!$conn->query("DELETE FROM users WHERE id = $id")) {
        throw new Exception(mysqli_error($conn));
    }

    mysqli_commit($conn);
    if ((PHP_SAPI === 'cli-server' || defined('RENTIVO_LOCAL_APACHE')) && getenv('RMS_LOCAL_PAYEE_FILE')) {
        try {
            require_once __DIR__.'/../../tools/local_accounts.php';
            $routes = local_routes()->prepare('DELETE FROM resident_routes WHERE workspace=? AND resident=?');
            $routes->execute([getenv('RMS_WORKSPACE'),$id]);
        } catch (Throwable $error) {
            error_log('Resident login directory cleanup requires retry for resident '.$id);
        }
    }
    try { SecureDocumentAccess::purgeDetached($conn,$id); }
    catch (Throwable $error) { error_log('Detached document cleanup requires a retry for resident '.$id); }
    echo json_encode(['success' => true]);

} catch (Exception $e) {
    mysqli_rollback($conn);
    echo json_encode(['success' => false, 'message' => 'Error: ' . $e->getMessage()]);
}

mysqli_close($conn);
?>
