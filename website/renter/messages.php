<?php
require_once __DIR__ . '/../db.php';
require_once __DIR__ . '/../backend/includes/message_http.php';
workspace_message_endpoint($conn, 'resident', true);
