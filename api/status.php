<?php
require_once __DIR__ . '/config.php';
setCorsHeaders();

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    jsonResponse(['error' => 'Método não permitido'], 405);
}

$transactionId = $_GET['transactionId'] ?? '';

if (empty($transactionId)) {
    jsonResponse(['error' => 'transactionId é obrigatório'], 400);
}

// Primeiro verificar no armazenamento local
$transactions = loadData('transactions.json');

if (isset($transactions[$transactionId]) && $transactions[$transactionId]['paid']) {
    jsonResponse([
        'status' => 'PAID',
        'paidAt' => $transactions[$transactionId]['paidAt'],
        'purchaseEventId' => $transactions[$transactionId]['purchaseEventId'] ?? null
    ]);
}

// Se não está marcado como pago localmente, consultar na PixUp
$pixupData = checkPixUpStatus($transactionId);

if ($pixupData && isset($pixupData['status']) && strtoupper($pixupData['status']) === 'PAID') {
    // Atualizar localmente
    $paidAt = nowUTC();
    $storedData = $transactions[$transactionId] ?? [];
    $amount = $storedData['amountFloat'] ?? 0;
    $amountInCents = round($amount * 100);
    
    // Gerar event_id para Purchase
    $purchaseEventId = 'pur_' . bin2hex(random_bytes(8));
    
    if (isset($transactions[$transactionId])) {
        $transactions[$transactionId]['paid'] = true;
        $transactions[$transactionId]['paidAt'] = $paidAt;
        $transactions[$transactionId]['purchaseEventId'] = $purchaseEventId;
        
        // Atualizar também pelo externalId
        $extId = $transactions[$transactionId]['externalId'] ?? '';
        if ($extId && isset($transactions[$extId])) {
            $transactions[$extId]['paid'] = true;
            $transactions[$extId]['paidAt'] = $paidAt;
            $transactions[$extId]['purchaseEventId'] = $purchaseEventId;
        }
        
        saveData('transactions.json', $transactions);
        
        // ─── Enviar evento paid para Utmify ─────────────────────────────────
        $utmifyPayload = [
            'orderId'       => $transactionId,
            'platform'      => 'PixUp',
            'paymentMethod' => 'pix',
            'status'        => 'paid',
            'createdAt'     => $storedData['createdAt'],
            'approvedDate'  => $paidAt,
            'refundedAt'    => null,
            'customer'      => [
                'name'     => $storedData['customerName'] ?? 'Kit ferramentas',
                'email'    => $storedData['customerEmail'] ?? 'doador@doacaoangola.com',
                'phone'    => null,
                'document' => null,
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
        
        sendUtmify($utmifyPayload);
        
        // ─── Enviar Purchase para Facebook CAPI ─────────────────────────────
        sendFacebookEvent('Purchase', [
            'event_id'    => $purchaseEventId,
            'value'       => $amount,
            'order_id'    => $transactionId,
            'email'       => $storedData['customerEmail'] ?? null,
            'name'        => $storedData['customerName'] ?? null,
            'client_ip'   => $storedData['clientIp'] ?? null,
            'user_agent'  => $storedData['clientUa'] ?? null,
            'fbp'         => $storedData['fbp'] ?? null,
            'fbc'         => $storedData['fbc'] ?? null,
            'external_id' => $transactionId,
            'source_url'  => $storedData['sourceUrl'] ?? '',
        ]);
    }
    
    jsonResponse([
        'status' => 'PAID',
        'paidAt' => $paidAt,
        'purchaseEventId' => $purchaseEventId
    ]);
}

jsonResponse(['status' => 'PENDING']);
