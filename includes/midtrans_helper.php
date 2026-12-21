<?php
require_once __DIR__ . '/env_helper.php';

function getMidtransConfig() {
    $mode = strtolower(trim($_ENV['MIDTRANS_MODE'] ?? 'sandbox'));
    $isProd = ($mode === 'production');

    return [
        'mode' => $isProd ? 'production' : 'sandbox',
        'snap_api_url' => $isProd
            ? 'https://app.midtrans.com/snap/v1/transactions'
            : 'https://app.sandbox.midtrans.com/snap/v1/transactions',
        'server_key' => trim($_ENV['MIDTRANS_SERVER_KEY'] ?? ''),
        'client_key' => trim($_ENV['MIDTRANS_CLIENT_KEY'] ?? ''),
    ];
}

function isMidtransConfigured() {
    $cfg = getMidtransConfig();
    if (empty($cfg['server_key'])) {
        return false;
    }
    if (strpos($cfg['server_key'], 'your_midtrans') !== false) {
        return false;
    }
    return true;
}

function createMidtransSnapTransaction($user, $plan, $orderId, $finishUrl) {
    $cfg = getMidtransConfig();
    $amount = (int) $plan['price'];

    $payload = [
        'transaction_details' => [
            'order_id'     => $orderId,
            'gross_amount' => $amount,
        ],
        'item_details' => [
            [
                'id'       => $plan['slug'],
                'price'    => $amount,
                'quantity' => 1,
                'name'     => $plan['name'] . ' (30 Hari)',
            ]
        ],
        'customer_details' => [
            'first_name' => $user['name'] ?? 'Pengguna Panitia',
            'email'      => $user['email'] ?? 'user@example.com',
        ],
        'callbacks' => [
            'finish' => $finishUrl,
        ],
    ];

    $ch = curl_init();
    curl_setopt_array($ch, [
        CURLOPT_URL            => $cfg['snap_api_url'],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 20,
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => json_encode($payload),
        CURLOPT_HTTPHEADER     => [
            'Content-Type: application/json',
            'Accept: application/json',
            'Authorization: Basic ' . base64_encode($cfg['server_key'] . ':'),
        ],
    ]);

    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlErr  = curl_error($ch);
    curl_close($ch);

    if ($curlErr) {
        return ['success' => false, 'message' => 'Koneksi ke Midtrans gagal: ' . $curlErr];
    }

    $decoded = json_decode($response, true);
    if (!is_array($decoded) || $httpCode >= 400 || empty($decoded['redirect_url'])) {
        $errMsg = !empty($decoded['error_messages'])
            ? implode(', ', (array) $decoded['error_messages'])
            : ($decoded['status_message'] ?? 'Respons Midtrans tidak valid.');
        return ['success' => false, 'message' => $errMsg];
    }

    return [
        'success'      => true,
        'token'        => $decoded['token'] ?? null,
        'redirect_url' => $decoded['redirect_url'],
    ];
}

function verifyMidtransSignature($orderId, $statusCode, $grossAmount, $signatureKey) {
    $cfg = getMidtransConfig();
    if (empty($cfg['server_key']) || empty($signatureKey)) {
        return false;
    }
    $localSignature = hash('sha512', $orderId . $statusCode . $grossAmount . $cfg['server_key']);
    return hash_equals($localSignature, $signatureKey);
}
