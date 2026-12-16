<?php
declare(strict_types=1);

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/auth.php';
if (file_exists(__DIR__ . '/../includes/portal_helpers.php')) {
    require_once __DIR__ . '/../includes/portal_helpers.php';
}

if (isset($_GET['action']) && $_GET['action'] === 'logout') {
    try {
        if (function_exists('getDbConnection') && function_exists('logSecurityEvent')) {
            $pdoLog = getDbConnection();
            logSecurityEvent($pdoLog, 'LOGOUT', 'User logged out from Makati login.');
        }
    } catch (Throwable $ex) {
        error_log('Makati login logout log error: ' . $ex->getMessage());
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
    header('Location: ../index.php');
    exit;
}

$isGlobal = (!empty($_SESSION['user_id']) || !empty($_SESSION['logged_in'])) && isGlobalRole();
$branchId = isset($_SESSION['branch_id']) ? (int)$_SESSION['branch_id'] : 0;
$rawSessBranch = $_SESSION['branch'] ?? '';
if (is_array($rawSessBranch)) {
    $rawSessBranch = $rawSessBranch['name'] ?? $rawSessBranch['branch_name'] ?? '';
}
$branchStr = strtolower(trim((string)$rawSessBranch));

if ((!empty($_SESSION['user_id']) || !empty($_SESSION['logged_in'])) && ($isGlobal || $branchId === 1 || strpos($branchStr, 'makati') !== false)) {
    header('Location: makati_front.php');
    exit;
}

$error = '';
$success = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        $pdo = getDbConnection();
        if (function_exists('ensurePortalSchema')) {
            ensurePortalSchema($pdo);
        }

        $formType = (string)($_POST['form_type'] ?? '');

        if ($formType === 'register') {
            $reg_firstname = trim((string)($_POST['reg_firstname'] ?? ''));
            $reg_lastname  = trim((string)($_POST['reg_lastname'] ?? ''));
            $reg_username  = trim((string)($_POST['reg_username'] ?? ''));
            $reg_password  = (string)($_POST['reg_password'] ?? '');
            $reg_name      = trim($reg_firstname . ' ' . $reg_lastname);
            $reg_branch    = 'makati';
            $reg_branch_id = 1;
            $reg_role      = 'User';

            if ($reg_firstname === '' || $reg_lastname === '' || $reg_username === '' || strlen($reg_password) < 6) {
                $error = 'Please fill out all fields (password must be at least 6 characters).';
            } else {
                $check = $pdo->prepare('SELECT TOP (1) id FROM dbo.users WHERE username = :username');
                $check->execute([':username' => $reg_username]);

                if ($check->fetch()) {
                    $error = 'Error: Username is already taken. Please choose another.';
                } else {
                    $hashed_password = password_hash($reg_password, PASSWORD_DEFAULT);
                    $hasBranchId = $pdo->query("SELECT COL_LENGTH('dbo.users', 'branch_id')")->fetchColumn() !== null;

                    if ($hasBranchId) {
                        $stmt = $pdo->prepare(
                            'INSERT INTO dbo.users (firstname, lastname, name, username, password_hash, branch, branch_id, [role], is_approved)
                             VALUES (:firstname, :lastname, :name, :username, :password_hash, :branch, :branch_id, :role, 0)'
                        );
                        $stmt->execute([
                            ':firstname'     => $reg_firstname,
                            ':lastname'      => $reg_lastname,
                            ':name'          => $reg_name,
                            ':username'      => $reg_username,
                            ':password_hash' => $hashed_password,
                            ':branch'        => $reg_branch,
                            ':branch_id'     => $reg_branch_id,
                            ':role'          => $reg_role,
                        ]);
                    } else {
                        $stmt = $pdo->prepare(
                            'INSERT INTO dbo.users (firstname, lastname, name, username, password_hash, branch, [role], is_approved)
                             VALUES (:firstname, :lastname, :name, :username, :password_hash, :branch, :role, 0)'
                        );
                        $stmt->execute([
                            ':firstname'     => $reg_firstname,
                            ':lastname'      => $reg_lastname,
                            ':name'          => $reg_name,
                            ':username'      => $reg_username,
                            ':password_hash' => $hashed_password,
                            ':branch'        => $reg_branch,
                            ':role'          => $reg_role,
                        ]);
                    }

                    if (function_exists('logSecurityEvent')) {
                        logSecurityEvent($pdo, 'REGISTER_ACCOUNT', "Registered pending Makati user '{$reg_username}'", null, $reg_username, $reg_role, $reg_branch);
                    }

                    $success = 'Account successfully created! Please wait for IT Department approval before you can log in.';
                }
            }
        } elseif ($formType === 'login') {
            $username = trim((string)($_POST['username'] ?? ''));
            $password = (string)($_POST['password'] ?? '');

            $stmt = $pdo->prepare('SELECT TOP (1) * FROM dbo.users WHERE username = :username');
            $stmt->execute([':username' => $username]);
            $user = $stmt->fetch(PDO::FETCH_ASSOC);

            if ($user) {
                $roleVal       = (string)($user['role'] ?? $user['role_name'] ?? 'User');
                $userIsGlobal  = isGlobalRole($roleVal);
                $userBranchId  = isset($user['branch_id']) && $user['branch_id'] !== null ? (int)$user['branch_id'] : null;
                $rawUserBranch = $user['branch'] ?? '';
                if (is_array($rawUserBranch)) {
                    $rawUserBranch = $rawUserBranch['name'] ?? $rawUserBranch['branch_name'] ?? '';
                }
                $userBranchStr = strtolower(trim((string)$rawUserBranch));

                $canAccessMakati = $userIsGlobal || ($userBranchId === 1) || (strpos($userBranchStr, 'makati') !== false);

                if (!$canAccessMakati) {
                    $error = 'This account is not assigned to the Makati branch.';
                    if (function_exists('logSecurityEvent')) {
                        logSecurityEvent($pdo, 'LOGIN_FAILED', "Unauthorized Makati login attempt by '{$username}'", (int)$user['id'], $username, $roleVal, (string)$rawUserBranch);
                    }
                } elseif (isset($user['is_approved']) && (int)$user['is_approved'] === 0) {
                    $error = 'Access Denied: Your account is still pending approval from the IT Department.';
                    if (function_exists('logSecurityEvent')) {
                        logSecurityEvent($pdo, 'LOGIN_FAILED', "Unapproved Makati login attempt by '{$username}'", (int)$user['id'], $username, $roleVal, (string)$rawUserBranch);
                    }
                } elseif (isset($user['is_active']) && (int)$user['is_active'] === 0) {
                    $error = 'Access Denied: This account is inactive.';
                    if (function_exists('logSecurityEvent')) {
                        logSecurityEvent($pdo, 'LOGIN_FAILED', "Inactive Makati login attempt by '{$username}'", (int)$user['id'], $username, $roleVal, (string)$rawUserBranch);
                    }
                } elseif (password_verify($password, (string)($user['password_hash'] ?? ''))) {
                    session_regenerate_id(true);
                    $fullName = trim((string)($user['firstname'] ?? '') . ' ' . (string)($user['lastname'] ?? ''));
                    if ($fullName === '') {
                        $fullName = (string)($user['name'] ?? $username);
                    }
                    $finalBranch = $rawUserBranch !== '' ? (string)$rawUserBranch : 'makati';

                    $_SESSION['logged_in'] = true;
                    $_SESSION['user_id']   = (int)$user['id'];
                    $_SESSION['username']  = (string)$user['username'];
                    $_SESSION['full_name'] = $fullName;
                    $_SESSION['branch_id'] = $userBranchId ?? 1;
                    $_SESSION['branch']    = $finalBranch;
                    $_SESSION['name']      = (string)($user['firstname'] ?? $fullName);
                    $_SESSION['role']      = $roleVal;
                    $_SESSION['role_name'] = $roleVal;

                    if (function_exists('logSecurityEvent')) {
                        logSecurityEvent($pdo, 'LOGIN_SUCCESS', "Logged in to Makati Hub as '{$username}'", (int)$user['id'], (string)$user['username'], $roleVal, $finalBranch);
                    }

                    header('Location: makati_front.php');
                    exit;
                } else {
                    $error = 'Invalid password.';
                    if (function_exists('logSecurityEvent')) {
                        logSecurityEvent($pdo, 'LOGIN_FAILED', "Invalid password for Makati user '{$username}'", (int)$user['id'], $username, $roleVal, (string)$rawUserBranch);
                    }
                }
            } else {
                $error = 'No account found with that username.';
                if (function_exists('logSecurityEvent')) {
                    logSecurityEvent($pdo, 'LOGIN_FAILED', "Unknown Makati username '{$username}'", null, $username, 'User', 'makati');
                }
            }
        }
    } catch (Throwable $e) {
        error_log('Makati login error: ' . $e->getMessage());
        $error = 'Database error: ' . $e->getMessage();
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Makati Hub - Login</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <style>
        .back-link:hover {
            color: #d97706 !important;
            text-decoration: underline !important;
        }
        #registerForm { display: none; }
    </style>
</head>
<body style="background: #f1f5f9; min-height: 100vh; display: flex; align-items: center; justify-content: center; padding: 20px;">
    <div class="card p-4 shadow-sm" style="width: 100%; max-width: 400px; border: none; border-radius: 12px;">
        <h3 class="text-center fw-bold mb-4" style="color: #d97706;">Makati Hub</h3>

        <?php if ($error !== ''): ?>
            <div class="alert alert-danger py-2 small"><?= e($error) ?></div>
        <?php endif; ?>
        <?php if ($success !== ''): ?>
            <div class="alert alert-success py-2 small"><?= e($success) ?></div>
        <?php endif; ?>

        <div id="loginForm">
            <p class="text-center text-muted small mb-3">Sign in to access the Makati inventory</p>
            <form method="POST">
                <input type="hidden" name="form_type" value="login">
                <div class="mb-3">
                    <label class="form-label text-muted fw-semibold small">Username</label>
                    <input type="text" name="username" class="form-control" required autofocus>
                </div>
                <div class="mb-4">
                    <label class="form-label text-muted fw-semibold small">Password</label>
                    <input type="password" name="password" class="form-control" required>
                </div>
                <button type="submit" class="btn w-100 fw-bold mb-2" style="background-color: #d97706; color: white;">Log In</button>
                <button type="button" class="btn w-100 fw-bold btn-outline-warning" onclick="toggleForms()" style="color: #d97706; border-color: #d97706;">Create an Account</button>

                <div class="text-center mt-3">
                    <a href="../index.php" class="text-decoration-none text-muted small back-link">&larr; Back to Main Hub</a>
                </div>
            </form>
        </div>

        <div id="registerForm">
            <p class="text-center text-muted small mb-3">Register a Makati account (Needs IT Approval)</p>
            <form method="POST">
                <input type="hidden" name="form_type" value="register">
                <div class="row">
                    <div class="col-6 mb-3">
                        <label class="form-label text-muted fw-semibold small">First Name</label>
                        <input type="text" name="reg_firstname" class="form-control" required>
                    </div>
                    <div class="col-6 mb-3">
                        <label class="form-label text-muted fw-semibold small">Last Name</label>
                        <input type="text" name="reg_lastname" class="form-control" required>
                    </div>
                </div>
                <div class="mb-3">
                    <label class="form-label text-muted fw-semibold small">Username</label>
                    <input type="text" name="reg_username" class="form-control" required>
                </div>
                <div class="mb-4">
                    <label class="form-label text-muted fw-semibold small">Password</label>
                    <input type="password" name="reg_password" class="form-control" required minlength="6">
                </div>
                <button type="submit" class="btn w-100 fw-bold mb-2" style="background-color: #059669; color: white;">Submit for Approval</button>
                <button type="button" class="btn w-100 fw-bold btn-outline-secondary" onclick="toggleForms()">Back to Login</button>
            </form>
        </div>
    </div>

    <script>
        function toggleForms() {
            const login = document.getElementById('loginForm');
            const register = document.getElementById('registerForm');

            if (login.style.display === 'none') {
                login.style.display = 'block';
                register.style.display = 'none';
            } else {
                login.style.display = 'none';
                register.style.display = 'block';
            }
        }
    </script>
</body>
</html>