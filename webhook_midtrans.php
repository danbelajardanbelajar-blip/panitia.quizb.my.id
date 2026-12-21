<?php
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/midtrans_helper.php';
require_once __DIR__ . '/includes/subscription_helper.php';

header('Content-Type: application/json');

$rawJson = file_get_contents('php://input');
$data = json_decode($rawJson, true);

if (!is_array($data) || empty($data['order_id']) || empty($data['signature_key'])) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Invalid payload']);
    exit;
}

$orderId     = $data['order_id'];
$statusCode  = (string) ($data['status_code'] ?? '');
$grossAmount = (string) ($data['gross_amount'] ?? '');
$signature   = (string) ($data['signature_key'] ?? '');

if (!verifyMidtransSignature($orderId, $statusCode, $grossAmount, $signature)) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Invalid signature']);
    exit;
}

$pdo = getDB();
$stmt = $pdo->prepare("SELECT * FROM payments WHERE merchant_ref = ? LIMIT 1");
$stmt->execute([$orderId]);
$payment = $stmt->fetch();

if (!$payment) {
    http_response_code(404);
    echo json_encode(['success' => false, 'message' => 'Order not found']);
    exit;
}

// Idempotency: jangan proses ulang jika sudah PAID
if ($payment['status'] === 'PAID') {
    echo json_encode(['success' => true, 'message' => 'Already processed']);
    exit;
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
    SET status = ?, payment_method = ?, tripay_reference = COALESCE(?, tripay_reference), paid_at = COALESCE(?, paid_at), raw_callback = ?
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
    activateProSubscription($payment['user_id'], 30);

    try {
        $uStmt = $pdo->prepare("SELECT email, name FROM users WHERE id = ? LIMIT 1");
        $uStmt->execute([$payment['user_id']]);
        $user = $uStmt->fetch();

        if ($user && !empty($user['email'])) {
            require_once __DIR__ . '/includes/mail_helper.php';
            if (class_exists('MailHelper')) {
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
        error_log('Webhook email notification error: ' . $e->getMessage());
    }
}

echo json_encode(['success' => true]);
