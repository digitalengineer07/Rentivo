<?php
require_once __DIR__ . '/SecureCommunicationService.php';
require_once __DIR__ . '/api_auth.php';

function workspace_message_endpoint(mysqli $conn, string $role, bool $web): void {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    try {
        if ($web) {
            if (session_status() !== PHP_SESSION_ACTIVE) session_start();
            $id = (int)($_SESSION[$role === 'admin' ? 'admin_id' : 'user_id'] ?? 0);
            if (!$id || ($role === 'admin' && !isset($_SESSION['admin']))) throw new DomainException('Sign in required.', 403);
            $workspace = SecureCommunicationService::assertWorkspace($_SESSION['workspace_slug'] ?? '');
        } else {
            $identity = api_require_auth($conn, $role);
            $id = $identity['id'];
            $workspace = $identity['workspace_slug'];
        }
        $method = $_SERVER['REQUEST_METHOD'];
        $input = $_GET;
        if ($method === 'POST') {
            if ($web) {
                if (!verifyCsrfToken($_POST['csrf'] ?? null)) throw new DomainException('Invalid form token.', 403);
                $input = $_POST;
            } else {
                $input = json_decode(file_get_contents('php://input', false, null, 0, 65537), true);
                if (!is_array($input)) throw new DomainException('Invalid message request.', 400);
            }
        } elseif ($method !== 'GET') {
            header('Allow: GET, POST');
            throw new DomainException('Unsupported method.', 405);
        }
        if ($role === 'admin') {
            $renter = filter_var($input['renter_id'] ?? null, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
            if (!$renter) throw new DomainException('Choose a resident.', 400);
        } else {
            $renter = $id;
            foreach ([$_GET, $input] as $params) {
                if (array_key_exists('renter_id', $params) && filter_var($params['renter_id'], FILTER_VALIDATE_INT) !== $id) {
                    throw new DomainException('Thread not found.', 404);
                }
            }
        }
        if ($method === 'GET') {
            $result = ['messages'=>SecureCommunicationService::getThread($conn, $workspace, $renter)];
            if ($web) $result['csrf'] = getCsrfToken();
        } else {
            $body = $input['message_body'] ?? null;
            if (!is_string($body)) throw new DomainException('Enter a message.', 400);
            $message = $role === 'admin'
                ? SecureCommunicationService::sendAdminMessage($conn, $workspace, $id, $renter, $body)
                : SecureCommunicationService::sendRenterReply($conn, $workspace, $id, $body);
            http_response_code(201);
            $result = ['id'=>$message];
        }
        echo json_encode($result, JSON_HEX_TAG | JSON_HEX_AMP | JSON_THROW_ON_ERROR);
    } catch (DomainException $error) {
        http_response_code($error->getCode());
        echo json_encode(['message'=>$error->getMessage()]);
    } catch (Throwable $error) {
        error_log('Workspace messages: ' . $error->getMessage());
        http_response_code(503);
        echo json_encode(['message'=>'Messages are temporarily unavailable.']);
    }
}
