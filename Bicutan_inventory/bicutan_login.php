<?php
declare(strict_types=1);

define('IS_LOGIN_PAGE', true);
require_once __DIR__ . '/bicutan_backend.php';

$error_message   = '';
$success_message = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $formType = (string)($_POST['form_type'] ?? '');

    if ($formType === 'register') {
        $reg_name     = trim((string)($_POST['reg_name'] ?? ''));
        $reg_username = trim((string)($_POST['reg_username'] ?? ''));
        $reg_password = (string)($_POST['reg_password'] ?? '');
        $reg_branch   = 'Bicutan';

        $chk = $pdo->prepare('SELECT TOP 1 id FROM dbo.users WHERE username = :uname');
        $chk->execute([':uname' => $reg_username]);
        if ($chk->fetchColumn() !== false) {
            $error_message = 'Error: Username is already taken. Please choose another.';
        } else {
            $hashed = password_hash($reg_password, PASSWORD_DEFAULT);
            $bicutanId = getBranchIdByName($pdo, 'Bicutan');
            $stmt = $pdo->prepare(
                "INSERT INTO dbo.users (username, password_hash, name, [role], branch, branch_id, is_approved)
                 VALUES (:uname, :phash, :name, 'Operations', :branch, :bid, 0)"
            );
            $stmt->execute([
                ':uname'  => $reg_username,
                ':phash'  => $hashed,
                ':name'   => $reg_name,
                ':branch' => $reg_branch,
                ':bid'    => $bicutanId,
            ]);
            logSecurityEvent($pdo, 'REGISTER_ACCOUNT', "New Bicutan registration for '{$reg_username}' ({$reg_name})", null, $reg_username, 'Operations', 'Bicutan');
            $success_message = 'Account successfully created! Please wait for IT Department approval before logging in.';
        }
    } elseif ($formType === 'login') {
        $username = trim((string)($_POST['username'] ?? ''));
        $password = (string)($_POST['password'] ?? '');

        $stmt = $pdo->prepare('SELECT TOP 1 * FROM dbo.users WHERE username = :uname');
        $stmt->execute([':uname' => $username]);
        $row = $stmt->fetch();

        $storedHash = (string)($row['password_hash'] ?? $row['password'] ?? '');
        $userRole   = (string)($row['role'] ?? $row['role_name'] ?? 'Operations');
        $userBranch = (string)($row['branch'] ?? 'Bicutan');

        if ($row && password_verify($password, $storedHash)) {
            $isGlobal = isGlobalRole($userRole);
            $isBicutan = stripos($userBranch, 'bicutan') !== false;

            if (!$isGlobal && !$isBicutan) {
                logSecurityEvent($pdo, 'LOGIN_FAILED', "Blocked cross-branch login for '{$username}' (Branch: {$userBranch})", (int)$row['id'], $username, $userRole, $userBranch);
                $error_message = 'Access Denied: Your account is restricted to ' . htmlspecialchars($userBranch) . ' branch.';
            } elseif (isset($row['is_approved']) && (int)$row['is_approved'] === 0) {
                logSecurityEvent($pdo, 'LOGIN_FAILED', "Pending approval login attempt for '{$username}'", (int)$row['id'], $username, $userRole, $userBranch);
                $error_message = 'Access Denied: Your account is still pending approval from the IT Department.';
            } else {
                session_regenerate_id(true);
                $_SESSION['logged_in']  = true;
                $_SESSION['user_id']    = (int)$row['id'];
                $_SESSION['username']   = (string)$row['username'];
                $_SESSION['name']       = (string)($row['name'] ?? $row['username']);
                $_SESSION['role']       = $userRole;
                $_SESSION['role_name']  = $userRole;
                $_SESSION['branch']     = $isGlobal ? 'Bicutan' : $userBranch;
                $_SESSION['branch_id']  = !empty($row['branch_id']) ? (int)$row['branch_id'] : getBranchIdByName($pdo, 'Bicutan');

                logSecurityEvent($pdo, 'LOGIN_SUCCESS', "User '{$username}' logged into Bicutan Hub.", (int)$row['id'], $username, $userRole, $_SESSION['branch']);
                header('Location: bicutan_front.php');
                exit;
            }
        } else {
            logSecurityEvent($pdo, 'LOGIN_FAILED', "Invalid login attempt for '{$username}' on Bicutan Hub.", null, $username, null, 'Bicutan');
            $error_message = 'Invalid username or password.';
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Bicutan Inventory Hub - Portal</title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    <style>
        * { box-sizing: border-box; margin: 0; padding: 0; font-family: 'Inter', sans-serif; }
        body { background-color: #f8fafc; display: flex; align-items: center; justify-content: center; min-height: 100vh; }
        .login-card { background: #ffffff; padding: 36px; border-radius: 8px; box-shadow: 0 4px 6px -1px rgba(0,0,0,0.1); width: 100%; max-width: 400px; border: 1px solid #cbd5e1; }
        .login-card h2 { color: #0f172a; margin-bottom: 6px; font-size: 1.45rem; text-align: center; }
        .login-card p { color: #64748b; font-size: 0.85rem; text-align: center; margin-bottom: 20px; }
        .form-group { margin-bottom: 14px; }
        .form-group label { display: block; margin-bottom: 5px; font-size: 0.85rem; font-weight: 600; color: #475569; }
        .form-group input { width: 100%; padding: 9px 12px; border: 1px solid #cbd5e1; border-radius: 6px; font-size: 0.9rem; }
        .btn { width: 100%; background-color: #2563eb; color: #fff; border: none; padding: 10px; border-radius: 6px; font-weight: 600; cursor: pointer; margin-top: 6px; }
        .btn-outline { background-color: transparent; color: #2563eb; border: 1px solid #2563eb; }
        .alert { padding: 10px 12px; border-radius: 6px; margin-bottom: 16px; font-size: 0.85rem; text-align: center; }
        .alert-danger { background-color: #fef2f2; color: #dc2626; border: 1px solid #fca5a5; }
        .alert-success { background-color: #ecfdf5; color: #059669; border: 1px solid #a7f3d0; }
        #registerForm { display: none; }
    </style>
</head>
<body>
    <div class="login-card">
        <h2>Bicutan Hub</h2>
        <?php if ($error_message !== ''): ?><div class="alert alert-danger"><?php echo htmlspecialchars($error_message); ?></div><?php endif; ?>
        <?php if ($success_message !== ''): ?><div class="alert alert-success"><?php echo htmlspecialchars($success_message); ?></div><?php endif; ?>

        <div id="loginForm">
            <p>Sign in to access the Bicutan inventory</p>
            <form method="POST" action="bicutan_login.php">
                <input type="hidden" name="form_type" value="login">
                <div class="form-group"><label>Username</label><input type="text" name="username" required autofocus></div>
                <div class="form-group"><label>Password</label><input type="password" name="password" required></div>
                <button type="submit" class="btn">Log In</button>
                <button type="button" class="btn btn-outline" onclick="toggleForms()">Create an Account</button>
            </form>
        </div>

        <div id="registerForm">
            <p>Register an account (Needs IT Approval)</p>
            <form method="POST" action="bicutan_login.php">
                <input type="hidden" name="form_type" value="register">
                <div class="form-group"><label>Full Name</label><input type="text" name="reg_name" required></div>
                <div class="form-group"><label>Username</label><input type="text" name="reg_username" required></div>
                <div class="form-group"><label>Password</label><input type="password" name="reg_password" required minlength="6"></div>
                <button type="submit" class="btn" style="background-color:#059669;">Submit for Approval</button>
                <button type="button" class="btn btn-outline" onclick="toggleForms()">Back to Login</button>
            </form>
        </div>
    </div>
    <script>
        function toggleForms() {
            const l = document.getElementById('loginForm');
            const r = document.getElementById('registerForm');
            const showReg = (r.style.display !== 'block');
            r.style.display = showReg ? 'block' : 'none';
            l.style.display = showReg ? 'none' : 'block';
        }
    </script>
</body>
</html>