<?php
require_once __DIR__ . '/config.php';
setCorsHeaders();

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    jsonResponse(['error' => 'Método não permitido'], 405);
}

requireAuth();

$allTransactions = loadData('transactions.json');
$settings = loadData('settings.json');
$pixApiEnabled = $settings['pixApiEnabled'] ?? true;

$seen = [];
$totalPending = 0;
$totalPaid = 0;
$totalExpired = 0;
$amountPending = 0;
$amountPaid = 0;

foreach ($allTransactions as $key => $data) {
    $uniqueKey = $data['externalId'] ?? $key;
    if (in_array($uniqueKey, $seen)) continue;
    $seen[] = $uniqueKey;

    if (!empty($data['paid'])) {
        $totalPaid++;
        $amountPaid += ($data['amountFloat'] ?? 0);
    } elseif (!empty($data['expired'])) {
        $totalExpired++;
    } else {
        $totalPending++;
        $amountPending += ($data['amountFloat'] ?? 0);
    }
}

jsonResponse([
    'pixApiEnabled'    => $pixApiEnabled,
    'totalPending'     => $totalPending,
    'totalPaid'        => $totalPaid,
    'totalExpired'     => $totalExpired,
    'amountPending'    => round($amountPending * 100) / 100,
    'amountPaid'       => round($amountPaid * 100) / 100,
    'totalTransactions' => $totalPending + $totalPaid + $totalExpired
]);
