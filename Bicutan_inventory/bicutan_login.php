<?php
declare(strict_types=1);

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

date_default_timezone_set('Asia/Manila');

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/auth.php';
if (file_exists(__DIR__ . '/../includes/portal_helpers.php')) {
    require_once __DIR__ . '/../includes/portal_helpers.php';
}

// If already logged in with a valid Bicutan / Admin session, go straight to bicutan_front.php
if (!empty($_SESSION['logged_in']) && ($_GET['action'] ?? '') !== 'logout') {
    $b = strtolower(trim((string)($_SESSION['branch'] ?? '')));
    $bId = isset($_SESSION['branch_id']) ? (int)$_SESSION['branch_id'] : 0;
    if (isGlobalRole() || $bId === 2 || strpos($b, 'bicutan') !== false) {
        $_SESSION['bicutan_last_activity'] = time();
        $_SESSION['last_activity'] = time();
        header('Location: bicutan_front.php');
        exit;
    }
}

$error = '';
$success = '';

if (isset($_GET['action']) && $_GET['action'] === 'logout') {
    if (!empty($_SESSION['user_id']) && function_exists('logSecurityEvent')) {
        try {
            $pdo = getDbConnection();
            if (function_exists('ensureNotificationSchema')) {
                ensureNotificationSchema($pdo);
            }
            logSecurityEvent($pdo, 'LOGOUT', "User '{$_SESSION['username']}' logged out from Bicutan login.");
        } catch (Throwable $e) {
            error_log('Bicutan logout log error: ' . $e->getMessage());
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
}

if (isset($_GET['msg']) && $_GET['msg'] === 'logged_out') {
    $success = 'You have been logged out.';
} elseif ((isset($_GET['msg']) && $_GET['msg'] === 'session_timeout') || (isset($_GET['timeout']) && $_GET['timeout'] === '1')) {
    $error = 'Session expired due to inactivity in Bicutan branch. Please log in again.';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $formType = (string)($_POST['form_type'] ?? 'login');

    try {
        $pdo = getDbConnection();
        if (function_exists('ensureNotificationSchema')) {
            ensureNotificationSchema($pdo);
        }
    } catch (Throwable $e) {
        error_log('Bicutan login DB error: ' . $e->getMessage());
        $error = 'Database connection unavailable.';
    }

    if ($error === '' && $formType === 'register') {
        $first = trim((string)($_POST['reg_firstname'] ?? ''));
        $last  = trim((string)($_POST['reg_lastname'] ?? ''));
        $user  = trim((string)($_POST['reg_username'] ?? ''));
        $pass  = (string)($_POST['reg_password'] ?? '');

        if ($first === '' || $last === '' || $user === '' || strlen($pass) < 6) {
            $error = 'Please fill in all fields (password must be at least 6 characters).';
        } else {
            $chk = $pdo->prepare('SELECT TOP (1) id FROM dbo.users WHERE username = :u');
            $chk->execute([':u' => $user]);
            if ($chk->fetchColumn() !== false) {
                $error = 'Username already exists.';
            } else {
                $hash = password_hash($pass, PASSWORD_DEFAULT);
                $full = trim($first . ' ' . $last);
                $bicutanId = function_exists('getBranchIdByName') ? getBranchIdByName($pdo, 'Bicutan') : 2;

                $hasBranchCol = $pdo->query("SELECT COL_LENGTH('dbo.users', 'branch')")->fetchColumn() !== null;
                $hasBranchId  = $pdo->query("SELECT COL_LENGTH('dbo.users', 'branch_id')")->fetchColumn() !== null;
                $hasRoleCol   = $pdo->query("SELECT COL_LENGTH('dbo.users', 'role')")->fetchColumn() !== null;
                $hasRoleName  = $pdo->query("SELECT COL_LENGTH('dbo.users', 'role_name')")->fetchColumn() !== null;
                $hasApproved  = $pdo->query("SELECT COL_LENGTH('dbo.users', 'is_approved')")->fetchColumn() !== null;
                $hasActive    = $pdo->query("SELECT COL_LENGTH('dbo.users', 'is_active')")->fetchColumn() !== null;

                $cols = ['username', 'password_hash'];
                $vals = [':u', ':p'];
                $params = [':u' => $user, ':p' => $hash];

                if ($pdo->query("SELECT COL_LENGTH('dbo.users', 'name')")->fetchColumn() !== null) {
                    $cols[] = 'name';
                    $vals[] = ':name';
                    $params[':name'] = $full;
                }
                if ($hasRoleCol) {
                    $cols[] = '[role]';
                    $vals[] = ':role';
                    $params[':role'] = 'Operations';
                }
                if ($hasRoleName) {
                    $cols[] = 'role_name';
                    $vals[] = ':rname';
                    $params[':rname'] = 'Operations';
                }
                if ($hasBranchCol) {
                    $cols[] = 'branch';
                    $vals[] = ':br';
                    $params[':br'] = 'Bicutan';
                }
                if ($hasBranchId) {
                    $cols[] = 'branch_id';
                    $vals[] = ':bid';
                    $params[':bid'] = $bicutanId;
                }
                if ($hasApproved) {
                    $cols[] = 'is_approved';
                    $vals[] = '0';
                }
                if ($hasActive) {
                    $cols[] = 'is_active';
                    $vals[] = '0';
                }

                $sql = 'INSERT INTO dbo.users (' . implode(', ', $cols) . ') VALUES (' . implode(', ', $vals) . ')';
                $pdo->prepare($sql)->execute($params);

                if (function_exists('logSecurityEvent')) {
                    logSecurityEvent($pdo, 'REGISTER_ACCOUNT', "Self-registered Bicutan user '{$user}' pending approval", null, $user, 'Operations', 'Bicutan');
                }
                $success = 'Registration submitted! Please wait for IT / Admin approval.';
            }
        }
    } elseif ($error === '') {
        $username = trim((string)($_POST['username'] ?? ''));
        $password = (string)($_POST['password'] ?? '');

        $stmt = $pdo->prepare('SELECT TOP (1) * FROM dbo.users WHERE username = :u');
        $stmt->execute([':u' => $username]);
        $userRow = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($userRow) {
            $roleVal       = trim((string)($userRow['role_name'] ?? $userRow['role'] ?? 'Operations'));
            $userIsGlobal  = isGlobalRole($roleVal);
            $userBranchId  = isset($userRow['branch_id']) && $userRow['branch_id'] !== null ? (int)$userRow['branch_id'] : null;
            $rawUserBranch = $userRow['branch'] ?? '';
            if (is_array($rawUserBranch)) {
                $rawUserBranch = $rawUserBranch['name'] ?? $rawUserBranch['branch_name'] ?? '';
            }
            $userBranchStr = strtolower(trim((string)$rawUserBranch));
            $canAccessBicutan = $userIsGlobal || ($userBranchId === 2) || (strpos($userBranchStr, 'bicutan') !== false);

            $storedHash = (string)($userRow['password_hash'] ?? ($userRow['password'] ?? ''));

            if (!$canAccessBicutan) {
                $error = 'This account is not assigned to the Bicutan branch.';
                if (function_exists('logSecurityEvent')) {
                    logSecurityEvent($pdo, 'UNAUTHORIZED_ACCESS', "Unauthorized Bicutan login attempt by '{$username}' (branch: {$userBranchStr}, role: {$roleVal})", (int)$userRow['id'], $username, $roleVal, (string)$rawUserBranch);
                }
            } elseif (array_key_exists('is_approved', $userRow) && $userRow['is_approved'] !== null && (int)$userRow['is_approved'] !== 1) {
                $error = 'Access Denied: Your account is still pending approval from the IT Department.';
                if (function_exists('logSecurityEvent')) {
                    logSecurityEvent($pdo, 'LOGIN_FAILED', "Unapproved Bicutan login attempt by '{$username}'", (int)$userRow['id'], $username, $roleVal, (string)$rawUserBranch);
                }
            } elseif (array_key_exists('is_active', $userRow) && $userRow['is_active'] !== null && (int)$userRow['is_active'] !== 1) {
                $error = 'Access Denied: This account is inactive.';
                if (function_exists('logSecurityEvent')) {
                    logSecurityEvent($pdo, 'LOGIN_FAILED', "Inactive Bicutan login attempt by '{$username}'", (int)$userRow['id'], $username, $roleVal, (string)$rawUserBranch);
                }
            } elseif ($storedHash !== '' && password_verify($password, $storedHash)) {
                session_regenerate_id(true);
                $branchVal = trim((string)($rawUserBranch !== '' ? $rawUserBranch : 'Bicutan'));
                $nameVal   = trim((string)($userRow['name'] ?? $userRow['username']));
                $nowLogin  = time();

                $_SESSION['logged_in'] = true;
                $_SESSION['user_id']   = (int)$userRow['id'];
                $_SESSION['username']  = (string)$userRow['username'];
                $_SESSION['full_name'] = $nameVal;
                $_SESSION['name']      = $nameVal;
                $_SESSION['role']      = $roleVal;
                $_SESSION['role_name'] = $roleVal;
                $_SESSION['branch']    = $branchVal;
                $_SESSION['branch_id'] = $userBranchId ?? (function_exists('getBranchIdByName') ? getBranchIdByName($pdo, $branchVal) : 2);
                $_SESSION['bicutan_last_activity'] = $nowLogin;
                $_SESSION['last_activity'] = $nowLogin;

                if (function_exists('logSecurityEvent')) {
                    logSecurityEvent(
                        $pdo,
                        'LOGIN_SUCCESS',
                        "User '{$username}' signed in via Bicutan portal.",
                        (int)$userRow['id'],
                        (string)$userRow['username'],
                        $roleVal,
                        $branchVal
                    );
                }

                session_write_close();
                header('Location: bicutan_front.php');
                exit;
            } else {
                $error = 'Invalid password.';
                if (function_exists('logSecurityEvent')) {
                    logSecurityEvent($pdo, 'LOGIN_FAILED', "Invalid password for Bicutan user '{$username}'", (int)$userRow['id'], $username, $roleVal, (string)$rawUserBranch);
                }
            }
        } else {
            if (function_exists('logSecurityEvent')) {
                logSecurityEvent($pdo, 'LOGIN_FAILED', "Unknown Bicutan username '{$username}'", null, $username, null, 'Bicutan');
            }
            $error = 'No account found with that username.';
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Bicutan Hub Login - Triplex Portal</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
</head>
<body class="bg-light d-flex align-items-center justify-content-center min-vh-100">
<div class="card shadow-sm p-4" style="width: 100%; max-width: 420px;">
    <h4 class="fw-bold text-center mb-2">Bicutan Central Hub</h4>

    <?php if ($error !== ''): ?>
        <div class="alert alert-danger py-2 small"><?php echo htmlspecialchars($error); ?></div>
    <?php endif; ?>
    <?php if ($success !== ''): ?>
        <div class="alert alert-success py-2 small"><?php echo htmlspecialchars($success); ?></div>
    <?php endif; ?>

    <div id="loginForm">
        <p class="text-center text-muted small mb-3">Sign in to access Bicutan inventory &amp; queues</p>
        <form method="POST" action="bicutan_login.php">
            <input type="hidden" name="form_type" value="login">
            <div class="mb-3">
                <label class="form-label small fw-semibold">Username</label>
                <input type="text" name="username" class="form-control" required autofocus>
            </div>
            <div class="mb-3">
                <label class="form-label small fw-semibold">Password</label>
                <input type="password" name="password" class="form-control" required>
            </div>
            <button type="submit" class="btn btn-primary w-100 fw-bold mb-2">Log In</button>
            <button type="button" class="btn btn-outline-secondary w-100 fw-bold" onclick="toggleForms()">Create an Account</button>
            <div class="text-center mt-3">
                <a href="../index.php" class="text-decoration-none text-muted small">&larr; Back to Dashboard</a>
            </div>
        </form>
    </div>

    <div id="registerForm" style="display:none;">
        <p class="text-center text-muted small mb-3">Register a Bicutan account (Needs Approval)</p>
        <form method="POST" action="bicutan_login.php">
            <input type="hidden" name="form_type" value="register">
            <div class="row">
                <div class="col-6 mb-3">
                    <label class="form-label small fw-semibold">First Name</label>
                    <input type="text" name="reg_firstname" class="form-control" required>
                </div>
                <div class="col-6 mb-3">
                    <label class="form-label small fw-semibold">Last Name</label>
                    <input type="text" name="reg_lastname" class="form-control" required>
                </div>
            </div>
            <div class="mb-3">
                <label class="form-label small fw-semibold">Username</label>
                <input type="text" name="reg_username" class="form-control" required>
            </div>
            <div class="mb-3">
                <label class="form-label small fw-semibold">Password</label>
                <input type="password" name="reg_password" class="form-control" required minlength="6">
            </div>
            <button type="submit" class="btn btn-success w-100 fw-bold mb-2">Submit for Approval</button>
            <button type="button" class="btn btn-outline-secondary w-100 fw-bold" onclick="toggleForms()">Back to Login</button>
        </form>
    </div>
</div>
<script>
    function toggleForms() {
        const login = document.getElementById('loginForm');
        const reg = document.getElementById('registerForm');
        const showReg = reg.style.display === 'none';
        reg.style.display = showReg ? 'block' : 'none';
        login.style.display = showReg ? 'none' : 'block';
    }
</script>
</body>
</html>