<?php
declare(strict_types=1);

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// =========================================================
// BICUTAN 30-SECOND LOGIN / INACTIVITY TIMEOUT (BICUTAN ONLY)
// Resets whenever user activity is detected (including cursor movement/ping_activity)
// =========================================================
$bicutanIdleLimitSeconds = 30;
$bicutanReqAction = strtolower(trim((string)($_GET['action'] ?? $_POST['action'] ?? '')));

if ($bicutanReqAction === 'timeout_logout') {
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
    header('Location: bicutan_login.php?timeout=1');
    exit;
}

if ($bicutanReqAction === 'ping_activity') {
    if (empty($_SESSION['logged_in'])) {
        http_response_code(401);
        header('Content-Type: application/json');
        echo json_encode(['status' => 'expired']);
        exit;
    }
    $_SESSION['bicutan_last_activity'] = time();
    header('Content-Type: application/json');
    echo json_encode(['status' => 'ok', 'remaining' => $bicutanIdleLimitSeconds]);
    exit;
}

$sessionBranch = strtolower(trim((string)($_SESSION['branch'] ?? '')));
$sessionRole   = strtolower(trim((string)($_SESSION['role'] ?? $_SESSION['role_name'] ?? '')));
$isGlobalAdmin = in_array($sessionRole, ['admin', 'it support', 'it', 'it supp'], true);

if (empty($_SESSION['logged_in']) || ($sessionBranch !== 'bicutan' && !$isGlobalAdmin)) {
    header('Location: bicutan_login.php');
    exit;
}

if (!empty($_SESSION['bicutan_last_activity'])) {
    $elapsed = time() - (int)$_SESSION['bicutan_last_activity'];
    if ($elapsed >= $bicutanIdleLimitSeconds) {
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
        header('Location: bicutan_login.php?timeout=1');
        exit;
    }
}
$_SESSION['bicutan_last_activity'] = time();

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

ini_set('display_errors', '0');
error_reporting(E_ALL);
date_default_timezone_set('Asia/Manila');

require_once __DIR__ . '/../config/db.php';
if (file_exists(__DIR__ . '/../includes/portal_helpers.php')) {
    require_once __DIR__ . '/../includes/portal_helpers.php';
}

try {
    $pdo = getDbConnection();
} catch (Throwable $e) {
    error_log('Bicutan DB connection failed: ' . $e->getMessage());
    die("<div style='font-family: sans-serif; padding: 20px; background: #ffeeef; color: #c00; border: 1px solid #f99; border-radius: 8px;'>
            <h3>Database Connection Error</h3>
            <p>The system is currently unavailable. Please try again later.</p>
         </div>");
}

if (function_exists('ensurePortalSchema')) {
    ensurePortalSchema($pdo);
}
if (function_exists('ensureNotificationSchema')) {
    ensureNotificationSchema($pdo);
}

$ddlStatements = [
    "IF OBJECT_ID('dbo.categories', 'U') IS NULL
     CREATE TABLE dbo.categories (
         id INT IDENTITY(1,1) PRIMARY KEY,
         name NVARCHAR(255) NOT NULL UNIQUE
     )",
    "IF OBJECT_ID('dbo.sizes', 'U') IS NULL
     CREATE TABLE dbo.sizes (
         id INT IDENTITY(1,1) PRIMARY KEY,
         name NVARCHAR(255) NOT NULL UNIQUE
     )",
    "IF OBJECT_ID('dbo.request_transactions', 'U') IS NULL
     CREATE TABLE dbo.request_transactions (
         id INT IDENTITY(1,1) PRIMARY KEY,
         batch_reference NVARCHAR(50) NOT NULL UNIQUE,
         company_id INT NULL,
         requested_by NVARCHAR(255) NOT NULL,
         priority NVARCHAR(50) NOT NULL DEFAULT 'Willing to Wait',
         target_date DATE NULL,
         status NVARCHAR(50) NOT NULL DEFAULT 'Pending',
         created_at DATETIME2 NOT NULL DEFAULT SYSDATETIME()
     )",
    "IF OBJECT_ID('dbo.stock_requests', 'U') IS NULL
     CREATE TABLE dbo.stock_requests (
         id INT IDENTITY(1,1) PRIMARY KEY,
         item_id INT NULL,
         requested_by NVARCHAR(255) NOT NULL,
         quantity INT NOT NULL,
         purpose NVARCHAR(MAX) NULL,
         priority NVARCHAR(50) NOT NULL DEFAULT 'Willing to Wait',
         target_date DATE NULL,
         status NVARCHAR(50) NOT NULL DEFAULT 'Pending',
         created_at DATETIME2 NOT NULL DEFAULT SYSDATETIME(),
         updated_at DATETIME2 NOT NULL DEFAULT SYSDATETIME()
     )",
    "IF OBJECT_ID('dbo.markings', 'U') IS NULL
     CREATE TABLE dbo.markings (
         id INT IDENTITY(1,1) PRIMARY KEY,
         name NVARCHAR(255) NOT NULL UNIQUE
     )",
    "IF OBJECT_ID('dbo.transaction_logs', 'U') IS NULL
     CREATE TABLE dbo.transaction_logs (
         id BIGINT IDENTITY(1,1) PRIMARY KEY,
         transaction_type NVARCHAR(50) NOT NULL,
         reference_id INT NULL,
         description NVARCHAR(500) NOT NULL,
         quantity_change INT NOT NULL DEFAULT 0,
         created_at DATETIME2 NOT NULL DEFAULT SYSDATETIME()
     )",
];
foreach ($ddlStatements as $sql) {
    $pdo->exec($sql);
}

if ((int)$pdo->query('SELECT COUNT(*) FROM dbo.categories')->fetchColumn() === 0) {
    $pdo->exec("INSERT INTO dbo.categories (name) VALUES ('Copy Paper'), ('Special Paper'), ('Supplies')");
}
if ((int)$pdo->query('SELECT COUNT(*) FROM dbo.sizes')->fetchColumn() === 0) {
    $pdo->exec("INSERT INTO dbo.sizes (name) VALUES ('Standard'), ('Short (8.5 x 11 inches)'), ('Long (8.5 x 13 inches)'), ('A4 (8.27 x 11.69 inches)'), ('Special Cut')");
}
if ((int)$pdo->query('SELECT COUNT(*) FROM dbo.markings')->fetchColumn() === 0) {
    $defaultMarkings = ['Pang-uwi', 'Deliver', 'Pick-up', 'Rolls / Jumbo Roll', 'Bond Paper Roll', 'Special Cut Roll'];
    $seedMark = $pdo->prepare('IF NOT EXISTS (SELECT 1 FROM dbo.markings WHERE name = :name) INSERT INTO dbo.markings (name) VALUES (:name)');
    foreach ($defaultMarkings as $m) {
        $seedMark->execute([':name' => $m]);
    }
}

$columns_to_check = [
    'company_id'              => 'INT NULL',
    'branch_id'               => 'INT NULL',
    'source_branch_id'        => 'INT NULL',
    'parent_request_id'       => 'INT NULL',
    'is_auto_transfer'        => 'BIT NOT NULL DEFAULT 0',
    'rejection_reason'        => 'NVARCHAR(500) NULL',
    'production_status'       => 'NVARCHAR(60) NULL',
    'is_locked'               => 'BIT NOT NULL DEFAULT 0',
    'accepted_by_branch_id'   => 'INT NULL',
    'accepted_by_branch_name' => 'NVARCHAR(120) NULL',
    'accepted_by_role'        => 'NVARCHAR(80) NULL',
    'accepted_at'             => 'DATETIME2 NULL',
    'batch_reference'         => 'NVARCHAR(50) NULL',
    'target_date'             => 'DATE NULL',
    'pickup_date'             => 'DATE NULL',
    'request_type'            => "NVARCHAR(50) NOT NULL DEFAULT 'STANDARD'",
    'paper_item_name'         => 'NVARCHAR(255) NULL',
    'special_cut_size'        => 'NVARCHAR(100) NULL',
    'width'                   => 'DECIMAL(10,2) NULL',
    'height'                  => 'DECIMAL(10,2) NULL',
    'unit'                    => 'NVARCHAR(50) NULL',
    'marking'                 => 'NVARCHAR(100) NULL',
    'care_of'                 => 'NVARCHAR(255) NULL',
    'approved_by'             => 'NVARCHAR(255) NULL',
    'confirmed_by'            => 'NVARCHAR(255) NULL',
    'shipped_by'              => 'NVARCHAR(255) NULL',
    'received_by'             => 'NVARCHAR(255) NULL',
    'manifesting_code'        => 'NVARCHAR(100) NULL',
    'received_at'             => 'DATETIME2 NULL',
    'receiving_status'        => "NVARCHAR(50) NOT NULL DEFAULT 'For Receiving'",
    'updated_at'              => 'DATETIME2 NOT NULL DEFAULT SYSDATETIME()',
];
$checkColStmt = $pdo->prepare("SELECT COL_LENGTH('dbo.stock_requests', :col_name)");
foreach ($columns_to_check as $column => $definition) {
    $checkColStmt->execute([':col_name' => $column]);
    if ($checkColStmt->fetchColumn() === null) {
        $pdo->exec("ALTER TABLE dbo.stock_requests ADD [{$column}] {$definition}");
    }
}

$hasItemCategoryCol = $pdo->query("SELECT COL_LENGTH('dbo.items', 'category')")->fetchColumn() !== null;
$hasItemSizeCol     = $pdo->query("SELECT COL_LENGTH('dbo.items', 'size')")->fetchColumn() !== null;
$hasCategoryIdCol   = $pdo->query("SELECT COL_LENGTH('dbo.items', 'category_id')")->fetchColumn() !== null;
$hasIsRollCol       = $pdo->query("SELECT COL_LENGTH('dbo.items', 'is_roll')")->fetchColumn() !== null;
$hasRollLenCol      = $pdo->query("SELECT COL_LENGTH('dbo.items', 'roll_length')")->fetchColumn() !== null;
$hasPriceCol        = $pdo->query("SELECT COL_LENGTH('dbo.items', 'price')")->fetchColumn() !== null;
$hasUpdatedAtCol    = $pdo->query("SELECT COL_LENGTH('dbo.items', 'updated_at')")->fetchColumn() !== null;

$bicutanBranchId   = function_exists('getBranchIdByName') ? (int)getBranchIdByName($pdo, 'Bicutan') : 2;
$canSeeAllBranches = function_exists('canViewAllBranchesInventory') ? (bool)canViewAllBranchesInventory() : true;
$canAcceptStock    = function_exists('canAcceptOrRejectBranchStock')
    ? canAcceptOrRejectBranchStock()
    : (function_exists('canApproveOrRejectQueues') ? canApproveOrRejectQueues() : true);
$isAdminUser       = function_exists('isAdminOnlyRole') ? isAdminOnlyRole() : ($sessionRole === 'admin');
$currentUserId     = isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null;
$self              = 'bicutan_front.php';

$msg = isset($_GET['msg']) ? (string)$_GET['msg'] : '';
$tab = isset($_GET['tab']) ? (string)$_GET['tab'] : 'inventory';
if ($tab === 'queries') {
    $tab = 'history';
}
$search_query = isset($_GET['q']) ? trim((string)$_GET['q']) : '';

if ($search_query !== '' && function_exists('logQueryActivity')) {
    logQueryActivity($pdo, 'Bicutan Inventory', ['q' => $search_query]);
}

function logBicutanTx(PDO $pdo, string $type, ?int $refId, string $desc, int $qtyChange): void
{
    $stmt = $pdo->prepare(
        'INSERT INTO dbo.transaction_logs (transaction_type, reference_id, description, quantity_change)
         VALUES (:t, :r, :d, :q)'
    );
    $stmt->execute([':t' => $type, ':r' => $refId, ':d' => $desc, ':q' => $qtyChange]);
}

function generateBicutanSKU(PDO $pdo): string
{
    $maxId = (int)$pdo->query('SELECT ISNULL(MAX(id), 0) FROM dbo.items WITH (UPDLOCK, HOLDLOCK)')->fetchColumn();
    $nextId = $maxId + 1;
    $check = $pdo->prepare('SELECT 1 FROM dbo.items WHERE sku = :sku');
    do {
        $sku = 'BIC-' . str_pad((string)$nextId, 6, '0', STR_PAD_LEFT);
        $check->execute([':sku' => $sku]);
        if (!$check->fetchColumn()) {
            return $sku;
        }
        $nextId++;
    } while (true);
}

function getCountdownBadge(array $req): string
{
    $status = $req['status'] ?? 'Pending';
    if (in_array($status, ['Approved', 'Scheduled'], true)) {
        return '<span class="badge badge-success">Approved / Done</span>';
    }
    if ($status === 'Rejected') {
        return '<span class="badge badge-danger">Rejected</span>';
    }
    if (in_array($status, ['Shipped', 'Completed', 'Shipping Already Accepted', 'Ready for Delivery'], true)) {
        return '<span class="badge badge-success">Delivered / Shipped</span>';
    }

    $refDate = !empty($req['target_date']) ? $req['target_date'] : (!empty($req['pickup_date']) ? $req['pickup_date'] : null);
    if (!empty($refDate)) {
        $targetDt = substr((string)$refDate, 0, 10) . ' 23:59:59';
    } else {
        $days = (($req['priority'] ?? '') === 'Rush') ? 1 : 3;
        $targetDt = date('Y-m-d 23:59:59', strtotime((string)$req['created_at'] . " + {$days} days"));
    }

    return '<span class="live-countdown" data-target="' . htmlspecialchars($targetDt, ENT_QUOTES, 'UTF-8') . '">...</span>';
}

// Downloadable CSV form templates for Excel / CSV import
if (isset($_GET['action']) && $_GET['action'] === 'download_inventory_template') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="bicutan_inventory_import_template.csv"');
    echo "\xEF\xBB\xBF";
    $out = fopen('php://output', 'w');
    fputcsv($out, ['InventoryItemID', 'InventoryItemDescription', 'InventoryCategoryID']);
    fputcsv($out, ['2001', 'BOND PAPER SHORT 70GSM 8.5X11', '2']);
    fputcsv($out, ['2002', 'BOOKPAPER 50# 25X38 70GSM', '2']);
    fclose($out);
    exit;
}

if (isset($_GET['action']) && $_GET['action'] === 'download_customer_template') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="bicutan_customer_import_template.csv"');
    echo "\xEF\xBB\xBF";
    $out = fopen('php://output', 'w');
    fputcsv($out, ['CustomerID', 'CustomerName']);
    fputcsv($out, ['6001', 'BICUTAN SAMPLE PRINTING CORP.']);
    fputcsv($out, ['6002', 'BICUTAN SAMPLE TRADING INC.']);
    fclose($out);
    exit;
}

// Notification seen actions
if (isset($_POST['action']) && in_array($_POST['action'], ['mark_seen', 'dismiss_notification'], true)) {
    $notifId = (int)($_POST['notif_id'] ?? 0);
    if ($notifId > 0 && function_exists('markNotificationSeen')) {
        markNotificationSeen($pdo, $notifId);
    }
    header('Location: ?tab=' . urlencode($tab));
    exit;
}

if (isset($_POST['action']) && $_POST['action'] === 'mark_all_seen') {
    if (function_exists('markAllNotificationsSeen')) {
        markAllNotificationsSeen($pdo, $bicutanBranchId, $currentUserId);
    }
    header('Location: ?tab=' . urlencode($tab));
    exit;
}

// 3-Stage Shipping transitions
if (isset($_GET['action']) && $_GET['action'] === 'schedule_request') {
    $reqId = (int)($_GET['id'] ?? 0);
    $activeUser = (string)($_SESSION['full_name'] ?? $_SESSION['name'] ?? $_SESSION['username'] ?? 'Bicutan User');
    $stmt = $pdo->prepare(
        "UPDATE dbo.stock_requests
         SET status = 'Scheduled', confirmed_by = :u, updated_at = SYSDATETIME()
         WHERE id = :id AND status IN ('Approved', 'Ready for Delivery')"
    );
    $stmt->execute([':u' => $activeUser, ':id' => $reqId]);
    header("Location: {$self}?tab=tracking&msg=req_scheduled");
    exit;
}

if (isset($_GET['action']) && $_GET['action'] === 'ship_request') {
    $reqId = (int)($_GET['id'] ?? 0);
    $activeUser = (string)($_SESSION['full_name'] ?? $_SESSION['name'] ?? $_SESSION['username'] ?? 'Bicutan User');
    $stmt = $pdo->prepare(
        "UPDATE dbo.stock_requests
         SET status = 'Shipped', shipped_by = :u, updated_at = SYSDATETIME()
         WHERE id = :id AND status = 'Scheduled'"
    );
    $stmt->execute([':u' => $activeUser, ':id' => $reqId]);
    header("Location: {$self}?tab=tracking&msg=req_shipped");
    exit;
}

// Approve / Reject Queue Requests
if (isset($_POST['action']) && in_array($_POST['action'], ['approve_request', 'reject_request'], true)) {
    if (!hash_equals((string)$_SESSION['csrf_token'], (string)($_POST['csrf_token'] ?? ''))) {
        die('Invalid CSRF token.');
    }

    $reqId  = (int)($_POST['req_id'] ?? 0);
    $reason = trim((string)($_POST['rejection_reason'] ?? ''));

    if ($_POST['action'] === 'reject_request' && $reason === '') {
        header('Location: ?tab=queues&msg=missing_reject_reason');
        exit;
    }

    $reqStmt = $pdo->prepare('SELECT * FROM dbo.stock_requests WHERE id = :id');
    $reqStmt->execute([':id' => $reqId]);
    $reqRow = $reqStmt->fetch(PDO::FETCH_ASSOC);

    if ($reqRow) {
        $pdo->beginTransaction();
        try {
            $newStatus = ($_POST['action'] === 'approve_request') ? 'Approved' : 'Rejected';
            $actorName = (string)($_SESSION['full_name'] ?? $_SESSION['name'] ?? $_SESSION['username'] ?? 'Bicutan User');
            $actorRole = (string)($_SESSION['role'] ?? $_SESSION['role_name'] ?? 'Operations');

            if ($newStatus === 'Approved') {
                $upd = $pdo->prepare(
                    "UPDATE dbo.stock_requests
                     SET status = 'Approved',
                         approved_by = :ab,
                         is_locked = 1,
                         accepted_by_branch_id = :abid,
                         accepted_by_branch_name = 'Bicutan',
                         accepted_by_role = :arole,
                         accepted_at = SYSDATETIME(),
                         rejection_reason = NULL,
                         updated_at = SYSDATETIME()
                     WHERE id = :id"
                );
                $upd->execute([
                    ':ab'    => $actorName,
                    ':abid'  => $bicutanBranchId,
                    ':arole' => $actorRole,
                    ':id'    => $reqId,
                ]);
            } else {
                $upd = $pdo->prepare(
                    "UPDATE dbo.stock_requests
                     SET status = 'Rejected',
                         rejection_reason = :reason,
                         updated_at = SYSDATETIME()
                     WHERE id = :id"
                );
                $upd->execute([
                    ':reason' => substr($reason, 0, 495),
                    ':id'     => $reqId,
                ]);
            }

            $targetItemId = (int)($reqRow['item_id'] ?? 0);
            $reqQty       = max(0, (int)($reqRow['quantity'] ?? 0));
            if ($newStatus === 'Approved' && $targetItemId > 0 && $reqQty > 0 && function_exists('deductItemStockSafely')) {
                deductItemStockSafely($pdo, $targetItemId, $reqQty);
                logBicutanTx($pdo, 'DEDUCTED_STOCK', $reqId, "Approved request #{$reqId} by {$actorName} (Qty: {$reqQty})", -$reqQty);
            }

            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('Bicutan queue action error: ' . $e->getMessage());
        }
    }

    header('Location: ?tab=queues&msg=' . ($_POST['action'] === 'approve_request' ? 'request_approved' : 'request_rejected'));
    exit;
}

if (isset($_POST['action']) && $_POST['action'] === 'bulk_approve') {
    $refTab = $_POST['tab'] ?? 'queues';
    $activeUser = (string)($_SESSION['full_name'] ?? $_SESSION['name'] ?? $_SESSION['username'] ?? 'Bicutan User');
    $ids = $_POST['request_ids'] ?? [];
    if (is_array($ids) && !empty($ids)) {
        foreach ($ids as $rawId) {
            $reqId = (int)$rawId;
            $pdo->beginTransaction();
            try {
                $reqStmt = $pdo->prepare("SELECT * FROM dbo.stock_requests WITH (UPDLOCK, ROWLOCK) WHERE id = :id AND status = 'Pending'");
                $reqStmt->execute([':id' => $reqId]);
                $reqRow = $reqStmt->fetch(PDO::FETCH_ASSOC);
                if ($reqRow) {
                    $upd = $pdo->prepare(
                        "UPDATE dbo.stock_requests
                         SET status = 'Approved', approved_by = :ab, updated_at = SYSDATETIME()
                         WHERE id = :id"
                    );
                    $upd->execute([':ab' => $activeUser, ':id' => $reqId]);
                    $targetItemId = (int)($reqRow['item_id'] ?? 0);
                    $reqQty = max(0, (int)($reqRow['quantity'] ?? 0));
                    if ($targetItemId > 0 && $reqQty > 0 && function_exists('deductItemStockSafely')) {
                        deductItemStockSafely($pdo, $targetItemId, $reqQty);
                        logBicutanTx($pdo, 'DEDUCTED_STOCK', $reqId, "Bulk approved request #{$reqId} by {$activeUser}", -$reqQty);
                    }
                }
                $pdo->commit();
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
            }
        }
    }
    header("Location: {$self}?tab={$refTab}&msg=bulk_approved");
    exit;
}

// Categories, Sizes & Markings CRUD
foreach (['add_category' => ['dbo.categories', 'category_name', 'cat_added'], 'add_size' => ['dbo.sizes', 'size_name', 'size_added'], 'add_marking' => ['dbo.markings', 'marking_name', 'marking_added']] as $act => [$tbl, $field, $mCode]) {
    if (isset($_POST['action']) && $_POST['action'] === $act) {
        $val = trim((string)($_POST[$field] ?? ''));
        if ($val !== '') {
            $stmt = $pdo->prepare("IF NOT EXISTS (SELECT 1 FROM {$tbl} WHERE name = :n) INSERT INTO {$tbl} (name) VALUES (:n)");
            $stmt->execute([':n' => $val]);
        }
        header("Location: {$self}?tab=markings&msg={$mCode}");
        exit;
    }
}

foreach (['delete_category' => ['dbo.categories', 'cat_deleted'], 'delete_size' => ['dbo.sizes', 'size_deleted'], 'delete_marking' => ['dbo.markings', 'marking_deleted']] as $act => [$tbl, $mCode]) {
    if (isset($_GET['action']) && $_GET['action'] === $act) {
        $stmt = $pdo->prepare("DELETE FROM {$tbl} WHERE id = :id");
        $stmt->execute([':id' => (int)$_GET['id']]);
        header("Location: {$self}?tab=markings&msg={$mCode}");
        exit;
    }
}

// Item Create / Update / Delete (Schema-safe for dbo.items)
if (isset($_POST['action']) && $_POST['action'] === 'create_item') {
    $itemName = trim((string)($_POST['item_name'] ?? ''));
    $category = trim((string)($_POST['category'] ?? 'General'));
    $size     = trim((string)($_POST['size'] ?? 'Standard'));
    $isRoll   = isset($_POST['is_roll']) ? 1 : 0;
    $rollLen  = ($isRoll && ($_POST['roll_length'] ?? '') !== '') ? (float)$_POST['roll_length'] : null;
    $qty      = (int)($_POST['quantity'] ?? 0);
    $sku      = generateBicutanSKU($pdo);
    $actor    = (string)($_SESSION['full_name'] ?? $_SESSION['name'] ?? $_SESSION['username'] ?? 'Bicutan User');

    if ($category !== '') {
        $pdo->prepare('IF NOT EXISTS (SELECT 1 FROM dbo.categories WHERE name = :n) INSERT INTO dbo.categories (name) VALUES (:n)')->execute([':n' => $category]);
    }
    if ($size !== '') {
        $pdo->prepare('IF NOT EXISTS (SELECT 1 FROM dbo.sizes WHERE name = :n) INSERT INTO dbo.sizes (name) VALUES (:n)')->execute([':n' => $size]);
    }

    $categoryId = null;
    if ($hasCategoryIdCol && $category !== '') {
        $catStmt = $pdo->prepare('SELECT TOP (1) id FROM dbo.categories WHERE LOWER(name) = LOWER(:n)');
        $catStmt->execute([':n' => $category]);
        $foundCatId = $catStmt->fetchColumn();
        $categoryId = $foundCatId !== false ? (int)$foundCatId : null;
    }

    $cols = ['item_name', 'sku', 'quantity', 'branch_id'];
    $vals = [':name', ':sku', ':qty', ':bid'];
    $params = [
        ':name' => $itemName,
        ':sku'  => $sku,
        ':qty'  => $qty,
        ':bid'  => $bicutanBranchId,
    ];

    if ($hasCategoryIdCol) {
        $cols[] = 'category_id';
        $vals[] = ':cat_id';
        $params[':cat_id'] = $categoryId;
    }
    if ($hasItemCategoryCol) {
        $cols[] = '[category]';
        $vals[] = ':cat';
        $params[':cat'] = $category;
    }
    if ($hasItemSizeCol) {
        $cols[] = '[size]';
        $vals[] = ':sz';
        $params[':sz'] = $size;
    }
    if ($hasIsRollCol) {
        $cols[] = 'is_roll';
        $vals[] = ':roll';
        $params[':roll'] = $isRoll;
    }
    if ($hasRollLenCol) {
        $cols[] = 'roll_length';
        $vals[] = ':len';
        $params[':len'] = $rollLen;
    }
    if ($hasPriceCol) {
        $cols[] = 'price';
        $vals[] = '0.00';
    }
    if ($hasUpdatedAtCol) {
        $cols[] = 'updated_at';
        $vals[] = 'SYSDATETIME()';
    }

    $sql = 'INSERT INTO dbo.items (' . implode(', ', $cols) . ') VALUES (' . implode(', ', $vals) . ')';
    $pdo->prepare($sql)->execute($params);
    $newId = (int)$pdo->lastInsertId();

    if ($newId > 0 && function_exists('checkAndNotifyLowStock')) {
        checkAndNotifyLowStock($pdo, $newId);
    }
    if ($qty > 0) {
        logBicutanTx($pdo, 'ADDED_STOCK', $newId, "Added item {$itemName} ({$sku}) qty {$qty} by {$actor}", $qty);
    }
    header("Location: {$self}?tab=inventory&msg=item_added");
    exit;
}

if (isset($_POST['action']) && $_POST['action'] === 'update_item') {
    $id       = (int)($_POST['id'] ?? 0);
    $itemName = trim((string)($_POST['item_name'] ?? ''));
    $category = trim((string)($_POST['category'] ?? 'General'));
    $size     = trim((string)($_POST['size'] ?? 'Standard'));
    $isRoll   = isset($_POST['is_roll']) ? 1 : 0;
    $rollLen  = ($isRoll && ($_POST['roll_length'] ?? '') !== '') ? (float)$_POST['roll_length'] : null;
    $qty      = max(0, (int)($_POST['quantity'] ?? 0));
    $actor    = (string)($_SESSION['full_name'] ?? $_SESSION['name'] ?? $_SESSION['username'] ?? 'Bicutan User');

    $oldStmt = $pdo->prepare('SELECT quantity FROM dbo.items WHERE id = :old_id');
    $oldStmt->execute([':old_id' => $id]);
    $oldQty = (int)$oldStmt->fetchColumn();

    $categoryId = null;
    if ($hasCategoryIdCol && $category !== '') {
        $insCat = $pdo->prepare(
            'IF NOT EXISTS (SELECT 1 FROM dbo.categories WHERE LOWER(name) = LOWER(:cat_chk))
             INSERT INTO dbo.categories (name) VALUES (:cat_ins)'
        );
        $insCat->execute([
            ':cat_chk' => $category,
            ':cat_ins' => $category,
        ]);

        $catStmt = $pdo->prepare('SELECT TOP (1) id FROM dbo.categories WHERE LOWER(name) = LOWER(:cat_sel)');
        $catStmt->execute([':cat_sel' => $category]);
        $foundCatId = $catStmt->fetchColumn();
        $categoryId = $foundCatId !== false ? (int)$foundCatId : null;
    }

    $sets   = [];
    $params = [];

    $sets[]            = 'item_name = :u_name';
    $params[':u_name'] = $itemName;

    $sets[]           = 'quantity = :u_qty';
    $params[':u_qty'] = $qty;

    if ($hasCategoryIdCol) {
        $sets[]               = 'category_id = :u_cat_id';
        $params[':u_cat_id'] = $categoryId;
    }
    if ($hasItemCategoryCol) {
        $sets[]           = '[category] = :u_cat';
        $params[':u_cat'] = $category;
    }
    if ($hasItemSizeCol) {
        $sets[]          = '[size] = :u_sz';
        $params[':u_sz'] = $size;
    }
    if ($hasIsRollCol) {
        $sets[]            = 'is_roll = :u_roll';
        $params[':u_roll'] = $isRoll;
    }
    if ($hasRollLenCol) {
        $sets[]           = 'roll_length = :u_len';
        $params[':u_len'] = $rollLen;
    }
    if ($hasUpdatedAtCol) {
        $sets[] = 'updated_at = SYSDATETIME()';
    }

    $params[':u_id'] = $id;
    $sql = 'UPDATE dbo.items SET ' . implode(', ', $sets) . ' WHERE id = :u_id';
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);

    if (function_exists('checkAndNotifyLowStock')) {
        checkAndNotifyLowStock($pdo, $id);
    }
    if ($oldQty !== $qty) {
        $diff = $qty - $oldQty;
        logBicutanTx($pdo, $diff > 0 ? 'ADDED_STOCK' : 'DEDUCTED_STOCK', $id, "Updated item {$itemName} from {$oldQty} to {$qty} by {$actor}", $diff);
    }
    header("Location: {$self}?tab=inventory&msg=item_updated");
    exit;
}

if (isset($_GET['action']) && $_GET['action'] === 'delete_item') {
    $stmt = $pdo->prepare('DELETE FROM dbo.items WHERE id = :id');
    $stmt->execute([':id' => (int)$_GET['id']]);
    header("Location: {$self}?tab=inventory&msg=item_deleted");
    exit;
}

$catalogResult = null;
if (function_exists('handleCatalogImportAndAdd')) {
    $catalogResult = handleCatalogImportAndAdd($pdo, $bicutanBranchId, 'Bicutan');
} elseif (function_exists('handleCatalogPostAction')) {
    $catalogResult = handleCatalogPostAction($pdo, 'Bicutan');
}
if ($catalogResult !== null) {
    $catAct = strtolower(trim((string)($_POST['catalog_action'] ?? '')));
    $isItemCat = in_array($catAct, ['add_single_item', 'import_items_excel', 'add_inventory_item', 'import_inventory_file', 'add_item_single', 'import_inventory'], true)
        || !empty($_FILES['inventory_import_file']['tmp_name'])
        || !empty($_FILES['item_excel']['tmp_name']);
    $redirectTab = $isItemCat ? 'inventory' : 'history';
    header("Location: ?tab={$redirectTab}&msg=" . urlencode($catalogResult));
    exit;
}

if (isset($_GET['action']) && $_GET['action'] === 'export_csv') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="bicutan_transactions_backup_' . date('Y-m-d') . '.csv"');
    $out = fopen('php://output', 'w');
    fputcsv($out, ['Batch Ref', 'Company', 'SKU', 'Item Name', 'Qty', 'Status', 'Created At', 'Requested By', 'Marking', 'c/o']);
    $rows = $pdo->query("
        SELECT r.*, c.company_name, COALESCE(i.item_name, r.paper_item_name, 'Special Cut') AS item_name, COALESCE(i.sku, 'SPECIAL') AS sku
        FROM dbo.stock_requests r
        LEFT JOIN dbo.companies c ON r.company_id = c.id
        LEFT JOIN dbo.items i ON r.item_id = i.id
        ORDER BY r.id DESC
    ")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as $r) {
        fputcsv($out, [$r['batch_reference'] ?? '', $r['company_name'] ?? 'N/A', $r['sku'], $r['item_name'], $r['quantity'], $r['status'], $r['created_at'], $r['requested_by'], $r['marking'] ?? '', $r['care_of'] ?? '']);
    }
    fclose($out);
    exit;
}

if (isset($_GET['action']) && $_GET['action'] === 'export_shipping_excel') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="Bicutan_Shipping_Report_' . date('Y_m_d') . '.csv"');
    $out = fopen('php://output', 'w');
    fputcsv($out, ['Tracking ID', 'SKU', 'Item Name', 'Qty', 'Company', 'Status', 'Updated At']);
    $rows = $pdo->query("
        SELECT r.id, r.quantity, r.status, r.updated_at, c.company_name,
               COALESCE(i.item_name, r.paper_item_name, 'Special Cut') AS item_name,
               COALESCE(i.sku, 'SPECIAL') AS sku
        FROM dbo.stock_requests r
        LEFT JOIN dbo.companies c ON r.company_id = c.id
        LEFT JOIN dbo.items i ON r.item_id = i.id
        WHERE r.status IN ('Shipped', 'Shipping Already Accepted', 'Approved', 'Completed')
        ORDER BY r.updated_at DESC
    ")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as $r) {
        fputcsv($out, ['#TRK-' . $r['id'], $r['sku'], $r['item_name'], $r['quantity'], $r['company_name'] ?? 'N/A', $r['status'], $r['updated_at']]);
    }
    fclose($out);
    exit;
}

$categories      = $pdo->query('SELECT * FROM dbo.categories ORDER BY name ASC')->fetchAll(PDO::FETCH_ASSOC);
$sizes_list      = $pdo->query('SELECT * FROM dbo.sizes ORDER BY name ASC')->fetchAll(PDO::FETCH_ASSOC);
$markings_list   = $pdo->query('SELECT * FROM dbo.markings ORDER BY name ASC')->fetchAll(PDO::FETCH_ASSOC);
$companies_list  = $pdo->query('SELECT * FROM dbo.companies ORDER BY company_name ASC')->fetchAll(PDO::FETCH_ASSOC);
$allBranchesList = $pdo->query('SELECT id, name FROM dbo.branches ORDER BY name ASC')->fetchAll(PDO::FETCH_ASSOC);

$filterBranchId = isset($_GET['filter_branch_id']) && $_GET['filter_branch_id'] !== '' ? (int)$_GET['filter_branch_id'] : 0;
if ($filterBranchId > 0) {
    $itStmt = $pdo->prepare('SELECT * FROM dbo.items WHERE branch_id = :bid ORDER BY id DESC');
    $itStmt->execute([':bid' => $filterBranchId]);
    $items = $itStmt->fetchAll(PDO::FETCH_ASSOC);
} else {
    $items = $pdo->query('SELECT * FROM dbo.items ORDER BY id DESC')->fetchAll(PDO::FETCH_ASSOC);
}

if ($search_query !== '') {
    $items = array_values(array_filter($items, static function (array $row) use ($search_query): bool {
        $needle = mb_strtolower($search_query);
        return mb_strpos(mb_strtolower((string)($row['item_name'] ?? '')), $needle) !== false
            || mb_strpos(mb_strtolower((string)($row['sku'] ?? '')), $needle) !== false;
    }));
}

$itemNameLookup = [];
foreach ($items as $itRow) {
    $itemNameLookup[(int)$itRow['id']] = (string)$itRow['item_name'];
}

if (isset($_POST['action']) && in_array($_POST['action'], ['submit_bicutan_request', 'submit_bulk_request'], true)) {
    if (!hash_equals((string)$_SESSION['csrf_token'], (string)($_POST['csrf_token'] ?? ''))) {
        die('Invalid CSRF token.');
    }

    $requested_by   = (string)($_SESSION['full_name'] ?? $_SESSION['name'] ?? $_SESSION['username'] ?? 'Bicutan Hub User');
    $company_id     = isset($_POST['company_id']) && $_POST['company_id'] !== '' ? (int)$_POST['company_id'] : 0;
    $new_company    = isset($_POST['new_company']) ? trim((string)$_POST['new_company']) : '';
    $priority       = isset($_POST['priority']) ? (string)$_POST['priority'] : 'Willing to Wait';
    $target_date    = !empty($_POST['target_date']) ? (string)$_POST['target_date'] : date('Y-m-d', strtotime('+7 days'));
    $purpose        = 'Direct Request from Bicutan Hub';
    $global_marking = trim((string)($_POST['global_marking'] ?? 'Standard Batch'));

    $req_types   = $_POST['request_types'] ?? ['STANDARD'];
    $item_ids    = $_POST['item_ids'] ?? [];
    $paper_names = $_POST['paper_names'] ?? [];
    $cut_sizes   = $_POST['cut_sizes'] ?? [];
    $widths      = $_POST['widths'] ?? [];
    $heights     = $_POST['heights'] ?? [];
    $units       = $_POST['units'] ?? [];
    $quantities  = $_POST['quantities'] ?? [1];

    $pdo->beginTransaction();
    try {
        if ($company_id === 0 && $new_company !== '') {
            $chk_stmt = $pdo->prepare('SELECT TOP (1) id FROM dbo.companies WHERE LOWER(company_name) = LOWER(:company_name)');
            $chk_stmt->execute([':company_name' => $new_company]);
            $existingId = $chk_stmt->fetchColumn();
            if ($existingId !== false) {
                $company_id = (int)$existingId;
            } else {
                $ins_comp = $pdo->prepare('INSERT INTO dbo.companies (company_name, branch_id, created_by) VALUES (:cname, :bid, :cby)');
                $ins_comp->execute([':cname' => $new_company, ':bid' => $bicutanBranchId, ':cby' => $requested_by]);
                $company_id = (int)($pdo->lastInsertId() ?: 0);
                if ($company_id <= 0) {
                    $chk_stmt->execute([':company_name' => $new_company]);
                    $company_id = (int)($chk_stmt->fetchColumn() ?: 0);
                }
            }
        }

        $batch_ref = 'REQ-BCT-' . strtoupper(substr(uniqid(), -6)) . '-' . date('ymd');
        $pdo->prepare(
            "INSERT INTO dbo.request_transactions (batch_reference, company_id, requested_by, priority, target_date, status)
             VALUES (:bref, :cid, :by, :prio, :td, 'Pending')"
        )->execute([
            ':bref' => $batch_ref,
            ':cid'  => $company_id > 0 ? $company_id : null,
            ':by'   => $requested_by,
            ':prio' => $priority,
            ':td'   => $target_date,
        ]);

        $hasBranchCol = $pdo->query("SELECT COL_LENGTH('dbo.stock_requests', 'branch')")->fetchColumn() !== null;
        $reqCols = [
            'item_id', 'requested_by', 'company_id', 'branch_id', 'quantity', 'purpose',
            'priority', 'target_date', 'status', 'batch_reference', 'request_type',
            'paper_item_name', 'special_cut_size', 'width', 'height', 'unit',
            'marking', 'care_of', 'receiving_status', 'created_at', 'updated_at',
        ];
        $reqVals = [
            ':item_id', ':requested_by', ':company_id', ':branch_id', ':quantity', ':purpose',
            ':priority', ':target_date', "'Pending'", ':batch_reference', ':request_type',
            ':paper_item_name', ':special_cut_size', ':width', ':height', ':unit',
            ':marking', ':care_of', "'For Receiving'", 'SYSDATETIME()', 'SYSDATETIME()',
        ];
        if ($hasBranchCol) {
            $reqCols[] = 'branch';
            $reqVals[] = "'Bicutan'";
        }

        $stmt = $pdo->prepare(
            'INSERT INTO dbo.stock_requests (' . implode(', ', $reqCols) . ') VALUES (' . implode(', ', $reqVals) . ')'
        );

        $shortageWarnings = [];
        $success_count = 0;

        for ($i = 0, $n = count($quantities); $i < $n; $i++) {
            $r_type = strtoupper(trim((string)($req_types[$i] ?? 'STANDARD')));
            $qty    = max(1, (int)($quantities[$i] ?? 1));
            $iid    = ($r_type === 'STANDARD') ? (int)($item_ids[$i] ?? 0) : 0;
            $label  = ($r_type === 'STANDARD') ? ($itemNameLookup[$iid] ?? "Item #{$iid}") : trim((string)($paper_names[$i] ?? 'Special Cut'));

            $stmt->execute([
                ':item_id'          => ($r_type === 'STANDARD' && $iid > 0) ? $iid : null,
                ':requested_by'     => $requested_by,
                ':company_id'       => $company_id > 0 ? $company_id : null,
                ':branch_id'        => $bicutanBranchId,
                ':quantity'         => $qty,
                ':purpose'          => $purpose,
                ':priority'         => $priority,
                ':target_date'      => $target_date,
                ':batch_reference'  => $batch_ref,
                ':request_type'     => $r_type,
                ':paper_item_name'  => ($r_type === 'SPECIAL') ? trim((string)($paper_names[$i] ?? '')) : null,
                ':special_cut_size' => ($r_type === 'SPECIAL') ? trim((string)($cut_sizes[$i] ?? '')) : null,
                ':width'            => ($r_type === 'SPECIAL' && !empty($widths[$i])) ? (float)$widths[$i] : null,
                ':height'           => ($r_type === 'SPECIAL' && !empty($heights[$i])) ? (float)$heights[$i] : null,
                ':unit'             => ($r_type === 'SPECIAL') ? trim((string)($units[$i] ?? '')) : null,
                ':marking'          => $global_marking,
                ':care_of'          => $requested_by,
            ]);

            $newReqId = (int)($pdo->lastInsertId() ?: 0);
            if ($r_type === 'STANDARD' && $iid > 0 && function_exists('deductItemStockSafely')) {
                deductItemStockSafely($pdo, $iid, $qty);
            }
            if (function_exists('processShortfallAndAutoTransfer') && $r_type === 'STANDARD' && $iid > 0) {
                $shortInfo = processShortfallAndAutoTransfer($pdo, $bicutanBranchId, $iid, $qty, $newReqId, $company_id, $requested_by, $priority, $target_date, $global_marking, $requested_by);
                if (!empty($shortInfo['is_short'])) {
                    $shortageWarnings[] = "{$label}: Bicutan stock was {$shortInfo['local_qty']} (short by {$shortInfo['shortfall']}).";
                }
            }
            $success_count++;
        }

        if ($success_count > 0) {
            $pdo->commit();
            if (!empty($shortageWarnings)) {
                $_SESSION['flash_shortage_warnings'] = $shortageWarnings;
            }
            header('Location: ?tab=queues&msg=req_created');
            exit;
        }
        $pdo->rollBack();
        header('Location: ?tab=inventory&msg=empty_request');
        exit;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('Bicutan request error: ' . $e->getMessage());
        header('Location: ?tab=inventory&msg=error_request');
        exit;
    }
}

$queue_requests = $pdo->query("
    SELECT r.*, c.company_name,
           COALESCE(sb.name, b.name, 'Bicutan') AS branch_name,
           COALESCE(sb.name, b.name, 'Bicutan') AS source_branch_name,
           COALESCE(i.item_name, r.paper_item_name, 'Special Cut Item') AS item_name,
           COALESCE(i.sku, 'SPECIAL') AS sku,
           COALESCE(i.quantity, 0) AS available_stock
    FROM dbo.stock_requests r
    LEFT JOIN dbo.items i ON r.item_id = i.id
    LEFT JOIN dbo.companies c ON r.company_id = c.id
    LEFT JOIN dbo.branches sb ON r.source_branch_id = sb.id
    LEFT JOIN dbo.branches b ON r.branch_id = b.id
    WHERE r.status = 'Pending'
    ORDER BY CASE r.priority WHEN 'Rush' THEN 1 WHEN '2-3 Days' THEN 2 ELSE 3 END, r.id ASC
")->fetchAll(PDO::FETCH_ASSOC);

$queues_data = $queue_requests;

$production_data = $pdo->query("
    SELECT r.*, c.company_name,
           COALESCE(sb.name, b.name, 'Bicutan') AS source_branch_name,
           COALESCE(i.item_name, r.paper_item_name, 'Paper Item') AS item_name,
           COALESCE(i.sku, 'PROD') AS sku
    FROM dbo.stock_requests r
    LEFT JOIN dbo.companies c ON r.company_id = c.id
    LEFT JOIN dbo.items i ON r.item_id = i.id
    LEFT JOIN dbo.branches sb ON r.source_branch_id = sb.id
    LEFT JOIN dbo.branches b ON r.branch_id = b.id
    WHERE r.request_type = 'FOR_PRODUCTION' OR r.production_status IN ('For Production', 'Ready for Delivery')
    ORDER BY r.created_at DESC
")->fetchAll(PDO::FETCH_ASSOC);

$catCond  = $hasItemCategoryCol ? " OR i.category LIKE '%Special Cut%'" : '';
$sizeCond = $hasItemSizeCol     ? " OR i.size LIKE '%Special Cut%'" : '';

$special_cut_orders = $pdo->query("
    SELECT r.*, c.company_name,
           COALESCE(sb.name, b.name, 'Bicutan') AS branch,
           COALESCE(i.item_name, r.paper_item_name, 'Special Cut Item') AS item_name,
           COALESCE(i.sku, 'SPECIAL') AS sku,
           COALESCE(i.quantity, 0) AS available_stock
    FROM dbo.stock_requests r
    LEFT JOIN dbo.items i ON r.item_id = i.id
    LEFT JOIN dbo.companies c ON r.company_id = c.id
    LEFT JOIN dbo.branches sb ON r.source_branch_id = sb.id
    LEFT JOIN dbo.branches b ON r.branch_id = b.id
    WHERE r.request_type = 'SPECIAL'{$catCond}{$sizeCond} OR r.purpose LIKE '%Special Cut%'
    ORDER BY r.id DESC
")->fetchAll(PDO::FETCH_ASSOC);

$q_company = (string)($_GET['q_company'] ?? '');
$q_status  = (string)($_GET['q_status'] ?? '');
$q_search  = trim((string)($_GET['q_search'] ?? ''));
$q_page    = max(1, (int)($_GET['q_page'] ?? 1));
$q_limit   = 15;
$q_offset  = ($q_page - 1) * $q_limit;

$whereSql = ' WHERE 1=1';
$qParams = [];
if ($q_company !== '') { $whereSql .= ' AND r.company_id = :cid'; $qParams[':cid'] = (int)$q_company; }
if ($q_status !== '') { $whereSql .= ' AND r.status = :st'; $qParams[':st'] = $q_status; }
if ($q_search !== '') {
    $whereSql .= ' AND (c.company_name LIKE :s1 OR r.batch_reference LIKE :s2 OR i.item_name LIKE :s3 OR r.paper_item_name LIKE :s4)';
    $like = '%' . $q_search . '%';
    $qParams[':s1'] = $like; $qParams[':s2'] = $like; $qParams[':s3'] = $like; $qParams[':s4'] = $like;
}

$cStmt = $pdo->prepare("SELECT COUNT(*) FROM dbo.stock_requests r LEFT JOIN dbo.companies c ON r.company_id = c.id LEFT JOIN dbo.items i ON r.item_id = i.id {$whereSql}");
$cStmt->execute($qParams);
$total_queries_pages = max(1, (int)ceil(((int)$cStmt->fetchColumn()) / $q_limit));

$rStmt = $pdo->prepare("
    SELECT r.*, c.company_name,
           COALESCE(i.item_name, r.paper_item_name, 'Special Cut') AS item_name,
           COALESCE(i.sku, 'SPECIAL') AS sku
    FROM dbo.stock_requests r
    LEFT JOIN dbo.companies c ON r.company_id = c.id
    LEFT JOIN dbo.items i ON r.item_id = i.id
    {$whereSql}
    ORDER BY r.id DESC
    OFFSET :off ROWS FETCH NEXT :lim ROWS ONLY
");
foreach ($qParams as $k => $v) {
    $rStmt->bindValue($k, $v, is_int($v) ? PDO::PARAM_INT : PDO::PARAM_STR);
}
$rStmt->bindValue(':off', $q_offset, PDO::PARAM_INT);
$rStmt->bindValue(':lim', $q_limit, PDO::PARAM_INT);
$rStmt->execute();
$query_results = $rStmt->fetchAll(PDO::FETCH_ASSOC);

$branchNotifications = function_exists('getBranchNotifications') ? getBranchNotifications($pdo, $bicutanBranchId, $currentUserId) : [];
$unseenNotifCount    = function_exists('countUnseenNotifications') ? countUnseenNotifications($branchNotifications) : 0;
$flashWarnings       = $_SESSION['flash_shortage_warnings'] ?? [];
unset($_SESSION['flash_shortage_warnings']);