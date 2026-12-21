<?php
require_once __DIR__ . '/includes/auth_helper.php';
require_once __DIR__ . '/includes/csrf_helper.php';
require_once __DIR__ . '/includes/format_helper.php';
require_once __DIR__ . '/includes/subscription_helper.php';
require_once __DIR__ . '/includes/midtrans_helper.php';
require_once __DIR__ . '/config/database.php';

requireLogin();

$pdo = getDB();
$ownerId = getOriginalUserId();
$currentUser = getCurrentUser();

// Sinkronkan status transaksi jika user kembali dari Midtrans atau masih ada invoice UNPAID terbaru
$checkOrderId = $_GET['order_id'] ?? ($_GET['ref'] ?? null);
if (!$checkOrderId) {
    $latestUnpaidStmt = $pdo->prepare("SELECT merchant_ref FROM payments WHERE user_id = ? AND status = 'UNPAID' ORDER BY created_at DESC LIMIT 1");
    $latestUnpaidStmt->execute([$ownerId]);
    $checkOrderId = $latestUnpaidStmt->fetchColumn() ?: null;
}

if ($checkOrderId) {
    $cStmt = $pdo->prepare("SELECT * FROM payments WHERE merchant_ref = ? AND user_id = ? LIMIT 1");
    $cStmt->execute([$checkOrderId, $ownerId]);
    $cPay = $cStmt->fetch();
    if ($cPay && $cPay['status'] === 'UNPAID') {
        $stRes = getMidtransTransactionStatus($checkOrderId);
        if (!empty($stRes['success'])) {
            $updatedStatus = applyMidtransStatusUpdate($pdo, $cPay, $stRes['data'], json_encode($stRes['data']));
            if ($updatedStatus === 'PAID') {
                $_SESSION['flash_success'] = 'Pembayaran berhasil dikonfirmasi! Paket Pro Bulanan Anda kini aktif selama 30 hari.';
                header('Location: billing.php');
                exit;
            }
        }
    }
}

$sub = getWorkspaceSubscription($ownerId);

$planStmt = $pdo->prepare("SELECT * FROM plans WHERE slug = 'pro_monthly' AND is_active = 1 LIMIT 1");
$planStmt->execute();
$proPlan = $planStmt->fetch();

// Handle Checkout POST
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'checkout') {
    if (!verifyCsrfToken($_POST['csrf_token'] ?? '')) {
        die("CSRF token tidak valid.");
    }

    if (!$proPlan) {
        $_SESSION['flash_error'] = 'Paket Pro Bulanan tidak ditemukan di database.';
        header('Location: billing.php');
        exit;
    }

    if (!isMidtransConfigured()) {
        $_SESSION['flash_error'] = 'Kredensial Midtrans belum diisi di file .env (MIDTRANS_SERVER_KEY).';
        header('Location: billing.php');
        exit;
    }

    $protocol = (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on') ? 'https://' : 'http://';
    $basePath = rtrim(dirname($_SERVER['SCRIPT_NAME']), '/\\');
    $baseUrl = rtrim($_ENV['APP_URL'] ?? ($protocol . $_SERVER['HTTP_HOST'] . $basePath), '/');

    $orderId = 'PAN-' . $ownerId . '-' . time() . '-' . random_int(100, 999);
    $finishUrl = $baseUrl . '/billing.php?ref=' . urlencode($orderId);

    $res = createMidtransSnapTransaction($currentUser, $proPlan, $orderId, $finishUrl);

    if (!empty($res['success']) && !empty($res['redirect_url'])) {
        $ins = $pdo->prepare("
            INSERT INTO payments (user_id, plan_id, merchant_ref, tripay_reference, payment_method, amount, status, checkout_url, expired_at)
            VALUES (?, ?, ?, ?, 'Midtrans Snap', ?, 'UNPAID', ?, DATE_ADD(NOW(), INTERVAL 1 DAY))
        ");
        $ins->execute([
            $ownerId,
            $proPlan['id'],
            $orderId,
            $res['token'] ?? null,
            (int)$proPlan['price'],
            $res['redirect_url'],
        ]);

        header('Location: ' . $res['redirect_url']);
        exit;
    }

    $_SESSION['flash_error'] = 'Gagal membuat transaksi Midtrans: ' . ($res['message'] ?? 'Unknown error');
    header('Location: billing.php');
    exit;
}

$payStmt = $pdo->prepare("SELECT * FROM payments WHERE user_id = ? ORDER BY created_at DESC LIMIT 10");
$payStmt->execute([$ownerId]);
$payments = $payStmt->fetchAll();

$activeMenu = 'billing';
$title = 'Langganan & Upgrade Pro - Sistem Administrasi Panitia';
include __DIR__ . '/views/layouts/header.php';
?>

<div class="d-flex justify-content-between align-items-center mb-4 flex-wrap gap-3">
    <div>
        <h2 class="mb-1" style="font-weight: 800;">Langganan &amp; Billing</h2>
        <p class="text-muted-modern mb-0">Kelola paket langganan Pro dan riwayat pembayaran Anda.</p>
    </div>
    <?php if (getMidtransConfig()['mode'] === 'sandbox'): ?>
        <span class="badge bg-warning text-dark px-3 py-2 rounded-pill">Mode Sandbox (Testing)</span>
    <?php endif; ?>
</div>

<?php if (isset($_SESSION['flash_success'])): ?>
    <div class="alert alert-success alert-dismissible fade show mb-4" role="alert">
        <i data-lucide="check-circle" class="me-2" style="width: 18px; margin-top: -2px;"></i>
        <?= htmlspecialchars($_SESSION['flash_success']) ?>
        <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
    </div>
    <?php unset($_SESSION['flash_success']); ?>
<?php endif; ?>

<?php if (isset($_SESSION['flash_error'])): ?>
    <div class="alert alert-danger alert-dismissible fade show mb-4" role="alert">
        <i data-lucide="alert-circle" class="me-2" style="width: 18px; margin-top: -2px;"></i>
        <?= htmlspecialchars($_SESSION['flash_error']) ?>
        <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
    </div>
    <?php unset($_SESSION['flash_error']); ?>
<?php endif; ?>

<?php if (isset($_GET['ref'])): ?>
    <div class="alert alert-info alert-dismissible fade show mb-4" role="alert">
        <i data-lucide="info" class="me-2" style="width: 18px; margin-top: -2px;"></i>
        Transaksi <strong><?= htmlspecialchars($_GET['ref']) ?></strong> sedang diproses. Jika Anda baru saja membayar, status akan otomatis aktif dalam beberapa detik setelah konfirmasi dari Midtrans.
        <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
    </div>
<?php endif; ?>

<div class="row g-4 mb-4">
    <!-- Status Saat Ini -->
    <div class="col-lg-5">
        <div class="card-modern h-100">
            <div class="card-header-modern">
                <div class="d-flex align-items-center gap-2">
                    <i data-lucide="shield-check" class="text-primary"></i>
                    <span>Status Paket Anda</span>
                </div>
            </div>
            <div class="card-body-modern">
                <div class="mb-3">
                    <span class="text-muted-modern d-block mb-1" style="font-size: 0.85rem;">Paket Aktif</span>
                    <h4 class="fw-bold mb-1"><?= htmlspecialchars($sub['plan_name']) ?></h4>
                    <?php if ($sub['status'] === 'active' && $sub['is_pro']): ?>
                        <span class="badge-modern badge-success"><i data-lucide="check-circle-2" style="width:14px;"></i> Aktif (<?= $sub['days_left'] ?> hari tersisa)</span>
                    <?php elseif ($sub['is_trial']): ?>
                        <span class="badge-modern badge-info"><i data-lucide="clock" style="width:14px;"></i> Masa Trial (<?= $sub['days_left'] ?> hari tersisa)</span>
                    <?php else: ?>
                        <span class="badge-modern badge-danger"><i data-lucide="lock" style="width:14px;"></i> Expired (Mode Terbatas)</span>
                    <?php endif; ?>
                </div>

                <?php if (!empty($sub['expires_at'])): ?>
                    <p class="text-muted-modern mb-3" style="font-size: 0.9rem;">
                        Berlaku hingga: <strong><?= date('d M Y H:i', strtotime($sub['expires_at'])) ?></strong>
                    </p>
                <?php endif; ?>

                <hr>
                <div style="font-size: 0.9rem;">
                    <div class="fw-semibold mb-2">Hak Akses Saat Ini:</div>
                    <ul class="list-unstyled d-flex flex-column gap-2 mb-0">
                        <li class="d-flex align-items-center gap-2">
                            <i data-lucide="<?= $sub['is_pro'] ? 'check' : 'alert-triangle' ?>" class="<?= $sub['is_pro'] ? 'text-success' : 'text-warning' ?>" style="width:16px;"></i>
                            <span>Kegiatan: <strong><?= $sub['is_pro'] ? 'Unlimited' : 'Maksimal 1 kegiatan' ?></strong></span>
                        </li>
                        <li class="d-flex align-items-center gap-2">
                            <i data-lucide="<?= $sub['is_pro'] ? 'check' : 'lock' ?>" class="<?= $sub['is_pro'] ? 'text-success' : 'text-danger' ?>" style="width:16px;"></i>
                            <span>Kolaborasi Tim: <strong><?= $sub['is_pro'] ? 'Unlimited anggota' : 'Terkunci' ?></strong></span>
                        </li>
                        <li class="d-flex align-items-center gap-2">
                            <i data-lucide="<?= $sub['allow_export'] ? 'check' : 'lock' ?>" class="<?= $sub['allow_export'] ? 'text-success' : 'text-danger' ?>" style="width:16px;"></i>
                            <span>Export Word (.docx): <strong><?= $sub['allow_export'] ? 'Terbuka' : 'Terkunci' ?></strong></span>
                        </li>
                    </ul>
                </div>
            </div>
        </div>
    </div>

    <!-- Form Upgrade Pro -->
    <div class="col-lg-7">
        <div class="card-modern h-100" style="border-color: var(--primary);">
            <div class="card-header-modern" style="background: rgba(79, 70, 229, 0.04);">
                <div class="d-flex align-items-center justify-content-between w-100">
                    <div class="d-flex align-items-center gap-2">
                        <i data-lucide="sparkles" class="text-primary"></i>
                        <span>Upgrade / Perpanjang Pro Bulanan</span>
                    </div>
                    <span class="fw-bold text-primary" style="font-size: 1.15rem;">
                        Rp <?= number_format($proPlan['price'] ?? 7000, 0, ',', '.') ?> <small class="text-muted fw-normal">/ 30 hari</small>
                    </span>
                </div>
            </div>
            <div class="card-body-modern">
                <p class="text-muted-modern mb-3" style="font-size: 0.9rem;">
                    Buka semua fitur tanpa batas: Kegiatan <strong>Unlimited</strong>, Kolaborasi Tim <strong>Unlimited</strong>, dan Export <strong>RAPB &amp; Laporan (.docx)</strong>.
                </p>
                <p class="text-muted-modern mb-4" style="font-size: 0.85rem;">
                    Mendukung pembayaran otomatis via <strong>QRIS, GoPay, ShopeePay, dan Virtual Account</strong> melalui Midtrans.
                </p>

                <?php if (!isMidtransConfigured()): ?>
                    <div class="alert alert-warning border-0 rounded-3" style="font-size: 0.9rem;">
                        <i data-lucide="alert-triangle" class="me-1" style="width: 16px; margin-top: -2px;"></i>
                        Kredensial Midtrans belum diisi di file <code>.env</code> (<code>MIDTRANS_SERVER_KEY</code>).
                    </div>
                <?php else: ?>
                    <form action="billing.php" method="POST">
                        <input type="hidden" name="csrf_token" value="<?= generateCsrfToken() ?>">
                        <input type="hidden" name="action" value="checkout">

                        <button type="submit" class="btn-modern btn-primary-modern w-100 justify-content-center py-2">
                            <i data-lucide="credit-card"></i>
                            <?= $sub['status'] === 'active' ? 'Perpanjang 30 Hari (Rp 7.000)' : 'Bayar &amp; Aktifkan Pro (Rp 7.000)' ?>
                        </button>
                    </form>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>

<!-- Riwayat Pembayaran -->
<div class="card-modern">
    <div class="card-header-modern">
        <div class="d-flex align-items-center gap-2">
            <i data-lucide="receipt" class="text-primary"></i>
            <span>Riwayat Pembayaran</span>
        </div>
    </div>
    <div class="table-responsive-modern">
        <table class="table-modern">
            <thead>
                <tr>
                    <th>No. Invoice</th>
                    <th>Metode</th>
                    <th>Nominal</th>
                    <th>Status</th>
                    <th>Tanggal</th>
                    <th class="text-end">Aksi</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($payments)): ?>
                    <tr>
                        <td colspan="6" class="text-center text-muted py-4">Belum ada riwayat transaksi.</td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($payments as $p): ?>
                        <tr>
                            <td class="fw-semibold"><?= htmlspecialchars($p['merchant_ref']) ?></td>
                            <td><?= htmlspecialchars($p['payment_method']) ?></td>
                            <td>Rp <?= number_format($p['amount'], 0, ',', '.') ?></td>
                            <td>
                                <?php
                                $st = $p['status'];
                                $cls = 'badge-gray';
                                if ($st === 'PAID') $cls = 'badge-success';
                                elseif ($st === 'UNPAID') $cls = 'badge-warning';
                                elseif ($st === 'EXPIRED' || $st === 'FAILED') $cls = 'badge-danger';
                                ?>
                                <span class="badge-modern <?= $cls ?>"><?= htmlspecialchars($st) ?></span>
                            </td>
                            <td><?= date('d M Y H:i', strtotime($p['created_at'])) ?></td>
                            <td class="text-end">
                                <?php if ($p['status'] === 'UNPAID' && !empty($p['checkout_url'])): ?>
                                    <a href="billing.php?ref=<?= urlencode($p['merchant_ref']) ?>" class="btn-modern btn-secondary-modern py-1 px-2 me-1" style="font-size: 0.8rem;">
                                        Cek Status
                                    </a>
                                    <a href="<?= htmlspecialchars($p['checkout_url']) ?>" target="_blank" class="btn-modern btn-primary-modern py-1 px-3" style="font-size: 0.8rem;">
                                        Bayar Sekarang
                                    </a>
                                <?php else: ?>
                                    <span class="text-muted">-</span>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<?php include __DIR__ . '/views/layouts/footer.php'; ?>
