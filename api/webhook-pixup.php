<?php
require_once __DIR__ . '/config.php';
setCorsHeaders();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    jsonResponse(['error' => 'Método não permitido'], 405);
}

$input = getJsonInput();

// Log do webhook
$logFile = DATA_DIR . 'webhook_log.txt';
$logEntry = date('Y-m-d H:i:s') . ' | ' . json_encode($input) . "\n";
file_put_contents($logFile, $logEntry, FILE_APPEND | LOCK_EX);

$event = $input['requestBody'] ?? $input;
$status = strtoupper($event['status'] ?? '');

if ($status !== 'PAID') {
    jsonResponse(['message' => 'Evento ignorado', 'status' => $status]);
}

$transactionId = $event['transactionId'] ?? '';
$externalId    = $event['external_id'] ?? '';
$amount        = floatval($event['amount'] ?? 0);
$amountInCents = round($amount * 100);
$approvedDate  = $event['dateApproval'] ?? nowUTC();

// Atualizar transação local
$transactions = loadData('transactions.json');
$storedData = $transactions[$transactionId] ?? $transactions[$externalId] ?? [];

if (isset($transactions[$transactionId])) {
    $transactions[$transactionId]['paid'] = true;
    $transactions[$transactionId]['paidAt'] = $approvedDate;
}
if (isset($transactions[$externalId])) {
    $transactions[$externalId]['paid'] = true;
    $transactions[$externalId]['paidAt'] = $approvedDate;
}

saveData('transactions.json', $transactions);

// ─── Enviar evento paid para Utmify ─────────────────────────────────────────
$utmifyPayload = [
    'orderId'       => $transactionId ?: $externalId ?: ('WH-' . time()),
    'platform'      => 'PixUp',
    'paymentMethod' => 'pix',
    'status'        => 'paid',
    'createdAt'     => $storedData['createdAt'] ?? $approvedDate,
    'approvedDate'  => $approvedDate,
    'refundedAt'    => null,
    'customer'      => [
        'name'     => $event['creditParty']['name'] ?? $storedData['customerName'] ?? 'Kit ferramentas',
        'email'    => $event['creditParty']['email'] ?? $storedData['customerEmail'] ?? 'doador@doacaoangola.com',
        'phone'    => null,
        'document' => $event['creditParty']['taxId'] ?? null,
        'country'  => 'BR',
        'ip'       => $storedData['clientIp'] ?? null
    ],
    'products' => [[
        'id'           => 'DOACAO-ANGOLA-001',
        'name'         => 'Doação Humanitária Angola',
        'planId'       => null,
        'planName'     => null,
        'quantity'     => 1,
        'priceInCents' => $amountInCents
    ]],
    'trackingParameters' => [
        'src'          => $storedData['trackingParams']['src'] ?? null,
        'sck'          => $storedData['trackingParams']['sck'] ?? null,
        'utm_source'   => $storedData['trackingParams']['utm_source'] ?? null,
        'utm_campaign' => $storedData['trackingParams']['utm_campaign'] ?? null,
        'utm_medium'   => $storedData['trackingParams']['utm_medium'] ?? null,
        'utm_content'  => $storedData['trackingParams']['utm_content'] ?? null,
        'utm_term'     => $storedData['trackingParams']['utm_term'] ?? null,
    ],
    'commission' => [
        'totalPriceInCents'     => $amountInCents,
        'gatewayFeeInCents'     => 0,
        'userCommissionInCents' => $amountInCents
    ],
    'isTest' => false
];

$utmResult = sendUtmify($utmifyPayload);

// ─── Enviar Purchase para Facebook CAPI (Server-Side) ───────────────────────
$purchaseEventId = 'pur_' . bin2hex(random_bytes(8));

sendFacebookEvent('Purchase', [
    'event_id'    => $purchaseEventId,
    'value'       => $amount,
    'order_id'    => $transactionId ?: $externalId,
    'email'       => $event['creditParty']['email'] ?? $storedData['customerEmail'] ?? null,
    'name'        => $event['creditParty']['name'] ?? $storedData['customerName'] ?? null,
    'phone'       => null,
    'client_ip'   => $storedData['clientIp'] ?? null,
    'user_agent'  => $storedData['clientUa'] ?? null,
    'fbp'         => $storedData['fbp'] ?? null,
    'fbc'         => $storedData['fbc'] ?? null,
    'external_id' => $transactionId ?: $externalId,
    'source_url'  => $storedData['sourceUrl'] ?? '',
]);

jsonResponse(['message' => 'OK', 'utmify' => $utmResult, 'fb_event_id' => $purchaseEventId]);
