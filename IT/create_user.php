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

requireRole(['Admin', 'IT Support'], '../index.php');

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

function normalizeBranchInput(mixed $val): string
{
    if (is_array($val)) {
        $val = $val['name'] ?? $val['branch_name'] ?? '';
    }
    return trim((string)$val);
}

function ensureItSecurityLogSchema(PDO $pdo): void
{
    $pdo->exec("
        IF OBJECT_ID('dbo.security_logs', 'U') IS NULL
        BEGIN
            CREATE TABLE dbo.security_logs (
                id BIGINT IDENTITY(1,1) PRIMARY KEY,
                user_id INT NULL,
                username NVARCHAR(150) NULL,
                user_role NVARCHAR(100) NULL,
                branch_name NVARCHAR(100) NULL,
                event_type NVARCHAR(100) NOT NULL,
                description NVARCHAR(1000) NOT NULL,
                ip_address NVARCHAR(64) NULL,
                user_agent NVARCHAR(255) NULL,
                created_at DATETIME2 NOT NULL DEFAULT SYSDATETIME()
            );
        END
    ");

    foreach ([
        ['user_id', 'INT NULL'],
        ['username', 'NVARCHAR(150) NULL'],
        ['user_role', 'NVARCHAR(100) NULL'],
        ['branch_name', 'NVARCHAR(100) NULL'],
        ['event_type', 'NVARCHAR(100) NOT NULL'],
        ['description', 'NVARCHAR(1000) NOT NULL'],
        ['ip_address', 'NVARCHAR(64) NULL'],
        ['user_agent', 'NVARCHAR(255) NULL'],
        ['created_at', 'DATETIME2 NOT NULL DEFAULT SYSDATETIME()'],
    ] as [$col, $def]) {
        $pdo->exec("
            IF COL_LENGTH('dbo.security_logs', '{$col}') IS NULL
                ALTER TABLE dbo.security_logs ADD [{$col}] {$def};
        ");
    }
}

function recordItSecurityLog(PDO $pdo, string $eventType, string $description, string $targetBranch = ''): ?string
{
    try {
        ensureItSecurityLogSchema($pdo);
        $uid   = isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null;
        $uname = (string)($_SESSION['username'] ?? $_SESSION['name'] ?? 'system');
        $urole = (string)($_SESSION['role'] ?? $_SESSION['role_name'] ?? 'IT Support');
        $ubr   = $targetBranch !== '' ? $targetBranch : normalizeBranchInput($_SESSION['branch'] ?? 'IT');
        $ip    = (string)($_SERVER['REMOTE_ADDR'] ?? '');
        $ua    = substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 250);

        $stmt = $pdo->prepare(
            "INSERT INTO dbo.security_logs
             (user_id, username, user_role, branch_name, event_type, description, ip_address, user_agent, created_at)
             VALUES (:uid, :uname, :urole, :ubr, :etype, :descr, :ip, :ua, SYSDATETIME())"
        );
        $stmt->execute([
            ':uid'   => $uid,
            ':uname' => substr($uname, 0, 150),
            ':urole' => substr($urole, 0, 100),
            ':ubr'   => substr($ubr, 0, 100),
            ':etype' => substr($eventType, 0, 100),
            ':descr' => substr($description, 0, 1000),
            ':ip'    => substr($ip, 0, 64),
            ':ua'    => $ua,
        ]);
        return null;
    } catch (Throwable $ex) {
        error_log('IT create_user security log error: ' . $ex->getMessage());
        return $ex->getMessage();
    }
}

$error = '';
$pendingCount = 0;

try {
    $pdoInit = getDbConnection();
    if (function_exists('ensurePortalSchema')) {
        ensurePortalSchema($pdoInit);
    }
    if ($pdoInit->query("SELECT OBJECT_ID('dbo.users', 'U')")->fetchColumn() !== null
        && $pdoInit->query("SELECT COL_LENGTH('dbo.users', 'is_approved')")->fetchColumn() !== null) {
        $pendingCount = (int)$pdoInit->query('SELECT COUNT(*) FROM dbo.users WHERE COALESCE(is_approved, 0) = 0')->fetchColumn();
    }
} catch (Throwable $ex) {
    error_log('IT create_user init count error: ' . $ex->getMessage());
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!empty($_POST['csrf_token']) && !hash_equals((string)$_SESSION['csrf_token'], (string)$_POST['csrf_token'])) {
        $error = 'Invalid security token. Please refresh and try again.';
    } else {
        $firstname = trim((string)($_POST['firstname'] ?? ''));
        $lastname  = trim((string)($_POST['lastname'] ?? ''));
        $email     = trim((string)($_POST['email'] ?? ''));
        $username  = trim((string)($_POST['username'] ?? ''));
        $password  = (string)($_POST['password'] ?? '');
        $role      = trim((string)($_POST['role'] ?? 'User'));
        $branch    = normalizeBranchInput($_POST['branch'] ?? 'makati');
        $fullName  = trim($firstname . ' ' . $lastname);

        if ($firstname === '' || $lastname === '' || $username === '' || strlen($password) < 6) {
            $error = 'Please complete all required account fields (password must be at least 6 characters).';
        } else {
            try {
                $pdo = getDbConnection();
                if (function_exists('ensurePortalSchema')) {
                    ensurePortalSchema($pdo);
                }

                $chk = $pdo->prepare('SELECT TOP (1) id FROM dbo.users WHERE LOWER(username) = LOWER(:chk_u)');
                $chk->execute([':chk_u' => $username]);
                if ($chk->fetchColumn() !== false) {
                    $error = 'Username already exists. Please choose a different username.';
                } else {
                    $globalAccount = isGlobalRole($role);
                    $finalBranch   = $globalAccount ? 'ALL' : ($branch !== '' ? $branch : 'makati');
                    $branchId      = null;

                    if (!$globalAccount) {
                        if (function_exists('getBranchIdByName')) {
                            $branchId = getBranchIdByName($pdo, $finalBranch);
                        } else {
                            $branchId = (stripos($finalBranch, 'bicutan') !== false) ? 2 : 1;
                        }
                    }

                    $hashed = password_hash($password, PASSWORD_DEFAULT);
                    $hasBranchId = $pdo->query("SELECT COL_LENGTH('dbo.users', 'branch_id')")->fetchColumn() !== null;
                    $hasRoleName = $pdo->query("SELECT COL_LENGTH('dbo.users', 'role_name')")->fetchColumn() !== null;
                    $hasIsActive = $pdo->query("SELECT COL_LENGTH('dbo.users', 'is_active')")->fetchColumn() !== null;

                    $cols = ['firstname', 'lastname', 'name', 'email', 'username', 'password_hash', '[role]', 'branch', 'is_approved'];
                    $vals = [':firstname', ':lastname', ':name', ':email', ':username', ':password_hash', ':role', ':branch', '1'];
                    $params = [
                        ':firstname'     => $firstname,
                        ':lastname'      => $lastname,
                        ':name'          => $fullName,
                        ':email'         => $email,
                        ':username'      => $username,
                        ':password_hash' => $hashed,
                        ':role'          => $role,
                        ':branch'        => $finalBranch,
                    ];

                    if ($hasRoleName) {
                        $cols[] = 'role_name';
                        $vals[] = ':role_name';
                        $params[':role_name'] = $role;
                    }
                    if ($hasBranchId) {
                        $cols[] = 'branch_id';
                        $vals[] = ':branch_id';
                        $params[':branch_id'] = $branchId;
                    }
                    if ($hasIsActive) {
                        $cols[] = 'is_active';
                        $vals[] = '1';
                    }

                    $sql = 'INSERT INTO dbo.users (' . implode(', ', $cols) . ') VALUES (' . implode(', ', $vals) . ')';
                    $pdo->prepare($sql)->execute($params);

                    $logErr = recordItSecurityLog(
                        $pdo,
                        'CREATE_USER',
                        "Created account '{$username}' ({$fullName}) with role '{$role}' and branch '{$finalBranch}'",
                        $finalBranch
                    );

                    if ($logErr !== null) {
                        $_SESSION['security_log_warning'] = $logErr;
                    }
                    header('Location: ITtriplex.php?tab=viewAll&msg=user_created');
                    exit;
                }
            } catch (Throwable $ex) {
                error_log('IT create_user error: ' . $ex->getMessage());
                $error = 'Failed to create account: ' . $ex->getMessage();
            }
        }
    }
}

$displayActor = (string)($_SESSION['full_name'] ?? $_SESSION['name'] ?? $_SESSION['username'] ?? 'IT Admin');
$displayRole  = (string)($_SESSION['role_name'] ?? $_SESSION['role'] ?? 'IT Support');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Create Account — IT-Triplex Hub</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    <style>
        * { box-sizing: border-box; }
        :root { --sidebar-width: 265px; }
        body {
            background: #f8fafc;
            color: #0f172a;
            font-family: 'Inter', system-ui, sans-serif;
            font-size: 0.88rem;
            margin: 0;
        }
        .sidebar {
            width: var(--sidebar-width);
            height: 100vh;
            position: fixed;
            top: 0;
            left: 0;
            background: linear-gradient(180deg, #091326 0%, #060d1a 100%);
            color: #cbd5e1;
            border-right: 1px solid rgba(255, 255, 255, 0.06);
            display: flex;
            flex-direction: column;
            z-index: 1000;
        }
        .sidebar-brand {
            padding: 20px 18px;
            font-weight: 700;
            font-size: 1.02rem;
            color: #ffffff;
            border-bottom: 1px solid rgba(255, 255, 255, 0.06);
            display: flex;
            align-items: center;
            gap: 10px;
        }
        .brand-logo-mark {
            width: 28px;
            height: 28px;
            border-radius: 6px;
            background: linear-gradient(135deg, #38bdf8 0%, #2563eb 100%);
            display: inline-flex;
            align-items: center;
            justify-content: center;
            color: #ffffff;
            flex-shrink: 0;
        }
        .sidebar-menu {
            list-style: none;
            padding: 14px 12px;
            margin: 0;
            flex-grow: 1;
            overflow-y: auto;
            display: flex;
            flex-direction: column;
            gap: 4px;
        }
        .sidebar-menu li a {
            display: flex;
            align-items: center;
            justify-content: space-between;
            padding: 10px 14px;
            color: #cbd5e1;
            text-decoration: none;
            border-radius: 8px;
            font-weight: 500;
            transition: all 0.18s ease;
        }
        .sidebar-menu li a:hover {
            background: rgba(255, 255, 255, 0.06);
            color: #ffffff;
        }
        .sidebar-menu li.active a {
            background: #2563eb;
            color: #ffffff;
            font-weight: 600;
            box-shadow: 0 4px 12px rgba(37, 99, 235, 0.35);
        }
        .sidebar-footer {
            margin-top: auto;
            padding: 14px;
            border-top: 1px solid rgba(255, 255, 255, 0.08);
            display: flex;
            align-items: center;
            gap: 10px;
        }
        .sidebar-avatar {
            width: 30px;
            height: 30px;
            border-radius: 50%;
            background: #06b6d4;
            color: #081120;
            display: flex;
            align-items: center;
            justify-content: center;
            font-weight: 700;
            flex-shrink: 0;
        }
        .main-content {
            margin-left: var(--sidebar-width);
            padding: 24px 28px;
        }
        .top-bar {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 10px;
            margin-bottom: 18px;
            padding-bottom: 12px;
            border-bottom: 1px solid #cbd5e1;
            flex-wrap: wrap;
        }
        .card {
            border: 1px solid #e2e8f0;
            border-top: 3px solid #2563eb;
            border-radius: 12px;
            background: #ffffff;
            box-shadow: 0 4px 14px rgba(15, 23, 42, 0.04);
            max-width: 680px;
        }
        @media (max-width: 768px) {
            .sidebar { position: relative; width: 100%; height: auto; }
            .main-content { margin-left: 0; padding: 16px; }
        }
    </style>
</head>
<body>
<aside class="sidebar">
    <div class="sidebar-brand">
        <span class="brand-logo-mark"><i class="fa-solid fa-shield-halved fa-sm"></i></span>
        <span>IT-Triplex Hub</span>
    </div>
    <ul class="sidebar-menu">
        <li>
            <a href="ITtriplex.php?tab=pending">
                <span><i class="fa-solid fa-user-clock me-2"></i>Pending Approvals</span>
                <?php if ($pendingCount > 0): ?><span class="badge bg-danger"><?php echo $pendingCount; ?></span><?php endif; ?>
            </a>
        </li>
        <li><a href="ITtriplex.php?tab=viewAll"><span><i class="fa-solid fa-users me-2"></i>All User Accounts</span></a></li>
        <li><a href="ITtriplex.php?tab=viewBicutan"><span><i class="fa-solid fa-warehouse me-2"></i>Bicutan Accounts</span></a></li>
        <li><a href="ITtriplex.php?tab=viewMakati"><span><i class="fa-solid fa-building me-2"></i>Makati Accounts</span></a></li>
        <li class="active"><a href="create_user.php"><span><i class="fa-solid fa-user-plus me-2"></i>Create Account Page</span></a></li>
        <li><a href="ITtriplex.php?tab=manifest"><span><i class="fa-solid fa-barcode me-2"></i>Manifest ID Override</span></a></li>
        <li><a href="ITtriplex.php?tab=historyDir"><span><i class="fa-solid fa-clock-rotate-left me-2"></i>Request History</span></a></li>
        <li><a href="ITtriplex.php?tab=catalog"><span><i class="fa-solid fa-file-import me-2"></i>Catalog &amp; Imports</span></a></li>
        <li><a href="ITtriplex.php?tab=logs"><span><i class="fa-solid fa-clipboard-list me-2"></i>Security Logs</span></a></li>
    </ul>

    <div class="sidebar-footer">
        <div class="sidebar-avatar"><i class="fa-solid fa-user-shield fa-xs"></i></div>
        <div style="line-height:1.25;">
            <div class="fw-bold text-white small"><?php echo htmlspecialchars($displayActor); ?></div>
            <div class="text-secondary" style="font-size:0.72rem;"><?php echo htmlspecialchars($displayRole); ?></div>
            <a href="../index.php?logout=1" class="text-danger text-decoration-none fw-semibold" style="font-size:0.74rem;">Logout</a>
        </div>
    </div>
</aside>

<main class="main-content">
    <div class="top-bar">
        <div class="d-flex align-items-center gap-2 flex-wrap">
            <a href="../index.php" class="btn btn-outline-secondary btn-sm">
                <i class="fa-solid fa-arrow-left me-1"></i> Back to Dashboard
            </a>
            <a href="ITtriplex.php" class="btn btn-outline-primary btn-sm">
                <i class="fa-solid fa-table-list me-1"></i> Back to IT-Triplex
            </a>
        </div>
        <span class="text-muted small">IT Account Provisioning</span>
    </div>

    <div class="card p-4">
        <h3 class="fw-bold mb-1">Create User Account</h3>
        <p class="text-muted small mb-4">New accounts created here are approved immediately and recorded in Security Logs.</p>

        <?php if ($error !== ''): ?>
            <div class="alert alert-danger py-2 px-3 small mb-3"><?php echo htmlspecialchars($error); ?></div>
        <?php endif; ?>

        <form method="POST">
            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars((string)$_SESSION['csrf_token']); ?>">
            <div class="row g-2 mb-3">
                <div class="col-md-6">
                    <label class="form-label fw-semibold small">First Name *</label>
                    <input type="text" name="firstname" class="form-control" required>
                </div>
                <div class="col-md-6">
                    <label class="form-label fw-semibold small">Last Name *</label>
                    <input type="text" name="lastname" class="form-control" required>
                </div>
            </div>
            <div class="mb-3">
                <label class="form-label fw-semibold small">Email</label>
                <input type="email" name="email" class="form-control">
            </div>
            <div class="row g-2 mb-3">
                <div class="col-md-6">
                    <label class="form-label fw-semibold small">Username *</label>
                    <input type="text" name="username" class="form-control" required>
                </div>
                <div class="col-md-6">
                    <label class="form-label fw-semibold small">Password (min 6 chars) *</label>
                    <input type="password" name="password" class="form-control" minlength="6" required>
                </div>
            </div>
            <div class="row g-2 mb-3">
                <div class="col-md-6">
                    <label class="form-label fw-semibold small">Role *</label>
                    <select name="role" class="form-select">
                        <option value="Operations">Operations</option>
                        <option value="Logistics">Logistics</option>
                        <option value="User">User</option>
                        <option value="Admin">Admin</option>
                        <option value="IT Support">IT Support</option>
                    </select>
                </div>
                <div class="col-md-6">
                    <label class="form-label fw-semibold small">Branch *</label>
                    <select name="branch" class="form-select">
                        <option value="Makati">Makati</option>
                        <option value="Bicutan">Bicutan</option>
                    </select>
                </div>
            </div>
            <div class="d-flex justify-content-end gap-2 mt-4">
                <a href="ITtriplex.php" class="btn btn-outline-secondary">Cancel</a>
                <button type="submit" class="btn btn-primary">Create Account</button>
            </div>
        </form>
    </div>
</main>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>