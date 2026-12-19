<?php
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../../includes/api_auth.php';
header('Cache-Control: no-store');
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); exit; }
$token = api_request_token();
$data = json_decode(file_get_contents('php://input', false, null, 0, 2049), true);
$refresh = $data['refresh_token'] ?? '';
if (!is_string($refresh) || api_foreign_token($refresh) || api_foreign_token($token)) {
    http_response_code(403);
    echo json_encode(['status'=>'error','message'=>'Session belongs to a different workspace.']);
    exit;
}
accounting_atomic($conn, function () use ($conn, $refresh, $token) {
    $session = $refresh !== '' ? api_lock_refresh($conn, hash('sha256', $refresh)) : null;
    if (!$session && $token !== '' && api_validate_token($conn, $token)) {
        $session = api_lock_refresh($conn, hash('sha256', $token), true);
        $hash = hash('sha256', $token);
        accounting_query($conn, "UPDATE api_sessions SET revoked_at=NOW() WHERE token_hash='$hash'");
    }
    if ($session) {
        api_revoke_family($conn, $session['family_id']);
        auth_audit($conn, 'LOGOUT', $session['role'], (int)$session['account_id']);
    }
});
echo json_encode(['status'=>'success']);
