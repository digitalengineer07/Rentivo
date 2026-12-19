<?php
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/backend/includes/workspace_images.php';
session_start();
if (empty($_SESSION['admin']) && empty($_SESSION['user_id'])) { http_response_code(403); exit; }
$file = workspace_image_directory() . '/developer.png';
if (!is_file($file)) $file = __DIR__ . '/assets/img/nikhil.png';
header('Content-Type: image/png');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, no-store');
readfile($file);
