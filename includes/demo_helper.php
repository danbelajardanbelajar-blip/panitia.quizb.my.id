<?php
require_once __DIR__ . '/auth_helper.php';
require_once __DIR__ . '/subscription_helper.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../models/User.php';
require_once __DIR__ . '/../models/Kegiatan.php';
require_once __DIR__ . '/../models/Rab.php';
require_once __DIR__ . '/../models/RabItem.php';
require_once __DIR__ . '/../models/Transaksi.php';
require_once __DIR__ . '/../models/CatatanKegiatan.php';

/**
 * Masuk sebagai akun demo bersama. Akun, langganan, dan data contohnya dibuat otomatis.
 * Akun ini hanya bisa melihat: semua POST ditolak di requireLogin().
 */
function loginDemoUser() {
    $pdo = getDB();
    $pdo->beginTransaction();
    try {
        $pdo->prepare("INSERT IGNORE INTO users (google_id, email, name) VALUES ('demo', ?, 'Akun Demo')")
            ->execute([DEMO_EMAIL]);

        // Kunci baris akun agar dua pengunjung bersamaan tidak membuat data contoh ganda
        $stmt = $pdo->prepare("SELECT * FROM users WHERE email = ? FOR UPDATE");
        $stmt->execute([DEMO_EMAIL]);
        $user = $stmt->fetch();
        if (!$user) {
            throw new RuntimeException('Akun demo tidak dapat dibuat.');
        }

        // Masa trial diperpanjang setiap login agar semua fitur tetap terbuka
        ensureUserSubscription($user['id']);
        $pdo->prepare("UPDATE subscriptions SET status = 'trial', expires_at = DATE_ADD(NOW(), INTERVAL 7 DAY) WHERE user_id = ?")
            ->execute([$user['id']]);
        $pdo->prepare("UPDATE users SET last_login_at = NOW() WHERE id = ?")->execute([$user['id']]);

        if (Kegiatan::count($user['id']) == 0) {
            seedDemoData($user['id']);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }

    $user['role'] = 'user'; // akun demo tidak pernah menjadi admin
    loginUser($user);
}

function seedDemoData($userId) {
    $tgl = fn($hari) => date('Y-m-d', strtotime("$hari days"));

    Kegiatan::create($userId, [
        'nama_kegiatan' => 'Bakti Sosial Ramadan',
        'tema' => 'Berbagi untuk Sesama',
        'deskripsi' => 'Pembagian paket sembako untuk warga sekitar.',
        'tanggal_mulai' => $tgl(-60),
        'tanggal_selesai' => $tgl(-59),
        'lokasi' => 'Balai Warga',
        'penanggung_jawab' => 'Siti Aminah',
        'status' => 'Selesai',
    ]);

    $kegiatanId = Kegiatan::create($userId, [
        'nama_kegiatan' => 'Seminar Nasional Teknologi',
        'tema' => 'Inovasi AI untuk Masa Depan',
        'deskripsi' => 'Seminar tentang penerapan kecerdasan buatan di berbagai sektor industri.',
        'tanggal_mulai' => $tgl(30),
        'tanggal_selesai' => $tgl(31),
        'lokasi' => 'Gedung Serbaguna Utama',
        'penanggung_jawab' => 'Budi Santoso',
        'status' => 'Persiapan',
        'catatan' => 'Pastikan semua pembicara sudah dikonfirmasi.',
    ]);

    $rabId = Rab::create([
        'kegiatan_id' => $kegiatanId,
        'nama_rab' => 'RAPB Utama Seminar',
        'nomor_dokumen' => 'RAPB/SEM/01',
        'tanggal' => $tgl(-20),
        'catatan' => 'Anggaran awal untuk pengajuan sponsor.',
        'status' => 'Disetujui',
    ]);
    foreach ([
        ['pemasukan', 'Sponsor', 'Sponsor Utama', 1, 'Paket', 15000000],
        ['pemasukan', 'Tiket', 'Tiket Peserta', 200, 'Orang', 50000],
        ['pengeluaran', 'Konsumsi', 'Nasi Kotak Peserta', 200, 'Box', 25000],
        ['pengeluaran', 'Konsumsi', 'Snack Box', 200, 'Box', 15000],
        ['pengeluaran', 'ATK', 'Blocknote & Pulpen', 200, 'Set', 10000],
        ['pengeluaran', 'Honor', 'Honor Pemateri', 3, 'Orang', 1500000],
        ['pengeluaran', 'Sewa', 'Sewa Gedung', 2, 'Hari', 5000000],
    ] as [$jenis, $kategori, $nama, $volume, $satuan, $harga]) {
        RabItem::create([
            'rab_id' => $rabId, 'jenis' => $jenis, 'kategori' => $kategori, 'nama_item' => $nama,
            'volume' => $volume, 'satuan' => $satuan, 'harga_satuan' => $harga,
        ]);
    }

    foreach ([
        ['pemasukan', 'Sponsor', 'Sponsor Termin 1', 10000000, 'PT Teknologi Jaya', 'Transfer', 'BKT-001', -15],
        ['pemasukan', 'Dana Panitia', 'Iuran Kepanitiaan', 500000, 'Kas Panitia', 'Cash', 'BKT-002', -14],
        ['pengeluaran', 'Sewa', 'DP Sewa Gedung', 5000000, 'Pengelola Gedung', 'Transfer', 'BKK-001', -12],
        ['pengeluaran', 'ATK', 'Beli Kertas dan Tinta', 250000, 'Toko ATK Maju', 'Cash', 'BKK-002', -10],
    ] as [$jenis, $kategori, $nama, $nominal, $pihak, $metode, $bukti, $hari]) {
        Transaksi::create([
            'kegiatan_id' => $kegiatanId, 'jenis' => $jenis, 'kategori' => $kategori,
            'nama_transaksi' => $nama, 'nominal' => $nominal, 'sumber_tujuan' => $pihak,
            'metode_pembayaran' => $metode, 'nomor_bukti' => $bukti, 'tanggal' => $tgl($hari),
        ]);
    }

    foreach ([
        ['Rapat Perdana Kepanitiaan', 'Membahas pembagian divisi dan jadwal kerja tiap divisi.', 'Rapat', 'Ketua Panitia', 'Selesai', '14:00:00', -20],
        ['Pembayaran DP Gedung', 'DP gedung sebesar 50% sudah dibayar.', 'Persiapan', 'Bendahara', 'Selesai', '10:00:00', -12],
        ['Tindak Lanjut Sponsor', 'Tiga perusahaan sasaran belum membalas dan perlu dihubungi lewat telepon.', 'Kendala', 'Divisi Dana Usaha', 'Dalam Proses', '09:00:00', -7],
    ] as [$judul, $isi, $kategori, $pj, $status, $waktu, $hari]) {
        CatatanKegiatan::create([
            'kegiatan_id' => $kegiatanId, 'tanggal' => $tgl($hari), 'waktu' => $waktu, 'judul' => $judul,
            'isi' => $isi, 'kategori' => $kategori, 'penanggung_jawab' => $pj, 'status' => $status,
        ]);
    }
}
