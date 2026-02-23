<?php
require_once __DIR__ . '/config.php';
setCorsHeaders();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    jsonResponse(['error' => 'Método não permitido'], 405);
}

requireAuth();

$settings = loadData('settings.json');
$pixApiEnabled = $settings['pixApiEnabled'] ?? true;
$pixApiEnabled = !$pixApiEnabled;
$settings['pixApiEnabled'] = $pixApiEnabled;
saveData('settings.json', $settings);

jsonResponse(['pixApiEnabled' => $pixApiEnabled]);
