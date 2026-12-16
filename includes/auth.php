<?php
declare(strict_types=1);

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

/**
 * Returns true if the account has IT Support or Admin privileges (global access).
 */
if (!function_exists('isItOrAdminRole')) {
    function isItOrAdminRole(?string $role = null): bool
    {
        $roleValue = $role ?? ($_SESSION['role'] ?? $_SESSION['role_name'] ?? '');
        $normalized = strtolower(trim((string)$roleValue));
        return in_array($normalized, ['admin', 'administrator', 'it support', 'it', 'it supp'], true);
    }
}

/**
 * Backward-compatible alias for global IT / Admin access checks.
 */
if (!function_exists('isGlobalRole')) {
    function isGlobalRole(?string $role = null): bool
    {
        return isItOrAdminRole($role);
    }
}

if (!function_exists('requireLogin')) {
    function requireLogin(string $redirectTo = '../index.php'): void
    {
        if (empty($_SESSION['user_id']) && empty($_SESSION['logged_in'])) {
            header("Location: {$redirectTo}");
            exit;
        }
    }
}

if (!function_exists('requireRole')) {
    function requireRole(array $allowedRoles, string $redirectTo = '../index.php'): void
    {
        requireLogin($redirectTo);

        $currentRole = strtolower(trim((string)($_SESSION['role'] ?? $_SESSION['role_name'] ?? '')));
        $allowedLower = array_map(static fn(string $r): string => strtolower(trim($r)), $allowedRoles);

        if (!in_array($currentRole, $allowedLower, true)) {
            http_response_code(403);
            echo '<h3>403 Forbidden</h3><p>Your account role does not have access to this module.</p>';
            exit;
        }
    }
}

if (!function_exists('requireGlobalAdmin')) {
    function requireGlobalAdmin(string $redirectTo = '../index.php'): void
    {
        requireLogin($redirectTo);

        if (!isItOrAdminRole()) {
            http_response_code(403);
            echo '<h3>403 Forbidden</h3><p>IT Support or Admin privileges are required.</p>';
            exit;
        }
    }
}

if (!function_exists('requireBranchAccess')) {
    function requireBranchAccess(int $requiredBranchId, string $redirectTo = '../index.php'): void
    {
        requireLogin($redirectTo);

        if (isItOrAdminRole()) {
            return;
        }

        $userBranchId = isset($_SESSION['branch_id']) && $_SESSION['branch_id'] !== null
            ? (int)$_SESSION['branch_id']
            : 0;

        if ($userBranchId !== $requiredBranchId) {
            http_response_code(403);
            echo '<h3>403 Access Denied</h3><p>You do not have permission to access this branch.</p>';
            exit;
        }
    }
}

if (!function_exists('e')) {
    function e(?string $value): string
    {
        return htmlspecialchars((string)($value ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}