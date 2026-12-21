<?php
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/midtrans_helper.php';
require_once __DIR__ . '/includes/subscription_helper.php';

header('Content-Type: application/json');

$rawJson = file_get_contents('php://input');
$data = json_decode($rawJson, true);

if (!is_array($data) || empty($data['order_id'])) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Invalid payload']);
    exit;
}

$orderId     = $data['order_id'];
$statusCode  = (string) ($data['status_code'] ?? '');
$grossAmount = (string) ($data['gross_amount'] ?? '');
$signature   = (string) ($data['signature_key'] ?? '');

$verifiedData = null;
if (verifyMidtransSignature($orderId, $statusCode, $grossAmount, $signature)) {
    $verifiedData = $data;
} else {
    // Fallback: verifikasi langsung ke Midtrans Status API (untuk Scoped Server Key)
    $statusCheck = getMidtransTransactionStatus($orderId);
    if (!empty($statusCheck['success'])) {
        $verifiedData = $statusCheck['data'];
    }
}

if (!$verifiedData) {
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

applyMidtransStatusUpdate($pdo, $payment, $verifiedData, $rawJson);

echo json_encode(['success' => true]);
