<?php
require_once __DIR__ . '/config.php';
setCorsHeaders();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    jsonResponse(['error' => 'Método não permitido'], 405);
}

// Verificar se a API PIX está ativa
$settings = loadData('settings.json');
$pixApiEnabled = $settings['pixApiEnabled'] ?? true;

if (!$pixApiEnabled) {
    jsonResponse(['error' => 'API PIX temporariamente desativada'], 503);
}

$input = getJsonInput();
$amount = $input['amount'] ?? null;

if (!$amount || !is_numeric($amount) || floatval($amount) <= 0) {
    jsonResponse(['error' => 'Valor inválido'], 400);
}

$amountFloat     = floatval($amount);
$trackingParams  = $input['trackingParams'] ?? [];
$customerName    = $input['customerName'] ?? 'Kit ferramentas';
$customerEmail   = $input['customerEmail'] ?? 'doador@doacaoangola.com';
$customerPhone   = $input['customerPhone'] ?? null;
$customerDocument = $input['customerDocument'] ?? null;

// ─── Capturar dados do browser para Facebook CAPI ───────────────────────────
$clientIp    = $_SERVER['HTTP_X_FORWARDED_FOR'] ?? $_SERVER['HTTP_X_REAL_IP'] ?? $_SERVER['REMOTE_ADDR'] ?? '';
// Pegar apenas o primeiro IP se houver vários
if (strpos($clientIp, ',') !== false) {
    $clientIp = trim(explode(',', $clientIp)[0]);
}
$clientUa    = $_SERVER['HTTP_USER_AGENT'] ?? '';
$fbp         = $input['fbp'] ?? null;
$fbc         = $input['fbc'] ?? null;
$eventId     = $input['event_id'] ?? ('ic_' . bin2hex(random_bytes(8)));
$sourceUrl   = $input['source_url'] ?? '';

// Obter token PixUp
$token = getAccessToken();
if (!$token) {
    jsonResponse(['error' => 'Erro ao obter token PixUp'], 500);
}

$externalId = 'DOA-' . time() . rand(100, 999);
$createdAt  = nowUTC();
$webhookUrl = getWebhookUrl();

// Gerar QR Code PIX via PixUp
$pixBody = [
    'amount'        => $amountFloat,
    'external_id'   => $externalId,
    'postbackUrl'   => $webhookUrl,
    'payerQuestion' => 'Doação Humanitária Angola',
    'payer'         => [
        'name'     => $customerName,
        'document' => $customerDocument ?: gerarCPFAleatorio()
    ]
];

$ch = curl_init('https://api.pixupbr.com/v2/pix/qrcode');
curl_setopt_array($ch, [
    CURLOPT_POST           => true,
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_HTTPHEADER     => [
        'accept: application/json',
        'content-type: application/json',
        'Authorization: Bearer ' . $token
    ],
    CURLOPT_POSTFIELDS     => json_encode($pixBody),
    CURLOPT_TIMEOUT        => 30,
]);

$response = curl_exec($ch);
$httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
curl_close($ch);

$pixData = json_decode($response, true);

if ($httpCode < 200 || $httpCode >= 300 || !$pixData) {
    jsonResponse(['error' => 'Erro na API PixUp', 'details' => $pixData], $httpCode ?: 500);
}

// Salvar transação (incluindo dados do browser para uso posterior no webhook)
$transactions = loadData('transactions.json');
$transactionData = [
    'transactionId'  => $pixData['transactionId'],
    'externalId'     => $externalId,
    'createdAt'      => $createdAt,
    'amountFloat'    => $amountFloat,
    'trackingParams' => $trackingParams,
    'customerName'   => $customerName,
    'customerEmail'  => $customerEmail,
    'paid'           => false,
    'expired'        => false,
    'paidAt'         => null,
    // Dados do browser para Facebook CAPI no webhook de pagamento
    'fbp'            => $fbp,
    'fbc'            => $fbc,
    'clientIp'       => $clientIp,
    'clientUa'       => $clientUa,
    'sourceUrl'      => $sourceUrl,
    'eventId'        => $eventId,
];

$transactions[$pixData['transactionId']] = $transactionData;
$transactions[$externalId] = $transactionData;
saveData('transactions.json', $transactions);

// Gerar QR Code como imagem
$qrImageUrl = 'https://api.qrserver.com/v1/create-qr-code/?size=250x250&data=' . urlencode($pixData['qrcode']);

// ─── Enviar evento waiting_payment para Utmify ─────────────────────────────
$amountInCents = round($amountFloat * 100);
$utmifyPayload = [
    'orderId'       => $pixData['transactionId'] ?: $externalId,
    'platform'      => 'PixUp',
    'paymentMethod' => 'pix',
    'status'        => 'waiting_payment',
    'createdAt'     => $createdAt,
    'approvedDate'  => null,
    'refundedAt'    => null,
    'products' => [[
        'id'           => 'DOACAO-ANGOLA-001',
        'name'         => 'Doacao Humanitaria Angola',
        'planId'       => null,
        'planName'     => null,
        'quantity'     => 1,
        'priceInCents' => $amountInCents
    ]],
    'customer'      => [
        'name'     => $customerName,
        'email'    => $customerEmail,
        'phone'    => $customerPhone ?: null,
        'document' => $customerDocument ?: null,
        'country'  => 'BR',
        'ip'       => $clientIp
    ],
    'trackingParameters' => [
        'utm_source'   => $trackingParams['utm_source'] ?? null,
        'utm_campaign' => $trackingParams['utm_campaign'] ?? null,
        'utm_medium'   => $trackingParams['utm_medium'] ?? null,
        'utm_content'  => $trackingParams['utm_content'] ?? null,
        'utm_term'     => $trackingParams['utm_term'] ?? null,
    ],
    'commission' => [
        'totalPriceInCents'     => $amountInCents,
        'gatewayFeeInCents'     => 0,
        'userCommissionInCents' => $amountInCents
    ],
    'isTest' => false
];

sendUtmify($utmifyPayload);

// ─── Enviar InitiateCheckout para Facebook CAPI (Server-Side) ──────────────
sendFacebookEvent('InitiateCheckout', [
    'event_id'    => $eventId,
    'value'       => $amountFloat,
    'order_id'    => $pixData['transactionId'] ?: $externalId,
    'email'       => $customerEmail,
    'name'        => $customerName,
    'phone'       => $customerPhone,
    'client_ip'   => $clientIp,
    'user_agent'  => $clientUa,
    'fbp'         => $fbp,
    'fbc'         => $fbc,
    'external_id' => $pixData['transactionId'] ?: $externalId,
    'source_url'  => $sourceUrl,
]);

jsonResponse([
    'transactionId' => $pixData['transactionId'],
    'externalId'    => $externalId,
    'createdAt'     => $createdAt,
    'status'        => $pixData['status'],
    'amount'        => $pixData['amount'],
    'qrcode'        => $pixData['qrcode'],
    'qrImageUrl'    => $qrImageUrl,
    'dueDate'       => $pixData['calendar']['dueDate'] ?? null,
    'eventId'       => $eventId,
]);
