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
        'core_api_url' => $isProd
            ? 'https://api.midtrans.com/v2'
            : 'https://api.sandbox.midtrans.com/v2',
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

function getMidtransTransactionStatus($orderId) {
    if (!isMidtransConfigured() || empty($orderId)) {
        return ['success' => false, 'message' => 'Midtrans not configured'];
    }
    $cfg = getMidtransConfig();
    $ch = curl_init();
    curl_setopt_array($ch, [
        CURLOPT_URL            => $cfg['core_api_url'] . '/' . urlencode($orderId) . '/status',
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 15,
        CURLOPT_HTTPHEADER     => [
            'Accept: application/json',
            'Authorization: Basic ' . base64_encode($cfg['server_key'] . ':'),
        ],
    ]);
    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    $decoded = json_decode($response, true);
    if (!is_array($decoded) || $httpCode >= 400 || empty($decoded['transaction_status'])) {
        return ['success' => false, 'message' => $decoded['error'] ?? ($decoded['status_message'] ?? 'Status check failed')];
    }

    return ['success' => true, 'data' => $decoded];
}

function applyMidtransStatusUpdate($pdo, $payment, $data, $rawJson = null) {
    if (!$payment || $payment['status'] === 'PAID') {
        return $payment['status'] ?? 'PAID';
    }

    $txStatus    = strtolower($data['transaction_status'] ?? '');
    $fraudStatus = strtolower($data['fraud_status'] ?? '');
    $paymentType = $data['payment_type'] ?? $payment['payment_method'];

    $newStatus = 'UNPAID';
    if ($txStatus === 'settlement' || ($txStatus === 'capture' && ($fraudStatus === '' || $fraudStatus === 'accept'))) {
        $newStatus = 'PAID';
    } elseif ($txStatus === 'expire') {
        $newStatus = 'EXPIRED';
    } elseif (in_array($txStatus, ['cancel', 'deny', 'failure'], true)) {
        $newStatus = 'FAILED';
    } elseif (in_array($txStatus, ['refund', 'partial_refund'], true)) {
        $newStatus = 'REFUND';
    }

    $paidAt = ($newStatus === 'PAID') ? date('Y-m-d H:i:s') : null;
    $upd = $pdo->prepare("
        UPDATE payments
        SET status = ?, payment_method = ?, tripay_reference = COALESCE(?, tripay_reference), paid_at = COALESCE(?, paid_at), raw_callback = COALESCE(?, raw_callback)
        WHERE id = ?
    ");
    $upd->execute([
        $newStatus,
        $paymentType,
        $data['transaction_id'] ?? null,
        $paidAt,
        $rawJson,
        $payment['id'],
    ]);

    if ($newStatus === 'PAID') {
        require_once __DIR__ . '/subscription_helper.php';
        activateProSubscription($payment['user_id'], 30);

        try {
            $uStmt = $pdo->prepare("SELECT email, name FROM users WHERE id = ? LIMIT 1");
            $uStmt->execute([$payment['user_id']]);
            $user = $uStmt->fetch();

            if ($user && !empty($user['email'])) {
                require_once __DIR__ . '/mail_helper.php';
                if (class_exists('MailHelper')) {
                    $orderId = $payment['merchant_ref'];
                    $subject = "Pembayaran Berhasil - Akun Pro Aktif (" . $orderId . ")";
                    $messageHTML = "
                    <div style='font-family: Arial, sans-serif; max-width: 600px; margin: 0 auto; border: 1px solid #e2e8f0; border-radius: 12px; overflow: hidden;'>
                        <div style='background-color: #4f46e5; padding: 20px; text-align: center;'>
                            <h2 style='color: white; margin: 0;'>Pembayaran Berhasil</h2>
                        </div>
                        <div style='padding: 24px; color: #333;'>
                            <p>Halo <strong>" . htmlspecialchars($user['name']) . "</strong>,</p>
                            <p>Terima kasih! Pembayaran Anda untuk paket <strong>Pro Bulanan (Rp " . number_format($payment['amount'], 0, ',', '.') . ")</strong> dengan nomor invoice <strong>" . htmlspecialchars($orderId) . "</strong> telah kami terima.</p>
                            <p>Akun Anda kini aktif selama <strong>30 hari</strong> dengan akses penuh ke seluruh fitur (Kegiatan Unlimited, Kolaborasi Tim, dan Export Word).</p>
                            <br>
                            <p>Salam,<br>Tim Admin Panitia</p>
                        </div>
                    </div>";
                    MailHelper::sendNotification($user['email'], $subject, $messageHTML);
                }
            }
        } catch (\Throwable $e) {
            error_log('Payment email notification error: ' . $e->getMessage());
        }
    }

    return $newStatus;
}
