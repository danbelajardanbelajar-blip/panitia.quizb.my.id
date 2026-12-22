<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

function isLoggedIn() {
    return isset($_SESSION['user_id']) && !empty($_SESSION['user_id']);
}

// Domain .invalid tidak bisa dimiliki siapa pun, jadi tidak akan bentrok dengan akun Google
const DEMO_EMAIL = 'demo@panitia.invalid';

function isDemoUser() {
    return isLoggedIn() && ($_SESSION['user_email'] ?? '') === DEMO_EMAIL;
}

function requireLogin() {
    if (!isLoggedIn()) {
        header('Location: login.php');
        exit;
    }

    // Akun demo dipakai bersama oleh pengunjung anonim: hanya boleh melihat workspace-nya sendiri.
    // Admin yang memakai Login As tetap bisa mengubah data contoh.
    if (isDemoUser() && !isImpersonating()) {
        unset($_SESSION['active_workspace_id']);
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $_SESSION['demo_blocked'] = true;
            header('Location: ' . basename($_SERVER['SCRIPT_NAME']));
            exit;
        }
    }

    // Jika sedang berada di workspace orang lain, pastikan pemilik workspace masih Pro/Trial
    if (!empty($_SESSION['active_workspace_id']) && $_SESSION['active_workspace_id'] != ($_SESSION['user_id'] ?? null)) {
        require_once __DIR__ . '/subscription_helper.php';
        if (!canAccessSharedWorkspace($_SESSION['active_workspace_id'])) {
            unset($_SESSION['active_workspace_id']);
            $_SESSION['flash_error'] = 'Akses ke workspace kolaborasi terkunci sementara karena masa Trial/Pro pemilik workspace telah berakhir.';
            header('Location: dashboard.php');
            exit;
        }
    }
}

function getCurrentUserId() {
    return $_SESSION['active_workspace_id'] ?? ($_SESSION['user_id'] ?? null);
}

function getOriginalUserId() {
    return $_SESSION['user_id'] ?? null;
}

function getCurrentUser() {
    if (!isLoggedIn()) return null;
    return [
        'id' => $_SESSION['user_id'],
        'name' => $_SESSION['user_name'],
        'email' => $_SESSION['user_email'],
        'avatar' => $_SESSION['user_avatar'],
        'role' => $_SESSION['user_role'] ?? 'user'
    ];
}

function isAdmin() {
    return isLoggedIn() && (($_SESSION['user_role'] ?? 'user') === 'admin');
}

function isImpersonating() {
    return isLoggedIn() && !empty($_SESSION['impersonator_id']);
}

function startImpersonation($targetUser) {
    if (!isAdmin() || !$targetUser) {
        return false;
    }
    if (empty($_SESSION['impersonator_id'])) {
        $_SESSION['impersonator_id'] = $_SESSION['user_id'];
        $_SESSION['impersonator_name'] = $_SESSION['user_name'];
        $_SESSION['impersonator_email'] = $_SESSION['user_email'];
        $_SESSION['impersonator_avatar'] = $_SESSION['user_avatar'];
        $_SESSION['impersonator_role'] = $_SESSION['user_role'] ?? 'admin';
    }
    session_regenerate_id(true);
    unset($_SESSION['active_workspace_id']);
    $_SESSION['user_id'] = $targetUser['id'];
    $_SESSION['user_name'] = $targetUser['name'];
    $_SESSION['user_email'] = $targetUser['email'];
    $_SESSION['user_avatar'] = $targetUser['avatar'];
    $_SESSION['user_role'] = $targetUser['role'] ?? 'user';
    return true;
}

function stopImpersonation() {
    if (!isImpersonating()) {
        return false;
    }
    session_regenerate_id(true);
    unset($_SESSION['active_workspace_id']);
    $_SESSION['user_id'] = $_SESSION['impersonator_id'];
    $_SESSION['user_name'] = $_SESSION['impersonator_name'];
    $_SESSION['user_email'] = $_SESSION['impersonator_email'];
    $_SESSION['user_avatar'] = $_SESSION['impersonator_avatar'];
    $_SESSION['user_role'] = $_SESSION['impersonator_role'] ?? 'admin';
    unset(
        $_SESSION['impersonator_id'],
        $_SESSION['impersonator_name'],
        $_SESSION['impersonator_email'],
        $_SESSION['impersonator_avatar'],
        $_SESSION['impersonator_role']
    );
    return true;
}

function requireAdmin() {
    requireLogin();
    if (!isAdmin()) {
        $_SESSION['flash_error'] = 'Akses ditolak. Halaman tersebut khusus untuk Admin.';
        header('Location: dashboard.php');
        exit;
    }
}

function loginUser($user) {
    session_regenerate_id(true); // Prevent session fixation
    $_SESSION['user_id'] = $user['id'];
    $_SESSION['user_name'] = $user['name'];
    $_SESSION['user_email'] = $user['email'];
    $_SESSION['user_avatar'] = $user['avatar'];
    $_SESSION['user_role'] = $user['role'] ?? 'user';
}

function logoutUser() {
    session_unset();
    session_destroy();
}
