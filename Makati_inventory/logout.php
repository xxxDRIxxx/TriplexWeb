<?php
declare(strict_types=1);

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

if (file_exists(__DIR__ . '/../config/db.php') && file_exists(__DIR__ . '/../includes/portal_helpers.php')) {
    try {
        require_once __DIR__ . '/../config/db.php';
        require_once __DIR__ . '/../includes/portal_helpers.php';
        if (function_exists('getDbConnection') && function_exists('logSecurityEvent')) {
            $pdoLog = getDbConnection();
            logSecurityEvent($pdoLog, 'LOGOUT', 'User logged out from Makati module.');
        }
    } catch (Throwable $ex) {
        error_log('Makati logout log error: ' . $ex->getMessage());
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

if (session_status() === PHP_SESSION_ACTIVE) {
    session_destroy();
}

header('Location: makati_login.php');
exit;