<?php
require_once __DIR__ . '/workspace_directory.php';

function workspace_directory_call(string $action, array $details): array {
    $workspace = getenv('RMS_WORKSPACE');
    $key = getenv('RMS_WORKSPACE_PUBLISH_KEY');
    $directory = getenv('RMS_WORKSPACE_DIRECTORY_URL');
    if (!$workspace || !$directory || !preg_match('/^[a-f0-9]{64}$/D', (string)$key)) {
        throw new RuntimeException('The central auth directory is not configured.');
    }
    if (defined('RENTIVO_HOSTED') || (PHP_SAPI === 'cli-server' || defined('RENTIVO_LOCAL_APACHE')) && getenv('RMS_LOCAL_SHARED') && getenv('RMS_ENV') === 'development') {
        $entry = workspace_authorize_directory_call($workspace, $key);
        if ($action === 'admit_login') {
            return ['ticket'=>workspace_admit_login($workspace,$details['ip_key'],$details['account_key'])];
        }
        if ($action === 'release_login') {
            workspace_release_login($workspace,$details['ticket']);
        } elseif ($action === 'confirm_activation') {
            workspace_confirm_activation($workspace,$details['code_hash']);
        } elseif ($action === 'reserve_activation') {
            try {
                return ['id'=>workspace_reserve_activation($workspace,$entry,$details['code_hash'])];
            } catch (DomainException $error) {
                throw new InvalidArgumentException('The activation code is invalid, expired, or already used.');
            }
        } else {
            throw new InvalidArgumentException('Unknown directory operation.');
        }
        return ['ok'=>true];
    }
    $url = workspace_directory_base_url($directory) . '/api/workspaces/signup-directory.php';
    $request = curl_init($url);
    curl_setopt_array($request, [
        CURLOPT_POST=>true,
        CURLOPT_POSTFIELDS=>json_encode(['workspace'=>$workspace, 'publish_key'=>$key, 'action'=>$action] + $details, JSON_THROW_ON_ERROR),
        CURLOPT_HTTPHEADER=>['Content-Type: application/json'],
        CURLOPT_RETURNTRANSFER=>true,
        CURLOPT_CONNECTTIMEOUT=>3,
        CURLOPT_TIMEOUT=>7,
        CURLOPT_FOLLOWLOCATION=>false,
    ]);
    try {
        $body = curl_exec($request);
        $status = curl_getinfo($request, CURLINFO_RESPONSE_CODE);
        $data = is_string($body) ? json_decode($body, true) : null;
        if ($status === 409 && $action === 'reserve_activation') {
            throw new InvalidArgumentException('The activation code is invalid, expired, or already used.');
        }
        if ($status !== 200 || !is_array($data)) throw new RuntimeException('The central auth directory is unavailable.');
        return $data;
    } finally {
        curl_close($request);
    }
}
