<?php
require_once __DIR__ . '/../../includes/workspace_directory.php';
header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store');

try {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        header('Allow: POST');
        http_response_code(405);
        echo json_encode(['message'=>'Use POST for workspace signup.']);
        exit;
    }
    $body = file_get_contents('php://input', false, null, 0, 2049);
    $payload = is_string($body) && strlen($body) <= 2048 ? json_decode($body, true) : null;
    if (is_string($payload['activation_code'] ?? null)) {
        echo json_encode(['url'=>workspace_find_signup($payload['activation_code'])]);
    } elseif (is_string($payload['workspace'] ?? null) && is_string($payload['publish_key'] ?? null)) {
        $workspace = $payload['workspace'];
        $entry = workspace_authorize_directory_call($workspace, $payload['publish_key']);
        $field = static function (string $name) use ($payload): string {
            if (!is_string($payload[$name] ?? null)) throw new InvalidArgumentException('Invalid directory fields.');
            return $payload[$name];
        };
        switch ($payload['action'] ?? '') {
            case 'reserve_activation':
                echo json_encode(['id'=>workspace_reserve_activation($workspace, $entry, $field('code_hash'))]);
                break;
            case 'confirm_activation':
                workspace_confirm_activation($workspace, $field('code_hash'));
                echo json_encode(['ok'=>true]);
                break;
            case 'admit_login':
                echo json_encode(['ticket'=>workspace_admit_login($workspace, $field('ip_key'), $field('account_key'))]);
                break;
            case 'release_login':
                workspace_release_login($workspace, $field('ticket'));
                echo json_encode(['ok'=>true]);
                break;
            default:
                throw new InvalidArgumentException('Invalid directory action.');
        }
    } else {
        throw new InvalidArgumentException('Invalid signup directory request.');
    }
} catch (DomainException $error) {
    http_response_code(409);
    echo json_encode(['message'=>$error->getMessage()]);
} catch (InvalidArgumentException $error) {
    http_response_code(400);
    echo json_encode(['message'=>$error->getMessage()]);
} catch (Throwable $error) {
    error_log('Signup directory failed: ' . $error->getMessage());
    http_response_code(503);
    echo json_encode(['message'=>'The signup directory is temporarily unavailable.']);
}
