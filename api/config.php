<?php
// ─── Configurações do Sistema ────────────────────────────────────────────────

// Credenciais PixUp
define('PIXUP_CLIENT_ID', 'Maria2327_7691014355792199');
define('PIXUP_SECRET',    'b2779c681e736bc685c3f07538c2467e15e43eec1b458ae167ca198b67e6ab8b');

// Credencial Utmify
define('UTMIFY_API_TOKEN', '95U5aOQTazVkZ4Y1GI1V2wZyX5AzNwJ5pC8o');
define('UTMIFY_ENDPOINT',  'https://api.utmify.com.br/api-credentials/orders');

// Facebook Conversions API
define('FB_PIXEL_ID',     '864689236071773');
define('FB_ACCESS_TOKEN', 'EAFfSimHw6rMBQ7SdJ0tYJZC675w1KWmahCui7mlUK3PlWPndgtZCJn8iGT2Rt1VbOusLjiExjVK45A9MnLtw8MRdd9LOsJOqveDsBmO2TE6OgK8hHgSSddDQv29gkHZAdsohyDxbNrLiAbw1yRsVGP5LqfiRaeWhpXuUoaH1DmKNFq3tgM7SeVKF2Oaijr9pQZDZD');
define('FB_API_VERSION',  'v21.0');

// Senha do Painel (hash bcrypt - senha original não visível)
define('PAINEL_PASSWORD_HASH', '$2y$10$41UJ.G0gGbP0GRV6ta9NYu9bfHQJxZvXUa0aPyLRx5TkIfla1djla');

// Diretório de dados (relativo à raiz do site)
define('DATA_DIR', __DIR__ . '/../data/');

// ─── Headers CORS ────────────────────────────────────────────────────────────
function setCorsHeaders() {
    header('Content-Type: application/json; charset=utf-8');
    header('Access-Control-Allow-Origin: *');
    header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
    header('Access-Control-Allow-Headers: Content-Type, x-session-token');

    if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
        http_response_code(200);
        exit;
    }
}

// ─── Helpers ─────────────────────────────────────────────────────────────────

function nowUTC() {
    return gmdate('Y-m-d H:i:s');
}

function getJsonInput() {
    $raw = file_get_contents('php://input');
    return json_decode($raw, true) ?: [];
}

function jsonResponse($data, $code = 200) {
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

// ─── Armazenamento em arquivo JSON ───────────────────────────────────────────

function loadData($file) {
    $path = DATA_DIR . $file;
    if (!file_exists($path)) return [];
    $content = file_get_contents($path);
    return json_decode($content, true) ?: [];
}

function saveData($file, $data) {
    $path = DATA_DIR . $file;
    if (!is_dir(DATA_DIR)) {
        mkdir(DATA_DIR, 0755, true);
    }
    file_put_contents($path, json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), LOCK_EX);
}

// ─── Token PixUp (cache em arquivo) ─────────────────────────────────────────

function getAccessToken() {
    $tokenFile = DATA_DIR . 'pixup_token.json';
    
    if (file_exists($tokenFile)) {
        $cached = json_decode(file_get_contents($tokenFile), true);
        if ($cached && isset($cached['token']) && time() < $cached['expiry']) {
            return $cached['token'];
        }
    }

    $credentials = base64_encode(PIXUP_CLIENT_ID . ':' . PIXUP_SECRET);

    $ch = curl_init('https://api.pixupbr.com/v2/oauth/token');
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER     => [
            'accept: application/json',
            'Authorization: Basic ' . $credentials
        ],
        CURLOPT_TIMEOUT        => 30,
    ]);

    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($httpCode !== 200) {
        return false;
    }

    $data = json_decode($response, true);
    if (!isset($data['access_token'])) {
        return false;
    }

    // Salvar token em cache (expira 60s antes do real)
    $cacheData = [
        'token'  => $data['access_token'],
        'expiry' => time() + ($data['expires_in'] - 60)
    ];
    
    if (!is_dir(DATA_DIR)) mkdir(DATA_DIR, 0755, true);
    file_put_contents($tokenFile, json_encode($cacheData), LOCK_EX);

    return $data['access_token'];
}

// ─── Enviar para Utmif// ─── Enviar para Utmify ─────────────────────────────

function sendUtmify($payload) {
    $ch = curl_init(UTMIFY_ENDPOINT);
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER     => [
            'Content-Type: application/json',
            'x-api-token: ' . UTMIFY_API_TOKEN
        ],
        CURLOPT_POSTFIELDS     => json_encode($payload),
        CURLOPT_TIMEOUT        => 30,
    ]);

    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $error = curl_error($ch);
    curl_close($ch);

    // Log de requisição Utmify
    $logFile = DATA_DIR . 'utmify_log.txt';
    $logEntry = date('Y-m-d H:i:s') . ' | HTTP ' . $httpCode . ' | Error: ' . $error . ' | Response: ' . substr($response, 0, 200) . "\n";
    file_put_contents($logFile, $logEntry, FILE_APPEND | LOCK_EX);

    return ['ok' => ($httpCode >= 200 && $httpCode < 300), 'status' => $httpCode, 'body' => $response];
}

// ─── Consultar status PixUp ─────────────────────────────────────────────────

function checkPixUpStatus($transactionId) {
    $token = getAccessToken();
    if (!$token) return null;

    $ch = curl_init("https://api.pixupbr.com/v2/pix/qrcode/{$transactionId}");
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER     => [
            'accept: application/json',
            'Authorization: Bearer ' . $token
        ],
        CURLOPT_TIMEOUT        => 30,
    ]);

    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($httpCode !== 200) return null;
    return json_decode($response, true);
}

// ─── Sessões do painel ──────────────────────────────────────────────────────

function validateSession() {
    $token = $_SERVER['HTTP_X_SESSION_TOKEN'] ?? '';
    if (empty($token)) return false;

    $sessions = loadData('sessions.json');
    if (!isset($sessions[$token])) return false;

    // Sessão expira em 24h
    if (time() - $sessions[$token]['createdAt'] > 86400) {
        unset($sessions[$token]);
        saveData('sessions.json', $sessions);
        return false;
    }

    return true;
}

function requireAuth() {
    if (!validateSession()) {
        jsonResponse(['error' => 'Não autorizado'], 401);
    }
}

// ─── Gerar CPF aleatório ────────────────────────────────────────────────────

function gerarCPFAleatorio() {
    $n = [];
    for ($i = 0; $i < 9; $i++) {
        $n[] = rand(1, 9);
    }
    
    $sum = 0;
    for ($i = 0; $i < 9; $i++) {
        $sum += $n[$i] * (10 - $i);
    }
    $d1 = $sum % 11;
    $n[] = ($d1 < 2) ? 0 : 11 - $d1;

    $sum = 0;
    for ($i = 0; $i < 10; $i++) {
        $sum += $n[$i] * (11 - $i);
    }
    $d2 = $sum % 11;
    $n[] = ($d2 < 2) ? 0 : 11 - $d2;

    return implode('', $n);
}

// ─── Obter URL base do webhook ──────────────────────────────────────────────

function getWebhookUrl() {
    $protocol = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    if (isset($_SERVER['HTTP_X_FORWARDED_PROTO'])) {
        $protocol = $_SERVER['HTTP_X_FORWARDED_PROTO'];
    }
    $host = $_SERVER['HTTP_HOST'];
    return "{$protocol}://{$host}/api/webhook-pixup.php";
}

// ─── Facebook Conversions API (Server-Side) ────────────────────────────────

function sendFacebookEvent($eventName, $eventData) {
    $url = 'https://graph.facebook.com/' . FB_API_VERSION . '/' . FB_PIXEL_ID . '/events?access_token=' . FB_ACCESS_TOKEN;

    $eventTime = time();
    $eventId   = $eventData['event_id'] ?? ('srv_' . bin2hex(random_bytes(12)));

    // Preparar user_data com hashing SHA256 onde necessário
    $userData = [];

    // Email - hash obrigatório
    if (!empty($eventData['email'])) {
        $userData['em'] = [hash('sha256', strtolower(trim($eventData['email'])))];
    }

    // Telefone - hash obrigatório
    if (!empty($eventData['phone'])) {
        $phone = preg_replace('/[^0-9]/', '', $eventData['phone']);
        if ($phone) $userData['ph'] = [hash('sha256', $phone)];
    }

    // Nome - hash obrigatório
    if (!empty($eventData['name'])) {
        $names = explode(' ', trim($eventData['name']));
        $userData['fn'] = [hash('sha256', strtolower($names[0]))];
        if (count($names) > 1) {
            $userData['ln'] = [hash('sha256', strtolower(end($names)))];
        }
    }

    // País - hash obrigatório
    $userData['country'] = [hash('sha256', 'br')];

    // IP do cliente - NÃO fazer hash
    if (!empty($eventData['client_ip'])) {
        $userData['client_ip_address'] = $eventData['client_ip'];
    }

    // User Agent - NÃO fazer hash
    if (!empty($eventData['user_agent'])) {
        $userData['client_user_agent'] = $eventData['user_agent'];
    }

    // fbc (Facebook Click ID) - NÃO fazer hash
    if (!empty($eventData['fbc'])) {
        $userData['fbc'] = $eventData['fbc'];
    }

    // fbp (Facebook Browser ID) - NÃO fazer hash
    if (!empty($eventData['fbp'])) {
        $userData['fbp'] = $eventData['fbp'];
    }

    // external_id - hash recomendado
    if (!empty($eventData['external_id'])) {
        $userData['external_id'] = [hash('sha256', strtolower($eventData['external_id']))];
    }

    // Preparar custom_data
    $customData = [
        'currency'     => 'BRL',
        'value'        => floatval($eventData['value'] ?? 0),
        'content_name' => 'Doação Humanitária Angola',
        'content_type' => 'product',
        'content_ids'  => ['DOACAO-ANGOLA-001'],
    ];

    if (!empty($eventData['order_id'])) {
        $customData['order_id'] = $eventData['order_id'];
    }

    // Montar evento
    $event = [
        'event_name'      => $eventName,
        'event_time'      => $eventTime,
        'event_id'        => $eventId,
        'action_source'   => 'website',
        'event_source_url' => $eventData['source_url'] ?? '',
        'user_data'       => $userData,
        'custom_data'     => $customData,
    ];

    $payload = json_encode(['data' => [$event]]);

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
        CURLOPT_POSTFIELDS     => $payload,
        CURLOPT_TIMEOUT        => 15,
    ]);

    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    // Log do evento Facebook
    $logFile = DATA_DIR . 'fb_events_log.txt';
    $logEntry = date('Y-m-d H:i:s') . ' | ' . $eventName . ' | HTTP ' . $httpCode . ' | ' . $response . "\n";
    file_put_contents($logFile, $logEntry, FILE_APPEND | LOCK_EX);

    return ['ok' => ($httpCode >= 200 && $httpCode < 300), 'status' => $httpCode, 'body' => $response];
}
