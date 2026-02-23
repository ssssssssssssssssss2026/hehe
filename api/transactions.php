<?php
require_once __DIR__ . '/config.php';
setCorsHeaders();

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    jsonResponse(['error' => 'Método não permitido'], 405);
}

requireAuth();

$allTransactions = loadData('transactions.json');
$seen = [];
$transactions = [];

foreach ($allTransactions as $key => $data) {
    $uniqueKey = $data['externalId'] ?? $key;
    if (in_array($uniqueKey, $seen)) continue;
    $seen[] = $uniqueKey;

    // Encontrar o transactionId real (não o externalId)
    $transactionId = $key;
    if (strpos($key, 'DOA-') === 0) {
        foreach ($allTransactions as $k => $v) {
            if (strpos($k, 'DOA-') !== 0 && ($v['externalId'] ?? '') === $key) {
                $transactionId = $k;
                break;
            }
        }
    }

    $status = 'PENDING';
    if (!empty($data['paid'])) {
        $status = 'PAID';
    } elseif (!empty($data['expired'])) {
        $status = 'EXPIRED';
    }

    $transactions[] = [
        'transactionId' => $transactionId,
        'externalId'    => $data['externalId'] ?? '',
        'amount'        => $data['amountFloat'] ?? 0,
        'status'        => $status,
        'createdAt'     => $data['createdAt'] ?? '',
        'paidAt'        => $data['paidAt'] ?? null,
        'customerName'  => $data['customerName'] ?? 'N/A',
        'customerEmail' => $data['customerEmail'] ?? 'N/A',
    ];
}

// Ordenar por data de criação (mais recente primeiro)
usort($transactions, function($a, $b) {
    return strcmp($b['createdAt'], $a['createdAt']);
});

jsonResponse(['transactions' => $transactions]);
