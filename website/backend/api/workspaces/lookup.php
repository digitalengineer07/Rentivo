<?php
require_once __DIR__ . '/../../includes/workspace_directory.php';
header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store');
try {
    if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
        header('Allow: GET');
        http_response_code(405);
        echo json_encode(['message'=>'Use GET to look up a workspace.']);
        exit;
    }
    $id = $_GET['id'] ?? '';
    if (!is_string($id)) throw new InvalidArgumentException('Enter a valid Landlord ID.');
    $workspace = workspace_lookup($id);
    if (!$workspace) {
        http_response_code(404);
        echo json_encode(['message'=>'No workspace found for this Landlord ID.']);
        exit;
    }
    echo json_encode($workspace);
} catch (InvalidArgumentException $error) {
    http_response_code(400);
    echo json_encode(['message'=>$error->getMessage()]);
} catch (Throwable $error) {
    error_log('Workspace lookup failed: ' . $error->getMessage());
    http_response_code(503);
    echo json_encode(['message'=>'Workspace lookup is temporarily unavailable.']);
}
