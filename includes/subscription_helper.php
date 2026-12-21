<?php
require_once __DIR__ . '/../config/database.php';

/**
 * Pastikan user memiliki baris langganan (otomatis mulai Trial 7 hari jika belum ada).
 */
function ensureUserSubscription($userId) {
    if (!$userId) return;
    $pdo = getDB();

    $stmt = $pdo->prepare("SELECT id FROM subscriptions WHERE user_id = ? LIMIT 1");
    $stmt->execute([$userId]);
    if ($stmt->fetch()) {
        return;
    }

    $planStmt = $pdo->prepare("SELECT id, duration_days FROM plans WHERE slug = 'trial' LIMIT 1");
    $planStmt->execute();
    $trialPlan = $planStmt->fetch();
    if (!$trialPlan) {
        return;
    }

    $days = (int) $trialPlan['duration_days'];
    $insert = $pdo->prepare("
        INSERT IGNORE INTO subscriptions (user_id, plan_id, status, starts_at, expires_at)
        VALUES (?, ?, 'trial', NOW(), DATE_ADD(NOW(), INTERVAL ? DAY))
    ");
    $insert->execute([$userId, $trialPlan['id'], $days]);
}

/**
 * Ambil status langganan efektif dari pemilik workspace.
 */
function getWorkspaceSubscription($workspaceOwnerId) {
    if (!$workspaceOwnerId) {
        return [
            'status' => 'expired',
            'plan_name' => 'Mode Terbatas',
            'is_pro' => false,
            'is_trial' => false,
            'days_left' => 0,
            'expires_at' => null,
            'max_kegiatan' => 1,
            'max_members' => 0,
            'allow_export' => false,
        ];
    }

    ensureUserSubscription($workspaceOwnerId);
    $pdo = getDB();

    $stmt = $pdo->prepare("
        SELECT s.*, p.slug AS plan_slug, p.name AS plan_name, p.max_kegiatan, p.max_members, p.allow_export
        FROM subscriptions s
        JOIN plans p ON s.plan_id = p.id
        WHERE s.user_id = ?
        LIMIT 1
    ");
    $stmt->execute([$workspaceOwnerId]);
    $sub = $stmt->fetch();

    if (!$sub) {
        return [
            'status' => 'expired',
            'plan_name' => 'Mode Terbatas',
            'is_pro' => false,
            'is_trial' => false,
            'days_left' => 0,
            'expires_at' => null,
            'max_kegiatan' => 1,
            'max_members' => 0,
            'allow_export' => false,
        ];
    }

    $now = time();
    $expiresTs = strtotime($sub['expires_at']);
    $isExpired = ($expiresTs <= $now);

    if ($isExpired && $sub['status'] !== 'expired') {
        $upd = $pdo->prepare("UPDATE subscriptions SET status = 'expired' WHERE id = ?");
        $upd->execute([$sub['id']]);
        $sub['status'] = 'expired';
    }

    $isPro = (!$isExpired && in_array($sub['status'], ['trial', 'active'], true));
    $daysLeft = $isPro ? (int) max(0, ceil(($expiresTs - $now) / 86400)) : 0;

    return [
        'id' => $sub['id'],
        'status' => $sub['status'],
        'plan_slug' => $sub['plan_slug'],
        'plan_name' => $isPro ? $sub['plan_name'] : 'Mode Terbatas (Expired)',
        'is_pro' => $isPro,
        'is_trial' => ($isPro && $sub['status'] === 'trial'),
        'days_left' => $daysLeft,
        'starts_at' => $sub['starts_at'],
        'expires_at' => $sub['expires_at'],
        'max_kegiatan' => $isPro ? null : 1,
        'max_members' => $isPro ? null : 0,
        'allow_export' => $isPro,
    ];
}

function canCreateKegiatan($workspaceOwnerId) {
    $sub = getWorkspaceSubscription($workspaceOwnerId);
    if ($sub['is_pro']) {
        return true;
    }

    $pdo = getDB();
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM kegiatan WHERE user_id = ?");
    $stmt->execute([$workspaceOwnerId]);
    $count = (int) $stmt->fetchColumn();

    return $count < (int) $sub['max_kegiatan'];
}

function canAddTeamMember($workspaceOwnerId) {
    $sub = getWorkspaceSubscription($workspaceOwnerId);
    return (bool) $sub['is_pro'];
}

function canAccessSharedWorkspace($workspaceOwnerId) {
    $sub = getWorkspaceSubscription($workspaceOwnerId);
    return (bool) $sub['is_pro'];
}

function canExportDocx($workspaceOwnerId) {
    $sub = getWorkspaceSubscription($workspaceOwnerId);
    return (bool) $sub['allow_export'];
}

/**
 * Aktifkan atau perpanjang paket Pro Bulanan setelah pembayaran PAID dari Tripay.
 */
function activateProSubscription($userId, $durationDays = 30) {
    $pdo = getDB();
    ensureUserSubscription($userId);

    $planStmt = $pdo->prepare("SELECT id, duration_days FROM plans WHERE slug = 'pro_monthly' LIMIT 1");
    $planStmt->execute();
    $proPlan = $planStmt->fetch();
    if (!$proPlan) {
        return false;
    }

    $days = $durationDays > 0 ? (int) $durationDays : (int) $proPlan['duration_days'];

    $subStmt = $pdo->prepare("SELECT id, status, expires_at FROM subscriptions WHERE user_id = ? LIMIT 1");
    $subStmt->execute([$userId]);
    $current = $subStmt->fetch();

    if ($current && $current['status'] === 'active' && strtotime($current['expires_at']) > time()) {
        $upd = $pdo->prepare("
            UPDATE subscriptions
            SET plan_id = ?, status = 'active', expires_at = DATE_ADD(expires_at, INTERVAL ? DAY)
            WHERE user_id = ?
        ");
        return $upd->execute([$proPlan['id'], $days, $userId]);
    }

    $upd = $pdo->prepare("
        UPDATE subscriptions
        SET plan_id = ?, status = 'active', starts_at = NOW(), expires_at = DATE_ADD(NOW(), INTERVAL ? DAY)
        WHERE user_id = ?
    ");
    return $upd->execute([$proPlan['id'], $days, $userId]);
}
