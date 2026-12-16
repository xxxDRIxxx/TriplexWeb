<?php
declare(strict_types=1);

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

function itNormalizeBranch(mixed $val): string
{
    if (is_array($val)) {
        $val = $val['name'] ?? $val['branch_name'] ?? '';
    }
    return trim((string)$val);
}

$sessionRole   = strtolower(trim((string)($_SESSION['role'] ?? $_SESSION['role_name'] ?? '')));
$isAllowedRole = in_array($sessionRole, ['admin', 'it support', 'it', 'it supp', 'administrator'], true);
$isAuthedUser  = !empty($_SESSION['logged_in']) || !empty($_SESSION['user_id']);

if (!$isAuthedUser || !$isAllowedRole) {
    header('Location: ../index.php?msg=unauthorized');
    exit;
}

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

ini_set('display_errors', '0');
error_reporting(E_ALL);
date_default_timezone_set('Asia/Manila');

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/portal_helpers.php';

try {
    $pdo = getDbConnection();
} catch (Throwable $e) {
    error_log('ITtriplex DB connection error: ' . $e->getMessage());
    die("<div style='font-family:sans-serif;padding:20px;background:#fee2e2;color:#991b1b;border:1px solid #fca5a5;border-radius:8px;'>
            <h3>Database Connection Error</h3>
            <p>Unable to connect to MS SQL Server. Please verify config/db.php and SQL Server service status.</p>
         </div>");
}

ensurePortalSchema($pdo);
ensureNotificationSchema($pdo);

// Ensure dbo.security_logs exists with all expected columns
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
] as [$sCol, $sDef]) {
    $pdo->exec("
        IF COL_LENGTH('dbo.security_logs', '{$sCol}') IS NULL
            ALTER TABLE dbo.security_logs ADD [{$sCol}] {$sDef};
    ");
}

// Ensure optional user columns exist in dbo.users using T-SQL COL_LENGTH checks
$userColChecks = [
    'firstname'   => 'NVARCHAR(100) NULL',
    'lastname'    => 'NVARCHAR(100) NULL',
    'name'        => 'NVARCHAR(200) NULL',
    'email'       => 'NVARCHAR(200) NULL',
    'role'        => 'NVARCHAR(60) NULL',
    'role_name'   => 'NVARCHAR(60) NULL',
    'branch'      => 'NVARCHAR(100) NULL',
    'branch_id'   => 'INT NULL',
    'is_approved' => 'BIT NOT NULL DEFAULT 1',
    'is_active'   => 'BIT NOT NULL DEFAULT 1',
];
foreach ($userColChecks as $col => $def) {
    $pdo->exec("
        IF OBJECT_ID('dbo.users', 'U') IS NOT NULL AND COL_LENGTH('dbo.users', '{$col}') IS NULL
            ALTER TABLE dbo.users ADD [{$col}] {$def};
    ");
}

// Ensure latest catalog columns exist on dbo.companies and dbo.items
foreach ([
    ['dbo.companies', 'external_customer_id', 'INT NULL'],
    ['dbo.companies', 'shipping_address', 'NVARCHAR(500) NULL'],
    ['dbo.companies', 'branch_id', 'INT NULL'],
    ['dbo.companies', 'created_by', 'NVARCHAR(120) NULL'],
    ['dbo.items', 'external_item_id', 'INT NULL'],
    ['dbo.items', 'sku', 'NVARCHAR(100) NULL'],
    ['dbo.items', 'category_id', 'INT NULL'],
    ['dbo.items', 'branch_id', 'INT NULL'],
    ['dbo.items', 'quantity', 'INT NOT NULL DEFAULT 0'],
    ['dbo.items', 'reserved_qty', 'INT NOT NULL DEFAULT 0'],
    ['dbo.items', 'safety_stock', 'INT NOT NULL DEFAULT 15'],
    ['dbo.items', 'updated_at', 'DATETIME2 NOT NULL DEFAULT SYSDATETIME()'],
] as [$cTbl, $cCol, $cDef]) {
    $pdo->exec("
        IF OBJECT_ID('{$cTbl}', 'U') IS NOT NULL AND COL_LENGTH('{$cTbl}', '{$cCol}') IS NULL
            ALTER TABLE {$cTbl} ADD [{$cCol}] {$cDef};
    ");
}

function itWriteSecurityLog(PDO $pdo, string $eventType, string $description, string $branchOverride = ''): void
{
    try {
        $uid   = isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null;
        $uname = (string)($_SESSION['username'] ?? $_SESSION['name'] ?? 'it_admin');
        $urole = (string)($_SESSION['role'] ?? $_SESSION['role_name'] ?? 'IT Support');
        $ubr   = $branchOverride !== '' ? $branchOverride : itNormalizeBranch($_SESSION['branch'] ?? 'IT');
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
    } catch (Throwable $ex) {
        error_log('ITtriplex security log error: ' . $ex->getMessage());
        $_SESSION['security_log_warning'] = $ex->getMessage();
    }
}

function itImportLatestCatalog(PDO $pdo, string $rawAction, int $targetBranchId, string $targetBranchName, int $defaultQty = 0): ?string
{
    $act = strtolower(trim($rawAction));
    $actor = (string)($_SESSION['full_name'] ?? $_SESSION['name'] ?? $_SESSION['username'] ?? 'IT Support');

    if (in_array($act, ['import_company_customer', 'import_companies_excel', 'import_companies'], true)) {
        $f = null;
        foreach (['company_customer_file', 'customer_excel', 'import_file', 'file'] as $k) {
            if (!empty($_FILES[$k]['tmp_name'])) {
                $f = $_FILES[$k];
                break;
            }
        }
        if ($f === null || (int)($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            $_SESSION['import_error_detail'] = 'No valid company/customer spreadsheet file uploaded.';
            return 'error_upload';
        }

        try {
            $rows = parseImportRows((string)$f['tmp_name'], (string)$f['name']);
        } catch (Throwable $e) {
            $_SESSION['import_error_detail'] = $e->getMessage();
            return 'error_parser';
        }
        if (empty($rows)) {
            $_SESSION['import_error_detail'] = 'Uploaded company/customer file is empty.';
            return 'error_empty_file';
        }

        $nameHeaders = ['CustomerName', 'customer_name', 'customer name', 'CompanyName', 'company_name', 'company name', 'Company', 'Customer', 'Name'];
        $idHeaders   = ['CustomerID', 'customer_id', 'customer id', 'CompanyID', 'company_id', 'ID'];
        $addrHeaders = ['ShippingAddress', 'shipping_address', 'shipping address', 'Address', 'address'];

        if (!hasMatchingHeader($rows[0], $nameHeaders)) {
            $_SESSION['import_error_detail'] = 'Missing CustomerName / CompanyName column. Found: ' . implode(', ', array_keys($rows[0]));
            return 'error_wrong_columns';
        }

        $existing = [];
        foreach ($pdo->query('SELECT LOWER(LTRIM(RTRIM(company_name))) FROM dbo.companies')->fetchAll(PDO::FETCH_COLUMN) as $en) {
            $existing[(string)$en] = true;
        }

        $ins = $pdo->prepare(
            'INSERT INTO dbo.companies (external_customer_id, company_name, shipping_address, branch_id, created_by, created_at)
             VALUES (:ext_id, :cname, :saddr, :bid, :cby, SYSDATETIME())'
        );

        $added = 0;
        $skipped = 0;
        $pdo->beginTransaction();
        try {
            foreach ($rows as $r) {
                $cName = substr(trim(pickRowValue($r, $nameHeaders)), 0, 250);
                if ($cName === '' || $cName === '.' || preg_match('/^\d+$/', $cName)) {
                    $skipped++;
                    continue;
                }
                $key = strtolower($cName);
                if (isset($existing[$key])) {
                    $skipped++;
                    continue;
                }
                $extRaw  = trim(pickRowValue($r, $idHeaders));
                $addrRaw = trim(pickRowValue($r, $addrHeaders));
                $ins->execute([
                    ':ext_id' => ($extRaw !== '' && is_numeric($extRaw)) ? (int)$extRaw : null,
                    ':cname'  => $cName,
                    ':saddr'  => $addrRaw !== '' ? substr($addrRaw, 0, 495) : null,
                    ':bid'    => $targetBranchId > 0 ? $targetBranchId : null,
                    ':cby'    => substr($actor, 0, 120),
                ]);
                $existing[$key] = true;
                $added++;
            }
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $_SESSION['import_error_detail'] = $e->getMessage();
            return 'error_import';
        }

        $_SESSION['import_summary'] = "Companies ({$targetBranchName}): {$added} added, {$skipped} skipped.";
        itWriteSecurityLog($pdo, 'IMPORT_COMPANY_CUSTOMER', "Imported {$added} companies (skipped {$skipped}) to {$targetBranchName}", $targetBranchName);
        return 'import_success';
    }

    if (in_array($act, ['import_inventory_file', 'import_items_excel', 'import_inventory'], true)) {
        $f = null;
        foreach (['inventory_import_file', 'item_excel', 'import_file', 'file'] as $k) {
            if (!empty($_FILES[$k]['tmp_name'])) {
                $f = $_FILES[$k];
                break;
            }
        }
        if ($f === null || (int)($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            $_SESSION['import_error_detail'] = 'No valid inventory spreadsheet file uploaded.';
            return 'error_upload';
        }

        try {
            $rows = parseImportRows((string)$f['tmp_name'], (string)$f['name']);
        } catch (Throwable $e) {
            $_SESSION['import_error_detail'] = $e->getMessage();
            return 'error_parser';
        }
        if (empty($rows)) {
            $_SESSION['import_error_detail'] = 'Uploaded inventory file is empty.';
            return 'error_empty_file';
        }

        $descHeaders = ['InventoryItemDescription', 'inventory_item_description', 'ItemDescription', 'item_description', 'ItemName', 'item_name', 'Description', 'Name'];
        $idHeaders   = ['InventoryItemID', 'inventory_item_id', 'ItemID', 'item_id', 'SKU', 'sku', 'ID'];
        $catHeaders  = ['InventoryCategoryID', 'inventory_category_id', 'CategoryID', 'category_id'];
        $qtyHeaders  = ['Quantity', 'quantity', 'Qty', 'qty', 'Stock', 'stock'];

        if (!hasMatchingHeader($rows[0], $descHeaders)) {
            $_SESSION['import_error_detail'] = 'Missing InventoryItemDescription column. Found: ' . implode(', ', array_keys($rows[0]));
            return 'error_wrong_columns';
        }

        $existingItems = [];
        $existingSkus  = [];
        foreach ($pdo->query("SELECT LOWER(LTRIM(RTRIM(item_name))) AS nm, LOWER(COALESCE(sku, '')) AS sk, branch_id FROM dbo.items")->fetchAll(PDO::FETCH_ASSOC) as $dbR) {
            $bKey = ($dbR['branch_id'] !== null ? (int)$dbR['branch_id'] : 0) . '|' . (string)$dbR['nm'];
            $existingItems[$bKey] = true;
            if ((string)$dbR['sk'] !== '') {
                $existingSkus[(string)$dbR['sk']] = true;
            }
        }

        $prefix = strtoupper(substr(preg_replace('/[^A-Za-z]/', '', $targetBranchName) ?: 'BR', 0, 3));
        $ins = $pdo->prepare(
            'INSERT INTO dbo.items (external_item_id, sku, item_name, category_id, branch_id, quantity, reserved_qty, safety_stock, updated_at)
             VALUES (:ext_id, :sku, :iname, :cat_id, :bid, :qty, 0, 15, SYSDATETIME())'
        );

        $added = 0;
        $skipped = 0;
        $insertedIds = [];
        $pdo->beginTransaction();
        try {
            foreach ($rows as $r) {
                $desc = substr(trim(pickRowValue($r, $descHeaders)), 0, 250);
                if ($desc === '' || preg_match('/^\d+$/', $desc)) {
                    $skipped++;
                    continue;
                }
                $key = ($targetBranchId > 0 ? $targetBranchId : 0) . '|' . strtolower($desc);
                if (isset($existingItems[$key])) {
                    $skipped++;
                    continue;
                }

                $extRaw = trim(pickRowValue($r, $idHeaders));
                $catRaw = trim(pickRowValue($r, $catHeaders));
                $qtyRaw = trim(pickRowValue($r, $qtyHeaders));

                $extId  = ($extRaw !== '' && is_numeric($extRaw)) ? (int)$extRaw : null;
                $catId  = ($catRaw !== '' && is_numeric($catRaw)) ? (int)$catRaw : 2;
                $rowQty = ($qtyRaw !== '' && is_numeric($qtyRaw)) ? max(0, (int)$qtyRaw) : max(0, $defaultQty);
                $sku    = $extId !== null
                    ? ($prefix . '-' . $extId)
                    : ($prefix . '-' . strtoupper(substr(bin2hex(random_bytes(3)), 0, 6)));

                if (isset($existingSkus[strtolower($sku)])) {
                    $sku = $sku . '-' . strtoupper(substr(bin2hex(random_bytes(2)), 0, 4));
                }

                $ins->execute([
                    ':ext_id' => $extId,
                    ':sku'    => substr($sku, 0, 95),
                    ':iname'  => $desc,
                    ':cat_id' => $catId,
                    ':bid'    => $targetBranchId > 0 ? $targetBranchId : null,
                    ':qty'    => $rowQty,
                ]);

                $newId = (int)($pdo->lastInsertId() ?: 0);
                if ($newId > 0) {
                    $insertedIds[] = $newId;
                }
                $existingItems[$key] = true;
                $existingSkus[strtolower($sku)] = true;
                $added++;
            }
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $_SESSION['import_error_detail'] = $e->getMessage();
            return 'error_import';
        }

        if (function_exists('checkAndNotifyLowStock')) {
            foreach ($insertedIds as $iid) {
                checkAndNotifyLowStock($pdo, $iid);
            }
        }

        $_SESSION['import_summary'] = "Inventory ({$targetBranchName}): {$added} added, {$skipped} skipped.";
        itWriteSecurityLog($pdo, 'IMPORT_INVENTORY', "Imported {$added} items (skipped {$skipped}) to {$targetBranchName}", $targetBranchName);
        return 'import_success';
    }

    return null;
}

$tab          = isset($_GET['tab']) ? (string)$_GET['tab'] : 'pending';
$msg          = isset($_GET['msg']) ? (string)$_GET['msg'] : '';
$search_query = isset($_GET['q']) ? trim((string)$_GET['q']) : '';
$viewCompId   = isset($_GET['company_id']) ? (int)$_GET['company_id'] : 0;

$makatiBranchId  = getBranchIdByName($pdo, 'Makati');
$bicutanBranchId = getBranchIdByName($pdo, 'Bicutan');
$currentUserId   = isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals((string)$_SESSION['csrf_token'], (string)($_POST['csrf_token'] ?? ''))) {
        die('Invalid CSRF token.');
    }

    $action = trim((string)($_POST['action'] ?? ''));

    if ($action === 'mark_seen' || $action === 'dismiss_notification') {
        $notifId = (int)($_POST['notif_id'] ?? 0);
        if ($notifId > 0) {
            markNotificationSeen($pdo, $notifId);
        }
        header('Location: ?tab=' . urlencode($tab));
        exit;
    }

    if ($action === 'mark_all_seen') {
        markAllNotificationsSeen($pdo, $bicutanBranchId, $currentUserId);
        header('Location: ?tab=' . urlencode($tab));
        exit;
    }

    if ($action === 'approve_user') {
        $uid = (int)($_POST['user_id'] ?? 0);
        if ($uid > 0) {
            $stmt = $pdo->prepare('UPDATE dbo.users SET is_approved = 1, is_active = 1 WHERE id = :id');
            $stmt->execute([':id' => $uid]);
            itWriteSecurityLog($pdo, 'APPROVE_USER', "Approved pending user account #{$uid}");
        }
        header('Location: ?tab=pending&msg=user_approved');
        exit;
    }

    if ($action === 'reject_user' || $action === 'delete_user') {
        $uid = (int)($_POST['user_id'] ?? 0);
        $retTab = (string)($_POST['return_tab'] ?? 'pending');
        if ($uid > 0 && $uid !== (int)($_SESSION['user_id'] ?? 0)) {
            $stmt = $pdo->prepare('DELETE FROM dbo.users WHERE id = :id');
            $stmt->execute([':id' => $uid]);
            itWriteSecurityLog($pdo, 'DELETE_USER', "Removed user account #{$uid}");
        }
        header('Location: ?tab=' . urlencode($retTab) . '&msg=user_deleted');
        exit;
    }

    if ($action === 'create_user') {
        $firstname = trim((string)($_POST['firstname'] ?? ''));
        $lastname  = trim((string)($_POST['lastname'] ?? ''));
        $email     = trim((string)($_POST['email'] ?? ''));
        $username  = trim((string)($_POST['username'] ?? ''));
        $password  = (string)($_POST['password'] ?? '');
        $roleVal   = trim((string)($_POST['role'] ?? 'Operations'));
        $branchVal = itNormalizeBranch($_POST['branch'] ?? 'Makati');
        $fullName  = trim($firstname . ' ' . $lastname);
        $branchId  = getBranchIdByName($pdo, $branchVal);

        if ($firstname === '' || $lastname === '' || $username === '' || strlen($password) < 6) {
            header('Location: ?tab=pending&msg=invalid_user_input');
            exit;
        }

        $chk = $pdo->prepare('SELECT TOP (1) id FROM dbo.users WHERE LOWER(username) = LOWER(:u)');
        $chk->execute([':u' => $username]);
        if ($chk->fetchColumn() !== false) {
            header('Location: ?tab=pending&msg=username_exists');
            exit;
        }

        $hash = password_hash($password, PASSWORD_DEFAULT);
        $ins  = $pdo->prepare(
            'INSERT INTO dbo.users
             (firstname, lastname, name, email, username, password_hash, [role], role_name, branch, branch_id, is_approved, is_active)
             VALUES
             (:fn, :ln, :name, :email, :u, :ph, :role, :rname, :br, :bid, 1, 1)'
        );
        $ins->execute([
            ':fn'    => $firstname,
            ':ln'    => $lastname,
            ':name'  => $fullName,
            ':email' => $email,
            ':u'     => $username,
            ':ph'    => $hash,
            ':role'  => $roleVal,
            ':rname' => $roleVal,
            ':br'    => $branchVal,
            ':bid'   => $branchId,
        ]);

        itWriteSecurityLog($pdo, 'CREATE_USER', "Created user '{$username}' ({$roleVal} - {$branchVal})", $branchVal);
        header('Location: ?tab=viewAll&msg=user_created');
        exit;
    }

    if ($action === 'update_user') {
        $uid       = (int)($_POST['user_id'] ?? 0);
        $firstname = trim((string)($_POST['firstname'] ?? ''));
        $lastname  = trim((string)($_POST['lastname'] ?? ''));
        $email     = trim((string)($_POST['email'] ?? ''));
        $roleVal   = trim((string)($_POST['role'] ?? 'Operations'));
        $branchVal = itNormalizeBranch($_POST['branch'] ?? 'Makati');
        $newPass   = (string)($_POST['password'] ?? '');
        $retTab    = (string)($_POST['return_tab'] ?? 'viewAll');
        $fullName  = trim($firstname . ' ' . $lastname);
        $branchId  = getBranchIdByName($pdo, $branchVal);

        if ($uid > 0 && $fullName !== '') {
            if ($newPass !== '') {
                $stmt = $pdo->prepare(
                    'UPDATE dbo.users
                     SET firstname = :fn, lastname = :ln, name = :name, email = :email,
                         [role] = :role, role_name = :rname, branch = :br, branch_id = :bid,
                         password_hash = :ph
                     WHERE id = :id'
                );
                $stmt->execute([
                    ':fn'    => $firstname,
                    ':ln'    => $lastname,
                    ':name'  => $fullName,
                    ':email' => $email,
                    ':role'  => $roleVal,
                    ':rname' => $roleVal,
                    ':br'    => $branchVal,
                    ':bid'   => $branchId,
                    ':ph'    => password_hash($newPass, PASSWORD_DEFAULT),
                    ':id'    => $uid,
                ]);
            } else {
                $stmt = $pdo->prepare(
                    'UPDATE dbo.users
                     SET firstname = :fn, lastname = :ln, name = :name, email = :email,
                         [role] = :role, role_name = :rname, branch = :br, branch_id = :bid
                     WHERE id = :id'
                );
                $stmt->execute([
                    ':fn'    => $firstname,
                    ':ln'    => $lastname,
                    ':name'  => $fullName,
                    ':email' => $email,
                    ':role'  => $roleVal,
                    ':rname' => $roleVal,
                    ':br'    => $branchVal,
                    ':bid'   => $branchId,
                    ':id'    => $uid,
                ]);
            }
            itWriteSecurityLog($pdo, 'UPDATE_USER', "Updated user #{$uid} ({$fullName}, {$roleVal}, {$branchVal})", $branchVal);
        }
        header('Location: ?tab=' . urlencode($retTab) . '&msg=user_updated');
        exit;
    }

    if ($action === 'update_manifest') {
        $reqId = (int)($_POST['req_id'] ?? 0);
        $code  = trim((string)($_POST['manifesting_code'] ?? ''));
        if ($reqId > 0 && $code !== '') {
            $stmt = $pdo->prepare(
                "UPDATE dbo.stock_requests
                 SET manifesting_code = :code,
                     receiving_status = 'Manifested',
                     marking = ISNULL(marking, '') + ' | Manifest Updated (IT)',
                     updated_at = SYSDATETIME()
                 WHERE id = :id"
            );
            $stmt->execute([':code' => $code, ':id' => $reqId]);
            itWriteSecurityLog($pdo, 'OVERRIDE_MANIFEST', "Updated Manifest ID on request #{$reqId} to '{$code}'");
        }
        header('Location: ?tab=manifest&msg=manifest_updated');
        exit;
    }

    if (!empty($_POST['catalog_action'])) {
        $targetBranchName = itNormalizeBranch($_POST['target_branch_name'] ?? 'Bicutan');
        if ($targetBranchName === '') {
            $targetBranchName = 'Bicutan';
        }
        $targetBranchId = getBranchIdByName($pdo, $targetBranchName);
        $defQty         = (int)($_POST['default_import_qty'] ?? $_POST['default_qty'] ?? 0);
        $catalogResult  = itImportLatestCatalog($pdo, (string)$_POST['catalog_action'], $targetBranchId, $targetBranchName, $defQty);
        if ($catalogResult !== null) {
            header('Location: ?tab=catalog&msg=' . urlencode($catalogResult));
            exit;
        }
    }
}

$branchesList = $pdo->query('SELECT id, name FROM dbo.branches ORDER BY name ASC')->fetchAll(PDO::FETCH_ASSOC);

$pendingUsers = $pdo->query(
    'SELECT * FROM dbo.users WHERE COALESCE(is_approved, 0) = 0 ORDER BY id DESC'
)->fetchAll(PDO::FETCH_ASSOC);

$allUsers = $pdo->query('SELECT * FROM dbo.users ORDER BY id ASC')->fetchAll(PDO::FETCH_ASSOC);

$bicutanUsers = array_values(array_filter($allUsers, static function (array $u): bool {
    $b = strtolower(itNormalizeBranch($u['branch'] ?? ''));
    return strpos($b, 'bicutan') !== false;
}));

$makatiUsers = array_values(array_filter($allUsers, static function (array $u): bool {
    $b = strtolower(itNormalizeBranch($u['branch'] ?? ''));
    return strpos($b, 'makati') !== false && strpos($b, 'bicutan') === false;
}));

$manifestRows = [];
if ($tab === 'manifest') {
    $mSql = "SELECT TOP 150 r.id, r.batch_reference, r.quantity, r.status, r.receiving_status,
                    r.manifesting_code, r.marking, r.updated_at,
                    c.company_name, b.name AS branch_name,
                    COALESCE(i.item_name, r.paper_item_name, 'Special Cut') AS item_name
             FROM dbo.stock_requests r
             LEFT JOIN dbo.companies c ON r.company_id = c.id
             LEFT JOIN dbo.branches b ON r.branch_id = b.id
             LEFT JOIN dbo.items i ON r.item_id = i.id ";
    $mParams = [];
    if ($search_query !== '') {
        $mSql .= " WHERE r.batch_reference LIKE :q1 OR r.manifesting_code LIKE :q2 OR c.company_name LIKE :q3 OR i.item_name LIKE :q4 ";
        $like = '%' . $search_query . '%';
        $mParams = [':q1' => $like, ':q2' => $like, ':q3' => $like, ':q4' => $like];
    }
    $mSql .= " ORDER BY r.updated_at DESC";
    $mStmt = $pdo->prepare($mSql);
    $mStmt->execute($mParams);
    $manifestRows = $mStmt->fetchAll(PDO::FETCH_ASSOC);
}

$historyDirRows = [];
if ($tab === 'historyDir') {
    $historyDirRows = $pdo->query(
        "SELECT c.id, c.company_name, c.shipping_address,
                COUNT(r.id) AS total_requests,
                COALESCE(SUM(r.quantity), 0) AS total_qty,
                MAX(r.created_at) AS latest_date
         FROM dbo.companies c
         LEFT JOIN dbo.stock_requests r ON c.id = r.company_id
         GROUP BY c.id, c.company_name, c.shipping_address
         ORDER BY MAX(r.created_at) DESC, c.company_name ASC"
    )->fetchAll(PDO::FETCH_ASSOC);
}

$historyDetailRows = [];
$selectedCompanyName = 'All Companies';
if ($tab === 'historyDetail') {
    if ($viewCompId > 0) {
        $cnStmt = $pdo->prepare('SELECT company_name FROM dbo.companies WHERE id = :id');
        $cnStmt->execute([':id' => $viewCompId]);
        $selectedCompanyName = (string)($cnStmt->fetchColumn() ?: 'Selected Company');

        $hdStmt = $pdo->prepare(
            "SELECT r.*, c.company_name, b.name AS branch_name,
                    COALESCE(i.item_name, r.paper_item_name, 'Special Cut') AS item_name
             FROM dbo.stock_requests r
             LEFT JOIN dbo.companies c ON r.company_id = c.id
             LEFT JOIN dbo.branches b ON r.branch_id = b.id
             LEFT JOIN dbo.items i ON r.item_id = i.id
             WHERE r.company_id = :cid
             ORDER BY r.created_at DESC"
        );
        $hdStmt->execute([':cid' => $viewCompId]);
        $historyDetailRows = $hdStmt->fetchAll(PDO::FETCH_ASSOC);
    } else {
        $historyDetailRows = $pdo->query(
            "SELECT TOP 150 r.*, c.company_name, b.name AS branch_name,
                    COALESCE(i.item_name, r.paper_item_name, 'Special Cut') AS item_name
             FROM dbo.stock_requests r
             LEFT JOIN dbo.companies c ON r.company_id = c.id
             LEFT JOIN dbo.branches b ON r.branch_id = b.id
             LEFT JOIN dbo.items i ON r.item_id = i.id
             ORDER BY r.created_at DESC"
        )->fetchAll(PDO::FETCH_ASSOC);
    }
}

$securityLogs = [];
if ($tab === 'logs') {
    $lSql = 'SELECT TOP 250 * FROM dbo.security_logs ';
    $lParams = [];
    if ($search_query !== '') {
        $lSql .= ' WHERE username LIKE :q1 OR event_type LIKE :q2 OR description LIKE :q3 OR branch_name LIKE :q4 ';
        $like = '%' . $search_query . '%';
        $lParams = [':q1' => $like, ':q2' => $like, ':q3' => $like, ':q4' => $like];
    }
    $lSql .= ' ORDER BY id DESC';
    $lStmt = $pdo->prepare($lSql);
    $lStmt->execute($lParams);
    $securityLogs = $lStmt->fetchAll(PDO::FETCH_ASSOC);
}

$allBranchNotifs = $pdo->query(
    "SELECT TOP 40 n.*, tb.name AS target_branch_name, sb.name AS source_branch_name
     FROM dbo.branch_notifications n
     LEFT JOIN dbo.branches tb ON n.target_branch_id = tb.id
     LEFT JOIN dbo.branches sb ON n.source_branch_id = sb.id
     ORDER BY COALESCE(n.is_seen, 0) ASC, n.created_at DESC, n.id DESC"
)->fetchAll(PDO::FETCH_ASSOC);

$unseenNotifCount = 0;
foreach ($allBranchNotifs as $bnItem) {
    if (empty($bnItem['is_seen']) && empty($bnItem['is_read'])) {
        $unseenNotifCount++;
    }
}

$logWarn = $_SESSION['security_log_warning'] ?? '';
unset($_SESSION['security_log_warning']);
$importErrDetail = $_SESSION['import_error_detail'] ?? '';
unset($_SESSION['import_error_detail']);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>IT-Triplex Administration Portal</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    <style>
        * { box-sizing: border-box; }
        :root { --sidebar-width: 265px; }
        body { background: #f8fafc; font-family: 'Inter', system-ui, sans-serif; color: #0f172a; font-size: 0.88rem; margin: 0; }
        .sidebar {
            width: var(--sidebar-width); height: 100vh; position: fixed; top: 0; left: 0;
            background: linear-gradient(180deg, #091326 0%, #060d1a 100%);
            color: #cbd5e1; border-right: 1px solid rgba(255, 255, 255, 0.06);
            display: flex; flex-direction: column; z-index: 1000;
        }
        .sidebar-brand {
            padding: 20px 18px; font-weight: 700; font-size: 1.02rem; color: #ffffff;
            border-bottom: 1px solid rgba(255, 255, 255, 0.06); display: flex; align-items: center; gap: 10px;
        }
        .brand-logo-mark {
            width: 28px; height: 28px; border-radius: 6px;
            background: linear-gradient(135deg, #38bdf8 0%, #2563eb 100%);
            display: inline-flex; align-items: center; justify-content: center; color: #ffffff;
        }
        .sidebar-menu { list-style: none; padding: 14px 12px; margin: 0; flex-grow: 1; overflow-y: auto; display: flex; flex-direction: column; gap: 4px; }
        .sidebar-menu li a {
            display: flex; align-items: center; justify-content: space-between;
            padding: 10px 14px; color: #cbd5e1; text-decoration: none;
            border-radius: 8px; font-weight: 500; transition: all 0.18s ease;
        }
        .sidebar-menu li a:hover { background: rgba(255, 255, 255, 0.06); color: #ffffff; }
        .sidebar-menu li.active a {
            background: #2563eb; color: #ffffff; font-weight: 600;
            box-shadow: 0 4px 12px rgba(37, 99, 235, 0.35);
        }
        .sidebar-footer {
            margin-top: auto; padding: 14px; border-top: 1px solid rgba(255, 255, 255, 0.08);
            display: flex; align-items: center; gap: 10px;
        }
        .sidebar-avatar {
            width: 30px; height: 30px; border-radius: 50%;
            background: #06b6d4; color: #081120;
            display: flex; align-items: center; justify-content: center; font-weight: 700; flex-shrink: 0;
        }
        .main-content { margin-left: var(--sidebar-width); padding: 24px 28px; }
        .top-bar {
            display: flex; justify-content: space-between; align-items: center;
            margin-bottom: 18px; padding-bottom: 12px; border-bottom: 1px solid #cbd5e1;
            flex-wrap: wrap; gap: 10px;
        }
        .stat-strip { display: grid; grid-template-columns: repeat(auto-fit, minmax(165px, 1fr)); gap: 14px; margin-bottom: 18px; }
        .stat-box {
            background: #ffffff; border: 1px solid #e2e8f0; border-top: 3px solid #2563eb;
            border-radius: 12px; padding: 14px 16px; box-shadow: 0 2px 8px rgba(15, 23, 42, 0.03);
        }
        .stat-box:nth-child(2) { border-top-color: #d97706; }
        .stat-box:nth-child(3) { border-top-color: #059669; }
        .stat-box:nth-child(4) { border-top-color: #0284c7; }
        .stat-box span { font-size: 0.7rem; font-weight: 700; text-transform: uppercase; color: #64748b; }
        .stat-box h4 { margin: 4px 0 0; font-weight: 700; font-size: 1.25rem; font-variant-numeric: tabular-nums; }
        .card {
            border: 1px solid #e2e8f0; border-radius: 12px; background: #ffffff;
            box-shadow: 0 4px 14px rgba(15, 23, 42, 0.04);
        }
        .table { font-variant-numeric: tabular-nums; }
        .table th {
            background: #f1f5f9; color: #334155; font-weight: 600;
            font-size: 0.72rem; text-transform: uppercase; letter-spacing: 0.04em;
            border-bottom: 1px solid #cbd5e1;
        }
        .notif-unseen { background: #eff6ff; border-left: 4px solid #2563eb; font-weight: 600; }
        .notif-seen { background: #ffffff; border-left: 4px solid #cbd5e1; color: #64748b; font-weight: 400; }
        @media (max-width: 768px) {
            .sidebar { position: relative; width: 100%; height: auto; }
            .main-content { margin-left: 0; padding: 16px; }
        }
    </style>
</head>
<body>

<div class="sidebar">
    <div class="sidebar-brand">
        <span class="brand-logo-mark"><i class="fa-solid fa-shield-halved fa-sm"></i></span>
        <span>IT-Triplex Hub</span>
    </div>
    <ul class="sidebar-menu">
        <li class="<?php echo $tab === 'pending' ? 'active' : ''; ?>">
            <a href="?tab=pending"><span><i class="fa-solid fa-user-clock me-2"></i>Pending Approvals</span><?php if (count($pendingUsers) > 0): ?><span class="badge bg-danger"><?php echo count($pendingUsers); ?></span><?php endif; ?></a>
        </li>
        <li class="<?php echo $tab === 'viewAll' ? 'active' : ''; ?>"><a href="?tab=viewAll"><span><i class="fa-solid fa-users me-2"></i>All User Accounts</span></a></li>
        <li class="<?php echo $tab === 'viewBicutan' ? 'active' : ''; ?>"><a href="?tab=viewBicutan"><span><i class="fa-solid fa-warehouse me-2"></i>Bicutan Accounts</span></a></li>
        <li class="<?php echo $tab === 'viewMakati' ? 'active' : ''; ?>"><a href="?tab=viewMakati"><span><i class="fa-solid fa-building me-2"></i>Makati Accounts</span></a></li>
        <li><a href="create_user.php"><span><i class="fa-solid fa-user-plus me-2"></i>Create Account Page</span></a></li>
        <li class="<?php echo $tab === 'manifest' ? 'active' : ''; ?>"><a href="?tab=manifest"><span><i class="fa-solid fa-barcode me-2"></i>Manifest ID Override</span></a></li>
        <li class="<?php echo in_array($tab, ['historyDir', 'historyDetail'], true) ? 'active' : ''; ?>"><a href="?tab=historyDir"><span><i class="fa-solid fa-clock-rotate-left me-2"></i>Request History</span></a></li>
        <li class="<?php echo $tab === 'catalog' ? 'active' : ''; ?>"><a href="?tab=catalog"><span><i class="fa-solid fa-file-import me-2"></i>Catalog &amp; Imports</span></a></li>
        <li class="<?php echo $tab === 'logs' ? 'active' : ''; ?>"><a href="?tab=logs"><span><i class="fa-solid fa-clipboard-list me-2"></i>Security Logs</span></a></li>
    </ul>

    <div class="sidebar-footer">
        <div class="sidebar-avatar"><i class="fa-solid fa-user-shield fa-xs"></i></div>
        <div style="line-height:1.25;">
            <div class="fw-bold text-white small"><?php echo htmlspecialchars((string)($_SESSION['full_name'] ?? $_SESSION['name'] ?? $_SESSION['username'] ?? 'IT Admin')); ?></div>
            <div class="text-secondary" style="font-size:0.72rem;"><?php echo htmlspecialchars((string)($_SESSION['role'] ?? $_SESSION['role_name'] ?? 'IT Support')); ?></div>
            <a href="../index.php?logout=1" class="text-danger text-decoration-none fw-semibold" style="font-size:0.74rem;">Logout</a>
        </div>
    </div>
</div>

<div class="main-content">

    <div class="top-bar">
        <div class="d-flex align-items-center gap-2 flex-wrap">
            <a href="../index.php" class="btn btn-outline-secondary btn-sm">
                <i class="fa-solid fa-arrow-left me-1"></i> Back to Dashboard
            </a>
            <button type="button" class="btn btn-primary btn-sm" data-bs-toggle="modal" data-bs-target="#createUserModal">
                <i class="fa-solid fa-user-plus me-1"></i> Create Account
            </button>
        </div>

        <div class="dropdown">
            <button class="btn btn-outline-primary btn-sm position-relative" type="button" id="itNotifBtn" data-bs-toggle="dropdown" aria-expanded="false">
                <i class="fa-solid fa-bell me-1"></i> Notifications
                <?php if ($unseenNotifCount > 0): ?>
                    <span class="badge bg-danger ms-1"><?php echo $unseenNotifCount; ?></span>
                <?php endif; ?>
            </button>
            <ul class="dropdown-menu dropdown-menu-end shadow p-2" aria-labelledby="itNotifBtn" style="width:390px;max-height:440px;overflow-y:auto;">
                <li class="d-flex justify-content-between align-items-center px-2 py-1 bg-light border-bottom fw-bold small mb-2">
                    <span>Branch Alerts &amp; Order Requests (<?php echo count($allBranchNotifs); ?>)</span>
                    <?php if ($unseenNotifCount > 0): ?>
                        <form method="POST" class="m-0">
                            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars((string)$_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8'); ?>">
                            <input type="hidden" name="action" value="mark_all_seen">
                            <button type="submit" class="btn btn-link btn-sm p-0 text-decoration-none">Mark all seen</button>
                        </form>
                    <?php endif; ?>
                </li>
                <?php if (empty($allBranchNotifs)): ?>
                    <li class="px-3 py-3 text-center text-muted small">No notifications recorded yet.</li>
                <?php else: ?>
                    <?php foreach ($allBranchNotifs as $bn): ?>
                        <?php $isSeen = !empty($bn['is_seen']) || !empty($bn['is_read']); ?>
                        <li class="px-3 py-2 mb-2 rounded border small <?php echo $isSeen ? 'notif-seen' : 'notif-unseen'; ?>">
                            <div class="d-flex justify-content-between align-items-start gap-2">
                                <div>
                                    <span class="badge bg-secondary"><?php echo htmlspecialchars((string)($bn['target_branch_name'] ?? 'Branch')); ?></span>
                                    <span class="badge <?php echo $bn['notif_type'] === 'LOW_STOCK' ? 'bg-danger' : 'bg-warning text-dark'; ?>"><?php echo htmlspecialchars((string)$bn['notif_type']); ?></span>
                                    <div class="mt-1"><?php echo htmlspecialchars((string)$bn['title']); ?></div>
                                    <div><?php echo htmlspecialchars((string)$bn['message']); ?></div>
                                </div>
                                <?php if (!$isSeen): ?>
                                    <form method="POST" class="m-0">
                                        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars((string)$_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8'); ?>">
                                        <input type="hidden" name="action" value="mark_seen">
                                        <input type="hidden" name="notif_id" value="<?php echo (int)$bn['id']; ?>">
                                        <button type="submit" class="btn btn-sm btn-outline-primary py-0 px-2" style="font-size:0.72rem;">Mark Seen</button>
                                    </form>
                                <?php else: ?>
                                    <span class="badge bg-secondary-subtle text-secondary" style="font-size:0.7rem;">Seen</span>
                                <?php endif; ?>
                            </div>
                        </li>
                    <?php endforeach; ?>
                <?php endif; ?>
            </ul>
        </div>
    </div>

    <div class="stat-strip">
        <div class="stat-box"><span>Pending Approvals</span><h4><?php echo count($pendingUsers); ?></h4></div>
        <div class="stat-box"><span>Total Accounts</span><h4><?php echo count($allUsers); ?></h4></div>
        <div class="stat-box"><span>Bicutan Accounts</span><h4><?php echo count($bicutanUsers); ?></h4></div>
        <div class="stat-box"><span>Makati Accounts</span><h4><?php echo count($makatiUsers); ?></h4></div>
    </div>

    <?php if ($logWarn !== ''): ?>
        <div class="alert alert-warning py-2 px-3 small mb-3">
            Security log warning: <strong><?php echo htmlspecialchars($logWarn); ?></strong>
        </div>
    <?php endif; ?>

    <?php if ($msg !== ''): ?>
        <?php $isErr = strpos($msg, 'error') === 0 || strpos($msg, 'invalid') === 0 || $msg === 'username_exists'; ?>
        <div class="alert <?php echo $isErr ? 'alert-danger' : 'alert-info'; ?> alert-dismissible fade show py-2 px-3 small mb-3">
            Status: <strong><?php echo htmlspecialchars($msg); ?></strong>
            <?php if (!empty($_SESSION['import_summary'])): ?>
                — <?php echo htmlspecialchars((string)$_SESSION['import_summary']); unset($_SESSION['import_summary']); ?>
            <?php endif; ?>
            <?php if ($importErrDetail !== ''): ?>
                — <?php echo htmlspecialchars($importErrDetail); ?>
            <?php endif; ?>
            <button type="button" class="btn-close btn-close-sm" data-bs-dismiss="alert"></button>
        </div>
    <?php endif; ?>

    <?php if ($tab === 'pending'): ?>
        <h3 class="fw-bold mb-3"><i class="fa-solid fa-user-clock text-primary"></i> Pending Account Approvals</h3>
        <div class="card p-4">
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0">
                    <thead><tr><th>ID</th><th>Username</th><th>Full Name</th><th>Email</th><th>Branch</th><th>Role</th><th>Actions</th></tr></thead>
                    <tbody>
                    <?php if (empty($pendingUsers)): ?>
                        <tr><td colspan="7" class="text-center text-muted py-4">No pending registration requests.</td></tr>
                    <?php else: ?>
                        <?php foreach ($pendingUsers as $pu): ?>
                            <tr>
                                <td>#<?php echo (int)$pu['id']; ?></td>
                                <td><code><?php echo htmlspecialchars((string)$pu['username']); ?></code></td>
                                <td><strong><?php echo htmlspecialchars((string)($pu['name'] ?? trim(($pu['firstname'] ?? '') . ' ' . ($pu['lastname'] ?? '')))); ?></strong></td>
                                <td><?php echo htmlspecialchars((string)($pu['email'] ?? 'N/A')); ?></td>
                                <td><span class="badge bg-light text-dark border"><?php echo htmlspecialchars((string)($pu['branch'] ?? 'Unassigned')); ?></span></td>
                                <td><span class="badge bg-primary"><?php echo htmlspecialchars((string)($pu['role_name'] ?? $pu['role'] ?? 'Operations')); ?></span></td>
                                <td class="d-flex gap-1">
                                    <form method="POST" class="m-0">
                                        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars((string)$_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8'); ?>">
                                        <input type="hidden" name="action" value="approve_user">
                                        <input type="hidden" name="user_id" value="<?php echo (int)$pu['id']; ?>">
                                        <button type="submit" class="btn btn-sm btn-success">Approve</button>
                                    </form>
                                    <form method="POST" class="m-0">
                                        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars((string)$_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8'); ?>">
                                        <input type="hidden" name="action" value="reject_user">
                                        <input type="hidden" name="return_tab" value="pending">
                                        <input type="hidden" name="user_id" value="<?php echo (int)$pu['id']; ?>">
                                        <button type="submit" class="btn btn-sm btn-danger" onclick="return confirm('Reject and delete this user?')">Reject</button>
                                    </form>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>

    <?php elseif (in_array($tab, ['viewAll', 'viewBicutan', 'viewMakati'], true)): ?>
        <?php
        $displayUsers = $allUsers;
        $headingTitle = 'All User Accounts';
        if ($tab === 'viewBicutan') {
            $displayUsers = $bicutanUsers;
            $headingTitle = 'Bicutan Hub Accounts';
        } elseif ($tab === 'viewMakati') {
            $displayUsers = $makatiUsers;
            $headingTitle = 'Makati Hub Accounts';
        }
        ?>
        <h3 class="fw-bold mb-3"><i class="fa-solid fa-users text-primary"></i> <?php echo htmlspecialchars($headingTitle); ?></h3>
        <div class="card p-4">
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0">
                    <thead><tr><th>ID</th><th>Username</th><th>Full Name</th><th>Email</th><th>Role</th><th>Branch</th><th>Status</th><th>Actions</th></tr></thead>
                    <tbody>
                    <?php if (empty($displayUsers)): ?>
                        <tr><td colspan="8" class="text-center text-muted py-4">No accounts found in this view.</td></tr>
                    <?php else: ?>
                        <?php foreach ($displayUsers as $u): ?>
                            <?php
                            $uRole   = (string)($u['role_name'] ?? $u['role'] ?? 'Operations');
                            $uBranch = itNormalizeBranch($u['branch'] ?? 'Makati');
                            $uFirst  = (string)($u['firstname'] ?? '');
                            $uLast   = (string)($u['lastname'] ?? '');
                            $uName   = (string)($u['name'] ?? trim($uFirst . ' ' . $uLast) ?: $u['username']);
                            if ($uFirst === '' && strpos($uName, ' ') !== false) {
                                [$uFirst, $uLast] = explode(' ', $uName, 2);
                            } elseif ($uFirst === '') {
                                $uFirst = $uName;
                            }
                            $isAppr = (int)($u['is_approved'] ?? 1) === 1;
                            ?>
                            <tr>
                                <td>#<?php echo (int)$u['id']; ?></td>
                                <td><code><?php echo htmlspecialchars((string)$u['username']); ?></code></td>
                                <td><strong><?php echo htmlspecialchars($uName); ?></strong></td>
                                <td><?php echo htmlspecialchars((string)($u['email'] ?? '')); ?></td>
                                <td><span class="badge bg-primary"><?php echo htmlspecialchars($uRole); ?></span></td>
                                <td><span class="badge bg-light text-dark border"><?php echo htmlspecialchars($uBranch); ?></span></td>
                                <td><?php echo $isAppr ? '<span class="badge bg-success">Active</span>' : '<span class="badge bg-warning text-dark">Pending</span>'; ?></td>
                                <td class="d-flex gap-1">
                                    <button type="button" class="btn btn-sm btn-outline-primary"
                                            onclick="openEditModal(<?php echo (int)$u['id']; ?>, '<?php echo htmlspecialchars($uFirst, ENT_QUOTES); ?>', '<?php echo htmlspecialchars($uLast, ENT_QUOTES); ?>', '<?php echo htmlspecialchars((string)($u['email'] ?? ''), ENT_QUOTES); ?>', '<?php echo htmlspecialchars($uRole, ENT_QUOTES); ?>', '<?php echo htmlspecialchars($uBranch, ENT_QUOTES); ?>', '<?php echo htmlspecialchars($tab, ENT_QUOTES); ?>')">
                                        Edit
                                    </button>
                                    <?php if ((int)$u['id'] !== (int)($_SESSION['user_id'] ?? 0)): ?>
                                        <form method="POST" class="m-0">
                                            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars((string)$_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8'); ?>">
                                            <input type="hidden" name="action" value="delete_user">
                                            <input type="hidden" name="return_tab" value="<?php echo htmlspecialchars($tab); ?>">
                                            <input type="hidden" name="user_id" value="<?php echo (int)$u['id']; ?>">
                                            <button type="submit" class="btn btn-sm btn-outline-danger" onclick="return confirm('Delete this user account?')">Delete</button>
                                        </form>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>

    <?php elseif ($tab === 'manifest'): ?>
        <h3 class="fw-bold mb-3"><i class="fa-solid fa-barcode text-primary"></i> Manifest ID Override</h3>
        <div class="card p-3 mb-3">
            <form method="GET" class="row g-2">
                <input type="hidden" name="tab" value="manifest">
                <div class="col-md-10"><input type="text" name="q" class="form-control" placeholder="Search batch reference, manifest code, company, or item..." value="<?php echo htmlspecialchars($search_query); ?>"></div>
                <div class="col-md-2 d-grid"><button type="submit" class="btn btn-primary">Search</button></div>
            </form>
        </div>
        <div class="card p-4">
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0">
                    <thead><tr><th>Req ID</th><th>Batch Ref</th><th>Branch</th><th>Company</th><th>Item</th><th>Qty</th><th>Status</th><th>Manifest ID</th></tr></thead>
                    <tbody>
                    <?php if (empty($manifestRows)): ?>
                        <tr><td colspan="8" class="text-center text-muted py-4">No requests found.</td></tr>
                    <?php else: ?>
                        <?php foreach ($manifestRows as $mr): ?>
                            <tr>
                                <td>#<?php echo (int)$mr['id']; ?></td>
                                <td><code><?php echo htmlspecialchars((string)($mr['batch_reference'] ?? 'N/A')); ?></code></td>
                                <td><?php echo htmlspecialchars((string)($mr['branch_name'] ?? 'N/A')); ?></td>
                                <td><?php echo htmlspecialchars((string)($mr['company_name'] ?? 'N/A')); ?></td>
                                <td><?php echo htmlspecialchars((string)$mr['item_name']); ?></td>
                                <td><strong><?php echo (int)$mr['quantity']; ?></strong></td>
                                <td><?php echo htmlspecialchars((string)$mr['status']); ?></td>
                                <td>
                                    <form method="POST" class="d-inline-flex gap-1">
                                        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars((string)$_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8'); ?>">
                                        <input type="hidden" name="action" value="update_manifest">
                                        <input type="hidden" name="req_id" value="<?php echo (int)$mr['id']; ?>">
                                        <input type="text" name="manifesting_code" class="form-control form-control-sm" value="<?php echo htmlspecialchars((string)($mr['manifesting_code'] ?? '')); ?>" placeholder="MAN-..." required style="width:150px;">
                                        <button type="submit" class="btn btn-sm btn-primary">Save</button>
                                    </form>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>

    <?php elseif ($tab === 'historyDir'): ?>
        <div class="d-flex justify-content-between align-items-center mb-3">
            <h3 class="fw-bold mb-0"><i class="fa-solid fa-clock-rotate-left text-primary"></i> Company Request Directory</h3>
            <a href="?tab=historyDetail" class="btn btn-outline-primary btn-sm">View All Line Items</a>
        </div>
        <div class="card p-4">
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0">
                    <thead><tr><th>Company Name</th><th>Shipping Address</th><th class="text-center">Total Requests</th><th class="text-center">Total Qty</th><th>Latest Request</th><th class="text-end">Details</th></tr></thead>
                    <tbody>
                    <?php if (empty($historyDirRows)): ?>
                        <tr><td colspan="6" class="text-center text-muted py-4">No company records found.</td></tr>
                    <?php else: ?>
                        <?php foreach ($historyDirRows as $hd): ?>
                            <tr>
                                <td><strong><?php echo htmlspecialchars((string)$hd['company_name']); ?></strong></td>
                                <td><small class="text-muted"><?php echo htmlspecialchars((string)($hd['shipping_address'] ?? '-')); ?></small></td>
                                <td class="text-center"><?php echo (int)$hd['total_requests']; ?></td>
                                <td class="text-center"><?php echo number_format((float)$hd['total_qty']); ?></td>
                                <td><small class="text-muted"><?php echo !empty($hd['latest_date']) ? date('M d, Y h:i A', strtotime((string)$hd['latest_date'])) : 'No orders yet'; ?></small></td>
                                <td class="text-end">
                                    <a href="?tab=historyDetail&company_id=<?php echo (int)$hd['id']; ?>" class="btn btn-sm btn-outline-primary">View Orders</a>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>

    <?php elseif ($tab === 'historyDetail'): ?>
        <div class="d-flex justify-content-between align-items-center mb-3">
            <h3 class="fw-bold mb-0"><i class="fa-solid fa-list-check text-primary"></i> Orders: <?php echo htmlspecialchars($selectedCompanyName); ?></h3>
            <a href="?tab=historyDir" class="btn btn-outline-secondary btn-sm">&larr; Back to Directory</a>
        </div>
        <div class="card p-4">
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0">
                    <thead><tr><th>Req ID</th><th>Batch Ref</th><th>Branch</th><th>Company</th><th>Item</th><th>Qty</th><th>Status</th><th>Manifest</th><th>Date</th></tr></thead>
                    <tbody>
                    <?php if (empty($historyDetailRows)): ?>
                        <tr><td colspan="9" class="text-center text-muted py-4">No order line items found.</td></tr>
                    <?php else: ?>
                        <?php foreach ($historyDetailRows as $hr): ?>
                            <tr>
                                <td>#<?php echo (int)$hr['id']; ?></td>
                                <td><code><?php echo htmlspecialchars((string)($hr['batch_reference'] ?? 'N/A')); ?></code></td>
                                <td><?php echo htmlspecialchars((string)($hr['branch_name'] ?? 'N/A')); ?></td>
                                <td><?php echo htmlspecialchars((string)($hr['company_name'] ?? 'N/A')); ?></td>
                                <td><strong><?php echo htmlspecialchars((string)$hr['item_name']); ?></strong></td>
                                <td><?php echo (int)$hr['quantity']; ?></td>
                                <td><?php echo htmlspecialchars((string)$hr['status']); ?></td>
                                <td><code><?php echo htmlspecialchars((string)($hr['manifesting_code'] ?? '-')); ?></code></td>
                                <td><small class="text-muted"><?php echo !empty($hr['created_at']) ? date('M d, Y', strtotime((string)$hr['created_at'])) : 'N/A'; ?></small></td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>

    <?php elseif ($tab === 'catalog'): ?>
        <h3 class="fw-bold mb-3"><i class="fa-solid fa-file-import text-primary"></i> Import Companies &amp; Branch Inventory</h3>
        <div class="row g-4">
            <div class="col-md-6">
                <div class="card p-4">
                    <h5 class="fw-bold mb-3">Import Customers / Companies (CSV / XLS / XLSX)</h5>
                    <form method="POST" enctype="multipart/form-data">
                        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars((string)$_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8'); ?>">
                        <input type="hidden" name="catalog_action" value="import_company_customer">
                        <div class="mb-3">
                            <label class="form-label">Target Branch</label>
                            <select name="target_branch_name" class="form-select">
                                <?php foreach ($branchesList as $br): ?>
                                    <option value="<?php echo htmlspecialchars((string)$br['name']); ?>"><?php echo htmlspecialchars((string)$br['name']); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="mb-3">
                            <label class="form-label">Spreadsheet File *</label>
                            <input type="file" name="company_customer_file" class="form-control" accept=".csv,.xls,.xlsx" required>
                        </div>
                        <button type="submit" class="btn btn-primary">Import Companies</button>
                    </form>
                </div>
            </div>
            <div class="col-md-6">
                <div class="card p-4">
                    <h5 class="fw-bold mb-3">Import Inventory Items (CSV / XLS / XLSX)</h5>
                    <form method="POST" enctype="multipart/form-data">
                        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars((string)$_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8'); ?>">
                        <input type="hidden" name="catalog_action" value="import_inventory_file">
                        <div class="mb-3">
                            <label class="form-label">Target Branch</label>
                            <select name="target_branch_name" class="form-select">
                                <?php foreach ($branchesList as $br): ?>
                                    <option value="<?php echo htmlspecialchars((string)$br['name']); ?>"><?php echo htmlspecialchars((string)$br['name']); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="mb-3">
                            <label class="form-label">Spreadsheet File *</label>
                            <input type="file" name="inventory_import_file" class="form-control" accept=".csv,.xls,.xlsx" required>
                        </div>
                        <div class="mb-3">
                            <label class="form-label">Default Starting Qty (if file has no Quantity column)</label>
                            <input type="number" name="default_import_qty" class="form-control" min="0" value="0">
                        </div>
                        <button type="submit" class="btn btn-success">Import Inventory</button>
                    </form>
                </div>
            </div>
        </div>

    <?php elseif ($tab === 'logs'): ?>
        <h3 class="fw-bold mb-3"><i class="fa-solid fa-clipboard-list text-primary"></i> Security &amp; Activity Logs</h3>
        <div class="card p-3 mb-3">
            <form method="GET" class="row g-2">
                <input type="hidden" name="tab" value="logs">
                <div class="col-md-10"><input type="text" name="q" class="form-control" placeholder="Filter by username, event type, branch, or description..." value="<?php echo htmlspecialchars($search_query); ?>"></div>
                <div class="col-md-2 d-grid"><button type="submit" class="btn btn-primary">Filter Logs</button></div>
            </form>
        </div>
        <div class="card p-4">
            <div class="table-responsive">
                <table class="table table-sm table-hover align-middle mb-0">
                    <thead><tr><th>ID</th><th>User</th><th>Role</th><th>Branch</th><th>Event</th><th>Description</th><th>IP</th><th>Timestamp</th></tr></thead>
                    <tbody>
                    <?php if (empty($securityLogs)): ?>
                        <tr><td colspan="8" class="text-center text-muted py-4">No security logs found.</td></tr>
                    <?php else: ?>
                        <?php foreach ($securityLogs as $sl): ?>
                            <tr>
                                <td>#<?php echo (int)$sl['id']; ?></td>
                                <td><code><?php echo htmlspecialchars((string)($sl['username'] ?? '')); ?></code></td>
                                <td><?php echo htmlspecialchars((string)($sl['user_role'] ?? '')); ?></td>
                                <td><?php echo htmlspecialchars((string)($sl['branch_name'] ?? '')); ?></td>
                                <td><span class="badge bg-dark"><?php echo htmlspecialchars((string)($sl['event_type'] ?? '')); ?></span></td>
                                <td><?php echo htmlspecialchars((string)($sl['description'] ?? '')); ?></td>
                                <td><small><?php echo htmlspecialchars((string)($sl['ip_address'] ?? '')); ?></small></td>
                                <td><small class="text-muted"><?php echo htmlspecialchars((string)($sl['created_at'] ?? '')); ?></small></td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    <?php endif; ?>
</div>

<div class="modal fade" id="createUserModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <form method="POST">
                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars((string)$_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8'); ?>">
                <input type="hidden" name="action" value="create_user">
                <div class="modal-header">
                    <h5 class="modal-title fw-bold"><i class="fa-solid fa-user-plus text-primary"></i> Create User Account</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <div class="row g-2 mb-3">
                        <div class="col-6"><label class="form-label">First Name *</label><input type="text" name="firstname" class="form-control" required></div>
                        <div class="col-6"><label class="form-label">Last Name *</label><input type="text" name="lastname" class="form-control" required></div>
                    </div>
                    <div class="mb-3"><label class="form-label">Email</label><input type="email" name="email" class="form-control"></div>
                    <div class="row g-2 mb-3">
                        <div class="col-6"><label class="form-label">Username *</label><input type="text" name="username" class="form-control" required></div>
                        <div class="col-6"><label class="form-label">Password *</label><input type="password" name="password" class="form-control" minlength="6" required></div>
                    </div>
                    <div class="row g-2">
                        <div class="col-6">
                            <label class="form-label">Role *</label>
                            <select name="role" class="form-select">
                                <option value="Operations">Operations</option>
                                <option value="Admin">Admin</option>
                                <option value="IT Support">IT Support</option>
                                <option value="Logistics">Logistics</option>
                                <option value="User">User</option>
                            </select>
                        </div>
                        <div class="col-6">
                            <label class="form-label">Branch *</label>
                            <select name="branch" class="form-select">
                                <?php foreach ($branchesList as $br): ?>
                                    <option value="<?php echo htmlspecialchars((string)$br['name']); ?>"><?php echo htmlspecialchars((string)$br['name']); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-primary">Create Account</button>
                </div>
            </form>
        </div>
    </div>
</div>

<div class="modal fade" id="editUserModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <form method="POST">
                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars((string)$_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8'); ?>">
                <input type="hidden" name="action" value="update_user">
                <input type="hidden" name="user_id" id="edit_user_id">
                <input type="hidden" name="return_tab" id="edit_return_tab" value="viewAll">
                <div class="modal-header">
                    <h5 class="modal-title fw-bold"><i class="fa-solid fa-user-pen text-primary"></i> Edit User Account</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <div class="row g-2 mb-3">
                        <div class="col-6"><label class="form-label">First Name *</label><input type="text" name="firstname" id="edit_firstname" class="form-control" required></div>
                        <div class="col-6"><label class="form-label">Last Name *</label><input type="text" name="lastname" id="edit_lastname" class="form-control" required></div>
                    </div>
                    <div class="mb-3"><label class="form-label">Email</label><input type="email" name="email" id="edit_email" class="form-control"></div>
                    <div class="row g-2 mb-3">
                        <div class="col-6">
                            <label class="form-label">Role</label>
                            <select name="role" id="edit_role" class="form-select">
                                <option value="Operations">Operations</option>
                                <option value="Admin">Admin</option>
                                <option value="IT Support">IT Support</option>
                                <option value="Logistics">Logistics</option>
                                <option value="User">User</option>
                            </select>
                        </div>
                        <div class="col-6">
                            <label class="form-label">Branch</label>
                            <select name="branch" id="edit_branch" class="form-select">
                                <?php foreach ($branchesList as $br): ?>
                                    <option value="<?php echo htmlspecialchars((string)$br['name']); ?>"><?php echo htmlspecialchars((string)$br['name']); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </div>
                    <div class="mb-2">
                        <label class="form-label">New Password (leave blank to keep current)</label>
                        <input type="password" name="password" class="form-control" minlength="6">
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-primary">Save Changes</button>
                </div>
            </form>
        </div>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script>
function openEditModal(id, first, last, email, role, branch, returnTab) {
    document.getElementById('edit_user_id').value = id;
    document.getElementById('edit_firstname').value = first;
    document.getElementById('edit_lastname').value = last;
    document.getElementById('edit_email').value = email;
    document.getElementById('edit_role').value = role;
    document.getElementById('edit_branch').value = branch;
    document.getElementById('edit_return_tab').value = returnTab;
    new bootstrap.Modal(document.getElementById('editUserModal')).show();
}
</script>
</body>
</html>