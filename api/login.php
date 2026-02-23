<?php
require_once __DIR__ . '/config.php';
setCorsHeaders();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    jsonResponse(['error' => 'Método não permitido'], 405);
}

$input = getJsonInput();
$password = $input['password'] ?? '';

if (!password_verify($password, PAINEL_PASSWORD_HASH)) {
    jsonResponse(['error' => 'Senha incorreta'], 401);
}

// Gerar token de sessão
$token = bin2hex(random_bytes(32));
$sessions = loadData('sessions.json');
$sessions[$token] = ['createdAt' => time()];
saveData('sessions.json', $sessions);

jsonResponse(['token' => $token]);
