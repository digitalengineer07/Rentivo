<?php
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../../includes/api_auth.php';
header('Cache-Control: no-store');
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); exit; }
$data = json_decode(file_get_contents('php://input', false, null, 0, 2049), true);
$refresh = $data['refresh_token'] ?? '';
if (is_string($refresh) && api_foreign_token($refresh)) {
    http_response_code(403);
    echo json_encode(['message'=>'Session belongs to a different workspace.']);
    exit;
}
try {
    if (is_string($refresh) && preg_match('/^' . preg_quote(api_workspace_prefix(), '/') . '[a-f0-9]{64}$/D', $refresh)) {
        $session = api_rotate_session($conn, $refresh);
        if ($session) { echo json_encode($session); exit; }
    }
    http_response_code(401);
    echo json_encode(['message'=>'Session expired. Sign in again.']);
} catch (Throwable $error) {
    error_log('Session refresh failed: ' . $error->getMessage());
    http_response_code(503);
    echo json_encode(['message'=>'Session refresh is temporarily unavailable.']);
}
