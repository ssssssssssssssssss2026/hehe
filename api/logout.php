<?php
require_once __DIR__ . '/config.php';
setCorsHeaders();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    jsonResponse(['error' => 'Método não permitido'], 405);
}

requireAuth();

$token = $_SERVER['HTTP_X_SESSION_TOKEN'] ?? '';
$sessions = loadData('sessions.json');
unset($sessions[$token]);
saveData('sessions.json', $sessions);

jsonResponse(['ok' => true]);
