<?php
declare(strict_types=1);

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

date_default_timezone_set('Asia/Manila');

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/portal_helpers.php';

// Strictly enforce IT Support or Admin role access
requireRole(['Admin', 'IT Support'], '../index.php');

$canViewSecLogs = isItOrAdminRole();
$pdo = getDbConnection();
ensurePortalSchema($pdo);

// ---------------------------------------------------------
// DATABASE SYNC FOR COMPATIBILITY (T-SQL SAFE)
// ---------------------------------------------------------
$syncColumns = [
    'is_approved'   => 'ALTER TABLE dbo.users ADD is_approved BIT NOT NULL DEFAULT 1',
    'name'          => 'ALTER TABLE dbo.users ADD name NVARCHAR(100) NULL',
    'firstname'     => "ALTER TABLE dbo.users ADD firstname NVARCHAR(100) NOT NULL DEFAULT ''",
    'lastname'      => "ALTER TABLE dbo.users ADD lastname NVARCHAR(100) NOT NULL DEFAULT ''",
    'email'         => "ALTER TABLE dbo.users ADD email NVARCHAR(150) NOT NULL DEFAULT ''",
    'password_hash' => "ALTER TABLE dbo.users ADD password_hash NVARCHAR(255) NOT NULL DEFAULT ''",
    'role'          => "ALTER TABLE dbo.users ADD [role] NVARCHAR(50) NOT NULL DEFAULT 'User'",
    'branch'        => "ALTER TABLE dbo.users ADD branch NVARCHAR(100) NOT NULL DEFAULT 'makati'",
    'branch_id'     => 'ALTER TABLE dbo.users ADD branch_id INT NULL',
    'created_at'    => 'ALTER TABLE dbo.users ADD created_at DATETIME2 NOT NULL DEFAULT SYSDATETIME()',
];

foreach ($syncColumns as $colName => $alterSql) {
    $check = $pdo->prepare("SELECT COL_LENGTH('dbo.users', :col_name)");
    $check->execute([':col_name' => $colName]);
    if ($check->fetchColumn() === null) {
        $pdo->exec($alterSql);
    }
}

// Handle Company/Customer & Inventory Import + Single Add inside IT-Triplex
$catalogMsg = handleCatalogImportAndAdd($pdo, null, 'IT-Triplex');

$msg = $catalogMsg ?? '';
$errorMsg = '';
$active_tab = isset($_GET['tab']) ? (string)$_GET['tab'] : 'pending';
if ($catalogMsg !== null) {
    $active_tab = 'catalogImport';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && empty($_POST['catalog_action'])) {
    $action = (string)($_POST['action'] ?? '');

    try {
        if ($action === 'approve_user') {
            $user_id = (int)($_POST['user_id'] ?? 0);
            if ($user_id > 0) {
                $stmt = $pdo->prepare('UPDATE dbo.users SET is_approved = 1 WHERE id = :id');
                $stmt->execute([':id' => $user_id]);
                logSecurityEvent($pdo, 'USER_APPROVED', "Approved account ID #{$user_id}");
                $msg = 'user_approved';
                $active_tab = 'pending';
            }
        }

        if ($action === 'delete_user') {
            $user_id = (int)($_POST['user_id'] ?? 0);
            $branch_target = trim((string)($_POST['branch_target'] ?? ''));
            if ($user_id > 0) {
                $stmt = $pdo->prepare('DELETE FROM dbo.users WHERE id = :id');
                $stmt->execute([':id' => $user_id]);
                logSecurityEvent($pdo, 'USER_DELETED', "Deleted account ID #{$user_id} (Target: {$branch_target})");
                $msg = 'user_deleted';
                if ($branch_target === 'pending') {
                    $active_tab = 'pending';
                } else {
                    $active_tab = (strtolower($branch_target) === 'bicutan') ? 'viewBicutan' : 'viewMakati';
                }
            }
        }

        if ($action === 'update_user') {
            $user_id       = (int)($_POST['user_id'] ?? 0);
            $firstname     = trim((string)($_POST['firstname'] ?? ''));
            $lastname      = trim((string)($_POST['lastname'] ?? ''));
            $email         = trim((string)($_POST['email'] ?? ''));
            $username      = trim((string)($_POST['username'] ?? ''));
            $password      = (string)($_POST['password'] ?? '');
            $role          = trim((string)($_POST['role'] ?? 'User'));
            $branch        = trim((string)($_POST['branch'] ?? 'makati'));
            $full_name     = trim($firstname . ' ' . $lastname);
            $isBicutan     = (stripos($branch, 'bicutan') !== false);
            $globalAccount = isItOrAdminRole($role);
            $branchId      = $globalAccount ? null : ($isBicutan ? 2 : 1);
            $branchStore   = $globalAccount ? 'ALL' : $branch;

            if ($user_id > 0) {
                if ($password !== '') {
                    $hashed = password_hash($password, PASSWORD_DEFAULT);
                    $stmt = $pdo->prepare(
                        'UPDATE dbo.users
                         SET firstname = :firstname,
                             lastname = :lastname,
                             name = :name,
                             email = :email,
                             username = :username,
                             password_hash = :password_hash,
                             [role] = :role,
                             branch = :branch,
                             branch_id = :branch_id
                         WHERE id = :id'
                    );
                    $stmt->execute([
                        ':firstname'     => $firstname,
                        ':lastname'      => $lastname,
                        ':name'          => $full_name,
                        ':email'         => $email,
                        ':username'      => $username,
                        ':password_hash' => $hashed,
                        ':role'          => $role,
                        ':branch'        => $branchStore,
                        ':branch_id'     => $branchId,
                        ':id'            => $user_id,
                    ]);
                    logSecurityEvent($pdo, 'USER_UPDATED', "Updated account '{$username}' (#{$user_id}) Role: {$role} (including password reset)");
                } else {
                    $stmt = $pdo->prepare(
                        'UPDATE dbo.users
                         SET firstname = :firstname,
                             lastname = :lastname,
                             name = :name,
                             email = :email,
                             username = :username,
                             [role] = :role,
                             branch = :branch,
                             branch_id = :branch_id
                         WHERE id = :id'
                    );
                    $stmt->execute([
                        ':firstname' => $firstname,
                        ':lastname'  => $lastname,
                        ':name'      => $full_name,
                        ':email'     => $email,
                        ':username'  => $username,
                        ':role'      => $role,
                        ':branch'    => $branchStore,
                        ':branch_id' => $branchId,
                        ':id'        => $user_id,
                    ]);
                    logSecurityEvent($pdo, 'USER_UPDATED', "Updated account '{$username}' (#{$user_id}) Role: {$role}, Branch: {$branchStore}");
                }

                $msg = 'user_updated';
                $active_tab = $isBicutan ? 'viewBicutan' : 'viewMakati';
            }
        }

        if ($action === 'secure_manifest_update') {
            $req_id = (int)($_POST['req_id'] ?? 0);
            $new_manifesting_code = trim((string)($_POST['manifesting_code'] ?? ''));

            if ($req_id > 0 && $new_manifesting_code !== '') {
                $stmt = $pdo->prepare(
                    "UPDATE dbo.stock_requests
                     SET manifesting_code = :code,
                         marking = ISNULL(marking, '') + ' | Manifest Updated (IT)'
                     WHERE id = :id"
                );
                $stmt->execute([
                    ':code' => $new_manifesting_code,
                    ':id'   => $req_id,
                ]);
                logSecurityEvent($pdo, 'MANIFEST_UPDATED', "Force-updated Manifest ID on Request #{$req_id} to '{$new_manifesting_code}'");
                $msg = 'manifest_updated';
                $active_tab = 'manifest';
            }
        }
    } catch (Throwable $ex) {
        $errorMsg = $ex->getMessage();
    }
}

$manifested_items = [];
try {
    $manifested_items = $pdo->query(
        "SELECT r.*, c.company_name, COALESCE(i.item_name, r.paper_item_name, 'Special Cut') AS item_name
         FROM dbo.stock_requests r
         LEFT JOIN dbo.companies c ON r.company_id = c.id
         LEFT JOIN dbo.items i ON r.item_id = i.id
         WHERE r.receiving_status = 'Manifested' OR r.status = 'Completed'
         ORDER BY r.updated_at DESC"
    )->fetchAll();
} catch (Throwable $ex) {
    $manifested_items = [];
}

$pending_users = [];
$bicutan_users = [];
$makati_users  = [];
try {
    $allUsers = $pdo->query('SELECT * FROM dbo.users ORDER BY id DESC')->fetchAll();
    foreach ($allUsers as $u) {
        if (isset($u['is_approved']) && (int)$u['is_approved'] === 0) {
            $pending_users[] = $u;
        } else {
            $bLower = strtolower(trim((string)($u['branch'] ?? '')));
            if ($bLower === 'bicutan' || $bLower === 'makati bicutan hub') {
                $bicutan_users[] = $u;
            } else {
                $makati_users[] = $u;
            }
        }
    }
} catch (Throwable $ex) {
    $errorMsg = $errorMsg ?: $ex->getMessage();
}

$pending_count = count($pending_users);
if ($pending_count === 0 && $active_tab === 'pending') {
    $active_tab = 'viewBicutan';
}

$history_directory = [];
try {
    $history_directory = $pdo->query(
        'SELECT c.id, c.company_name,
                COUNT(r.id) AS total_requests,
                SUM(r.quantity) AS total_quantity,
                MAX(r.created_at) AS latest_request
         FROM dbo.companies c
         JOIN dbo.stock_requests r ON c.id = r.company_id
         GROUP BY c.id, c.company_name
         ORDER BY MAX(r.created_at) DESC'
    )->fetchAll();
} catch (Throwable $ex) {
    $history_directory = [];
}

$history_data = [];
try {
    $history_data = $pdo->query(
        "SELECT r.*, c.company_name, c.id AS comp_id,
                COALESCE(i.item_name, r.paper_item_name, 'Special Cut') AS item_name
         FROM dbo.stock_requests r
         LEFT JOIN dbo.companies c ON r.company_id = c.id
         LEFT JOIN dbo.items i ON r.item_id = i.id
         ORDER BY r.created_at DESC"
    )->fetchAll();
} catch (Throwable $ex) {
    $history_data = [];
}

// Security & Activity Logs (Strictly IT Support & Admin only)
$logFilterType = trim((string)($_GET['log_type'] ?? ''));
$logSearch     = trim((string)($_GET['log_q'] ?? ''));
$securityLogs  = [];

if ($canViewSecLogs) {
    if ($logFilterType !== '' || $logSearch !== '') {
        logQueryActivity($pdo, 'IT-Triplex Security Logs', ['type' => $logFilterType, 'q' => $logSearch]);
    }
    try {
        $secSql = 'SELECT TOP (300) * FROM dbo.security_logs WHERE 1=1 ';
        $secParams = [];
        if ($logFilterType !== '') {
            $secSql .= ' AND event_type = :etype ';
            $secParams[':etype'] = $logFilterType;
        }
        if ($logSearch !== '') {
            $secSql .= ' AND (username LIKE :q1 OR user_role LIKE :q2 OR branch_name LIKE :q3 OR description LIKE :q4 OR ip_address LIKE :q5) ';
            $like = '%' . $logSearch . '%';
            for ($i = 1; $i <= 5; $i++) {
                $secParams[":q{$i}"] = $like;
            }
        }
        $secSql .= ' ORDER BY created_at DESC';
        $secStmt = $pdo->prepare($secSql);
        $secStmt->execute($secParams);
        $securityLogs = $secStmt->fetchAll();
    } catch (Throwable $ex) {
        $securityLogs = [];
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>IT-Triplex - Admin Portal</title>
    <style>
        * { box-sizing: border-box; margin: 0; padding: 0; font-family: "Inter", "Segoe UI", Arial, sans-serif; }
        body { min-height: 100vh; color: #0f172a; background-color: #f8fafc; display: flex; }
        .sidebar { width: 280px; background-color: #ffffff; border-right: 1px solid #e2e8f0; display: flex; flex-direction: column; padding: 24px 20px; }
        .sidebar-brand { font-size: 20px; font-weight: 800; margin-bottom: 30px; color: #0f172a; }
        .sidebar-menu { list-style: none; display: flex; flex-direction: column; gap: 6px; flex-grow: 1; }
        .sidebar-menu a, .dropdown-btn { display: flex; align-items: center; justify-content: space-between; width: 100%; padding: 12px 14px; color: #475569; background: none; border: none; text-decoration: none; border-radius: 8px; font-size: 14px; font-weight: 500; cursor: pointer; text-align: left; }
        .sidebar-menu a:hover, .dropdown-btn:hover { background-color: #f1f5f9; color: #0f172a; }
        .sidebar-menu a.active-link { background-color: #eff6ff; color: #2563eb; font-weight: 600; }
        .dropdown-container { display: flex; flex-direction: column; padding-left: 15px; gap: 4px; margin-top: 4px; }
        .dropdown-container a { padding: 8px 12px; font-size: 13px; color: #64748b; }
        .main-content { flex-grow: 1; display: flex; align-items: flex-start; justify-content: center; padding: 40px; overflow-y: auto; }
        .container { background: #ffffff; padding: 35px 40px; border-radius: 16px; box-shadow: 0 4px 20px rgba(0, 0, 0, 0.03); border: 1px solid #e2e8f0; max-width: 1050px; width: 100%; }
        .section-box { display: none; }
        .section-box.active { display: block; }
        .form-header { margin-bottom: 24px; }
        h1 { font-size: 22px; font-weight: 700; color: #0f172a; margin-bottom: 6px; }
        p { color: #64748b; font-size: 14px; }
        .badge { display: inline-block; padding: 4px 10px; font-size: 12px; font-weight: 600; border-radius: 20px; background-color: #eff6ff; color: #2563eb; margin-bottom: 12px; }
        .form-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 16px; margin-bottom: 16px; }
        .form-group { margin-bottom: 16px; text-align: left; }
        label { display: block; font-size: 13px; font-weight: 600; color: #334155; margin-bottom: 6px; }
        input, select { width: 100%; padding: 10px 14px; border: 1px solid #cbd5e1; border-radius: 8px; font-size: 14px; color: #0f172a; }
        .submit-btn { width: 100%; padding: 12px; background-color: #2563eb; color: #ffffff; border: none; border-radius: 8px; font-weight: 600; font-size: 14px; cursor: pointer; margin-top: 8px; }
        .table-responsive { width: 100%; max-height: 520px; overflow-y: auto; margin-top: 20px; border: 1px solid #e2e8f0; border-radius: 8px; }
        table { width: 100%; border-collapse: collapse; text-align: left; font-size: 14px; }
        th { background-color: #f8fafc; color: #475569; font-weight: 600; padding: 12px 16px; border-bottom: 1px solid #e2e8f0; position: sticky; top: 0; z-index: 10; }
        td { padding: 12px 16px; border-bottom: 1px solid #e2e8f0; color: #1e293b; }
        .pass-code { font-family: monospace; background: #f1f5f9; padding: 4px 8px; border-radius: 4px; color: #0f172a; font-weight: 600; font-size: 12px; }
        .edit-btn { background-color: #f1f5f9; color: #334155; border: 1px solid #cbd5e1; border-radius: 6px; padding: 6px 12px; font-size: 13px; font-weight: 600; cursor: pointer; }
        .del-btn { background-color: #fee2e2; color: #991b1b; border: 1px solid #fecaca; border-radius: 6px; padding: 6px 12px; font-size: 13px; font-weight: 600; cursor: pointer; }
        .status-badge { display: inline-block; padding: 3px 8px; border-radius: 4px; font-size: 12px; font-weight: 600; }
        .status-pend { background: #fef9c3; color: #854d0e; border: 1px solid #fde047; }
        .header-flex { display: flex; justify-content: space-between; align-items: flex-start; }
        .alert-err { background: #fee2e2; color: #991b1b; border: 1px solid #fecaca; padding: 12px 16px; border-radius: 8px; margin-bottom: 20px; font-size: 14px; }
        .alert-ok { background: #dcfce7; color: #166534; border: 1px solid #bbf7d0; padding: 12px 16px; border-radius: 8px; margin-bottom: 20px; font-size: 14px; font-weight: 500; }
        .import-card { border: 1px solid #e2e8f0; border-radius: 10px; padding: 18px; background: #f8fafc; }
    </style>
</head>
<body>

    <div class="sidebar">
        <div class="sidebar-brand">IT-Triplex</div>
        <ul class="sidebar-menu">
            <li><a href="../index.php">🏠 Back to Hub</a></li>

            <li>
                <a href="#" id="menuPending" onclick="switchView('pending')" class="<?= ($active_tab === 'pending') ? 'active-link' : ''; ?>">
                    🔔 Pending Approvals
                    <?php if ($pending_count > 0): ?>
                        <span style="background-color: #ef4444; color: white; border-radius: 20px; padding: 2px 8px; font-size: 11px; font-weight: bold; margin-left: auto;"><?= $pending_count; ?></span>
                    <?php endif; ?>
                </a>
            </li>

            <li>
                <button class="dropdown-btn" onclick="toggleDropdown('accountDropdown', 'arrow')">
                    <span>👤 Create Account</span><span id="arrow">▲</span>
                </button>
                <div class="dropdown-container" id="accountDropdown">
                    <a href="#" id="menuBicutan" onclick="switchView('bicutan')" class="<?= ($active_tab === 'bicutan') ? 'active-link' : ''; ?>">🏢 Bicutan Branch</a>
                    <a href="#" id="menuMakati" onclick="switchView('makati')" class="<?= ($active_tab === 'makati') ? 'active-link' : ''; ?>">🏢 Makati Branch</a>
                </div>
            </li>

            <li>
                <button class="dropdown-btn" onclick="toggleDropdown('viewDropdown', 'arrowView')">
                    <span>🔑 View Accounts</span><span id="arrowView">▼</span>
                </button>
                <div class="dropdown-container" id="viewDropdown" style="display: none;">
                    <a href="#" id="menuViewBicutan" onclick="switchView('viewBicutan')" class="<?= ($active_tab === 'viewBicutan') ? 'active-link' : ''; ?>">📋 Bicutan Directory</a>
                    <a href="#" id="menuViewMakati" onclick="switchView('viewMakati')" class="<?= ($active_tab === 'viewMakati') ? 'active-link' : ''; ?>">📋 Makati Directory</a>
                </div>
            </li>

            <li>
                <a href="#" id="menuCatalogImport" onclick="switchView('catalogImport')" class="<?= ($active_tab === 'catalogImport') ? 'active-link' : ''; ?>">
                    📥 Import Company / Inventory
                </a>
            </li>

            <li>
                <a href="#" id="menuManifest" onclick="switchView('manifest')" class="<?= ($active_tab === 'manifest') ? 'active-link' : ''; ?>">
                    📦 Edit Manifest IDs
                </a>
            </li>

            <li>
                <a href="#" id="menuHistoryDir" onclick="switchView('historyDir')" class="<?= ($active_tab === 'historyDir') ? 'active-link' : ''; ?>">
                    📜 Makati History
                </a>
            </li>

            <?php if ($canViewSecLogs): ?>
                <li>
                    <a href="#" id="menuSecurityLogs" onclick="switchView('securityLogs')" class="<?= ($active_tab === 'securityLogs') ? 'active-link' : ''; ?>">
                        🛡️ Security &amp; Activity Logs
                    </a>
                </li>
            <?php endif; ?>

            <li><a href="../index.php?logout=1">🚪 Logout</a></li>
        </ul>
    </div>

    <div class="main-content">

        <?php if ($errorMsg !== ''): ?>
            <div class="container active" style="margin-bottom: 20px;">
                <div class="alert-err">SQL Error: <?= e($errorMsg); ?></div>
            </div>
        <?php endif; ?>

        <!-- PENDING APPROVALS -->
        <div class="container section-box <?= ($active_tab === 'pending') ? 'active' : ''; ?>" id="boxPending">
            <div class="form-header">
                <div class="badge" style="background-color: #fef08a; color: #854d0e;">IT REVIEW QUEUE</div>
                <h1>Pending Account Registrations</h1>
                <p>Approve or reject employee accounts created through the login portal.</p>
            </div>

            <?php if ($msg === 'user_approved'): ?>
                <div class="alert-ok">✅ Account successfully approved! The user can now log in.</div>
            <?php endif; ?>

            <div class="table-responsive">
                <table>
                    <thead>
                        <tr>
                            <th>User Name</th>
                            <th>Branch</th>
                            <th>Username Setup</th>
                            <th>Date Requested</th>
                            <th style="text-align: right;">Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($pending_users)): ?>
                            <tr><td colspan="5" style="text-align: center; color: #64748b; padding: 20px;">No pending account approvals at the moment.</td></tr>
                        <?php else: ?>
                            <?php foreach ($pending_users as $pu): ?>
                                <tr>
                                    <td>
                                        <strong>
                                            <?php
                                            $disp_name = trim((string)($pu['firstname'] ?? '') . ' ' . (string)($pu['lastname'] ?? ''));
                                            echo e($disp_name !== '' ? $disp_name : (string)($pu['name'] ?? 'Unknown User'));
                                            ?>
                                        </strong>
                                    </td>
                                    <td><span class="status-badge status-pend"><?= e(strtoupper((string)($pu['branch'] ?? ''))); ?></span></td>
                                    <td><span class="pass-code"><?= e((string)$pu['username']); ?></span></td>
                                    <td><small style="color: #64748b;"><?= !empty($pu['created_at']) ? e(date('M d, Y h:i A', strtotime((string)$pu['created_at']))) : 'N/A'; ?></small></td>
                                    <td style="text-align: right;">
                                        <form action="ITtriplex.php" method="POST" style="display:inline-block;" onsubmit="return confirm('Allow this user to log in to the system?');">
                                            <input type="hidden" name="action" value="approve_user">
                                            <input type="hidden" name="user_id" value="<?= (int)$pu['id']; ?>">
                                            <button type="submit" class="edit-btn" style="background: #dcfce7; color: #166534; border-color: #bbf7d0;">Approve</button>
                                        </form>
                                        <form action="ITtriplex.php" method="POST" style="display:inline-block; margin-left: 4px;" onsubmit="return confirm('Reject and permanently delete this account request?');">
                                            <input type="hidden" name="action" value="delete_user">
                                            <input type="hidden" name="user_id" value="<?= (int)$pu['id']; ?>">
                                            <input type="hidden" name="branch_target" value="pending">
                                            <button type="submit" class="del-btn">Reject</button>
                                        </form>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>

        <!-- IMPORT COMPANY / CUSTOMER & INVENTORY -->
        <div class="container section-box <?= ($active_tab === 'catalogImport') ? 'active' : ''; ?>" id="boxCatalogImport">
            <div class="form-header">
                <div class="badge" style="background-color: #dcfce7; color: #166534;">MASTER DATA IMPORT</div>
                <h1>Import &amp; Add Companies, Customers &amp; Inventory</h1>
                <p>Bulk-import Excel/CSV master files (<code>tblCustomer.xls</code> / <code>tblInventoryItem.xls</code> format) or add single records.</p>
            </div>

            <?php if ($msg === 'import_success'): ?>
                <div class="alert-ok">✅ <?= e((string)($_SESSION['import_summary'] ?? 'Import completed successfully.')); ?></div>
            <?php elseif ($msg === 'company_added' || $msg === 'item_added'): ?>
                <div class="alert-ok">✅ Record successfully added to the master database.</div>
            <?php elseif (strpos($msg, 'error_') === 0): ?>
                <div class="alert-err">❌ Error (<?= e($msg); ?>): Please verify your file format (<code>.csv</code> or <code>.xls</code>/<code>.xlsx</code> with PhpSpreadsheet) and column headers.</div>
            <?php endif; ?>

            <div class="form-grid">
                <div class="import-card">
                    <h3 style="margin-bottom: 10px; font-size: 16px;">Import Companies &amp; Customers</h3>
                    <p style="margin-bottom: 12px; font-size: 12px;">Expected columns: <code>CustomerID, CustomerName</code></p>
                    <form action="ITtriplex.php" method="POST" enctype="multipart/form-data">
                        <input type="hidden" name="catalog_action" value="import_company_customer">
                        <input type="file" name="company_customer_file" accept=".xls,.xlsx,.csv" required>
                        <button type="submit" class="submit-btn" style="background-color: #059669;">Upload &amp; Import Customers</button>
                    </form>
                    <hr style="margin: 16px 0; border: 0; border-top: 1px solid #cbd5e1;">
                    <h3 style="margin-bottom: 10px; font-size: 16px;">Single Add Company / Customer</h3>
                    <form action="ITtriplex.php" method="POST">
                        <input type="hidden" name="catalog_action" value="add_company_customer">
                        <div class="form-group"><label>Customer ID (Optional)</label><input type="number" name="external_customer_id" placeholder="e.g. 52446"></div>
                        <div class="form-group"><label>Company / Customer Name</label><input type="text" name="company_name" required placeholder="e.g. Triplex Corporation"></div>
                        <button type="submit" class="submit-btn">Add Company / Customer</button>
                    </form>
                </div>

                <div class="import-card">
                    <h3 style="margin-bottom: 10px; font-size: 16px;">Import Inventory Items</h3>
                    <p style="margin-bottom: 12px; font-size: 12px;">Expected columns: <code>InventoryItemID, InventoryItemDescription, InventoryCategoryID</code></p>
                    <form action="ITtriplex.php" method="POST" enctype="multipart/form-data">
                        <input type="hidden" name="catalog_action" value="import_inventory_file">
                        <input type="file" name="inventory_import_file" accept=".xls,.xlsx,.csv" required>
                        <div class="form-group"><label>Default Initial Quantity</label><input type="number" name="default_qty" value="0" min="0"></div>
                        <button type="submit" class="submit-btn" style="background-color: #059669;">Upload &amp; Import Inventory</button>
                    </form>
                    <hr style="margin: 16px 0; border: 0; border-top: 1px solid #cbd5e1;">
                    <h3 style="margin-bottom: 10px; font-size: 16px;">Single Add Inventory Item</h3>
                    <form action="ITtriplex.php" method="POST">
                        <input type="hidden" name="catalog_action" value="add_inventory_item">
                        <div class="form-group"><label>Item Description</label><input type="text" name="item_description" required placeholder="e.g. BOOKPAPER IMPORTED 50# 28 X 34"></div>
                        <div class="form-grid">
                            <div class="form-group"><label>Category ID</label><input type="number" name="category_id" value="2"></div>
                            <div class="form-group"><label>Initial Quantity</label><input type="number" name="quantity" value="0" min="0"></div>
                        </div>
                        <button type="submit" class="submit-btn">Add Inventory Item</button>
                    </form>
                </div>
            </div>
        </div>

        <!-- BICUTAN CREATE FORM -->
        <div class="container section-box <?= ($active_tab === 'bicutan') ? 'active' : ''; ?>" id="boxBicutan">
            <div class="form-header">
                <div class="badge">BICUTAN BRANCH</div>
                <h1>Create Bicutan Account</h1>
                <p>Fill in the required details to provision a new user account for Bicutan.</p>
            </div>
            <form action="process_create.php" method="POST">
                <input type="hidden" name="branch" value="Makati Bicutan Hub">
                <div class="form-grid">
                    <div class="form-group"><label>First Name</label><input type="text" name="firstname" required></div>
                    <div class="form-group"><label>Last Name</label><input type="text" name="lastname" required></div>
                </div>
                <div class="form-group"><label>Company Email Address</label><input type="email" name="email"></div>
                <div class="form-grid">
                    <div class="form-group"><label>Username</label><input type="text" name="username" required></div>
                    <div class="form-group"><label>Temporary Password</label><input type="password" name="password" required></div>
                </div>
                <div class="form-group">
                    <label>Role</label>
                    <select name="role" required>
                        <option value="">Select Role</option>
                        <option value="Admin">Admin (All Branches)</option>
                        <option value="IT Support">IT Support (All Branches)</option>
                        <option value="Operations">Operations</option>
                        <option value="Logistics">Logistics</option>
                        <option value="User">User</option>
                    </select>
                </div>
                <button type="submit" class="submit-btn">Create Bicutan Account</button>
            </form>
        </div>

        <!-- MAKATI CREATE FORM -->
        <div class="container section-box <?= ($active_tab === 'makati') ? 'active' : ''; ?>" id="boxMakati">
            <div class="form-header">
                <div class="badge" style="background-color: #fef3c7; color: #d97706;">MAKATI BRANCH</div>
                <h1>Create Makati Account</h1>
                <p>Fill in the required details to provision a new user account for Makati.</p>
            </div>
            <form action="process_create.php" method="POST">
                <input type="hidden" name="branch" value="makati">
                <div class="form-grid">
                    <div class="form-group"><label>First Name</label><input type="text" name="firstname" required></div>
                    <div class="form-group"><label>Last Name</label><input type="text" name="lastname" required></div>
                </div>
                <div class="form-group"><label>Company Email Address</label><input type="email" name="email"></div>
                <div class="form-grid">
                    <div class="form-group"><label>Username</label><input type="text" name="username" required></div>
                    <div class="form-group"><label>Temporary Password</label><input type="password" name="password" required></div>
                </div>
                <div class="form-group">
                    <label>Role</label>
                    <select name="role" required>
                        <option value="">Select Role</option>
                        <option value="Admin">Admin (All Branches)</option>
                        <option value="IT Support">IT Support (All Branches)</option>
                        <option value="Operations">Operations</option>
                        <option value="Logistics">Logistics</option>
                        <option value="User">User</option>
                    </select>
                </div>
                <button type="submit" class="submit-btn" style="background-color: #d97706;">Create Makati Account</button>
            </form>
        </div>

        <!-- BICUTAN DIRECTORY -->
        <div class="container section-box <?= ($active_tab === 'viewBicutan') ? 'active' : ''; ?>" id="boxViewBicutan">
            <div class="form-header">
                <div class="badge">BICUTAN DIRECTORY</div>
                <h1>Bicutan Accounts</h1>
                <p>List of active authorized user accounts assigned to Bicutan.</p>
            </div>
            <div class="table-responsive">
                <table>
                    <thead>
                        <tr>
                            <th>Name</th>
                            <th>Role</th>
                            <th>Username</th>
                            <th style="text-align: right;">Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($bicutan_users)): ?>
                            <tr><td colspan="4" style="text-align: center; color: #64748b; padding: 20px;">No Bicutan accounts found.</td></tr>
                        <?php else: ?>
                            <?php foreach ($bicutan_users as $bu): ?>
                                <tr>
                                    <td>
                                        <strong>
                                            <?php
                                            $disp_name = trim((string)($bu['firstname'] ?? '') . ' ' . (string)($bu['lastname'] ?? ''));
                                            echo e($disp_name !== '' ? $disp_name : (string)($bu['name'] ?? 'Unknown User'));
                                            ?>
                                        </strong>
                                        <br><small style="color: #64748b;"><?= e((string)($bu['email'] ?? 'N/A')); ?></small>
                                    </td>
                                    <td><?= e((string)($bu['role'] ?? 'User')); ?></td>
                                    <td><span class="pass-code"><?= e((string)$bu['username']); ?></span></td>
                                    <td style="text-align: right;">
                                        <button type="button" class="edit-btn" onclick='openEditModal(<?= json_encode($bu, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT); ?>)'>Edit</button>
                                        <form action="ITtriplex.php" method="POST" style="display:inline-block; margin-left: 4px;" onsubmit="return confirm('Delete this account?');">
                                            <input type="hidden" name="action" value="delete_user">
                                            <input type="hidden" name="user_id" value="<?= (int)$bu['id']; ?>">
                                            <input type="hidden" name="branch_target" value="bicutan">
                                            <button type="submit" class="del-btn">Delete</button>
                                        </form>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>

        <!-- MAKATI DIRECTORY -->
        <div class="container section-box <?= ($active_tab === 'viewMakati') ? 'active' : ''; ?>" id="boxViewMakati">
            <div class="form-header">
                <div class="badge" style="background-color: #fef3c7; color: #d97706;">MAKATI DIRECTORY</div>
                <h1>Makati Accounts</h1>
                <p>List of active authorized user accounts assigned to Makati.</p>
            </div>
            <div class="table-responsive">
                <table>
                    <thead>
                        <tr>
                            <th>Name</th>
                            <th>Role</th>
                            <th>Username</th>
                            <th style="text-align: right;">Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($makati_users)): ?>
                            <tr><td colspan="4" style="text-align: center; color: #64748b; padding: 20px;">No Makati accounts found.</td></tr>
                        <?php else: ?>
                            <?php foreach ($makati_users as $mu): ?>
                                <tr>
                                    <td>
                                        <strong>
                                            <?php
                                            $disp_name = trim((string)($mu['firstname'] ?? '') . ' ' . (string)($mu['lastname'] ?? ''));
                                            echo e($disp_name !== '' ? $disp_name : (string)($mu['name'] ?? 'Unknown User'));
                                            ?>
                                        </strong>
                                        <br><small style="color: #64748b;"><?= e((string)($mu['email'] ?? 'N/A')); ?></small>
                                    </td>
                                    <td><?= e((string)($mu['role'] ?? 'User')); ?></td>
                                    <td><span class="pass-code"><?= e((string)$mu['username']); ?></span></td>
                                    <td style="text-align: right;">
                                        <button type="button" class="edit-btn" onclick='openEditModal(<?= json_encode($mu, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT); ?>)'>Edit</button>
                                        <form action="ITtriplex.php" method="POST" style="display:inline-block; margin-left: 4px;" onsubmit="return confirm('Delete this account?');">
                                            <input type="hidden" name="action" value="delete_user">
                                            <input type="hidden" name="user_id" value="<?= (int)$mu['id']; ?>">
                                            <input type="hidden" name="branch_target" value="makati">
                                            <button type="submit" class="del-btn">Delete</button>
                                        </form>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>

        <!-- EDIT USER MODAL -->
        <div id="editUserModal" style="display: none; position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(0,0,0,0.5); z-index: 1000; align-items: center; justify-content: center;">
            <div style="background: #ffffff; padding: 30px; border-radius: 16px; max-width: 500px; width: 100%;">
                <div class="form-header" style="margin-bottom: 16px;">
                    <div class="badge" style="background-color: #e2e8f0; color: #334155;">EDIT ACCOUNT</div>
                    <h1>Modify User Details</h1>
                    <p>Update user information, role, or password below.</p>
                </div>
                <form action="ITtriplex.php" method="POST">
                    <input type="hidden" name="action" value="update_user">
                    <input type="hidden" id="edit_user_id" name="user_id">
                    <div class="form-grid">
                        <div class="form-group"><label>First Name</label><input type="text" id="edit_firstname" name="firstname" required></div>
                        <div class="form-group"><label>Last Name</label><input type="text" id="edit_lastname" name="lastname" required></div>
                    </div>
                    <div class="form-group"><label>Email Address</label><input type="email" id="edit_email" name="email"></div>
                    <div class="form-grid">
                        <div class="form-group"><label>Username</label><input type="text" id="edit_username" name="username" required></div>
                        <div class="form-group"><label>New Password (Optional)</label><input type="password" name="password" placeholder="Leave blank if unchanged"></div>
                    </div>
                    <div class="form-grid">
                        <div class="form-group">
                            <label>Role</label>
                            <select id="edit_role" name="role" required>
                                <option value="User">User</option>
                                <option value="Admin">Admin</option>
                                <option value="IT Support">IT Support</option>
                                <option value="Operations">Operations</option>
                                <option value="Logistics">Logistics</option>
                            </select>
                        </div>
                        <div class="form-group">
                            <label>Branch (for branch-scoped roles)</label>
                            <select id="edit_branch" name="branch" required>
                                <option value="Makati Bicutan Hub">Bicutan</option>
                                <option value="makati">Makati</option>
                            </select>
                        </div>
                    </div>
                    <div style="display: flex; gap: 10px; margin-top: 10px;">
                        <button type="submit" class="submit-btn" style="margin-top: 0;">Save Changes</button>
                        <button type="button" class="edit-btn" onclick="closeEditModal()" style="width: 100%; padding: 12px;">Cancel</button>
                    </div>
                </form>
            </div>
        </div>

        <!-- MANIFEST TAB -->
        <div class="container section-box <?= ($active_tab === 'manifest') ? 'active' : ''; ?>" id="boxManifest">
            <?php if ($msg === 'manifest_updated'): ?>
                <div class="alert-ok">✅ Successfully updated the Manifesting Code!</div>
            <?php endif; ?>
            <div class="form-header">
                <div class="badge" style="background-color: #f3e8ff; color: #7e22ce;">ADMIN TOOL</div>
                <h1>Manage Manifest IDs</h1>
                <p>Select and modify Manifesting Codes for received items.</p>
            </div>
            <form action="ITtriplex.php" method="POST" style="background: #f8fafc; padding: 20px; border-radius: 8px; border: 1px solid #e2e8f0; margin-bottom: 24px;">
                <input type="hidden" name="action" value="secure_manifest_update">
                <div class="form-grid">
                    <div class="form-group">
                        <label>Target Request ID</label>
                        <input type="number" id="edit_req_id" name="req_id" required readonly style="background: #e2e8f0;">
                    </div>
                    <div class="form-group">
                        <label>New Manifest ID</label>
                        <input type="text" id="edit_manifest_code" name="manifesting_code" required>
                    </div>
                </div>
                <button type="submit" class="submit-btn" style="background-color: #7e22ce;">Force Update Manifest Record</button>
            </form>
            <div class="table-responsive">
                <table>
                    <thead>
                        <tr>
                            <th>Req ID</th>
                            <th>Current Manifest Code</th>
                            <th>Item Name</th>
                            <th>Company</th>
                            <th style="text-align: right;">Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($manifested_items)): ?>
                            <tr><td colspan="5" style="text-align: center; color: #64748b; padding: 20px;">No manifested items found.</td></tr>
                        <?php else: ?>
                            <?php foreach ($manifested_items as $man): ?>
                                <tr>
                                    <td><strong><?= (int)$man['id']; ?></strong></td>
                                    <td><span class="pass-code"><?= e((string)($man['manifesting_code'] ?? 'N/A')); ?></span></td>
                                    <td><?= e((string)$man['item_name']); ?></td>
                                    <td><?= e((string)($man['company_name'] ?? 'N/A')); ?></td>
                                    <td style="text-align: right;">
                                        <button type="button" class="edit-btn" onclick="loadManifestData(<?= (int)$man['id']; ?>, '<?= e((string)($man['manifesting_code'] ?? '')); ?>')">Edit</button>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>

        <!-- HISTORY DIRECTORY -->
        <div class="container section-box <?= ($active_tab === 'historyDir') ? 'active' : ''; ?>" id="boxHistoryDir">
            <div class="header-flex">
                <div class="form-header">
                    <div class="badge" style="background-color: #e0f2fe; color: #0369a1;">HUB HISTORY</div>
                    <h1>Company Directory</h1>
                    <p>Select a company to view request history.</p>
                </div>
                <button type="button" class="edit-btn" onclick="showHistory('all', 'All Companies')">View All Data</button>
            </div>
            <div class="table-responsive">
                <table>
                    <thead>
                        <tr>
                            <th>Company Name</th>
                            <th style="text-align: center;">Total Requests</th>
                            <th style="text-align: center;">Total Qty</th>
                            <th>Latest Update</th>
                            <th style="text-align: right;">Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($history_directory)): ?>
                            <tr><td colspan="5" style="text-align: center; color: #64748b; padding: 20px;">No companies found.</td></tr>
                        <?php else: ?>
                            <?php foreach ($history_directory as $hc): ?>
                                <tr>
                                    <td><strong><?= e((string)$hc['company_name']); ?></strong></td>
                                    <td style="text-align: center;"><?= (int)$hc['total_requests']; ?></td>
                                    <td style="text-align: center;"><?= number_format((float)$hc['total_quantity']); ?></td>
                                    <td><small style="color: #64748b;"><?= !empty($hc['latest_request']) ? e(date('M d, Y h:i A', strtotime((string)$hc['latest_request']))) : 'N/A'; ?></small></td>
                                    <td style="text-align: right;">
                                        <button type="button" class="edit-btn" onclick="showHistory(<?= (int)$hc['id']; ?>, '<?= e((string)$hc['company_name']); ?>')">View History</button>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>

        <!-- HISTORY DETAIL -->
        <div class="container section-box" id="boxHistoryDetail">
            <div class="header-flex">
                <div class="form-header">
                    <div class="badge" style="background-color: #e0f2fe; color: #0369a1;">HUB HISTORY</div>
                    <h1 id="historyDisplayTitle">Request History</h1>
                    <p>Complete track record of requests.</p>
                </div>
                <button type="button" class="edit-btn" onclick="switchView('historyDir')">← Back to Directory</button>
            </div>
            <div class="table-responsive">
                <table>
                    <thead>
                        <tr>
                            <th>Req ID</th>
                            <th>Batch Ref</th>
                            <th>Item Details</th>
                            <th>Qty</th>
                            <th>Status</th>
                            <th>Date</th>
                        </tr>
                    </thead>
                    <tbody id="historyTableBody">
                        <?php if (empty($history_data)): ?>
                            <tr id="noDataRow"><td colspan="6" style="text-align: center; color: #64748b; padding: 20px;">No history found.</td></tr>
                        <?php else: ?>
                            <?php foreach ($history_data as $h): ?>
                                <tr class="history-row" data-comp-id="<?= (int)($h['comp_id'] ?? 0); ?>">
                                    <td><strong>#<?= (int)$h['id']; ?></strong></td>
                                    <td><span class="pass-code"><?= e((string)($h['batch_reference'] ?? 'N/A')); ?></span></td>
                                    <td><?= e((string)$h['item_name']); ?></td>
                                    <td><strong><?= number_format((float)$h['quantity']); ?></strong></td>
                                    <td><span class="status-badge status-pend"><?= e((string)($h['status'] ?? 'Pending')); ?></span></td>
                                    <td><small style="color: #64748b;"><?= !empty($h['created_at']) ? e(date('M d, Y', strtotime((string)$h['created_at']))) : 'N/A'; ?></small></td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>

        <!-- SECURITY & ACTIVITY LOGS (STRICTLY IT SUPPORT & ADMIN ONLY) -->
        <?php if ($canViewSecLogs): ?>
            <div class="container section-box <?= ($active_tab === 'securityLogs') ? 'active' : ''; ?>" id="boxSecurityLogs">
                <div class="form-header">
                    <div class="badge" style="background-color: #fee2e2; color: #991b1b;">IT &amp; ADMIN ONLY</div>
                    <h1>Security &amp; Account Activity Logs</h1>
                    <p>Complete audit trail of logins, queries, imports, stock/request actions, and account changes across accounts.</p>
                </div>

                <form action="ITtriplex.php" method="GET" style="display: grid; grid-template-columns: 1fr 2fr auto; gap: 10px; margin-bottom: 16px;">
                    <input type="hidden" name="tab" value="securityLogs">
                    <select name="log_type" style="margin-bottom: 0;">
                        <option value="">All Event Types</option>
                        <option value="LOGIN_SUCCESS" <?= $logFilterType === 'LOGIN_SUCCESS' ? 'selected' : ''; ?>>LOGIN_SUCCESS</option>
                        <option value="LOGIN_FAILED" <?= $logFilterType === 'LOGIN_FAILED' ? 'selected' : ''; ?>>LOGIN_FAILED</option>
                        <option value="LOGOUT" <?= $logFilterType === 'LOGOUT' ? 'selected' : ''; ?>>LOGOUT</option>
                        <option value="QUERY_SEARCH" <?= $logFilterType === 'QUERY_SEARCH' ? 'selected' : ''; ?>>QUERY_SEARCH</option>
                        <option value="IMPORT_COMPANY_CUSTOMER" <?= $logFilterType === 'IMPORT_COMPANY_CUSTOMER' ? 'selected' : ''; ?>>IMPORT_COMPANY_CUSTOMER</option>
                        <option value="ADD_COMPANY_CUSTOMER" <?= $logFilterType === 'ADD_COMPANY_CUSTOMER' ? 'selected' : ''; ?>>ADD_COMPANY_CUSTOMER</option>
                        <option value="IMPORT_INVENTORY" <?= $logFilterType === 'IMPORT_INVENTORY' ? 'selected' : ''; ?>>IMPORT_INVENTORY</option>
                        <option value="ADD_INVENTORY_ITEM" <?= $logFilterType === 'ADD_INVENTORY_ITEM' ? 'selected' : ''; ?>>ADD_INVENTORY_ITEM</option>
                        <option value="CREATE_REQUEST" <?= $logFilterType === 'CREATE_REQUEST' ? 'selected' : ''; ?>>CREATE_REQUEST</option>
                        <option value="USER_APPROVED" <?= $logFilterType === 'USER_APPROVED' ? 'selected' : ''; ?>>USER_APPROVED</option>
                        <option value="USER_UPDATED" <?= $logFilterType === 'USER_UPDATED' ? 'selected' : ''; ?>>USER_UPDATED</option>
                        <option value="USER_DELETED" <?= $logFilterType === 'USER_DELETED' ? 'selected' : ''; ?>>USER_DELETED</option>
                        <option value="MANIFEST_UPDATED" <?= $logFilterType === 'MANIFEST_UPDATED' ? 'selected' : ''; ?>>MANIFEST_UPDATED</option>
                    </select>
                    <input type="text" name="log_q" value="<?= e($logSearch); ?>" placeholder="Search account, role, branch, IP, or action..." style="margin-bottom: 0;">
                    <button type="submit" class="edit-btn" style="padding: 10px 18px;">Filter Logs</button>
                </form>

                <div class="table-responsive">
                    <table>
                        <thead>
                            <tr>
                                <th>Timestamp</th>
                                <th>Account</th>
                                <th>Role</th>
                                <th>Branch</th>
                                <th>Event Type</th>
                                <th>Action Description</th>
                                <th>IP Address</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($securityLogs)): ?>
                                <tr><td colspan="7" style="text-align: center; color: #64748b; padding: 20px;">No security or activity log entries recorded yet.</td></tr>
                            <?php else: ?>
                                <?php foreach ($securityLogs as $lg): ?>
                                    <tr>
                                        <td><small style="color: #64748b;"><?= !empty($lg['created_at']) ? e(date('M d, Y h:i:s A', strtotime((string)$lg['created_at']))) : 'N/A'; ?></small></td>
                                        <td><strong><?= e((string)($lg['username'] ?? 'guest')); ?></strong></td>
                                        <td><?= e((string)($lg['user_role'] ?? '-')); ?></td>
                                        <td><?= e((string)($lg['branch_name'] ?? '-')); ?></td>
                                        <td><span class="pass-code"><?= e((string)($lg['event_type'] ?? '')); ?></span></td>
                                        <td><?= e((string)($lg['description'] ?? '')); ?></td>
                                        <td><code><?= e((string)($lg['ip_address'] ?? '-')); ?></code></td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        <?php endif; ?>

    </div>

    <script>
        function toggleDropdown(containerId, arrowId) {
            const dropdown = document.getElementById(containerId);
            const arrow = document.getElementById(arrowId);
            const isHidden = dropdown.style.display === "none" || dropdown.style.display === "";
            dropdown.style.display = isHidden ? "flex" : "none";
            arrow.textContent = isHidden ? "▲" : "▼";
        }

        function switchView(target) {
            document.querySelectorAll('.section-box').forEach(box => box.classList.remove('active'));
            document.querySelectorAll('.sidebar-menu a').forEach(link => link.classList.remove('active-link'));

            const map = {
                bicutan: ['boxBicutan', 'menuBicutan'],
                makati: ['boxMakati', 'menuMakati'],
                viewBicutan: ['boxViewBicutan', 'menuViewBicutan'],
                viewMakati: ['boxViewMakati', 'menuViewMakati'],
                catalogImport: ['boxCatalogImport', 'menuCatalogImport'],
                manifest: ['boxManifest', 'menuManifest'],
                historyDir: ['boxHistoryDir', 'menuHistoryDir'],
                historyDetail: ['boxHistoryDetail', 'menuHistoryDir'],
                pending: ['boxPending', 'menuPending'],
                securityLogs: ['boxSecurityLogs', 'menuSecurityLogs']
            };

            if (map[target] && document.getElementById(map[target][0])) {
                document.getElementById(map[target][0]).classList.add('active');
                if (document.getElementById(map[target][1])) {
                    document.getElementById(map[target][1]).classList.add('active-link');
                }
            }
        }

        function openEditModal(userData) {
            document.getElementById('edit_user_id').value = userData.id;

            let fName = userData.firstname || "";
            let lName = userData.lastname || "";
            if (fName === "" && lName === "" && userData.name) {
                let parts = String(userData.name).split(" ");
                fName = parts[0] || "";
                lName = parts.slice(1).join(" ");
            }

            document.getElementById('edit_firstname').value = fName;
            document.getElementById('edit_lastname').value = lName;
            document.getElementById('edit_email').value = userData.email || '';
            document.getElementById('edit_username').value = userData.username || '';
            document.getElementById('edit_role').value = userData.role || 'User';

            let branchVal = String(userData.branch || "").toLowerCase();
            document.getElementById('edit_branch').value = branchVal.includes("bicutan") ? "Makati Bicutan Hub" : "makati";

            document.getElementById('editUserModal').style.display = 'flex';
        }

        function closeEditModal() {
            document.getElementById('editUserModal').style.display = 'none';
        }

        function loadManifestData(reqId, currentCode) {
            document.getElementById('edit_req_id').value = reqId;
            document.getElementById('edit_manifest_code').value = currentCode;
            document.getElementById('edit_manifest_code').focus();
            window.scrollTo({ top: 0, behavior: 'smooth' });
        }

        function showHistory(compId, compName) {
            switchView('historyDetail');
            document.getElementById('historyDisplayTitle').innerText = "Request History - " + compName;

            let rows = document.querySelectorAll('.history-row');
            let visibleCount = 0;

            rows.forEach(row => {
                if (compId === 'all' || String(row.getAttribute('data-comp-id')) === String(compId)) {
                    row.style.display = '';
                    visibleCount++;
                } else {
                    row.style.display = 'none';
                }
            });

            let noDataRow = document.getElementById('noDataRow');
            if (!noDataRow && visibleCount === 0) {
                document.getElementById('historyTableBody')
                    .insertAdjacentHTML('beforeend', '<tr id="noDataRow"><td colspan="6" style="text-align: center; color: #64748b; padding: 20px;">No records found for this company.</td></tr>');
            } else if (noDataRow && visibleCount > 0) {
                noDataRow.remove();
            } else if (noDataRow && visibleCount === 0) {
                noDataRow.style.display = '';
            }
        }
    </script>

</body>
</html>