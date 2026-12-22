<?php
require_once __DIR__ . '/includes/auth_helper.php';
require_once __DIR__ . '/includes/csrf_helper.php';
require_once __DIR__ . '/includes/format_helper.php';
require_once __DIR__ . '/includes/subscription_helper.php';
require_once __DIR__ . '/config/database.php';

// Kembali ke akun Admin asli jika sedang dalam mode Login As
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'stop_impersonate') {
    requireLogin();
    if (!verifyCsrfToken($_POST['csrf_token'] ?? '')) {
        die("CSRF token tidak valid.");
    }
    if (stopImpersonation()) {
        $_SESSION['flash_success'] = "Anda telah kembali ke akun Admin.";
    }
    header('Location: admin.php');
    exit;
}

requireAdmin();

$pdo = getDB();
$currentAdminId = getOriginalUserId();

// Handle Admin Actions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrfToken($_POST['csrf_token'] ?? '')) {
        die("CSRF token tidak valid.");
    }

    $action = $_POST['action'] ?? '';
    $targetUserId = (int) ($_POST['target_user_id'] ?? 0);

    if ($targetUserId > 0) {
        if ($action === 'activate_pro') {
            if (activateProSubscription($targetUserId, 30)) {
                $_SESSION['flash_success'] = "Paket Pro (+30 hari) berhasil diaktifkan untuk user #$targetUserId.";
            } else {
                $_SESSION['flash_error'] = "Gagal mengaktifkan paket Pro.";
            }
        } elseif ($action === 'expire_sub') {
            ensureUserSubscription($targetUserId);
            $stmt = $pdo->prepare("UPDATE subscriptions SET status = 'expired', expires_at = NOW() WHERE user_id = ?");
            $stmt->execute([$targetUserId]);
            $_SESSION['flash_success'] = "Langganan user #$targetUserId diubah ke status Expired (Mode Terbatas).";
        } elseif ($action === 'toggle_role') {
            if ($targetUserId === (int) $currentAdminId) {
                $_SESSION['flash_error'] = "Anda tidak dapat mengubah role akun Anda sendiri.";
            } else {
                $newRole = ($_POST['new_role'] ?? '') === 'admin' ? 'admin' : 'user';
                $stmt = $pdo->prepare("UPDATE users SET role = ? WHERE id = ?");
                $stmt->execute([$newRole, $targetUserId]);
                $_SESSION['flash_success'] = "Role user #$targetUserId berhasil diubah menjadi $newRole.";
            }
        } elseif ($action === 'login_as') {
            if ($targetUserId === (int) $currentAdminId) {
                $_SESSION['flash_error'] = "Anda sudah login dengan akun ini.";
            } else {
                $tStmt = $pdo->prepare("SELECT * FROM users WHERE id = ? LIMIT 1");
                $tStmt->execute([$targetUserId]);
                $targetUser = $tStmt->fetch();
                if ($targetUser && startImpersonation($targetUser)) {
                    header('Location: dashboard.php');
                    exit;
                }
                $_SESSION['flash_error'] = "Gagal masuk sebagai user #$targetUserId.";
            }
        }
    }

    $redirectParams = [];
    if (!empty($_GET['search'])) {
        $redirectParams['search'] = $_GET['search'];
    }
    if (!empty($_GET['page']) && (int) $_GET['page'] > 1) {
        $redirectParams['page'] = (int) $_GET['page'];
    }
    $qs = !empty($redirectParams) ? ('?' . http_build_query($redirectParams)) : '';
    header('Location: admin.php' . $qs);
    exit;
}

// Statistics
$totalUsers = (int) $pdo->query("SELECT COUNT(*) FROM users")->fetchColumn();
$totalPro = (int) $pdo->query("SELECT COUNT(*) FROM subscriptions WHERE status = 'active' AND expires_at > NOW()")->fetchColumn();
$totalTrial = (int) $pdo->query("SELECT COUNT(*) FROM subscriptions WHERE status = 'trial' AND expires_at > NOW()")->fetchColumn();
$totalExpired = (int) $pdo->query("SELECT COUNT(*) FROM subscriptions WHERE status = 'expired' OR expires_at <= NOW()")->fetchColumn();
$totalRevenue = (int) $pdo->query("SELECT COALESCE(SUM(amount), 0) FROM payments WHERE status = 'PAID'")->fetchColumn();

// Search & Pagination Users
$search = trim($_GET['search'] ?? '');
$perPage = 10;
$page = max(1, (int) ($_GET['page'] ?? 1));

$whereSql = '';
$params = [];
if ($search !== '') {
    $whereSql = " WHERE u.name LIKE ? OR u.email LIKE ?";
    $params[] = "%$search%";
    $params[] = "%$search%";
}

$countStmt = $pdo->prepare("SELECT COUNT(*) FROM users u" . $whereSql);
$countStmt->execute($params);
$totalFilteredUsers = (int) $countStmt->fetchColumn();
$totalPages = max(1, (int) ceil($totalFilteredUsers / $perPage));
if ($page > $totalPages) {
    $page = $totalPages;
}
$offset = ($page - 1) * $perPage;

$sqlUsers = "
    SELECT u.*,
           s.status AS sub_status,
           s.expires_at AS sub_expires_at,
           p.name AS plan_name,
           (SELECT COUNT(*) FROM kegiatan k WHERE k.user_id = u.id) AS total_kegiatan
    FROM users u
    LEFT JOIN subscriptions s ON s.user_id = u.id
    LEFT JOIN plans p ON p.id = s.plan_id
" . $whereSql . " ORDER BY u.last_login_at DESC, u.created_at DESC LIMIT $perPage OFFSET $offset";
$uStmt = $pdo->prepare($sqlUsers);
$uStmt->execute($params);
$usersList = $uStmt->fetchAll();

// Recent Payments
$payStmt = $pdo->query("
    SELECT py.*, u.name AS user_name, u.email AS user_email
    FROM payments py
    JOIN users u ON u.id = py.user_id
    ORDER BY py.created_at DESC
    LIMIT 20
");
$recentPayments = $payStmt->fetchAll();

$activeMenu = 'admin';
$title = 'Panel Admin - Sistem Administrasi Panitia';
include __DIR__ . '/views/layouts/header.php';
?>

<div class="d-flex justify-content-between align-items-center mb-4 flex-wrap gap-3">
    <div>
        <h2 class="mb-1" style="font-weight: 800;">Panel Super Admin</h2>
        <p class="text-muted-modern mb-0">Kelola pengguna, status langganan Pro/Trial, dan riwayat pembayaran Midtrans.</p>
    </div>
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

<!-- Statistik Ringkas -->
<div class="row g-3 mb-4">
    <div class="col-6 col-md-3 col-xl">
        <div class="card-modern p-3 h-100">
            <div class="text-muted-modern" style="font-size: 0.8rem;">Total Pengguna</div>
            <div class="fw-bold mt-1" style="font-size: 1.5rem;"><?= $totalUsers ?></div>
        </div>
    </div>
    <div class="col-6 col-md-3 col-xl">
        <div class="card-modern p-3 h-100">
            <div class="text-muted-modern" style="font-size: 0.8rem;">Pro Aktif</div>
            <div class="fw-bold text-success mt-1" style="font-size: 1.5rem;"><?= $totalPro ?></div>
        </div>
    </div>
    <div class="col-6 col-md-3 col-xl">
        <div class="card-modern p-3 h-100">
            <div class="text-muted-modern" style="font-size: 0.8rem;">Masa Trial</div>
            <div class="fw-bold text-info mt-1" style="font-size: 1.5rem;"><?= $totalTrial ?></div>
        </div>
    </div>
    <div class="col-6 col-md-3 col-xl">
        <div class="card-modern p-3 h-100">
            <div class="text-muted-modern" style="font-size: 0.8rem;">Expired</div>
            <div class="fw-bold text-danger mt-1" style="font-size: 1.5rem;"><?= $totalExpired ?></div>
        </div>
    </div>
    <div class="col-12 col-xl-3">
        <div class="card-modern p-3 h-100" style="border-color: var(--primary);">
            <div class="text-muted-modern" style="font-size: 0.8rem;">Total Pendapatan (PAID)</div>
            <div class="fw-bold text-primary mt-1" style="font-size: 1.5rem;">Rp <?= number_format($totalRevenue, 0, ',', '.') ?></div>
        </div>
    </div>
</div>

<!-- Daftar Pengguna -->
<div class="card-modern mb-4">
    <div class="card-header-modern d-flex justify-content-between align-items-center flex-wrap gap-2">
        <div class="d-flex align-items-center gap-2">
            <i data-lucide="users" class="text-primary"></i>
            <span>Daftar Pengguna &amp; Langganan</span>
        </div>
        <form method="GET" action="admin.php" class="d-flex gap-2">
            <input type="text" name="search" class="form-control-modern py-1 px-3" placeholder="Cari nama / email..." value="<?= htmlspecialchars($search) ?>" style="min-width: 220px;">
            <button type="submit" class="btn-modern btn-secondary-modern py-1 px-3">Cari</button>
        </form>
    </div>
    <div class="table-responsive-modern">
        <table class="table-modern">
            <thead>
                <tr>
                    <th>Pengguna</th>
                    <th>Role</th>
                    <th>Kegiatan</th>
                    <th>Status Langganan</th>
                    <th>Login Terakhir</th>
                    <th class="text-end">Aksi Admin</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($usersList)): ?>
                    <tr>
                        <td colspan="6" class="text-center text-muted py-4">Tidak ada pengguna ditemukan.</td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($usersList as $u): ?>
                        <?php
                        $isSubActive = ($u['sub_status'] === 'active' && !empty($u['sub_expires_at']) && strtotime($u['sub_expires_at']) > time());
                        $isSubTrial = ($u['sub_status'] === 'trial' && !empty($u['sub_expires_at']) && strtotime($u['sub_expires_at']) > time());
                        ?>
                        <tr>
                            <td>
                                <div class="d-flex align-items-center gap-2">
                                    <img src="<?= htmlspecialchars($u['avatar'] ?? 'https://ui-avatars.com/api/?name=' . urlencode($u['name'])) ?>" alt="" style="width: 34px; height: 34px; border-radius: 50%; object-fit: cover;">
                                    <div>
                                        <div class="fw-semibold"><?= htmlspecialchars($u['name']) ?></div>
                                        <div class="text-muted-modern" style="font-size: 0.8rem;"><?= htmlspecialchars($u['email']) ?></div>
                                    </div>
                                </div>
                            </td>
                            <td>
                                <span class="badge-modern <?= ($u['role'] ?? 'user') === 'admin' ? 'badge-info' : 'badge-gray' ?>">
                                    <?= htmlspecialchars(strtoupper($u['role'] ?? 'user')) ?>
                                </span>
                            </td>
                            <td><?= (int) $u['total_kegiatan'] ?></td>
                            <td>
                                <?php if ($isSubActive): ?>
                                    <span class="badge-modern badge-success">Pro Aktif</span>
                                <?php elseif ($isSubTrial): ?>
                                    <span class="badge-modern badge-info">Trial</span>
                                <?php else: ?>
                                    <span class="badge-modern badge-danger">Expired</span>
                                <?php endif; ?>
                                <?php if (!empty($u['sub_expires_at'])): ?>
                                    <div class="text-muted-modern mt-1" style="font-size: 0.78rem;">
                                        s/d <?= date('d M Y H:i', strtotime($u['sub_expires_at'])) ?>
                                    </div>
                                <?php endif; ?>
                            </td>
                            <td>
                                <?php if (!empty($u['last_login_at'])): ?>
                                    <div class="fw-medium" style="font-size: 0.85rem;"><?= date('d M Y', strtotime($u['last_login_at'])) ?></div>
                                    <div class="text-muted-modern" style="font-size: 0.78rem;"><?= date('H:i', strtotime($u['last_login_at'])) ?></div>
                                <?php else: ?>
                                    <span class="text-muted-modern" style="font-size: 0.82rem;">Belum tercatat</span>
                                <?php endif; ?>
                            </td>
                            <td class="text-end">
                                <div class="d-inline-flex gap-1 flex-wrap justify-content-end">
                                    <form method="POST" action="admin.php" class="d-inline">
                                        <input type="hidden" name="csrf_token" value="<?= generateCsrfToken() ?>">
                                        <input type="hidden" name="action" value="activate_pro">
                                        <input type="hidden" name="target_user_id" value="<?= $u['id'] ?>">
                                        <button type="submit" class="btn-modern btn-primary-modern py-1 px-2" style="font-size: 0.78rem;" title="Aktifkan/Perpanjang Pro 30 Hari">
                                            +30 Hari Pro
                                        </button>
                                    </form>
                                    <form method="POST" action="admin.php" class="d-inline" onsubmit="return confirm('Ubah langganan user ini ke Expired (Mode Terbatas)?');">
                                        <input type="hidden" name="csrf_token" value="<?= generateCsrfToken() ?>">
                                        <input type="hidden" name="action" value="expire_sub">
                                        <input type="hidden" name="target_user_id" value="<?= $u['id'] ?>">
                                        <button type="submit" class="btn-modern btn-secondary-modern py-1 px-2" style="font-size: 0.78rem;">
                                            Set Expired
                                        </button>
                                    </form>
                                    <?php if ((int) $u['id'] !== (int) $currentAdminId): ?>
                                        <form method="POST" action="admin.php" class="d-inline">
                                            <input type="hidden" name="csrf_token" value="<?= generateCsrfToken() ?>">
                                            <input type="hidden" name="action" value="login_as">
                                            <input type="hidden" name="target_user_id" value="<?= $u['id'] ?>">
                                            <button type="submit" class="btn-modern btn-secondary-modern py-1 px-2" style="font-size: 0.78rem; color: var(--primary); border-color: var(--primary);" title="Masuk sebagai user ini">
                                                Login As
                                            </button>
                                        </form>
                                        <form method="POST" action="admin.php" class="d-inline" onsubmit="return confirm('Ubah role user ini?');">
                                            <input type="hidden" name="csrf_token" value="<?= generateCsrfToken() ?>">
                                            <input type="hidden" name="action" value="toggle_role">
                                            <input type="hidden" name="target_user_id" value="<?= $u['id'] ?>">
                                            <input type="hidden" name="new_role" value="<?= ($u['role'] ?? 'user') === 'admin' ? 'user' : 'admin' ?>">
                                            <button type="submit" class="btn-modern btn-ghost-modern py-1 px-2" style="font-size: 0.78rem;">
                                                <?= ($u['role'] ?? 'user') === 'admin' ? 'Jadikan User' : 'Jadikan Admin' ?>
                                            </button>
                                        </form>
                                    <?php endif; ?>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
    <?php if ($totalFilteredUsers > 0): ?>
        <?php
        $startItem = $offset + 1;
        $endItem = min($offset + count($usersList), $totalFilteredUsers);
        $baseQuery = $search !== '' ? ('search=' . urlencode($search) . '&') : '';
        ?>
        <div class="card-body-modern d-flex justify-content-between align-items-center flex-wrap gap-2" style="border-top: 1px solid var(--border); padding-top: 14px; padding-bottom: 14px;">
            <div class="text-muted-modern" style="font-size: 0.85rem;">
                Menampilkan <strong><?= $startItem ?>–<?= $endItem ?></strong> dari <strong><?= $totalFilteredUsers ?></strong> pengguna
            </div>
            <?php if ($totalPages > 1): ?>
                <nav aria-label="Paginasi pengguna">
                    <ul class="pagination pagination-sm mb-0">
                        <li class="page-item <?= $page <= 1 ? 'disabled' : '' ?>">
                            <a class="page-link" href="admin.php?<?= $baseQuery ?>page=<?= max(1, $page - 1) ?>">Prev</a>
                        </li>
                        <?php for ($p = max(1, $page - 2); $p <= min($totalPages, $page + 2); $p++): ?>
                            <li class="page-item <?= $p === $page ? 'active' : '' ?>">
                                <a class="page-link" href="admin.php?<?= $baseQuery ?>page=<?= $p ?>"><?= $p ?></a>
                            </li>
                        <?php endfor; ?>
                        <li class="page-item <?= $page >= $totalPages ? 'disabled' : '' ?>">
                            <a class="page-link" href="admin.php?<?= $baseQuery ?>page=<?= min($totalPages, $page + 1) ?>">Next</a>
                        </li>
                    </ul>
                </nav>
            <?php endif; ?>
        </div>
    <?php endif; ?>
</div>

<!-- Riwayat Pembayaran Midtrans -->
<div class="card-modern">
    <div class="card-header-modern">
        <div class="d-flex align-items-center gap-2">
            <i data-lucide="receipt" class="text-primary"></i>
            <span>20 Transaksi Pembayaran Terakhir</span>
        </div>
    </div>
    <div class="table-responsive-modern">
        <table class="table-modern">
            <thead>
                <tr>
                    <th>Invoice</th>
                    <th>Pengguna</th>
                    <th>Metode</th>
                    <th>Nominal</th>
                    <th>Status</th>
                    <th>Waktu</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($recentPayments)): ?>
                    <tr>
                        <td colspan="6" class="text-center text-muted py-4">Belum ada transaksi pembayaran.</td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($recentPayments as $p): ?>
                        <tr>
                            <td class="fw-semibold"><?= htmlspecialchars($p['merchant_ref']) ?></td>
                            <td>
                                <div><?= htmlspecialchars($p['user_name']) ?></div>
                                <div class="text-muted-modern" style="font-size: 0.78rem;"><?= htmlspecialchars($p['user_email']) ?></div>
                            </td>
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
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<?php include __DIR__ . '/views/layouts/footer.php'; ?>
