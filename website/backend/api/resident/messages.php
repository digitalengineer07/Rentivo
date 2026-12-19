<?php
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../../includes/message_http.php';
workspace_message_endpoint($conn, 'resident', false);
