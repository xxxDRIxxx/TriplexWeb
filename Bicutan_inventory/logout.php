<?php
declare(strict_types=1);

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

date_default_timezone_set('Asia/Manila');

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/portal_helpers.php';

if (!empty($_SESSION['user_id']) || !empty($_SESSION['username'])) {
    try {
        $pdo = getDbConnection();
        ensureNotificationSchema($pdo);
        logSecurityEvent(
            $pdo,
            'LOGOUT',
            "User '" . (string)($_SESSION['username'] ?? 'unknown') . "' logged out."
        );
    } catch (Throwable $e) {
        error_log('Logout audit error: ' . $e->getMessage());
    }
}

$_SESSION = [];

if (ini_get('session.use_cookies')) {
    $params = session_get_cookie_params();
    setcookie(
        session_name(),
        '',
        time() - 42000,
        $params['path'],
        $params['domain'],
        (bool)$params['secure'],
        (bool)$params['httponly']
    );
}

session_destroy();

header('Location: bicutan_login.php?msg=logged_out');
exit;