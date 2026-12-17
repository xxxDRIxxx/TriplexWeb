<?php
declare(strict_types=1);

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/auth.php';
if (file_exists(__DIR__ . '/includes/portal_helpers.php')) {
    require_once __DIR__ . '/includes/portal_helpers.php';
}

$error = '';

if (isset($_GET['logout'])) {
    try {
        $pdoLog = getDbConnection();
        if (function_exists('ensurePortalSchema')) {
            ensurePortalSchema($pdoLog);
        }
        if (function_exists('logSecurityEvent')) {
            logSecurityEvent($pdoLog, 'LOGOUT', 'User logged out from central hub.');
        }
    } catch (Throwable $ex) {
        error_log('Index logout log error: ' . $ex->getMessage());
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
    header('Location: index.php');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'login') {
    $username = trim((string)($_POST['username'] ?? ''));
    $password = (string)($_POST['password'] ?? '');

    try {
        $pdo = getDbConnection();
        if (function_exists('ensurePortalSchema')) {
            ensurePortalSchema($pdo);
        }

        $stmt = $pdo->prepare('SELECT TOP (1) * FROM dbo.users WHERE username = :username');
        $stmt->execute([':username' => $username]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($user) {
            if (isset($user['is_approved']) && (int)$user['is_approved'] === 0) {
                $error = 'Your account is still pending IT approval.';
                if (function_exists('logSecurityEvent')) {
                    logSecurityEvent($pdo, 'LOGIN_FAILED', "Pending approval login attempt for '{$username}'", (int)$user['id'], $username, (string)($user['role'] ?? ''), (string)($user['branch'] ?? ''));
                }
            } elseif (isset($user['is_active']) && (int)$user['is_active'] === 0) {
                $error = 'Your account is inactive.';
                if (function_exists('logSecurityEvent')) {
                    logSecurityEvent($pdo, 'LOGIN_FAILED', "Inactive account login attempt for '{$username}'", (int)$user['id'], $username, (string)($user['role'] ?? ''), (string)($user['branch'] ?? ''));
                }
            } elseif (password_verify($password, (string)($user['password_hash'] ?? ''))) {
                session_regenerate_id(true);
                $roleVal = trim((string)($user['role'] ?? $user['role_name'] ?? 'User'));
                $fullName = trim((string)($user['firstname'] ?? '') . ' ' . (string)($user['lastname'] ?? ''));
                if ($fullName === '') {
                    $fullName = (string)($user['name'] ?? $user['username']);
                }

                $rawBranch = $user['branch'] ?? '';
                if (is_array($rawBranch)) {
                    $rawBranch = $rawBranch['name'] ?? $rawBranch['branch_name'] ?? '';
                }
                $branchStr = trim((string)$rawBranch);

                $branchIdVal = isset($user['branch_id']) && $user['branch_id'] !== null && (int)$user['branch_id'] > 0
                    ? (int)$user['branch_id']
                    : (function_exists('getBranchIdByName') && $branchStr !== '' ? getBranchIdByName($pdo, $branchStr) : null);

                $_SESSION['logged_in'] = true;
                $_SESSION['user_id']   = (int)$user['id'];
                $_SESSION['username']  = (string)$user['username'];
                $_SESSION['full_name'] = $fullName;
                $_SESSION['name']      = (string)($user['firstname'] ?? $fullName);
                $_SESSION['role']      = $roleVal;
                $_SESSION['role_name'] = $roleVal;
                $_SESSION['branch_id'] = $branchIdVal;
                $_SESSION['branch']    = $branchStr;

                if (function_exists('logSecurityEvent')) {
                    logSecurityEvent($pdo, 'LOGIN_SUCCESS', "Logged in as '{$username}' via index.php", (int)$user['id'], (string)$user['username'], $roleVal, $branchStr);
                }

                header('Location: index.php');
                exit;
            } else {
                $error = 'Invalid username or password.';
                if (function_exists('logSecurityEvent')) {
                    logSecurityEvent($pdo, 'LOGIN_FAILED', "Failed login attempt for '{$username}'", (int)$user['id'], $username, (string)($user['role'] ?? ''), (string)($user['branch'] ?? ''));
                }
            }
        } else {
            $error = 'Invalid username or password.';
            if (function_exists('logSecurityEvent')) {
                logSecurityEvent($pdo, 'LOGIN_FAILED', "Unknown username login attempt '{$username}'", null, $username);
            }
        }
    } catch (Throwable $ex) {
        error_log('Index login error: ' . $ex->getMessage());
        $error = 'Login error: ' . $ex->getMessage();
    }
}

$isLoggedIn = !empty($_SESSION['user_id']) || !empty($_SESSION['logged_in']);
$isGlobal   = $isLoggedIn && isGlobalRole();
$userBranch = isset($_SESSION['branch_id']) && $_SESSION['branch_id'] !== null ? (int)$_SESSION['branch_id'] : null;

$displayName = (string)($_SESSION['full_name'] ?? $_SESSION['name'] ?? $_SESSION['username'] ?? 'User');
$displayRole = (string)($_SESSION['role_name'] ?? $_SESSION['role'] ?? 'User');

$branchModules = [
    1 => [
        'title' => 'Makati',
        'desc'  => 'Makati inventory',
        'url'   => 'Makati_inventory/makati_front.php',
        'icon'  => '🏙️',
    ],
    2 => [
        'title' => 'Bicutan',
        'desc'  => 'Bicutan inventory',
        'url'   => 'Bicutan_inventory/bicutan_front.php',
        'icon'  => '📦',
    ],
    3 => [
        'title' => 'Robinson Inventory',
        'desc'  => 'View Robinson inventory',
        'url'   => 'Robinson_inventory/Robinson_inventory.php',
        'icon'  => '🏢',
    ],
    4 => [
        'title' => 'ACSie Inventory',
        'desc'  => 'Manage ACSie inventory',
        'url'   => 'Acsie_inventory/Acsie_inventory.php',
        'icon'  => '📋',
    ],
    5 => [
        'title' => 'BLS Inventory',
        'desc'  => 'View BLS inventory',
        'url'   => 'BLS_inventory/BLS_inventory.php',
        'icon'  => '🗃️',
    ],
    6 => [
        'title' => 'Cervantes Inventory',
        'desc'  => 'Manage Cervantes inventory',
        'url'   => 'Cerventes_inventory/Cerventes_inventory.php',
        'icon'  => '🏬',
    ],
];
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Inventory Management Hub</title>
    <style>
        * {
            box-sizing: border-box;
            margin: 0;
            padding: 0;
            font-family: "Inter", "Segoe UI", Arial, sans-serif;
        }

        body {
            min-height: 100vh;
            color: #0f172a;
            background-color: #e2e8f0;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 40px 20px;
        }

        .page {
            width: 100%;
            max-width: 1150px;
        }

        .header {
            text-align: center;
            margin-bottom: 28px;
        }

        .logo {
            width: 64px;
            height: 64px;
            margin: 0 auto 14px;
            display: flex;
            align-items: center;
            justify-content: center;
            background: #ffffff;
            border-radius: 20px;
            box-shadow: 0 4px 15px rgba(0, 0, 0, 0.06);
            font-size: 30px;
        }

        .header h1 {
            font-size: 34px;
            font-weight: 800;
            letter-spacing: -0.6px;
            margin-bottom: 6px;
        }

        .header p {
            color: #64748b;
            font-size: 15px;
        }

        .login-box {
            max-width: 420px;
            margin: 0 auto;
            background: rgba(255, 255, 255, 0.85);
            border: 1px solid #ffffff;
            border-radius: 24px;
            padding: 32px;
            box-shadow: 0 15px 35px rgba(0, 0, 0, 0.06);
        }

        .login-box h2 {
            font-size: 20px;
            margin-bottom: 6px;
        }

        .login-box .sub {
            font-size: 13px;
            color: #64748b;
            margin-bottom: 20px;
        }

        .form-group {
            margin-bottom: 16px;
        }

        .form-group label {
            display: block;
            font-size: 13px;
            font-weight: 600;
            margin-bottom: 6px;
            color: #334155;
        }

        .form-group input {
            width: 100%;
            padding: 11px 14px;
            border-radius: 10px;
            border: 1px solid #cbd5e1;
            font-size: 14px;
        }

        .btn-primary {
            width: 100%;
            padding: 12px;
            border: none;
            border-radius: 10px;
            background: #0f172a;
            color: #ffffff;
            font-size: 14px;
            font-weight: 700;
            cursor: pointer;
        }

        .btn-primary:hover {
            background: #1e293b;
        }

        .error-box {
            background: #fee2e2;
            color: #991b1b;
            border: 1px solid #fecaca;
            padding: 10px 14px;
            border-radius: 10px;
            font-size: 13px;
            margin-bottom: 16px;
        }

        .dashboard {
            background: rgba(255, 255, 255, 0.65);
            border: 1px solid rgba(255, 255, 255, 0.9);
            border-radius: 28px;
            padding: 32px;
            box-shadow: 0 15px 35px rgba(0, 0, 0, 0.05);
        }

        .section-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 12px;
            margin-bottom: 24px;
            padding-bottom: 16px;
            border-bottom: 1px solid #e2e8f0;
        }

        .session-bar {
            display: flex;
            align-items: center;
            gap: 12px;
            font-size: 13px;
        }

        .logout-btn {
            padding: 7px 14px;
            border-radius: 8px;
            background: #fee2e2;
            color: #991b1b;
            text-decoration: none;
            font-weight: 700;
            font-size: 12px;
        }

        .grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(240px, 1fr));
            gap: 20px;
        }

        .card {
            position: relative;
            min-height: 120px;
            padding: 22px;
            background: #ffffff;
            border: 1px solid #e2e8f0;
            border-radius: 20px;
            text-decoration: none;
            color: #0f172a;
            display: flex;
            align-items: center;
            gap: 16px;
            transition: transform 0.2s ease, box-shadow 0.2s ease;
        }

        .card:hover {
            transform: translateY(-4px);
            box-shadow: 0 12px 24px rgba(0, 0, 0, 0.06);
        }

        .icon {
            width: 52px;
            height: 52px;
            flex-shrink: 0;
            display: flex;
            align-items: center;
            justify-content: center;
            background: #f8fafc;
            border: 1px solid #e2e8f0;
            border-radius: 14px;
            font-size: 24px;
        }

        .card-title {
            font-size: 16px;
            font-weight: 700;
            margin-bottom: 3px;
        }

        .card-description {
            font-size: 13px;
            color: #64748b;
        }

        .arrow {
            margin-left: auto;
            color: #94a3b8;
            font-size: 18px;
            font-weight: bold;
        }

        .footer {
            text-align: center;
            margin-top: 24px;
            color: #64748b;
            font-size: 13px;
        }
    </style>
</head>
<body>

<div class="page">
    <div class="header">
        <div class="logo">📦</div>
        <h1>Inventory Management Hub</h1>
        <p>Centralized access to inventory and customer management</p>
    </div>

    <?php if (!$isLoggedIn): ?>
        <div class="login-box">
            <h2>System Login</h2>
            <p class="sub">Sign in to view modules assigned to your role and branch.</p>

            <?php if ($error !== ''): ?>
                <div class="error-box"><?= e($error) ?></div>
            <?php endif; ?>

            <form method="POST" action="index.php">
                <input type="hidden" name="action" value="login">
                <div class="form-group">
                    <label for="username">Username</label>
                    <input type="text" id="username" name="username" required autofocus>
                </div>
                <div class="form-group">
                    <label for="password">Password</label>
                    <input type="password" id="password" name="password" required>
                </div>
                <button type="submit" class="btn-primary">Sign In</button>
            </form>
        </div>
    <?php else: ?>
        <div class="dashboard">
            <div class="section-header">
                <div>
                    <h2><?= $isGlobal ? 'All Branches & System Modules' : 'Assigned Branch Module' ?></h2>
                    <p style="color:#64748b;font-size:13px;margin-top:4px;">
                        <?= $isGlobal
                            ? 'Admin / IT Support access enabled across all branches.'
                            : 'Filtered by your account role and branch assignment.' ?>
                    </p>
                </div>
                <div class="session-bar">
                    <span>
                        <strong><?= e($displayName) ?></strong>
                        (<?= e($displayRole) ?>)
                    </span>
                    <a href="index.php?logout=1" class="logout-btn">Logout</a>
                </div>
            </div>

            <div class="grid">
                <?php
                $shown = 0;
                foreach ($branchModules as $branchId => $mod):
                    if ($isGlobal || ($userBranch !== null && $userBranch === $branchId)):
                        $shown++;
                ?>
                    <a href="<?= e($mod['url']) ?>" class="card">
                        <div class="icon"><?= $mod['icon'] ?></div>
                        <div>
                            <div class="card-title"><?= e($mod['title']) ?></div>
                            <div class="card-description"><?= e($mod['desc']) ?></div>
                        </div>
                        <div class="arrow">→</div>
                    </a>
                <?php
                    endif;
                endforeach;
                ?>

                <?php if ($isGlobal): $shown++; ?>
                    <a href="IT/ITtriplex.php" class="card">
                        <div class="icon">👥</div>
                        <div>
                            <div class="card-title">IT-Triplex</div>
                            <div class="card-description">Account &amp; system management</div>
                        </div>
                        <div class="arrow">→</div>
                    </a>
                <?php endif; ?>
            </div>

            <?php if ($shown === 0): ?>
                <p style="color:#b91c1c;font-size:14px;margin-top:12px;">
                    No branch module is assigned to your account. Please contact IT Support.
                </p>
            <?php endif; ?>
        </div>
    <?php endif; ?>

    <div class="footer">Inventory Management System</div>
</div>

</body>
</html>