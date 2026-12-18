<?php
declare(strict_types=1);

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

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
    error_log('Makati DB connection failed: ' . $e->getMessage());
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
    "IF OBJECT_ID('dbo.salespersons', 'U') IS NULL
     CREATE TABLE dbo.salespersons (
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

function logMakatiTx(PDO $pdo, string $type, ?int $refId, string $desc, int $qtyChange = 0): void
{
    try {
        $stmt = $pdo->prepare(
            'INSERT INTO dbo.transaction_logs (transaction_type, reference_id, description, quantity_change)
             VALUES (:tx_t, :tx_r, :tx_d, :tx_q)'
        );
        $stmt->execute([
            ':tx_t' => substr($type, 0, 50),
            ':tx_r' => $refId,
            ':tx_d' => substr($desc, 0, 500),
            ':tx_q' => $qtyChange,
        ]);

        if (function_exists('logSecurityEvent')) {
            logSecurityEvent($pdo, $type, $desc);
        }
    } catch (Throwable $e) {
        error_log('Makati log error: ' . $e->getMessage());
    }
}

$sessionBranch     = strtolower(trim((string)($_SESSION['branch'] ?? '')));
$sessionRole       = strtolower(trim((string)($_SESSION['role'] ?? $_SESSION['role_name'] ?? '')));
$isGlobalAdmin     = in_array($sessionRole, ['admin', 'it support', 'it', 'it supp', 'administrator'], true);
$actorNameForGuard = (string)($_SESSION['full_name'] ?? $_SESSION['name'] ?? $_SESSION['username'] ?? 'Guest');

if (empty($_SESSION['logged_in'])) {
    logMakatiTx($pdo, 'UNAUTHORIZED_ACCESS', null, "Unauthenticated access attempt to Makati module ({$_SERVER['REQUEST_URI']}) from IP " . ($_SERVER['REMOTE_ADDR'] ?? 'unknown'), 0);
    header('Location: makati_login.php');
    exit;
}

if ($sessionBranch !== 'makati' && !$isGlobalAdmin) {
    logMakatiTx($pdo, 'UNAUTHORIZED_ACCESS', null, "Unauthorized branch access to Makati module by {$actorNameForGuard} (Branch: {$sessionBranch}, Role: {$sessionRole})", 0);
    http_response_code(403);
    die("<div style='font-family: sans-serif; padding: 24px; max-width: 540px; margin: 40px auto; background: #fef2f2; color: #991b1b; border: 1px solid #fecaca; border-radius: 10px;'>
            <h3>Access Denied — Makati Branch Only</h3>
            <p>Your account (<strong>" . htmlspecialchars($actorNameForGuard, ENT_QUOTES, 'UTF-8') . "</strong>, branch: <strong>" . htmlspecialchars($sessionBranch ?: 'none', ENT_QUOTES, 'UTF-8') . "</strong>) is not authorized to access the Makati branch module. This attempt has been logged.</p>
         </div>");
}

if ((int)($pdo->query('SELECT COUNT(*) FROM dbo.categories')->fetchColumn() ?? 0) === 0) {
    $pdo->exec("INSERT INTO dbo.categories (name) VALUES ('Copy Paper'), ('Special Paper'), ('Supplies')");
}
if ((int)($pdo->query('SELECT COUNT(*) FROM dbo.sizes')->fetchColumn() ?? 0) === 0) {
    $pdo->exec("INSERT INTO dbo.sizes (name) VALUES ('Standard'), ('Short (8.5 x 11 inches)'), ('Long (8.5 x 13 inches)'), ('A4 (8.27 x 11.69 inches)'), ('Special Cut')");
}
if ((int)($pdo->query('SELECT COUNT(*) FROM dbo.markings')->fetchColumn() ?? 0) === 0) {
    $defaultMarkings = ['Pang-uwi', 'Deliver', 'Pick-up', 'Rolls / Jumbo Roll', 'Bond Paper Roll', 'Special Cut Roll'];
    $seedMark = $pdo->prepare('IF NOT EXISTS (SELECT 1 FROM dbo.markings WHERE name = :mk_chk) INSERT INTO dbo.markings (name) VALUES (:mk_ins)');
    foreach ($defaultMarkings as $m) {
        $seedMark->execute([':mk_chk' => $m, ':mk_ins' => $m]);
    }
}

if ($pdo->query("SELECT COL_LENGTH('dbo.companies', 'shipping_address')")->fetchColumn() === null) {
    $pdo->exec("ALTER TABLE dbo.companies ADD [shipping_address] NVARCHAR(500) NULL");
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
    'scheduled_date'          => 'DATE NULL',
    'pickup_date'             => 'DATE NULL',
    'request_type'            => "NVARCHAR(50) NOT NULL DEFAULT 'STANDARD'",
    'paper_item_name'         => 'NVARCHAR(255) NULL',
    'special_cut_size'        => 'NVARCHAR(100) NULL',
    'width'                   => 'DECIMAL(10,2) NULL',
    'height'                  => 'DECIMAL(10,2) NULL',
    'unit'                    => 'NVARCHAR(50) NULL',
    'marking'                 => 'NVARCHAR(100) NULL',
    'care_of'                 => 'NVARCHAR(255) NULL',
    'remarks'                 => 'NVARCHAR(1000) NULL',
    'shipping_address'        => 'NVARCHAR(500) NULL',
    'delay_reason'            => 'NVARCHAR(500) NULL',
    'redelivery_date'         => 'DATETIME2 NULL',
    'approved_by'             => 'NVARCHAR(255) NULL',
    'confirmed_by'            => 'NVARCHAR(255) NULL',
    'shipped_by'              => 'NVARCHAR(255) NULL',
    'received_by'             => 'NVARCHAR(255) NULL',
    'manifesting_code'        => 'NVARCHAR(100) NULL',
    'received_at'             => 'DATETIME2 NULL',
    'receiving_status'        => "NVARCHAR(50) NOT NULL DEFAULT 'For Receiving'",
    'updated_at'              => 'DATETIME2 NOT NULL DEFAULT SYSDATETIME()',
];
$checkColStmt = $pdo->prepare("SELECT COL_LENGTH('dbo.stock_requests', :col_chk)");
foreach ($columns_to_check as $column => $definition) {
    $checkColStmt->execute([':col_chk' => $column]);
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

$makatiBranchId    = function_exists('getBranchIdByName') ? (int)getBranchIdByName($pdo, 'Makati') : 1;
$canSeeAllBranches = function_exists('canViewAllBranchesInventory') ? (bool)canViewAllBranchesInventory() : $isGlobalAdmin;
$canAcceptStock    = true;
if (function_exists('canAcceptOrRejectBranchStock') && !$isGlobalAdmin && $sessionBranch !== 'makati') {
    $canAcceptStock = canAcceptOrRejectBranchStock() || (function_exists('canApproveOrRejectQueues') && canApproveOrRejectQueues());
}
$isAdminUser       = function_exists('isAdminOnlyRole') ? isAdminOnlyRole() : ($sessionRole === 'admin');
$currentUserId     = isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null;
$activePersonnel   = (string)($_SESSION['full_name'] ?? $_SESSION['name'] ?? $_SESSION['username'] ?? 'Makati Hub User');
$self              = 'makati_front.php';

$msg = isset($_GET['msg']) ? (string)$_GET['msg'] : '';
$tab = isset($_GET['tab']) ? (string)$_GET['tab'] : 'inventory';
if ($tab === 'queries') {
    $tab = 'history';
}
$search_query = isset($_GET['q']) ? trim((string)$_GET['q']) : '';

if ($search_query !== '' && function_exists('logQueryActivity')) {
    logQueryActivity($pdo, 'Makati Inventory', ['q' => $search_query]);
}

function isMakatiProdDoneRow(array $row): bool
{
    $pStat = trim((string)($row['production_status'] ?? ''));
    return in_array($pStat, ['Done & For Delivery', 'Ready for Delivery', 'Completed', 'Delivered'], true);
}

function hasMakatiPendingProduction(PDO $pdo, array $reqRow): bool
{
    $pStat = trim((string)($reqRow['production_status'] ?? ''));
    $rType = strtoupper(trim((string)($reqRow['request_type'] ?? 'STANDARD')));

    $lineNeedsProd = (!isMakatiProdDoneRow($reqRow)) && ($pStat === 'For Production' || $rType === 'SPECIAL');
    if ($lineNeedsProd) {
        return true;
    }

    $batchRef = trim((string)($reqRow['batch_reference'] ?? ''));
    if ($batchRef !== '') {
        $bStmt = $pdo->prepare(
            "SELECT COUNT(*)
             FROM dbo.stock_requests
             WHERE batch_reference = :bref
               AND (production_status = 'For Production' OR request_type = 'SPECIAL')
               AND COALESCE(production_status, '') NOT IN ('Done & For Delivery', 'Ready for Delivery', 'Completed', 'Delivered')
               AND status NOT IN ('Approved', 'Scheduled', 'Shipped', 'Shipping Already Accepted', 'Delayed', 'Completed', 'Delivered', 'Rejected')"
        );
        $bStmt->execute([':bref' => $batchRef]);
        if ((int)$bStmt->fetchColumn() > 0) {
            return true;
        }
    }

    return false;
}

function resolveMakatiOrderStatus(int $availableStock, int $orderedQty, string $baseStatus = 'Pending', string $prodStatus = ''): string
{
    if (in_array($baseStatus, ['Approved', 'Scheduled', 'Shipped', 'Shipping Already Accepted', 'Delayed', 'Completed', 'Delivered', 'Rejected'], true)) {
        return $baseStatus;
    }
    if ($orderedQty > 0 && $availableStock < $orderedQty) {
        return 'Pending & Need More Stocks';
    }
    if (in_array($prodStatus, ['Done & For Delivery', 'Ready for Delivery'], true)) {
        return 'Done & For Delivery';
    }
    return 'Pending';
}

function isReplenishmentOrder(array $req): bool
{
    $rType = strtoupper(trim((string)($req['request_type'] ?? '')));
    if (in_array($rType, ['AUTO_TRANSFER', 'MANUAL_TRANSFER', 'REPLENISHMENT'], true)) {
        return true;
    }
    if (!empty($req['is_auto_transfer']) && (int)$req['is_auto_transfer'] === 1) {
        return true;
    }
    $mk = (string)($req['marking'] ?? '');
    if (stripos($mk, 'Replenishment') !== false) {
        return true;
    }
    $purp = (string)($req['purpose'] ?? '');
    if (stripos($purp, 'Replenishment') !== false) {
        return true;
    }
    return false;
}

function getReplenishmentBadgeHtml(array $req): string
{
    if (!isReplenishmentOrder($req)) {
        return '';
    }
    $rType = strtoupper(trim((string)($req['request_type'] ?? '')));
    $label = ($rType === 'AUTO_TRANSFER') ? 'FOR REPLENISHMENT (AUTO)' : 'FOR REPLENISHMENT';
    return ' <span class="badge badge-replenish">🔁 ' . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . '</span>';
}

function triggerMakatiAutoReplenishmentIfShort(
    PDO $pdo,
    int $branchId,
    int $itemId,
    int $orderedQty,
    int $requestId,
    ?int $companyId,
    string $requestedBy,
    string $priority,
    string $targetDate,
    string $marking,
    string $careOf
): array {
    $stmt = $pdo->prepare('SELECT id, item_name, quantity FROM dbo.items WHERE id = :rep_iid');
    $stmt->execute([':rep_iid' => $itemId]);
    $item = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$item) {
        return ['is_short' => false, 'local_qty' => 0, 'shortfall' => 0];
    }

    $availableQty = (int)($item['quantity'] ?? 0);
    $shortfall    = $orderedQty - $availableQty;

    if ($shortfall <= 0) {
        return ['is_short' => false, 'local_qty' => $availableQty, 'shortfall' => 0];
    }

    if (function_exists('processShortfallAndAutoTransfer')) {
        $info = processShortfallAndAutoTransfer(
            $pdo,
            $branchId,
            $itemId,
            $orderedQty,
            $requestId,
            $companyId,
            $requestedBy,
            $priority,
            $targetDate,
            $marking,
            $careOf
        );
        if (is_array($info)) {
            $info['is_short'] = true;
            $info['local_qty'] = $availableQty;
            $info['shortfall'] = $shortfall;
            return $info;
        }
    }

    return ['is_short' => true, 'local_qty' => $availableQty, 'shortfall' => $shortfall];
}

function generateMakatiSKU(PDO $pdo): string
{
    $maxId  = (int)$pdo->query('SELECT ISNULL(MAX(id), 0) FROM dbo.items WITH (UPDLOCK, HOLDLOCK)')->fetchColumn();
    $nextId = $maxId + 1;
    $check  = $pdo->prepare('SELECT 1 FROM dbo.items WHERE sku = :sku_chk');
    do {
        $sku = 'TRX-' . str_pad((string)$nextId, 6, '0', STR_PAD_LEFT);
        $check->execute([':sku_chk' => $sku]);
        if (!$check->fetchColumn()) {
            return $sku;
        }
        $nextId++;
    } while (true);
}

function getMakatiTimeframeBounds(array $req): array
{
    $createdDate = !empty($req['created_at']) ? substr((string)$req['created_at'], 0, 10) : date('Y-m-d');
    $minDate = max(date('Y-m-d'), $createdDate);

    if (!empty($req['target_date'])) {
        $maxDate = substr((string)$req['target_date'], 0, 10);
    } else {
        $prio = (string)($req['priority'] ?? 'Willing to Wait');
        if ($prio === 'Rush') {
            $maxDate = date('Y-m-d', strtotime($createdDate . ' +1 day'));
        } elseif ($prio === '2-3 Days' || stripos($prio, '2-3') !== false) {
            $maxDate = date('Y-m-d', strtotime($createdDate . ' +3 days'));
        } else {
            $maxDate = date('Y-m-d', strtotime($createdDate . ' +7 days'));
        }
    }

    if ($maxDate < $minDate) {
        $maxDate = $minDate;
    }

    return ['min' => $minDate, 'max' => $maxDate];
}

function getMakatiCountdownBadge(array $req): string
{
    $status = (string)($req['status'] ?? 'Pending');
    if (in_array($status, ['Completed', 'Delivered'], true)) {
        return '<span class="badge badge-success">Delivered / Completed</span>';
    }
    if ($status === 'Rejected') {
        return '<span class="badge badge-danger">Rejected</span>';
    }
    if (in_array($status, ['Ready for Delivery', 'Done & For Delivery'], true)) {
        return '<span class="badge badge-normal">Done &amp; For Delivery</span>';
    }

    $refDate = !empty($req['redelivery_date'])
        ? substr((string)$req['redelivery_date'], 0, 10)
        : (!empty($req['scheduled_date']) ? substr((string)$req['scheduled_date'], 0, 10)
        : (!empty($req['target_date']) ? substr((string)$req['target_date'], 0, 10) : null));

    if (!empty($refDate)) {
        $targetDt = $refDate . ' 23:59:59';
    } else {
        $days = (($req['priority'] ?? '') === 'Rush') ? 1 : 3;
        $targetDt = date('Y-m-d 23:59:59', strtotime((string)$req['created_at'] . " + {$days} days"));
    }

    return '<span class="live-countdown" data-target="' . htmlspecialchars($targetDt, ENT_QUOTES, 'UTF-8') . '">...</span>';
}

function groupRequestsByBatchReference(array $rows, string $fallbackPrefix = '#REQ-'): array
{
    $grouped = [];
    foreach ($rows as $row) {
        $key = !empty($row['batch_reference'])
            ? (string)$row['batch_reference']
            : ($fallbackPrefix . (int)$row['id']);

        $qty = (int)($row['quantity'] ?? 0);

        if (!isset($grouped[$key])) {
            $grouped[$key] = array_merge($row, [
                'batch_ref_display' => !empty($row['batch_reference'])
                    ? (string)$row['batch_reference']
                    : ($fallbackPrefix . (int)$row['id']),
                'items_in_order'    => [],
                'request_ids'       => [],
                'total_qty'         => 0,
            ]);
        }

        $grouped[$key]['request_ids'][] = (int)$row['id'];
        $grouped[$key]['total_qty'] += $qty;
        $grouped[$key]['items_in_order'][] = [
            'id'        => (int)$row['id'],
            'sku'       => (string)($row['sku'] ?? 'N/A'),
            'item_name' => (string)($row['item_name'] ?? 'Item'),
            'quantity'  => $qty,
        ];
    }

    return array_values($grouped);
}

function groupMakatiTrackingOrders(array $rows): array
{
    return groupRequestsByBatchReference($rows, '#TRK-');
}

// Add Company / Customer (with optional shipping_address)
if (isset($_POST['action']) && $_POST['action'] === 'add_company_with_address') {
    if (!hash_equals((string)$_SESSION['csrf_token'], (string)($_POST['csrf_token'] ?? ''))) {
        die('Invalid CSRF token.');
    }
    $cName = trim((string)($_POST['company_name'] ?? ''));
    $extId = (($_POST['external_customer_id'] ?? '') !== '' && ctype_digit((string)$_POST['external_customer_id']))
        ? (int)$_POST['external_customer_id']
        : null;
    $shipAddr = trim((string)($_POST['shipping_address'] ?? ''));

    if ($cName !== '' && $cName !== '.') {
        $chk = $pdo->prepare('SELECT TOP (1) id FROM dbo.companies WHERE LOWER(company_name) = LOWER(:cmp_chk_n)');
        $chk->execute([':cmp_chk_n' => $cName]);
        if ($chk->fetchColumn() !== false) {
            header("Location: {$self}?tab=history&msg=error_duplicate_company");
            exit;
        }
        $ins = $pdo->prepare(
            'INSERT INTO dbo.companies (external_customer_id, company_name, shipping_address, branch_id, created_by)
             VALUES (:cmp_ext, :cmp_nm, :cmp_addr, :cmp_bid, :cmp_by)'
        );
        $ins->execute([
            ':cmp_ext'  => $extId,
            ':cmp_nm'   => substr($cName, 0, 250),
            ':cmp_addr' => $shipAddr !== '' ? substr($shipAddr, 0, 495) : null,
            ':cmp_bid'  => $makatiBranchId,
            ':cmp_by'   => $activePersonnel,
        ]);
        $newCompId = (int)($pdo->lastInsertId() ?: 0);
        logMakatiTx($pdo, 'COMPANY_ADDED', $newCompId > 0 ? $newCompId : null, "Added company '{$cName}' by {$activePersonnel}", 0);
        header("Location: {$self}?tab=history&msg=company_added");
        exit;
    }
    header("Location: {$self}?tab=history&msg=error_empty_company_name");
    exit;
}

// Edit Company / Customer Details (including shipping_address)
if (isset($_POST['action']) && $_POST['action'] === 'update_company_details') {
    if (!hash_equals((string)$_SESSION['csrf_token'], (string)($_POST['csrf_token'] ?? ''))) {
        die('Invalid CSRF token.');
    }
    $compId   = (int)($_POST['company_id'] ?? 0);
    $cName    = trim((string)($_POST['company_name'] ?? ''));
    $extId    = (($_POST['external_customer_id'] ?? '') !== '' && ctype_digit((string)$_POST['external_customer_id']))
        ? (int)$_POST['external_customer_id']
        : null;
    $shipAddr = trim((string)($_POST['shipping_address'] ?? ''));

    if ($compId > 0 && $cName !== '') {
        $updComp = $pdo->prepare(
            'UPDATE dbo.companies
             SET company_name = :upd_cmp_nm,
                 external_customer_id = :upd_cmp_ext,
                 shipping_address = :upd_cmp_addr
             WHERE id = :upd_cmp_id'
        );
        $updComp->execute([
            ':upd_cmp_nm'   => substr($cName, 0, 250),
            ':upd_cmp_ext'  => $extId,
            ':upd_cmp_addr' => $shipAddr !== '' ? substr($shipAddr, 0, 495) : null,
            ':upd_cmp_id'   => $compId,
        ]);

        if ($shipAddr !== '') {
            $syncReq = $pdo->prepare(
                "UPDATE dbo.stock_requests
                 SET shipping_address = :sync_addr, updated_at = SYSDATETIME()
                 WHERE company_id = :sync_cid AND status NOT IN ('Completed', 'Delivered', 'Rejected')"
            );
            $syncReq->execute([
                ':sync_addr' => substr($shipAddr, 0, 495),
                ':sync_cid'  => $compId,
            ]);
        }
        logMakatiTx($pdo, 'COMPANY_UPDATED', $compId, "Updated company #{$compId} ('{$cName}') by {$activePersonnel}", 0);
        header("Location: {$self}?tab=history&msg=company_updated");
        exit;
    }
    header("Location: {$self}?tab=history&msg=error_company_update");
    exit;
}

// Downloadable CSV form templates
if (isset($_GET['action']) && $_GET['action'] === 'download_inventory_template') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="makati_inventory_import_template.csv"');
    echo "\xEF\xBB\xBF";
    $out = fopen('php://output', 'w');
    fputcsv($out, ['InventoryItemID', 'InventoryItemDescription', 'InventoryCategoryID']);
    fputcsv($out, ['2001', 'COPYPAPER CACTUS 8-1/2 X 11, 70 GSM RM', '2']);
    fputcsv($out, ['2002', 'BOOKPAPER 50# 25X38 70GSM', '2']);
    fclose($out);
    exit;
}

if (isset($_GET['action']) && $_GET['action'] === 'download_customer_template') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="makati_customer_import_template.csv"');
    echo "\xEF\xBB\xBF";
    $out = fopen('php://output', 'w');
    fputcsv($out, ['CustomerID', 'CustomerName', 'ShippingAddress']);
    fputcsv($out, ['8317', 'OOCL PHILIPPINES INC.', 'Makati City']);
    fputcsv($out, ['8318', 'OXFORD CYBERNETICS, INC.', '']);
    fclose($out);
    exit;
}

// Notification seen / read / dismiss / mark all seen actions
if (isset($_POST['action']) && in_array($_POST['action'], ['mark_seen', 'mark_read', 'dismiss_notification'], true)) {
    if (!hash_equals((string)$_SESSION['csrf_token'], (string)($_POST['csrf_token'] ?? ''))) {
        die('Invalid CSRF token.');
    }
    $notifId = (int)($_POST['notif_id'] ?? 0);
    if ($notifId > 0) {
        if ($_POST['action'] === 'dismiss_notification') {
            $del = $pdo->prepare('DELETE FROM dbo.branch_notifications WHERE id = :dn_id');
            $del->execute([':dn_id' => $notifId]);
        } else {
            if (function_exists('markNotificationSeen')) {
                markNotificationSeen($pdo, $notifId);
            }
            $updN = $pdo->prepare('UPDATE dbo.branch_notifications SET is_seen = 1, is_read = 1 WHERE id = :mr_id');
            $updN->execute([':mr_id' => $notifId]);
        }
    }
    header("Location: {$self}?tab=" . urlencode($tab));
    exit;
}

if (isset($_POST['action']) && $_POST['action'] === 'mark_all_seen') {
    if (!hash_equals((string)$_SESSION['csrf_token'], (string)($_POST['csrf_token'] ?? ''))) {
        die('Invalid CSRF token.');
    }
    if (function_exists('markAllNotificationsSeen')) {
        markAllNotificationsSeen($pdo, $makatiBranchId, $currentUserId);
    }
    $markAllN = $pdo->prepare('UPDATE dbo.branch_notifications SET is_seen = 1, is_read = 1 WHERE target_branch_id = :ma_bid');
    $markAllN->execute([':ma_bid' => $makatiBranchId]);
    header("Location: {$self}?tab=" . urlencode($tab));
    exit;
}

// Confirm & Deliver Replenishment on "For Production"
if (isset($_POST['action']) && $_POST['action'] === 'mark_ready_for_delivery') {
    if (!hash_equals((string)$_SESSION['csrf_token'], (string)($_POST['csrf_token'] ?? ''))) {
        die('Invalid CSRF token.');
    }
    $prodId = (int)($_POST['prod_req_id'] ?? 0);
    if ($prodId > 0) {
        $pdo->beginTransaction();
        try {
            $pStmt = $pdo->prepare('SELECT * FROM dbo.stock_requests WITH (UPDLOCK, ROWLOCK) WHERE id = :pr_id');
            $pStmt->execute([':pr_id' => $prodId]);
            $pRow = $pStmt->fetch(PDO::FETCH_ASSOC);

            if ($pRow && !isMakatiProdDoneRow($pRow)) {
                $itemIdVal  = (int)($pRow['item_id'] ?? 0);
                $prodQtyVal = max(0, (int)($pRow['quantity'] ?? 0));

                if ($itemIdVal > 0 && $prodQtyVal > 0) {
                    $curStockStmt = $pdo->prepare('SELECT item_name, quantity FROM dbo.items WITH (UPDLOCK, ROWLOCK) WHERE id = :cs_iid');
                    $curStockStmt->execute([':cs_iid' => $itemIdVal]);
                    $curItem = $curStockStmt->fetch(PDO::FETCH_ASSOC);
                    $curAvail = (int)($curItem['quantity'] ?? 0);
                    $curName  = (string)($curItem['item_name'] ?? ($pRow['paper_item_name'] ?? "Item #{$itemIdVal}"));

                    $creditQty = max(0, $prodQtyVal - $curAvail);
                    if ($creditQty <= 0) {
                        $creditQty = $prodQtyVal;
                    }

                    $addSets = ['quantity = quantity + :add_q'];
                    $addParams = [':add_q' => $creditQty, ':add_iid' => $itemIdVal];
                    if ($hasUpdatedAtCol) {
                        $addSets[] = 'updated_at = SYSDATETIME()';
                    }
                    $pdo->prepare('UPDATE dbo.items SET ' . implode(', ', $addSets) . ' WHERE id = :add_iid')
                        ->execute($addParams);

                    logMakatiTx(
                        $pdo,
                        'REPLENISHMENT_CONFIRMED',
                        $prodId,
                        "Replenishment confirmed (+{$creditQty}) for {$curName} on For Production #{$prodId} by {$activePersonnel}",
                        $creditQty
                    );
                }

                $upd = $pdo->prepare(
                    "UPDATE dbo.stock_requests
                     SET production_status = 'Done & For Delivery',
                         status = CASE WHEN status IN ('Approved', 'Scheduled', 'Shipped', 'Shipping Already Accepted', 'Delayed', 'Completed', 'Delivered', 'Rejected') THEN status ELSE 'Pending' END,
                         is_locked = 0,
                         receiving_status = 'For Receiving',
                         updated_at = SYSDATETIME()
                     WHERE id = :pr_upd_id"
                );
                $upd->execute([':pr_upd_id' => $prodId]);

                if (!empty($pRow['batch_reference'])) {
                    $bRef = (string)$pRow['batch_reference'];
                    $remStmt = $pdo->prepare(
                        "SELECT COUNT(*)
                         FROM dbo.stock_requests
                         WHERE batch_reference = :bref
                           AND id <> :cur_pid
                           AND (production_status = 'For Production' OR request_type = 'SPECIAL')
                           AND COALESCE(production_status, '') NOT IN ('Done & For Delivery', 'Ready for Delivery', 'Completed', 'Delivered')
                           AND status NOT IN ('Approved', 'Scheduled', 'Shipped', 'Shipping Already Accepted', 'Delayed', 'Completed', 'Delivered', 'Rejected')"
                    );
                    $remStmt->execute([':bref' => $bRef, ':cur_pid' => $prodId]);
                    if ((int)$remStmt->fetchColumn() === 0) {
                        $pdo->prepare(
                            "UPDATE dbo.stock_requests
                             SET status = 'Pending', updated_at = SYSDATETIME()
                             WHERE batch_reference = :bref2
                               AND status NOT IN ('Approved', 'Scheduled', 'Shipped', 'Shipping Already Accepted', 'Delayed', 'Completed', 'Delivered', 'Rejected')"
                        )->execute([':bref2' => $bRef]);
                    }
                }

                if (!empty($pRow['parent_request_id'])) {
                    $parentUpd = $pdo->prepare(
                        "UPDATE dbo.stock_requests
                         SET status = CASE WHEN status NOT IN ('Approved', 'Scheduled', 'Shipped', 'Shipping Already Accepted', 'Delayed', 'Completed', 'Delivered', 'Rejected') THEN 'Pending' ELSE status END,
                             updated_at = SYSDATETIME()
                         WHERE id = :parent_id"
                    );
                    $parentUpd->execute([':parent_id' => (int)$pRow['parent_request_id']]);
                }

                if (!empty($pRow['source_branch_id']) && function_exists('createPortalNotification')) {
                    $itemLabel = (string)($pRow['paper_item_name'] ?? 'Production Item');
                    createPortalNotification(
                        $pdo,
                        (int)$pRow['source_branch_id'],
                        'PRODUCTION_READY',
                        'Replenishment Confirmed & Added to Inventory',
                        "Replenishment for {$itemLabel} (#{$prodId}) is Done & For Delivery and added to inventory. Returned to Queue & Production for approval.",
                        $makatiBranchId,
                        !empty($pRow['item_id']) ? (int)$pRow['item_id'] : null,
                        $prodId,
                        null,
                        'PRODUCTION'
                    );
                }
            }
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('Makati replenishment confirmation error: ' . $e->getMessage());
            $_SESSION['last_request_error'] = $e->getMessage();
            header("Location: {$self}?tab=production&msg=error_replenishment_confirm");
            exit;
        }
    }
    header("Location: {$self}?tab=production&msg=production_done_for_delivery");
    exit;
}

// Manual request stock from other branches
if (isset($_POST['action']) && $_POST['action'] === 'manual_request_other_branches') {
    if (!hash_equals((string)$_SESSION['csrf_token'], (string)($_POST['csrf_token'] ?? ''))) {
        die('Invalid CSRF token.');
    }
    $iid = (int)($_POST['item_id'] ?? 0);
    $reqQty = max(1, (int)($_POST['request_qty'] ?? 1));
    if (function_exists('requestStockFromOtherBranchesManual')) {
        $res = requestStockFromOtherBranchesManual($pdo, $makatiBranchId, $iid, $reqQty, $activePersonnel);
        $_SESSION['last_manual_request_msg'] = $res['message'];
    }
    logMakatiTx($pdo, 'MANUAL_REPLENISHMENT_REQUEST', $iid > 0 ? $iid : null, "Requested {$reqQty} unit(s) for item #{$iid} from other branches by {$activePersonnel}", $reqQty);
    header("Location: {$self}?tab=inventory&msg=manual_stock_requested");
    exit;
}

// Scheduling Phase: limited to timeframe given per order (moves whole batch_reference together)
if (isset($_POST['action']) && $_POST['action'] === 'schedule_request_custom') {
    if (!hash_equals((string)$_SESSION['csrf_token'], (string)($_POST['csrf_token'] ?? ''))) {
        die('Invalid CSRF token.');
    }
    $reqId         = (int)($_POST['req_id'] ?? 0);
    $chosenSchedDt = trim((string)($_POST['scheduled_date'] ?? ''));

    $rStmt = $pdo->prepare("SELECT * FROM dbo.stock_requests WHERE id = :sch_id AND status IN ('Approved', 'Ready for Delivery', 'Done & For Delivery')");
    $rStmt->execute([':sch_id' => $reqId]);
    $rRow = $rStmt->fetch(PDO::FETCH_ASSOC);

    if ($rRow) {
        if (hasMakatiPendingProduction($pdo, $rRow)) {
            $_SESSION['last_request_error'] = "Order #{$reqId} cannot be scheduled until production is marked Done & For Delivery.";
            header("Location: {$self}?tab=tracking&msg=error_production_not_done");
            exit;
        }

        $bounds = getMakatiTimeframeBounds($rRow);
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $chosenSchedDt) || $chosenSchedDt < $bounds['min'] || $chosenSchedDt > $bounds['max']) {
            $_SESSION['last_request_error'] = "Schedule date must be within order timeframe ({$bounds['min']} to {$bounds['max']}).";
            header("Location: {$self}?tab=tracking&msg=error_schedule_bounds");
            exit;
        }

        $bRef = trim((string)($rRow['batch_reference'] ?? ''));
        if ($bRef !== '') {
            $upd = $pdo->prepare(
                "UPDATE dbo.stock_requests
                 SET status = 'Scheduled',
                     scheduled_date = :sch_date,
                     target_date = :sch_target,
                     confirmed_by = :sch_by,
                     updated_at = SYSDATETIME()
                 WHERE batch_reference = :sch_bref
                   AND status IN ('Approved', 'Ready for Delivery', 'Done & For Delivery')"
            );
            $upd->execute([
                ':sch_date'   => $chosenSchedDt,
                ':sch_target' => $chosenSchedDt,
                ':sch_by'     => $activePersonnel,
                ':sch_bref'   => $bRef,
            ]);
            $pdo->prepare('UPDATE dbo.request_transactions SET status = :rt_st WHERE batch_reference = :rt_ref')
                ->execute([':rt_st' => 'Scheduled', ':rt_ref' => $bRef]);
            logMakatiTx($pdo, 'ORDER_SCHEDULED', $reqId, "Scheduled batch {$bRef} for {$chosenSchedDt} by {$activePersonnel}", 0);
        } else {
            $upd = $pdo->prepare(
                "UPDATE dbo.stock_requests
                 SET status = 'Scheduled',
                     scheduled_date = :sch_date,
                     target_date = :sch_target,
                     confirmed_by = :sch_by,
                     updated_at = SYSDATETIME()
                 WHERE id = :sch_where_id"
            );
            $upd->execute([
                ':sch_date'     => $chosenSchedDt,
                ':sch_target'   => $chosenSchedDt,
                ':sch_by'       => $activePersonnel,
                ':sch_where_id' => $reqId,
            ]);
            logMakatiTx($pdo, 'ORDER_SCHEDULED', $reqId, "Scheduled order #{$reqId} for {$chosenSchedDt} by {$activePersonnel}", 0);
        }

        header("Location: {$self}?tab=tracking&msg=req_scheduled");
        exit;
    }
    header("Location: {$self}?tab=tracking&msg=not_found");
    exit;
}

// Ship scheduled item(s) to In Transit (moves whole batch_reference together)
if (isset($_GET['action']) && $_GET['action'] === 'ship_request') {
    $reqId = (int)($_GET['id'] ?? 0);
    $rStmt = $pdo->prepare("SELECT id, batch_reference FROM dbo.stock_requests WHERE id = :id");
    $rStmt->execute([':id' => $reqId]);
    $rRow = $rStmt->fetch(PDO::FETCH_ASSOC);

    if ($rRow) {
        $bRef = trim((string)($rRow['batch_reference'] ?? ''));
        if ($bRef !== '') {
            $stmt = $pdo->prepare(
                "UPDATE dbo.stock_requests
                 SET status = 'Shipped', shipped_by = :sh_by, updated_at = SYSDATETIME()
                 WHERE batch_reference = :sh_bref AND status = 'Scheduled'"
            );
            $stmt->execute([':sh_by' => $activePersonnel, ':sh_bref' => $bRef]);
            if ($stmt->rowCount() > 0) {
                $pdo->prepare('UPDATE dbo.request_transactions SET status = :rt_st WHERE batch_reference = :rt_ref')
                    ->execute([':rt_st' => 'Shipped', ':rt_ref' => $bRef]);
                logMakatiTx($pdo, 'ORDER_SHIPPED', $reqId, "Shipped batch {$bRef} by {$activePersonnel}", 0);
            }
        } else {
            $stmt = $pdo->prepare(
                "UPDATE dbo.stock_requests
                 SET status = 'Shipped', shipped_by = :sh_by, updated_at = SYSDATETIME()
                 WHERE id = :sh_id AND status = 'Scheduled'"
            );
            $stmt->execute([':sh_by' => $activePersonnel, ':sh_id' => $reqId]);
            if ($stmt->rowCount() > 0) {
                logMakatiTx($pdo, 'ORDER_SHIPPED', $reqId, "Shipped order #{$reqId} by {$activePersonnel}", 0);
            }
        }
    }
    header("Location: {$self}?tab=tracking&msg=req_shipped");
    exit;
}

// In Transit outcome: Delivered OR Delayed (moves whole batch_reference together)
if (isset($_POST['action']) && $_POST['action'] === 'resolve_transit_order') {
    if (!hash_equals((string)$_SESSION['csrf_token'], (string)($_POST['csrf_token'] ?? ''))) {
        die('Invalid CSRF token.');
    }
    $reqId        = (int)($_POST['req_id'] ?? 0);
    $outcome      = (string)($_POST['transit_outcome'] ?? 'delivered');
    $delayReason  = trim((string)($_POST['delay_reason'] ?? ''));
    $redeliveryDt = trim((string)($_POST['redelivery_date'] ?? ''));
    $manifestCode = trim((string)($_POST['manifesting_code'] ?? ''));

    $trStmt = $pdo->prepare("SELECT * FROM dbo.stock_requests WHERE id = :tr_id AND status IN ('Shipped', 'Shipping Already Accepted', 'Delayed')");
    $trStmt->execute([':tr_id' => $reqId]);
    $trRow = $trStmt->fetch(PDO::FETCH_ASSOC);

    if ($trRow) {
        $bRef = trim((string)($trRow['batch_reference'] ?? ''));

        if ($outcome === 'delivered') {
            $delCode = $manifestCode !== '' ? $manifestCode : ('DEL-' . date('Ymd') . '-' . $reqId);
            if ($bRef !== '') {
                $upd = $pdo->prepare(
                    "UPDATE dbo.stock_requests
                     SET status = 'Delivered',
                         production_status = CASE WHEN production_status = 'For Production' THEN 'Done & For Delivery' ELSE production_status END,
                         receiving_status = 'Delivered',
                         received_by = :del_by,
                         manifesting_code = :del_code,
                         received_at = SYSDATETIME(),
                         updated_at = SYSDATETIME()
                     WHERE batch_reference = :del_bref
                       AND status IN ('Shipped', 'Shipping Already Accepted', 'Delayed')"
                );
                $upd->execute([':del_by' => $activePersonnel, ':del_code' => $delCode, ':del_bref' => $bRef]);
                $pdo->prepare('UPDATE dbo.request_transactions SET status = :rt_st WHERE batch_reference = :rt_ref')
                    ->execute([':rt_st' => 'Delivered', ':rt_ref' => $bRef]);
                logMakatiTx($pdo, 'ORDER_DELIVERED', $reqId, "Batch {$bRef} confirmed delivered by {$activePersonnel}", 0);
            } else {
                $upd = $pdo->prepare(
                    "UPDATE dbo.stock_requests
                     SET status = 'Delivered',
                         production_status = CASE WHEN production_status = 'For Production' THEN 'Done & For Delivery' ELSE production_status END,
                         receiving_status = 'Delivered',
                         received_by = :del_by,
                         manifesting_code = :del_code,
                         received_at = SYSDATETIME(),
                         updated_at = SYSDATETIME()
                     WHERE id = :del_id"
                );
                $upd->execute([':del_by' => $activePersonnel, ':del_code' => $delCode, ':del_id' => $reqId]);
                logMakatiTx($pdo, 'ORDER_DELIVERED', $reqId, "Order #{$reqId} confirmed delivered by {$activePersonnel}", 0);
            }
            header("Location: {$self}?tab=tracking&msg=order_delivered");
            exit;
        }

        if ($outcome === 'delayed') {
            if ($delayReason === '' || $redeliveryDt === '') {
                $_SESSION['last_request_error'] = 'Please enter a delay reason and choose a redelivery date/time.';
                header("Location: {$self}?tab=tracking&msg=error_delay_fields");
                exit;
            }
            $normalizedDt = str_replace('T', ' ', $redeliveryDt);
            if (strlen($normalizedDt) === 16) {
                $normalizedDt .= ':00';
            }
            $newTargetDate = substr($normalizedDt, 0, 10);

            if ($bRef !== '') {
                $upd = $pdo->prepare(
                    "UPDATE dbo.stock_requests
                     SET status = 'Delayed',
                         delay_reason = :dly_reason,
                         redelivery_date = :dly_redel_dt,
                         target_date = :dly_target_d,
                         scheduled_date = :dly_sched_d,
                         updated_at = SYSDATETIME()
                     WHERE batch_reference = :dly_bref
                       AND status IN ('Shipped', 'Shipping Already Accepted', 'Delayed')"
                );
                $upd->execute([
                    ':dly_reason'   => substr($delayReason, 0, 495),
                    ':dly_redel_dt' => $normalizedDt,
                    ':dly_target_d' => $newTargetDate,
                    ':dly_sched_d'  => $newTargetDate,
                    ':dly_bref'     => $bRef,
                ]);
                $pdo->prepare('UPDATE dbo.request_transactions SET status = :rt_st WHERE batch_reference = :rt_ref')
                    ->execute([':rt_st' => 'Delayed', ':rt_ref' => $bRef]);
                logMakatiTx($pdo, 'ORDER_DELAYED', $reqId, "Batch {$bRef} delayed ({$delayReason}); redelivery set to {$normalizedDt} by {$activePersonnel}", 0);
            } else {
                $upd = $pdo->prepare(
                    "UPDATE dbo.stock_requests
                     SET status = 'Delayed',
                         delay_reason = :dly_reason,
                         redelivery_date = :dly_redel_dt,
                         target_date = :dly_target_d,
                         scheduled_date = :dly_sched_d,
                         updated_at = SYSDATETIME()
                     WHERE id = :dly_id"
                );
                $upd->execute([
                    ':dly_reason'   => substr($delayReason, 0, 495),
                    ':dly_redel_dt' => $normalizedDt,
                    ':dly_target_d' => $newTargetDate,
                    ':dly_sched_d'  => $newTargetDate,
                    ':dly_id'       => $reqId,
                ]);
                logMakatiTx($pdo, 'ORDER_DELAYED', $reqId, "Order #{$reqId} delayed ({$delayReason}); redelivery set to {$normalizedDt} by {$activePersonnel}", 0);
            }
            header("Location: {$self}?tab=tracking&msg=order_delayed_rescheduled");
            exit;
        }
    }
    header("Location: {$self}?tab=tracking&msg=invalid_transit_action");
    exit;
}

// Approve / Reject (supports single request ID or entire grouped batch_reference)
if (isset($_POST['action']) && in_array($_POST['action'], ['approve_request', 'reject_request'], true)) {
    if (!hash_equals((string)$_SESSION['csrf_token'], (string)($_POST['csrf_token'] ?? ''))) {
        die('Invalid CSRF token.');
    }

    $reqId  = (int)($_POST['req_id'] ?? 0);
    $reason = trim((string)($_POST['rejection_reason'] ?? ''));

    if ($_POST['action'] === 'reject_request' && $reason === '') {
        header("Location: {$self}?tab=queues&msg=missing_reject_reason");
        exit;
    }

    $reqStmt = $pdo->prepare('SELECT * FROM dbo.stock_requests WHERE id = :qr_id');
    $reqStmt->execute([':qr_id' => $reqId]);
    $seedRow = $reqStmt->fetch(PDO::FETCH_ASSOC);

    if ($seedRow) {
        $newStatus = ($_POST['action'] === 'approve_request') ? 'Approved' : 'Rejected';
        $bRef      = trim((string)($seedRow['batch_reference'] ?? ''));

        if ($bRef !== '') {
            $batchStmt = $pdo->prepare(
                "SELECT * FROM dbo.stock_requests WITH (UPDLOCK, ROWLOCK)
                 WHERE batch_reference = :bref
                   AND status NOT IN ('Approved', 'Scheduled', 'Shipped', 'Shipping Already Accepted', 'Delayed', 'Completed', 'Delivered', 'Rejected')
                 ORDER BY id ASC"
            );
            $batchStmt->execute([':bref' => $bRef]);
            $targetRows = $batchStmt->fetchAll(PDO::FETCH_ASSOC);
        } else {
            $targetRows = [$seedRow];
        }

        if ($newStatus === 'Approved') {
            foreach ($targetRows as $tRow) {
                if (hasMakatiPendingProduction($pdo, $tRow)) {
                    $_SESSION['last_request_error'] = "Order #{$reqId} cannot be approved until For Production confirms and delivers all required production/replenishment items.";
                    header("Location: {$self}?tab=queues&msg=error_wait_for_production_done");
                    exit;
                }
                $tItemId = (int)($tRow['item_id'] ?? 0);
                $tQty    = max(0, (int)($tRow['quantity'] ?? 0));
                if ($tItemId > 0 && $tQty > 0) {
                    $chkSt = $pdo->prepare('SELECT quantity FROM dbo.items WHERE id = :cid');
                    $chkSt->execute([':cid' => $tItemId]);
                    $curAv = (int)($chkSt->fetchColumn() ?? 0);
                    if ($curAv < $tQty) {
                        $short = max(0, $tQty - $curAv);
                        $_SESSION['last_request_error'] = "Approval blocked: insufficient inventory for Order #{$reqId} (Available: {$curAv}, Ordered: {$tQty}, Shortfall: {$short}). Confirm replenishment on For Production first.";
                        header("Location: {$self}?tab=queues&msg=error_insufficient_inventory");
                        exit;
                    }
                }
            }
        }

        $pdo->beginTransaction();
        try {
            $actorRole = (string)($_SESSION['role'] ?? $_SESSION['role_name'] ?? 'Operations');

            foreach ($targetRows as $reqRow) {
                $curReqId = (int)$reqRow['id'];
                if ($newStatus === 'Approved') {
                    $targetItemId = (int)($reqRow['item_id'] ?? 0);
                    $reqQty       = max(0, (int)($reqRow['quantity'] ?? 0));

                    if ($targetItemId > 0 && $reqQty > 0) {
                        $deductSets = ['quantity = quantity - :ded_qty'];
                        $deductParams = [
                            ':ded_qty' => $reqQty,
                            ':ded_iid' => $targetItemId,
                            ':ded_chk' => $reqQty,
                        ];
                        if ($hasUpdatedAtCol) {
                            $deductSets[] = 'updated_at = SYSDATETIME()';
                        }
                        $deductStmt = $pdo->prepare(
                            'UPDATE dbo.items WITH (UPDLOCK, ROWLOCK)
                             SET ' . implode(', ', $deductSets) . '
                             WHERE id = :ded_iid
                               AND quantity >= :ded_chk'
                        );
                        $deductStmt->execute($deductParams);

                        if ($deductStmt->rowCount() === 0) {
                            $curStmt = $pdo->prepare('SELECT quantity FROM dbo.items WHERE id = :cur_iid');
                            $curStmt->execute([':cur_iid' => $targetItemId]);
                            $avail = (int)($curStmt->fetchColumn() ?? 0);
                            $short = max(0, $reqQty - $avail);

                            $pdo->rollBack();
                            $_SESSION['last_request_error'] = "Approval blocked: insufficient inventory for Order #{$curReqId} (Available: {$avail}, Ordered: {$reqQty}, Shortfall: {$short}). Confirm replenishment on For Production first.";
                            header("Location: {$self}?tab=queues&msg=error_insufficient_inventory");
                            exit;
                        }

                        logMakatiTx($pdo, 'DEDUCTED_STOCK', $curReqId, "Approved request #{$curReqId} by {$activePersonnel} (Qty: {$reqQty})", -$reqQty);
                    }

                    $upd = $pdo->prepare(
                        "UPDATE dbo.stock_requests
                         SET status = 'Approved',
                             approved_by = :ap_by,
                             is_locked = 1,
                             accepted_by_branch_id = :ap_bid,
                             accepted_by_branch_name = 'Makati',
                             accepted_by_role = :ap_role,
                             accepted_at = SYSDATETIME(),
                             rejection_reason = NULL,
                             updated_at = SYSDATETIME()
                         WHERE id = :ap_id"
                    );
                    $upd->execute([
                        ':ap_by'   => $activePersonnel,
                        ':ap_bid'  => $makatiBranchId,
                        ':ap_role' => $actorRole,
                        ':ap_id'   => $curReqId,
                    ]);

                    logMakatiTx($pdo, 'ORDER_APPROVED', $curReqId, "Order #{$curReqId} approved by {$activePersonnel}", 0);

                    $markN = $pdo->prepare('UPDATE dbo.branch_notifications SET is_seen = 1, is_read = 1 WHERE related_request_id = :n_req_id');
                    $markN->execute([':n_req_id' => $curReqId]);
                } else {
                    $upd = $pdo->prepare(
                        "UPDATE dbo.stock_requests
                         SET status = 'Rejected',
                             rejection_reason = :rj_reason,
                             updated_at = SYSDATETIME()
                         WHERE id = :rj_id"
                    );
                    $upd->execute([
                        ':rj_reason' => substr($reason, 0, 495),
                        ':rj_id'     => $curReqId,
                    ]);
                    logMakatiTx($pdo, 'ORDER_REJECTED', $curReqId, "Order #{$curReqId} rejected by {$activePersonnel} (Reason: {$reason})", 0);
                }
            }

            if ($bRef !== '') {
                $pdo->prepare('UPDATE dbo.request_transactions SET status = :rt_st WHERE batch_reference = :rt_ref')
                    ->execute([':rt_st' => $newStatus, ':rt_ref' => $bRef]);
            }

            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('Makati queue action error: ' . $e->getMessage());
            $_SESSION['last_request_error'] = $e->getMessage();
            header("Location: {$self}?tab=queues&msg=error_queue_action");
            exit;
        }
    }

    header("Location: {$self}?tab=queues&msg=" . ($_POST['action'] === 'approve_request' ? 'request_approved' : 'request_rejected'));
    exit;
}

if (isset($_POST['action']) && $_POST['action'] === 'bulk_approve') {
    if (!hash_equals((string)$_SESSION['csrf_token'], (string)($_POST['csrf_token'] ?? ''))) {
        die('Invalid CSRF token.');
    }
    $refTab = $_POST['tab'] ?? 'queues';
    $ids = $_POST['request_ids'] ?? [];
    $blockedCount = 0;

    if (is_array($ids) && !empty($ids)) {
        foreach ($ids as $rawId) {
            $reqId = (int)$rawId;
            $pdo->beginTransaction();
            try {
                $reqStmt = $pdo->prepare("SELECT * FROM dbo.stock_requests WITH (UPDLOCK, ROWLOCK) WHERE id = :ba_id AND status NOT IN ('Approved', 'Scheduled', 'Shipped', 'Shipping Already Accepted', 'Delayed', 'Completed', 'Delivered', 'Rejected')");
                $reqStmt->execute([':ba_id' => $reqId]);
                $seedRow = $reqStmt->fetch(PDO::FETCH_ASSOC);
                if ($seedRow) {
                    $bRef = trim((string)($seedRow['batch_reference'] ?? ''));
                    if ($bRef !== '') {
                        $bRowsStmt = $pdo->prepare(
                            "SELECT * FROM dbo.stock_requests WITH (UPDLOCK, ROWLOCK)
                             WHERE batch_reference = :bref
                               AND status NOT IN ('Approved', 'Scheduled', 'Shipped', 'Shipping Already Accepted', 'Delayed', 'Completed', 'Delivered', 'Rejected')"
                        );
                        $bRowsStmt->execute([':bref' => $bRef]);
                        $batchRows = $bRowsStmt->fetchAll(PDO::FETCH_ASSOC);
                    } else {
                        $batchRows = [$seedRow];
                    }

                    $canBatchApprove = true;
                    foreach ($batchRows as $brRow) {
                        if (hasMakatiPendingProduction($pdo, $brRow)) {
                            $canBatchApprove = false;
                            break;
                        }
                        $tItemId = (int)($brRow['item_id'] ?? 0);
                        $tQty    = max(0, (int)($brRow['quantity'] ?? 0));
                        if ($tItemId > 0 && $tQty > 0) {
                            $chkSt = $pdo->prepare('SELECT quantity FROM dbo.items WHERE id = :cid');
                            $chkSt->execute([':cid' => $tItemId]);
                            if ((int)($chkSt->fetchColumn() ?? 0) < $tQty) {
                                $canBatchApprove = false;
                                break;
                            }
                        }
                    }

                    if (!$canBatchApprove) {
                        $blockedCount++;
                        $pdo->rollBack();
                        continue;
                    }

                    foreach ($batchRows as $brRow) {
                        $curId        = (int)$brRow['id'];
                        $targetItemId = (int)($brRow['item_id'] ?? 0);
                        $reqQty       = max(0, (int)($brRow['quantity'] ?? 0));

                        if ($targetItemId > 0 && $reqQty > 0) {
                            $deductSets = ['quantity = quantity - :ba_qty'];
                            $deductParams = [
                                ':ba_qty' => $reqQty,
                                ':ba_iid' => $targetItemId,
                                ':ba_chk' => $reqQty,
                            ];
                            if ($hasUpdatedAtCol) {
                                $deductSets[] = 'updated_at = SYSDATETIME()';
                            }
                            $deductStmt = $pdo->prepare(
                                'UPDATE dbo.items WITH (UPDLOCK, ROWLOCK)
                                 SET ' . implode(', ', $deductSets) . '
                                 WHERE id = :ba_iid
                                   AND quantity >= :ba_chk'
                            );
                            $deductStmt->execute($deductParams);

                            if ($deductStmt->rowCount() === 0) {
                                $canBatchApprove = false;
                                break;
                            }

                            logMakatiTx($pdo, 'DEDUCTED_STOCK', $curId, "Bulk approved request #{$curId} by {$activePersonnel}", -$reqQty);
                        }

                        $upd = $pdo->prepare(
                            "UPDATE dbo.stock_requests
                             SET status = 'Approved',
                                 approved_by = :ba_by,
                                 is_locked = 1,
                                 accepted_by_branch_id = :ba_bid,
                                 accepted_by_branch_name = 'Makati',
                                 accepted_at = SYSDATETIME(),
                                 updated_at = SYSDATETIME()
                             WHERE id = :ba_upd_id"
                        );
                        $upd->execute([
                            ':ba_by'     => $activePersonnel,
                            ':ba_bid'    => $makatiBranchId,
                            ':ba_upd_id' => $curId,
                        ]);
                        logMakatiTx($pdo, 'ORDER_APPROVED', $curId, "Bulk approved order #{$curId} by {$activePersonnel}", 0);
                    }

                    if (!$canBatchApprove) {
                        $blockedCount++;
                        $pdo->rollBack();
                        continue;
                    }

                    if ($bRef !== '') {
                        $pdo->prepare('UPDATE dbo.request_transactions SET status = :rt_st WHERE batch_reference = :rt_ref')
                            ->execute([':rt_st' => 'Approved', ':rt_ref' => $bRef]);
                    }
                }
                $pdo->commit();
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                $blockedCount++;
            }
        }
    }
    if ($blockedCount > 0) {
        $_SESSION['last_request_error'] = "{$blockedCount} order(s) were skipped because inventory is insufficient or For Production is not yet marked Done & For Delivery.";
    }
    header("Location: {$self}?tab={$refTab}&msg=" . ($blockedCount > 0 ? 'error_insufficient_or_pending_prod' : 'bulk_approved'));
    exit;
}

// Categories, Sizes & Markings CRUD
foreach (['add_category' => ['dbo.categories', 'category_name', 'cat_added'], 'add_size' => ['dbo.sizes', 'size_name', 'size_added'], 'add_marking' => ['dbo.markings', 'marking_name', 'marking_added']] as $act => [$tbl, $field, $mCode]) {
    if (isset($_POST['action']) && $_POST['action'] === $act) {
        $val = trim((string)($_POST[$field] ?? ''));
        if ($val !== '') {
            $stmt = $pdo->prepare("IF NOT EXISTS (SELECT 1 FROM {$tbl} WHERE name = :cfg_chk) INSERT INTO {$tbl} (name) VALUES (:cfg_ins)");
            $stmt->execute([':cfg_chk' => $val, ':cfg_ins' => $val]);
            logMakatiTx($pdo, 'CONFIG_ADDED', null, "Added {$field} '{$val}' by {$activePersonnel}", 0);
        }
        header("Location: {$self}?tab=markings&msg={$mCode}");
        exit;
    }
}

foreach (['delete_category' => ['dbo.categories', 'cat_deleted'], 'delete_size' => ['dbo.sizes', 'size_deleted'], 'delete_marking' => ['dbo.markings', 'marking_deleted']] as $act => [$tbl, $mCode]) {
    if (isset($_GET['action']) && $_GET['action'] === $act) {
        $delId = (int)$_GET['id'];
        $stmt = $pdo->prepare("DELETE FROM {$tbl} WHERE id = :cfg_del_id");
        $stmt->execute([':cfg_del_id' => $delId]);
        logMakatiTx($pdo, 'CONFIG_DELETED', $delId, "Deleted from {$tbl} #{$delId} by {$activePersonnel}", 0);
        header("Location: {$self}?tab=markings&msg={$mCode}");
        exit;
    }
}

// Item Create / Update / Delete
if (isset($_POST['action']) && $_POST['action'] === 'create_item') {
    $itemName = trim((string)($_POST['item_name'] ?? ''));
    $category = trim((string)($_POST['category'] ?? 'General'));
    $size     = trim((string)($_POST['size'] ?? 'Standard'));
    $isRoll   = isset($_POST['is_roll']) ? 1 : 0;
    $rollLen  = ($isRoll && ($_POST['roll_length'] ?? '') !== '') ? (float)$_POST['roll_length'] : null;
    $qty      = max(0, (int)($_POST['quantity'] ?? 0));
    $sku      = generateMakatiSKU($pdo);

    if ($category !== '') {
        $pdo->prepare('IF NOT EXISTS (SELECT 1 FROM dbo.categories WHERE name = :c_chk) INSERT INTO dbo.categories (name) VALUES (:c_ins)')
            ->execute([':c_chk' => $category, ':c_ins' => $category]);
    }
    if ($size !== '') {
        $pdo->prepare('IF NOT EXISTS (SELECT 1 FROM dbo.sizes WHERE name = :s_chk) INSERT INTO dbo.sizes (name) VALUES (:s_ins)')
            ->execute([':s_chk' => $size, ':s_ins' => $size]);
    }

    $categoryId = null;
    if ($hasCategoryIdCol && $category !== '') {
        $catStmt = $pdo->prepare('SELECT TOP (1) id FROM dbo.categories WHERE LOWER(name) = LOWER(:c_sel)');
        $catStmt->execute([':c_sel' => $category]);
        $foundCatId = $catStmt->fetchColumn();
        $categoryId = $foundCatId !== false ? (int)$foundCatId : null;
    }

    $cols = ['item_name', 'sku', 'quantity', 'branch_id'];
    $vals = [':cr_name', ':cr_sku', ':cr_qty', ':cr_bid'];
    $params = [
        ':cr_name' => $itemName,
        ':cr_sku'  => $sku,
        ':cr_qty'  => $qty,
        ':cr_bid'  => $makatiBranchId,
    ];

    if ($hasCategoryIdCol) {
        $cols[] = 'category_id';
        $vals[] = ':cr_cat_id';
        $params[':cr_cat_id'] = $categoryId;
    }
    if ($hasItemCategoryCol) {
        $cols[] = '[category]';
        $vals[] = ':cr_cat';
        $params[':cr_cat'] = $category;
    }
    if ($hasItemSizeCol) {
        $cols[] = '[size]';
        $vals[] = ':cr_sz';
        $params[':cr_sz'] = $size;
    }
    if ($hasIsRollCol) {
        $cols[] = 'is_roll';
        $vals[] = ':cr_roll';
        $params[':cr_roll'] = $isRoll;
    }
    if ($hasRollLenCol) {
        $cols[] = 'roll_length';
        $vals[] = ':cr_len';
        $params[':cr_len'] = $rollLen;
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
    logMakatiTx($pdo, 'ADDED_STOCK', $newId > 0 ? $newId : null, "Created item {$itemName} ({$sku}) with initial qty {$qty} by {$activePersonnel}", $qty);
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

    $sets   = ['item_name = :u_name', 'quantity = :u_qty'];
    $params = [
        ':u_name' => $itemName,
        ':u_qty'  => $qty,
    ];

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
    $pdo->prepare($sql)->execute($params);

    if (function_exists('checkAndNotifyLowStock')) {
        checkAndNotifyLowStock($pdo, $id);
    }
    $diff = $qty - $oldQty;
    logMakatiTx($pdo, 'STOCK_ADJUSTMENT', $id, "Adjusted item #{$id} ({$itemName}) stock from {$oldQty} to {$qty} ({$diff}) by {$activePersonnel}", $diff);
    header("Location: {$self}?tab=inventory&msg=item_updated");
    exit;
}

if (isset($_GET['action']) && $_GET['action'] === 'delete_item') {
    $delId = (int)$_GET['id'];
    $stmt = $pdo->prepare('DELETE FROM dbo.items WHERE id = :del_it_id');
    $stmt->execute([':del_it_id' => $delId]);
    logMakatiTx($pdo, 'ITEM_DELETED', $delId, "Deleted item #{$delId} by {$activePersonnel}", 0);
    header("Location: {$self}?tab=inventory&msg=item_deleted");
    exit;
}

$catalogResult = null;
try {
    if (function_exists('handleCatalogImportAndAdd')) {
        $catalogResult = handleCatalogImportAndAdd($pdo, $makatiBranchId, 'Makati');
    } elseif (function_exists('handleCatalogPostAction')) {
        $catalogResult = handleCatalogPostAction($pdo, 'Makati');
    }
} catch (Throwable $e) {
    error_log('Makati catalog handler error: ' . $e->getMessage());
    $_SESSION['last_request_error'] = $e->getMessage();
    header("Location: {$self}?tab=inventory&msg=error_catalog");
    exit;
}
if ($catalogResult !== null) {
    $catAct = strtolower(trim((string)($_POST['catalog_action'] ?? '')));
    $isItemCat = in_array($catAct, ['add_single_item', 'import_items_excel', 'add_inventory_item', 'import_inventory_file', 'add_item_single', 'import_inventory'], true)
        || !empty($_FILES['inventory_import_file']['tmp_name'])
        || !empty($_FILES['item_excel']['tmp_name']);
    $redirectTab = $isItemCat ? 'inventory' : 'history';
    logMakatiTx($pdo, 'CATALOG_ACTION', null, "Catalog action '{$catAct}' ({$catalogResult}) by {$activePersonnel}", 0);
    header("Location: {$self}?tab={$redirectTab}&msg=" . urlencode($catalogResult));
    exit;
}

if (isset($_GET['action']) && $_GET['action'] === 'export_csv') {
    logMakatiTx($pdo, 'EXPORT_BACKUP_CSV', null, "Exported Makati transactions backup CSV by {$activePersonnel}", 0);
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="makati_transactions_backup_' . date('Y-m-d') . '.csv"');
    $out = fopen('php://output', 'w');
    fputcsv($out, ['Batch Ref', 'Company', 'Shipping Address', 'SKU', 'Item Name', 'Qty', 'Status', 'Created At', 'Requested By', 'Marking', 'c/o']);
    $rows = $pdo->query("
        SELECT r.*, c.company_name, COALESCE(r.shipping_address, c.shipping_address) AS effective_shipping_address,
               COALESCE(i.item_name, r.paper_item_name, 'Special Cut') AS item_name, COALESCE(i.sku, 'SPECIAL') AS sku
        FROM dbo.stock_requests r
        LEFT JOIN dbo.companies c ON r.company_id = c.id
        LEFT JOIN dbo.items i ON r.item_id = i.id
        ORDER BY r.id DESC
    ")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as $r) {
        fputcsv($out, [
            $r['batch_reference'] ?? '',
            $r['company_name'] ?? 'N/A',
            $r['effective_shipping_address'] ?? '',
            $r['sku'],
            $r['item_name'],
            $r['quantity'],
            $r['status'],
            $r['created_at'],
            $r['requested_by'],
            $r['marking'] ?? '',
            $r['care_of'] ?? '',
        ]);
    }
    fclose($out);
    exit;
}

if (isset($_GET['action']) && $_GET['action'] === 'export_shipping_excel') {
    logMakatiTx($pdo, 'EXPORT_SHIPPING_REPORT', null, "Exported Makati shipping report CSV by {$activePersonnel}", 0);
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="Makati_Shipping_Report_' . date('Y_m_d') . '.csv"');
    $out = fopen('php://output', 'w');
    fputcsv($out, ['Tracking ID', 'SKU', 'Item Name', 'Qty', 'Company', 'Shipping Address', 'Status', 'Delay Reason', 'Redelivery Date', 'Updated At']);
    $rows = $pdo->query("
        SELECT r.id, r.quantity, r.status, r.delay_reason, r.redelivery_date, r.updated_at, c.company_name,
               COALESCE(r.shipping_address, c.shipping_address) AS effective_shipping_address,
               COALESCE(i.item_name, r.paper_item_name, 'Special Cut') AS item_name,
               COALESCE(i.sku, 'SPECIAL') AS sku
        FROM dbo.stock_requests r
        LEFT JOIN dbo.companies c ON r.company_id = c.id
        LEFT JOIN dbo.items i ON r.item_id = i.id
        WHERE r.status IN ('Scheduled', 'Shipped', 'Shipping Already Accepted', 'Delayed', 'Completed', 'Delivered')
        ORDER BY r.updated_at DESC
    ")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as $r) {
        fputcsv($out, [
            '#TRK-' . $r['id'],
            $r['sku'],
            $r['item_name'],
            $r['quantity'],
            $r['company_name'] ?? 'N/A',
            $r['effective_shipping_address'] ?? '',
            $r['status'],
            $r['delay_reason'] ?? '',
            $r['redelivery_date'] ?? '',
            $r['updated_at'],
        ]);
    }
    fclose($out);
    exit;
}

$categories      = $pdo->query('SELECT * FROM dbo.categories ORDER BY name ASC')->fetchAll(PDO::FETCH_ASSOC);
$sizes_list      = $pdo->query('SELECT * FROM dbo.sizes ORDER BY name ASC')->fetchAll(PDO::FETCH_ASSOC);
$markings_list   = $pdo->query('SELECT * FROM dbo.markings ORDER BY name ASC')->fetchAll(PDO::FETCH_ASSOC);
$companies_list  = $pdo->query('SELECT * FROM dbo.companies ORDER BY company_name ASC')->fetchAll(PDO::FETCH_ASSOC);
$allBranchesList = $pdo->query('SELECT id, name FROM dbo.branches ORDER BY name ASC')->fetchAll(PDO::FETCH_ASSOC);

$companyAddrLookup = [];
foreach ($companies_list as $cmpRow) {
    $companyAddrLookup[(int)$cmpRow['id']] = (string)($cmpRow['shipping_address'] ?? '');
}

$filterBranchId = isset($_GET['filter_branch_id']) && $_GET['filter_branch_id'] !== '' ? (int)$_GET['filter_branch_id'] : 0;
if (!$canSeeAllBranches) {
    $itStmt = $pdo->prepare('SELECT * FROM dbo.items WHERE branch_id = :it_bid ORDER BY id DESC');
    $itStmt->execute([':it_bid' => $makatiBranchId]);
    $items = $itStmt->fetchAll(PDO::FETCH_ASSOC);
} elseif ($filterBranchId > 0) {
    $itStmt = $pdo->prepare('SELECT * FROM dbo.items WHERE branch_id = :flt_bid ORDER BY id DESC');
    $itStmt->execute([':flt_bid' => $filterBranchId]);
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

// Multi-item Stock Request Submission (DOES NOT deduct inventory; deduction happens only on approval)
if (isset($_POST['action']) && in_array($_POST['action'], ['submit_makati_request', 'submit_bulk_request'], true)) {
    if (!hash_equals((string)$_SESSION['csrf_token'], (string)($_POST['csrf_token'] ?? ''))) {
        die('Invalid CSRF token.');
    }

    $sourceBranchId = isset($_POST['source_branch_id']) && (int)$_POST['source_branch_id'] > 0
        ? (int)$_POST['source_branch_id']
        : $makatiBranchId;
    $sourceBranchName = function_exists('getBranchNameById') ? getBranchNameById($pdo, $sourceBranchId) : 'Makati';
    $requested_by     = trim((string)($_POST['requested_by'] ?? '')) !== '' ? trim((string)$_POST['requested_by']) : $activePersonnel;
    $careOf           = trim((string)($_POST['care_of'] ?? ''));
    $marking          = trim((string)($_POST['global_marking'] ?? ''));
    $remarksMsg       = trim((string)($_POST['remarks_message'] ?? ''));
    $purposeInput     = trim((string)($_POST['purpose'] ?? ''));
    $purpose          = $purposeInput !== '' ? $purposeInput : ($remarksMsg !== '' ? $remarksMsg : 'Direct Request from Makati Hub');
    $company_id       = isset($_POST['company_id']) && $_POST['company_id'] !== '' ? (int)$_POST['company_id'] : 0;
    $new_company      = isset($_POST['new_company']) ? trim((string)$_POST['new_company']) : '';
    $shipAddressInput = trim((string)($_POST['shipping_address'] ?? ''));
    $priority         = trim((string)($_POST['priority'] ?? '2-3 Days'));
    $target_date      = !empty($_POST['target_date']) ? (string)$_POST['target_date'] : date('Y-m-d', strtotime('+3 days'));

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
            $chk_stmt = $pdo->prepare('SELECT TOP (1) id FROM dbo.companies WHERE LOWER(company_name) = LOWER(:cmp_chk)');
            $chk_stmt->execute([':cmp_chk' => $new_company]);
            $existingId = $chk_stmt->fetchColumn();
            if ($existingId !== false) {
                $company_id = (int)$existingId;
                if ($shipAddressInput !== '') {
                    $updShip = $pdo->prepare('UPDATE dbo.companies SET shipping_address = :sh_addr WHERE id = :sh_cid');
                    $updShip->execute([':sh_addr' => substr($shipAddressInput, 0, 495), ':sh_cid' => $company_id]);
                }
            } else {
                $ins_comp = $pdo->prepare('INSERT INTO dbo.companies (company_name, shipping_address, branch_id, created_by) VALUES (:cmp_name, :cmp_saddr, :cmp_bid, :cmp_by)');
                $ins_comp->execute([
                    ':cmp_name'  => $new_company,
                    ':cmp_saddr' => $shipAddressInput !== '' ? substr($shipAddressInput, 0, 495) : null,
                    ':cmp_bid'   => $makatiBranchId,
                    ':cmp_by'    => $requested_by,
                ]);
                $company_id = (int)($pdo->lastInsertId() ?: 0);
                if ($company_id <= 0) {
                    $chk_stmt->execute([':cmp_chk' => $new_company]);
                    $company_id = (int)($chk_stmt->fetchColumn() ?: 0);
                }
            }
        } elseif ($company_id > 0 && $shipAddressInput !== '') {
            $updShip = $pdo->prepare('UPDATE dbo.companies SET shipping_address = :sh_addr WHERE id = :sh_cid');
            $updShip->execute([':sh_addr' => substr($shipAddressInput, 0, 495), ':sh_cid' => $company_id]);
        }

        $resolvedShipAddr = $shipAddressInput !== '' ? $shipAddressInput : ($company_id > 0 ? ($companyAddrLookup[$company_id] ?? '') : '');

        $batch_ref = 'REQ-MKT-' . strtoupper(substr(uniqid(), -6)) . '-' . date('ymd');
        $pdo->prepare(
            "INSERT INTO dbo.request_transactions (batch_reference, company_id, requested_by, priority, target_date, status)
             VALUES (:rt_bref, :rt_cid, :rt_by, :rt_prio, :rt_td, 'Pending')"
        )->execute([
            ':rt_bref' => $batch_ref,
            ':rt_cid'  => $company_id > 0 ? $company_id : null,
            ':rt_by'   => $requested_by,
            ':rt_prio' => $priority,
            ':rt_td'   => $target_date,
        ]);

        $stmt = $pdo->prepare(
            "INSERT INTO dbo.stock_requests
             (item_id, requested_by, company_id, branch_id, source_branch_id, quantity, purpose, remarks, shipping_address,
              priority, target_date, status, production_status, batch_reference, request_type, paper_item_name, special_cut_size,
              width, height, unit, marking, care_of, receiving_status, created_at, updated_at)
             VALUES
             (:sr_item_id, :sr_req_by, :sr_cid, :sr_bid, :sr_sbid, :sr_qty, :sr_purpose, :sr_remarks, :sr_saddr,
              :sr_prio, :sr_tdate, :sr_status, :sr_prod_status, :sr_bref, :sr_rtype, :sr_pname, :sr_csize,
              :sr_w, :sr_h, :sr_unit, :sr_mark, :sr_co, 'For Receiving', SYSDATETIME(), SYSDATETIME())"
        );

        $getNewReqId  = $pdo->prepare('SELECT TOP (1) id FROM dbo.stock_requests WHERE batch_reference = :sr_find_bref ORDER BY id DESC');
        $getAvailStmt = $pdo->prepare('SELECT quantity FROM dbo.items WHERE id = :av_iid');

        $shortageWarnings = [];
        $batchNeedsMoreStocks = false;
        $success_count = 0;

        for ($i = 0, $n = count($quantities); $i < $n; $i++) {
            $r_type = strtoupper(trim((string)($req_types[$i] ?? 'STANDARD')));
            $qty    = max(1, (int)($quantities[$i] ?? 1));
            $iid    = ($r_type === 'STANDARD') ? (int)($item_ids[$i] ?? 0) : 0;
            $pName  = ($r_type === 'SPECIAL') ? trim((string)($paper_names[$i] ?? 'Special Cut Paper')) : null;
            $label  = ($r_type === 'STANDARD') ? ($itemNameLookup[$iid] ?? "Item #{$iid}") : (string)$pName;

            if ($r_type === 'STANDARD' && $iid <= 0) {
                continue;
            }

            $availQty = 0;
            $isLineShort = ($r_type === 'SPECIAL');
            if ($r_type === 'STANDARD' && $iid > 0) {
                $getAvailStmt->execute([':av_iid' => $iid]);
                $availQty = (int)$getAvailStmt->fetchColumn();
                $isLineShort = ($availQty < $qty);
            }

            if ($isLineShort) {
                $batchNeedsMoreStocks = true;
            }

            $lineStatus = $isLineShort ? 'Pending & Need More Stocks' : 'Pending';
            $lineProdStatus = $isLineShort ? 'For Production' : null;

            $stmt->execute([
                ':sr_item_id'     => ($r_type === 'STANDARD' && $iid > 0) ? $iid : null,
                ':sr_req_by'      => $requested_by,
                ':sr_cid'         => $company_id > 0 ? $company_id : null,
                ':sr_bid'         => $sourceBranchId,
                ':sr_sbid'        => $sourceBranchId,
                ':sr_qty'         => $qty,
                ':sr_purpose'     => $purpose,
                ':sr_remarks'     => $remarksMsg !== '' ? $remarksMsg : null,
                ':sr_saddr'       => $resolvedShipAddr !== '' ? substr($resolvedShipAddr, 0, 495) : null,
                ':sr_prio'        => $priority,
                ':sr_tdate'       => $target_date,
                ':sr_status'      => $lineStatus,
                ':sr_prod_status' => $lineProdStatus,
                ':sr_bref'        => $batch_ref,
                ':sr_rtype'       => $r_type,
                ':sr_pname'       => $pName,
                ':sr_csize'       => ($r_type === 'SPECIAL') ? trim((string)($cut_sizes[$i] ?? '')) : null,
                ':sr_w'           => ($r_type === 'SPECIAL' && !empty($widths[$i])) ? (float)$widths[$i] : null,
                ':sr_h'           => ($r_type === 'SPECIAL' && !empty($heights[$i])) ? (float)$heights[$i] : null,
                ':sr_unit'        => ($r_type === 'SPECIAL') ? trim((string)($units[$i] ?? 'in')) : null,
                ':sr_mark'        => $marking !== '' ? $marking : null,
                ':sr_co'          => $careOf !== '' ? $careOf : null,
            ]);

            $newReqId = (int)($pdo->lastInsertId() ?: 0);
            if ($newReqId <= 0) {
                $getNewReqId->execute([':sr_find_bref' => $batch_ref]);
                $newReqId = (int)($getNewReqId->fetchColumn() ?: 0);
            }

            logMakatiTx($pdo, 'REQUEST_CREATED', $newReqId > 0 ? $newReqId : null, "Batch {$batch_ref}: requested {$qty} x {$label} by {$requested_by} (Status: {$lineStatus})", 0);

            if ($r_type === 'STANDARD' && $iid > 0 && $isLineShort) {
                triggerMakatiAutoReplenishmentIfShort(
                    $pdo,
                    $sourceBranchId,
                    $iid,
                    $qty,
                    $newReqId,
                    $company_id,
                    $requested_by,
                    $priority,
                    $target_date,
                    $marking,
                    $careOf !== '' ? $careOf : $requested_by
                );
                $shortageNum = max(1, $qty - $availQty);
                $shortageWarnings[] = "{$label}: Stock is {$availQty} (short by {$shortageNum}). Replenishment required before approval.";
            }
            if (function_exists('notifyOrderRequestStakeholders')) {
                notifyOrderRequestStakeholders(
                    $pdo,
                    $sourceBranchId,
                    $sourceBranchName,
                    $label,
                    $qty,
                    $newReqId,
                    $batch_ref,
                    $iid > 0 ? $iid : null
                );
            }
            $success_count++;
        }

        if ($success_count > 0) {
            $batchStatusLabel = $batchNeedsMoreStocks ? 'Pending & Need More Stocks' : 'Pending';
            $pdo->prepare('UPDATE dbo.request_transactions SET status = :rt_st WHERE batch_reference = :rt_ref')
                ->execute([':rt_st' => $batchStatusLabel, ':rt_ref' => $batch_ref]);

            $pdo->commit();
            if (!empty($shortageWarnings)) {
                $_SESSION['flash_shortage_warnings'] = $shortageWarnings;
            }
            header("Location: {$self}?tab=queues&msg=success_request");
            exit;
        }
        $pdo->rollBack();
        header("Location: {$self}?tab=inventory&msg=empty_request");
        exit;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('Makati request error: ' . $e->getMessage());
        $_SESSION['last_request_error'] = $e->getMessage();
        header("Location: {$self}?tab=inventory&msg=error_request");
        exit;
    }
}

// Active Queue: ONLY unapproved/unscheduled/undelivered orders
$queue_requests = $pdo->query("
    SELECT r.*, c.company_name, COALESCE(r.shipping_address, c.shipping_address) AS effective_shipping_address,
           COALESCE(b.name, 'Makati') AS target_branch_name,
           COALESCE(sb.name, b.name, 'Makati') AS branch_name,
           COALESCE(sb.name, b.name, 'Makati') AS source_branch_name,
           COALESCE(i.item_name, r.paper_item_name, 'Special Cut Item') AS item_name,
           COALESCE(i.sku, 'SPECIAL') AS sku,
           COALESCE(i.quantity, 0) AS available_stock
    FROM dbo.stock_requests r
    LEFT JOIN dbo.items i ON r.item_id = i.id
    LEFT JOIN dbo.companies c ON r.company_id = c.id
    LEFT JOIN dbo.branches sb ON r.source_branch_id = sb.id
    LEFT JOIN dbo.branches b ON r.branch_id = b.id
    WHERE r.status NOT IN ('Approved', 'Scheduled', 'Shipped', 'Shipping Already Accepted', 'Delayed', 'Completed', 'Delivered', 'Rejected')
      AND (
          r.status LIKE 'Pending%'
          OR r.production_status IN ('For Production', 'Done & For Delivery', 'Ready for Delivery')
      )
    ORDER BY CASE r.priority WHEN 'Rush' THEN 1 WHEN '2-3 Days' THEN 2 ELSE 3 END, r.id ASC
")->fetchAll(PDO::FETCH_ASSOC);

foreach ($queue_requests as &$mQueueRow) {
    $mQueueRow['prod_is_done'] = isMakatiProdDoneRow($mQueueRow);
    $mQueueRow['computed_order_status'] = resolveMakatiOrderStatus(
        (int)($mQueueRow['available_stock'] ?? 0),
        (int)($mQueueRow['quantity'] ?? 0),
        (string)($mQueueRow['status'] ?? 'Pending'),
        (string)($mQueueRow['production_status'] ?? '')
    );
}
unset($mQueueRow);

// Group multiple items from the same transaction (batch_reference) into ONE queue entry without breaking on shortfall/replenishment
$grouped_queues = [];
foreach ($queue_requests as $qRow) {
    $groupKey   = !empty($qRow['batch_reference']) ? (string)$qRow['batch_reference'] : ('MKT-' . (int)$qRow['id']);
    $isLineDone = !empty($qRow['prod_is_done']);
    $availQty   = (int)($qRow['available_stock'] ?? 0);
    $ordQty     = (int)($qRow['quantity'] ?? 0);
    $rType      = strtoupper(trim((string)($qRow['request_type'] ?? 'STANDARD')));
    $isLineShort = ($rType === 'STANDARD' && $availQty < $ordQty);

    $lineStillNeedsProd = (!$isLineDone) && (
        (string)($qRow['production_status'] ?? '') === 'For Production'
        || $rType === 'SPECIAL'
        || $isLineShort
    );

    if (!isset($grouped_queues[$groupKey])) {
        $grouped_queues[$groupKey] = array_merge($qRow, [
            'group_key'         => $groupKey,
            'batch_ref_display' => !empty($qRow['batch_reference']) ? (string)$qRow['batch_reference'] : ('#REQ-' . (int)$qRow['id']),
            'needs_more_stocks' => $isLineShort,
            'has_pending_prod'  => $lineStillNeedsProd,
            'all_prod_done'     => !$lineStillNeedsProd,
            'max_shortfall'     => $isLineShort ? max(0, $ordQty - $availQty) : 0,
            'order_status'      => $isLineShort ? 'Pending & Need More Stocks' : 'Pending',
            'items_in_order'    => [],
            'request_ids'       => [],
            'total_qty'         => 0,
        ]);
    } else {
        if ($lineStillNeedsProd) {
            $grouped_queues[$groupKey]['has_pending_prod'] = true;
            $grouped_queues[$groupKey]['all_prod_done'] = false;
        }
        if ($isLineShort) {
            $grouped_queues[$groupKey]['needs_more_stocks'] = true;
            $grouped_queues[$groupKey]['max_shortfall'] += max(0, $ordQty - $availQty);
            $grouped_queues[$groupKey]['order_status'] = 'Pending & Need More Stocks';
        }
    }

    $grouped_queues[$groupKey]['request_ids'][] = (int)$qRow['id'];
    $grouped_queues[$groupKey]['total_qty'] += $ordQty;
    $grouped_queues[$groupKey]['items_in_order'][] = [
        'id'              => (int)$qRow['id'],
        'sku'             => (string)($qRow['sku'] ?? 'N/A'),
        'item_name'       => (string)($qRow['item_name'] ?? 'Item'),
        'quantity'        => $ordQty,
        'available_stock' => $availQty,
        'shortfall'       => $isLineShort ? max(0, $ordQty - $availQty) : 0,
        'prod_done'       => $isLineDone,
        'line_status'     => (string)$qRow['computed_order_status'],
    ];
}
$queues_data = array_values($grouped_queues);

// Production rows: exclude orders already Approved, Scheduled, Shipped, Completed, Delivered, or Rejected
$all_prod_rows = $pdo->query("
    SELECT r.*, c.company_name, COALESCE(r.shipping_address, c.shipping_address) AS effective_shipping_address,
           COALESCE(sb.name, b.name, 'Makati') AS source_branch_name,
           COALESCE(i.item_name, r.paper_item_name, 'Paper Item') AS item_name,
           COALESCE(i.sku, 'PROD') AS sku,
           COALESCE(i.quantity, 0) AS available_stock
    FROM dbo.stock_requests r
    LEFT JOIN dbo.companies c ON r.company_id = c.id
    LEFT JOIN dbo.items i ON r.item_id = i.id
    LEFT JOIN dbo.branches sb ON r.source_branch_id = sb.id
    LEFT JOIN dbo.branches b ON r.branch_id = b.id
    WHERE r.status NOT IN ('Approved', 'Scheduled', 'Shipped', 'Shipping Already Accepted', 'Delayed', 'Completed', 'Delivered', 'Rejected')
      AND (
          r.request_type = 'FOR_PRODUCTION'
          OR r.production_status IN ('For Production', 'Pending Production', 'Ongoing Production', 'Done & For Delivery')
      )
    ORDER BY r.updated_at DESC, r.id DESC
")->fetchAll(PDO::FETCH_ASSOC);

$ongoing_production   = [];
$completed_production = [];

foreach ($all_prod_rows as $pRow) {
    $pStat = trim((string)($pRow['production_status'] ?? ''));
    $oStat = trim((string)($pRow['status'] ?? 'Pending'));
    $avail = (int)($pRow['available_stock'] ?? 0);
    $qty   = (int)($pRow['quantity'] ?? 0);

    if (isMakatiProdDoneRow($pRow)) {
        $pRow['order_status_label'] = resolveMakatiOrderStatus($avail, $qty, $oStat, $pStat);
        $pRow['prod_status_label']  = $pStat !== '' ? $pStat : 'Done & For Delivery';
        $completed_production[] = $pRow;
    } else {
        $pRow['order_status_label'] = resolveMakatiOrderStatus($avail, $qty, $oStat, $pStat);
        $pRow['prod_status_label']  = $pStat !== '' ? $pStat : 'For Production';
        $ongoing_production[] = $pRow;
    }
}

$production_data = $ongoing_production;

$catCond  = $hasItemCategoryCol ? " OR i.category LIKE '%Special Cut%'" : '';
$sizeCond = $hasItemSizeCol     ? " OR i.size LIKE '%Special Cut%'" : '';

$special_cut_orders = $pdo->query("
    SELECT r.*, c.company_name, COALESCE(r.shipping_address, c.shipping_address) AS effective_shipping_address,
           COALESCE(sb.name, b.name, 'Makati') AS branch,
           COALESCE(i.item_name, r.paper_item_name, 'Special Cut Item') AS item_name,
           COALESCE(i.sku, 'SPECIAL') AS sku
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
if ($q_company !== '') { $whereSql .= ' AND r.company_id = :qh_cid'; $qParams[':qh_cid'] = (int)$q_company; }
if ($q_status !== '') { $whereSql .= ' AND r.status = :qh_st'; $qParams[':qh_st'] = $q_status; }
if ($q_search !== '') {
    $whereSql .= ' AND (c.company_name LIKE :qh_s1 OR r.batch_reference LIKE :qh_s2 OR i.item_name LIKE :qh_s3 OR r.paper_item_name LIKE :qh_s4 OR COALESCE(r.shipping_address, c.shipping_address) LIKE :qh_s5)';
    $like = '%' . $q_search . '%';
    $qParams[':qh_s1'] = $like;
    $qParams[':qh_s2'] = $like;
    $qParams[':qh_s3'] = $like;
    $qParams[':qh_s4'] = $like;
    $qParams[':qh_s5'] = $like;
}

$cStmt = $pdo->prepare("SELECT COUNT(*) FROM dbo.stock_requests r LEFT JOIN dbo.companies c ON r.company_id = c.id LEFT JOIN dbo.items i ON r.item_id = i.id {$whereSql}");
$cStmt->execute($qParams);
$total_queries_pages = max(1, (int)ceil(((int)$cStmt->fetchColumn()) / $q_limit));

$rStmt = $pdo->prepare("
    SELECT r.*, c.company_name, COALESCE(r.shipping_address, c.shipping_address) AS effective_shipping_address,
           COALESCE(i.item_name, r.paper_item_name, 'Special Cut') AS item_name,
           COALESCE(i.sku, 'SPECIAL') AS sku
    FROM dbo.stock_requests r
    LEFT JOIN dbo.companies c ON r.company_id = c.id
    LEFT JOIN dbo.items i ON r.item_id = i.id
    {$whereSql}
    ORDER BY r.id DESC
    OFFSET :qh_off ROWS FETCH NEXT :qh_lim ROWS ONLY
");
foreach ($qParams as $k => $v) {
    $rStmt->bindValue($k, $v, is_int($v) ? PDO::PARAM_INT : PDO::PARAM_STR);
}
$rStmt->bindValue(':qh_off', $q_offset, PDO::PARAM_INT);
$rStmt->bindValue(':qh_lim', $q_limit, PDO::PARAM_INT);
$rStmt->execute();
$query_results = groupRequestsByBatchReference($rStmt->fetchAll(PDO::FETCH_ASSOC), '#REQ-');

$notifStmt = $pdo->prepare("
    SELECT TOP 40 n.*, sb.name AS source_branch_name, sr.status AS related_request_status
    FROM dbo.branch_notifications n
    LEFT JOIN dbo.branches sb ON n.source_branch_id = sb.id
    LEFT JOIN dbo.stock_requests sr ON n.related_request_id = sr.id
    WHERE n.target_branch_id = :nb_bid
       OR n.notif_category = 'OTHER_BRANCH_STOCK'
    ORDER BY COALESCE(n.is_seen, 0) ASC, n.created_at DESC, n.id DESC
");
$notifStmt->execute([':nb_bid' => $makatiBranchId]);
$branchNotifications = $notifStmt->fetchAll(PDO::FETCH_ASSOC);

$unseenNotifCount = 0;
foreach ($branchNotifications as $bnRow) {
    if (empty($bnRow['is_seen']) && empty($bnRow['is_read'])) {
        $unseenNotifCount++;
    }
}
$flashWarnings    = $_SESSION['flash_shortage_warnings'] ?? [];
unset($_SESSION['flash_shortage_warnings']);

$regular_items = [];
$roll_items = [];
foreach ($items as $it) {
    if (!empty($it['is_roll']) && (int)$it['is_roll'] === 1) {
        $roll_items[] = $it;
    } else {
        $regular_items[] = $it;
    }
}

$item_orders_map = [];
$ordered_item_ids = [];
$hasApprovedByCol  = $pdo->query("SELECT COL_LENGTH('dbo.stock_requests', 'approved_by')")->fetchColumn() !== null;
$hasConfirmedByCol = $pdo->query("SELECT COL_LENGTH('dbo.stock_requests', 'confirmed_by')")->fetchColumn() !== null;
$hasShippedByCol   = $pdo->query("SELECT COL_LENGTH('dbo.stock_requests', 'shipped_by')")->fetchColumn() !== null;
$hasReceivedByCol  = $pdo->query("SELECT COL_LENGTH('dbo.stock_requests', 'received_by')")->fetchColumn() !== null;

$apprSel = $hasApprovedByCol  ? 'r.approved_by'  : 'CAST(NULL AS NVARCHAR(255)) AS approved_by';
$confSel = $hasConfirmedByCol ? 'r.confirmed_by' : 'CAST(NULL AS NVARCHAR(255)) AS confirmed_by';
$shipSel = $hasShippedByCol   ? 'r.shipped_by'   : 'CAST(NULL AS NVARCHAR(255)) AS shipped_by';
$recvSel = $hasReceivedByCol  ? 'r.received_by'  : 'CAST(NULL AS NVARCHAR(255)) AS received_by';

$ordersRows = $pdo->query("
    SELECT r.item_id, r.quantity, r.status, r.production_status, r.created_at, r.target_date, r.updated_at, r.priority,
           r.request_type, r.is_auto_transfer, r.marking, r.purpose,
           COALESCE(r.shipping_address, c.shipping_address) AS effective_shipping_address,
           {$apprSel}, {$shipSel}, {$confSel}, {$recvSel},
           c.company_name, COALESCE(sb.name, b.name, 'Makati') AS branch, r.requested_by
    FROM dbo.stock_requests r
    LEFT JOIN dbo.companies c ON r.company_id = c.id
    LEFT JOIN dbo.branches sb ON r.source_branch_id = sb.id
    LEFT JOIN dbo.branches b ON r.branch_id = b.id
    WHERE r.item_id IS NOT NULL
    ORDER BY CASE r.priority WHEN 'Rush' THEN 1 WHEN '2-3 Days' THEN 2 ELSE 3 END, COALESCE(r.target_date, r.created_at) ASC
")->fetchAll(PDO::FETCH_ASSOC);
foreach ($ordersRows as $oRow) {
    $iid = (int)$oRow['item_id'];
    $item_orders_map[$iid][] = $oRow;
    $ordered_item_ids[$iid] = true;
}

$stock_level_items = array_values(array_filter($items, static function (array $it) use ($ordered_item_ids): bool {
    return isset($ordered_item_ids[(int)($it['id'] ?? 0)]);
}));

$production_items = [];
foreach ($queue_requests as $q_req) {
    $avail  = (int)($q_req['available_stock'] ?? 0);
    $reqQty = (int)($q_req['quantity'] ?? 0);
    $rType  = strtoupper((string)($q_req['request_type'] ?? 'STANDARD'));
    $isProdDone = isMakatiProdDoneRow($q_req);

    if ($rType === 'SPECIAL' || $avail < $reqQty) {
        $item_key  = !empty($q_req['item_id']) ? 'ITEM_' . $q_req['item_id'] : 'SPEC_' . $q_req['id'];
        $dim_label = ($rType === 'SPECIAL') ? ' (' . ($q_req['width'] ?? '') . 'x' . ($q_req['height'] ?? '') . ' ' . ($q_req['unit'] ?? '') . ')' : '';
        $neededQty = $isProdDone ? 0 : (($rType === 'SPECIAL') ? $reqQty : max(0, $reqQty - $avail));

        if (!isset($production_items[$item_key])) {
            $production_items[$item_key] = [
                'name'            => ($q_req['item_name'] ?? 'Item') . $dim_label,
                'sku'             => $q_req['sku'] ?? 'SPECIAL',
                'type'            => $rType,
                'requested_qty'   => $reqQty,
                'available_stock' => $avail,
                'needed_qty'      => $neededQty,
                'shortage_qty'    => $neededQty,
                'rush_count'      => (($q_req['priority'] ?? '') === 'Rush') ? 1 : 0,
            ];
        } else {
            $production_items[$item_key]['requested_qty'] += $reqQty;
            $production_items[$item_key]['needed_qty'] += $neededQty;
            $production_items[$item_key]['shortage_qty'] = $production_items[$item_key]['needed_qty'];
            if (($q_req['priority'] ?? '') === 'Rush') {
                $production_items[$item_key]['rush_count']++;
            }
        }
    }
}

$page_completed = isset($_GET['page_completed']) ? max(1, (int)$_GET['page_completed']) : 1;
$limit_completed = 10;
$offset_completed = ($page_completed - 1) * $limit_completed;

$completed_count = (int)$pdo->query("
    SELECT COUNT(*)
    FROM dbo.stock_requests
    WHERE status IN ('Completed', 'Delivered')
")->fetchColumn();
$total_pages_completed = max(1, (int)ceil($completed_count / $limit_completed));

$compStmt = $pdo->prepare("
    SELECT r.*, c.company_name, COALESCE(r.shipping_address, c.shipping_address) AS effective_shipping_address,
           {$apprSel}, {$confSel}, {$shipSel}, {$recvSel},
           COALESCE(sb.name, b.name, 'Makati') AS branch,
           COALESCE(i.item_name, r.paper_item_name, 'Special Cut Item') AS item_name,
           COALESCE(i.sku, 'SPECIAL') AS sku
    FROM dbo.stock_requests r
    LEFT JOIN dbo.companies c ON r.company_id = c.id
    LEFT JOIN dbo.items i ON r.item_id = i.id
    LEFT JOIN dbo.branches sb ON r.source_branch_id = sb.id
    LEFT JOIN dbo.branches b ON r.branch_id = b.id
    WHERE r.status IN ('Completed', 'Delivered')
    ORDER BY r.updated_at DESC
    OFFSET :cp_off ROWS FETCH NEXT :cp_lim ROWS ONLY
");
$compStmt->bindValue(':cp_off', $offset_completed, PDO::PARAM_INT);
$compStmt->bindValue(':cp_lim', $limit_completed, PDO::PARAM_INT);
$compStmt->execute();
$completed_orders = groupRequestsByBatchReference($compStmt->fetchAll(PDO::FETCH_ASSOC), '#TRK-');

$sort_stage1 = $_GET['sort_stage1'] ?? 'priority';
$stage1Order = "CASE r.priority WHEN 'Rush' THEN 1 WHEN '2-3 Days' THEN 2 ELSE 3 END, COALESCE(r.target_date, r.created_at) ASC";
if ($sort_stage1 === 'date_asc') {
    $stage1Order = "COALESCE(r.target_date, r.created_at) ASC, CASE r.priority WHEN 'Rush' THEN 1 WHEN '2-3 Days' THEN 2 ELSE 3 END";
} elseif ($sort_stage1 === 'date_desc') {
    $stage1Order = "COALESCE(r.target_date, r.created_at) DESC, CASE r.priority WHEN 'Rush' THEN 1 WHEN '2-3 Days' THEN 2 ELSE 3 END";
}

$approved_orders_raw = $pdo->query("
    SELECT r.*, c.company_name, COALESCE(r.shipping_address, c.shipping_address) AS effective_shipping_address,
           COALESCE(sb.name, b.name, 'Makati') AS branch,
           COALESCE(i.item_name, r.paper_item_name, 'Special Cut Item') AS item_name,
           COALESCE(i.sku, 'SPECIAL') AS sku
    FROM dbo.stock_requests r
    LEFT JOIN dbo.companies c ON r.company_id = c.id
    LEFT JOIN dbo.items i ON r.item_id = i.id
    LEFT JOIN dbo.branches sb ON r.source_branch_id = sb.id
    LEFT JOIN dbo.branches b ON r.branch_id = b.id
    WHERE r.status IN ('Approved', 'Ready for Delivery')
    ORDER BY {$stage1Order}
")->fetchAll(PDO::FETCH_ASSOC);
$approved_orders = groupMakatiTrackingOrders($approved_orders_raw);

$scheduled_orders_raw = $pdo->query("
    SELECT r.*, c.company_name, COALESCE(r.shipping_address, c.shipping_address) AS effective_shipping_address,
           COALESCE(sb.name, b.name, 'Makati') AS branch,
           COALESCE(i.item_name, r.paper_item_name, 'Special Cut Item') AS item_name,
           COALESCE(i.sku, 'SPECIAL') AS sku
    FROM dbo.stock_requests r
    LEFT JOIN dbo.companies c ON r.company_id = c.id
    LEFT JOIN dbo.items i ON r.item_id = i.id
    LEFT JOIN dbo.branches sb ON r.source_branch_id = sb.id
    LEFT JOIN dbo.branches b ON r.branch_id = b.id
    WHERE r.status = 'Scheduled'
    ORDER BY CASE r.priority WHEN 'Rush' THEN 1 WHEN '2-3 Days' THEN 2 ELSE 3 END, COALESCE(r.scheduled_date, r.target_date, r.updated_at) ASC
")->fetchAll(PDO::FETCH_ASSOC);
$scheduled_orders = groupMakatiTrackingOrders($scheduled_orders_raw);

$shipped_orders_raw = $pdo->query("
    SELECT r.*, c.company_name, COALESCE(r.shipping_address, c.shipping_address) AS effective_shipping_address,
           COALESCE(sb.name, b.name, 'Makati') AS branch,
           COALESCE(i.item_name, r.paper_item_name, 'Special Cut Item') AS item_name,
           COALESCE(i.sku, 'SPECIAL') AS sku
    FROM dbo.stock_requests r
    LEFT JOIN dbo.companies c ON r.company_id = c.id
    LEFT JOIN dbo.items i ON r.item_id = i.id
    LEFT JOIN dbo.branches sb ON r.source_branch_id = sb.id
    LEFT JOIN dbo.branches b ON r.branch_id = b.id
    WHERE r.status IN ('Shipped', 'Shipping Already Accepted', 'Delayed')
    ORDER BY r.updated_at DESC
")->fetchAll(PDO::FETCH_ASSOC);
$shipped_orders = groupMakatiTrackingOrders($shipped_orders_raw);

$git_logs = $pdo->query('SELECT TOP (100) * FROM dbo.transaction_logs ORDER BY id DESC')->fetchAll(PDO::FETCH_ASSOC);

$pending_req_count = count($queues_data);
$total_stock = 0;
foreach ($items as $it) {
    $total_stock += (int)($it['quantity'] ?? 0);
}
$dedStmt = $pdo->query("
    SELECT ISNULL(SUM(ABS(quantity_change)), 0)
    FROM dbo.transaction_logs
    WHERE (transaction_type = 'DEDUCTED_STOCK' OR quantity_change < 0)
      AND CAST(created_at AS DATE) = CAST(SYSDATETIME() AS DATE)
");
$total_deducted_today = (int)$dedStmt->fetchColumn();

$maxIdForSku = (int)$pdo->query('SELECT ISNULL(MAX(id), 0) FROM dbo.items')->fetchColumn();
$next_preview_sku = 'TRX-' . str_pad((string)($maxIdForSku + 1), 6, '0', STR_PAD_LEFT);