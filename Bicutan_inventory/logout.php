<?php
declare(strict_types=1);

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/portal_helpers.php';

if (!empty($_SESSION['user_id'])) {
    try {
        $pdo = getDbConnection();
        logSecurityEvent($pdo, 'LOGOUT', "User '" . ($_SESSION['username'] ?? 'unknown') . "' logged out from Bicutan Hub.");
    } catch (Throwable $e) {
        error_log('Bicutan logout log failed: ' . $e->getMessage());
    }
}

$_SESSION = [];
if (ini_get('session.use_cookies')) {
    $params = session_get_cookie_params();
    setcookie(session_name(), '', time() - 42000, $params['path'], $params['domain'], $params['secure'], $params['httponly']);
}
session_destroy();

header('Location: ../index.php');
exit;