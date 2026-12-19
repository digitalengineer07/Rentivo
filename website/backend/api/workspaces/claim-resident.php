<?php
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../../includes/enrollment.php';
require_once __DIR__ . '/../../includes/api_auth.php';
header('Cache-Control: no-store');

try {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        header('Allow: POST');
        http_response_code(405);
        echo json_encode(['message'=>'Use POST to activate an account.']);
        exit;
    }
    $body = file_get_contents('php://input', false, null, 0, 4097);
    $payload = is_string($body) && strlen($body) <= 4096 ? json_decode($body, true) : null;
    foreach (['id', 'invite_code', 'password'] as $field) {
        if (!is_string($payload[$field] ?? null)) throw new InvalidArgumentException('Complete all account setup fields.');
    }
    $result = enrollment_claim($conn, $payload['id'], $payload['invite_code'], $payload['password'],
        function (int $id, string $username, string $passwordHash) use ($conn) {
            auth_audit($conn, 'INVITE_REDEEMED', 'resident', $id);
            return ['username'=>$username] + api_issue_session($conn, $id, 'resident', $passwordHash);
        });
    http_response_code(201);
    echo json_encode($result, JSON_THROW_ON_ERROR);
} catch (InvalidArgumentException $error) {
    http_response_code(400);
    echo json_encode(['message'=>$error->getMessage()]);
} catch (Throwable $error) {
    error_log('Mobile resident activation failed: ' . $error->getMessage());
    http_response_code(503);
    echo json_encode(['message'=>'Account setup is temporarily unavailable.']);
}
