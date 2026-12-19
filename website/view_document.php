<?php
require_once __DIR__ . '/db.php';
session_start();
SecureDocumentAccess::serveDocument($conn,($_GET['download'] ?? '') === '1');
