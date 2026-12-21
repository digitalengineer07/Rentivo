<?php
// Included only by the loopback development router.
require_once __DIR__.'/../website/backend/includes/workspace_directory.php';
header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store');
try {
    if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
        http_response_code(405);
        exit;
    }
    $code = workspace_landlord_id($_GET['id'] ?? '');
    if ($directory) {
        session_start(['cookie_httponly'=>true,'cookie_samesite'=>'Strict','use_strict_mode'=>true]);
        $verified = !empty($_SESSION['join_email']) && ($_SESSION['join_expiry'] ?? 0)>time();
        session_write_close();
        if (!$verified) {
            http_response_code(403);
            echo json_encode(['message'=>'Verify your email to look up your landlord.']);
            exit;
        }
        $match = workspace_lookup($code);
        if (!$match) throw new InvalidArgumentException('Landlord code not found.');
        local_select_workspace(parse_url($match['url'], PHP_URL_PATH));
    }
    {
        require_once __DIR__.'/../website/backend/includes/database_connection.php';
        $conn = rms_database_connection();
        $stmt = $conn->prepare('SELECT p.full_name, b.name AS property_name
            FROM landlord_codes l JOIN admin a ON a.id=l.admin_id
            LEFT JOIN landlord_profiles p ON p.admin_id=a.id
            LEFT JOIN properties b ON b.id=p.property_id WHERE BINARY l.code=?');
        $stmt->bind_param('s',$code);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        if (!$row) throw new InvalidArgumentException('Landlord code not found.');
        echo json_encode(['name'=>$row['full_name'] ?: 'Landlord',
            'property'=>$row['property_name'] ?: 'Registered property']);
    }
} catch (InvalidArgumentException $error) {
    http_response_code(404);
    echo json_encode(['message'=>'Landlord code not found. Check the code with your landlord.']);
} catch (Throwable $error) {
    error_log('Landlord preview failed: '.get_class($error));
    http_response_code(503);
    echo json_encode(['message'=>'Unable to verify landlord right now. Please try again.']);
}
