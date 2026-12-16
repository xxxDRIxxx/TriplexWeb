<?php
declare(strict_types=1);

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

$sessionBranch = strtolower(trim((string)($_SESSION['branch'] ?? '')));
$sessionRole   = strtolower(trim((string)($_SESSION['role'] ?? $_SESSION['role_name'] ?? '')));
$isGlobalAdmin = in_array($sessionRole, ['admin', 'it support', 'it', 'it supp', 'administrator'], true);

if (empty($_SESSION['logged_in']) || ($sessionBranch !== 'makati' && !$isGlobalAdmin)) {
    header('Location: makati_login.php');
    exit;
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

if ((int)$pdo->query('SELECT COUNT(*) FROM dbo.categories')->fetchColumn() === 0) {
    $pdo->exec("INSERT INTO dbo.categories (name) VALUES ('Copy Paper'), ('Special Paper'), ('Supplies')");
}
if ((int)$pdo->query('SELECT COUNT(*) FROM dbo.sizes')->fetchColumn() === 0) {
    $pdo->exec("INSERT INTO dbo.sizes (name) VALUES ('Standard'), ('Short (8.5 x 11 inches)'), ('Long (8.5 x 13 inches)'), ('A4 (8.27 x 11.69 inches)'), ('Special Cut')");
}
if ((int)$pdo->query('SELECT COUNT(*) FROM dbo.markings')->fetchColumn() === 0) {
    $defaultMarkings = ['Pang-uwi', 'Deliver', 'Pick-up', 'Rolls / Jumbo Roll', 'Bond Paper Roll', 'Special Cut Roll'];
    $seedMark = $pdo->prepare('IF NOT EXISTS (SELECT 1 FROM dbo.markings WHERE name = :mk_chk) INSERT INTO dbo.markings (name) VALUES (:mk_ins)');
    foreach ($defaultMarkings as $m) {
        $seedMark->execute([':mk_chk' => $m, ':mk_ins' => $m]);
    }
}

// Ensure shipping_address exists on dbo.companies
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
$self              = 'Makati.php';

$msg = isset($_GET['msg']) ? (string)$_GET['msg'] : '';
$tab = isset($_GET['tab']) ? (string)$_GET['tab'] : 'inventory';
if ($tab === 'queries') {
    $tab = 'history';
}
$search_query = isset($_GET['q']) ? trim((string)$_GET['q']) : '';

if ($search_query !== '' && function_exists('logQueryActivity')) {
    logQueryActivity($pdo, 'Makati Inventory', ['q' => $search_query]);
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

function logMakatiTx(PDO $pdo, string $type, ?int $refId, string $desc, int $qtyChange): void
{
    $stmt = $pdo->prepare(
        'INSERT INTO dbo.transaction_logs (transaction_type, reference_id, description, quantity_change)
         VALUES (:tx_t, :tx_r, :tx_d, :tx_q)'
    );
    $stmt->execute([':tx_t' => $type, ':tx_r' => $refId, ':tx_d' => $desc, ':tx_q' => $qtyChange]);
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
    if ($status === 'Ready for Delivery') {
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
            header('Location: ?tab=history&msg=error_duplicate_company');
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
        header('Location: ?tab=history&msg=company_added');
        exit;
    }
    header('Location: ?tab=history&msg=error_empty_company_name');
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

        // Also sync shipping_address onto pending/active requests for this company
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
        header('Location: ?tab=history&msg=company_updated');
        exit;
    }
    header('Location: ?tab=history&msg=error_company_update');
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

// Notification seen / dismiss actions
if (isset($_POST['action']) && in_array($_POST['action'], ['mark_seen', 'dismiss_notification'], true)) {
    if (!hash_equals((string)$_SESSION['csrf_token'], (string)($_POST['csrf_token'] ?? ''))) {
        die('Invalid CSRF token.');
    }
    $notifId = (int)($_POST['notif_id'] ?? 0);
    if ($notifId > 0) {
        if ($_POST['action'] === 'dismiss_notification') {
            $del = $pdo->prepare('DELETE FROM dbo.branch_notifications WHERE id = :dn_id');
            $del->execute([':dn_id' => $notifId]);
        } elseif (function_exists('markNotificationSeen')) {
            markNotificationSeen($pdo, $notifId);
        }
    }
    header('Location: ?tab=' . urlencode($tab));
    exit;
}

if (isset($_POST['action']) && $_POST['action'] === 'mark_all_seen') {
    if (!hash_equals((string)$_SESSION['csrf_token'], (string)($_POST['csrf_token'] ?? ''))) {
        die('Invalid CSRF token.');
    }
    if (function_exists('markAllNotificationsSeen')) {
        markAllNotificationsSeen($pdo, $makatiBranchId, $currentUserId);
    }
    header('Location: ?tab=' . urlencode($tab));
    exit;
}

// Production status: Done & For Delivery -> updates production_status AND order status
if (isset($_POST['action']) && $_POST['action'] === 'mark_ready_for_delivery') {
    if (!hash_equals((string)$_SESSION['csrf_token'], (string)($_POST['csrf_token'] ?? ''))) {
        die('Invalid CSRF token.');
    }
    $prodId = (int)($_POST['prod_req_id'] ?? 0);
    if ($prodId > 0) {
        $pStmt = $pdo->prepare('SELECT * FROM dbo.stock_requests WHERE id = :pr_id');
        $pStmt->execute([':pr_id' => $prodId]);
        $pRow = $pStmt->fetch(PDO::FETCH_ASSOC);

        if ($pRow) {
            $upd = $pdo->prepare(
                "UPDATE dbo.stock_requests
                 SET production_status = 'Done & For Delivery',
                     status = 'Ready for Delivery',
                     receiving_status = 'Ready for Delivery',
                     updated_at = SYSDATETIME()
                 WHERE id = :pr_upd_id"
            );
            $upd->execute([':pr_upd_id' => $prodId]);

            if (!empty($pRow['parent_request_id'])) {
                $parentUpd = $pdo->prepare(
                    "UPDATE dbo.stock_requests
                     SET status = 'Ready for Delivery',
                         receiving_status = 'Ready for Delivery',
                         updated_at = SYSDATETIME()
                     WHERE id = :parent_id AND status = 'Pending'"
                );
                $parentUpd->execute([':parent_id' => (int)$pRow['parent_request_id']]);
            }

            if (!empty($pRow['source_branch_id']) && function_exists('createPortalNotification')) {
                $itemLabel = (string)($pRow['paper_item_name'] ?? 'Production Item');
                $qtyVal    = (int)($pRow['quantity'] ?? 0);
                createPortalNotification(
                    $pdo,
                    (int)$pRow['source_branch_id'],
                    'PRODUCTION_READY',
                    'Production Done & For Delivery',
                    "Production for {$qtyVal} unit(s) of {$itemLabel} (#{$prodId}) is DONE & For Delivery. Order status updated to Ready for Delivery.",
                    $makatiBranchId,
                    !empty($pRow['item_id']) ? (int)$pRow['item_id'] : null,
                    $prodId,
                    null,
                    'PRODUCTION'
                );
            }
        }
    }
    header('Location: ?tab=production&msg=production_done_for_delivery');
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
    header('Location: ?tab=inventory&msg=manual_stock_requested');
    exit;
}

// Scheduling Phase: limited to timeframe given per order
if (isset($_POST['action']) && $_POST['action'] === 'schedule_request_custom') {
    if (!hash_equals((string)$_SESSION['csrf_token'], (string)($_POST['csrf_token'] ?? ''))) {
        die('Invalid CSRF token.');
    }
    $reqId         = (int)($_POST['req_id'] ?? 0);
    $chosenSchedDt = trim((string)($_POST['scheduled_date'] ?? ''));

    $rStmt = $pdo->prepare("SELECT * FROM dbo.stock_requests WHERE id = :sch_id AND status IN ('Approved', 'Ready for Delivery')");
    $rStmt->execute([':sch_id' => $reqId]);
    $rRow = $rStmt->fetch(PDO::FETCH_ASSOC);

    if ($rRow) {
        $bounds = getMakatiTimeframeBounds($rRow);
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $chosenSchedDt) || $chosenSchedDt < $bounds['min'] || $chosenSchedDt > $bounds['max']) {
            $_SESSION['last_request_error'] = "Schedule date must be within order timeframe ({$bounds['min']} to {$bounds['max']}).";
            header("Location: {$self}?tab=tracking&msg=error_schedule_bounds");
            exit;
        }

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
        header("Location: {$self}?tab=tracking&msg=req_scheduled");
        exit;
    }
    header("Location: {$self}?tab=tracking&msg=not_found");
    exit;
}

// Ship scheduled item to In Transit
if (isset($_GET['action']) && $_GET['action'] === 'ship_request') {
    $reqId = (int)($_GET['id'] ?? 0);
    $stmt = $pdo->prepare(
        "UPDATE dbo.stock_requests
         SET status = 'Shipped', shipped_by = :sh_by, updated_at = SYSDATETIME()
         WHERE id = :sh_id AND status = 'Scheduled'"
    );
    $stmt->execute([
        ':sh_by' => $activePersonnel,
        ':sh_id' => $reqId,
    ]);
    header("Location: {$self}?tab=tracking&msg=req_shipped");
    exit;
}

// In Transit outcome: Delivered (Completed) OR Delayed (reason + new redelivery date/time)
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
        if ($outcome === 'delivered') {
            $upd = $pdo->prepare(
                "UPDATE dbo.stock_requests
                 SET status = 'Delivered',
                     receiving_status = 'Delivered',
                     received_by = :del_by,
                     manifesting_code = :del_code,
                     received_at = SYSDATETIME(),
                     updated_at = SYSDATETIME()
                 WHERE id = :del_id"
            );
            $upd->execute([
                ':del_by'   => $activePersonnel,
                ':del_code' => $manifestCode !== '' ? $manifestCode : ('DEL-' . date('Ymd') . '-' . $reqId),
                ':del_id'   => $reqId,
            ]);
            logMakatiTx($pdo, 'DELIVERED_ORDER', $reqId, "Order #{$reqId} confirmed delivered by {$activePersonnel}", 0);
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
            logMakatiTx($pdo, 'DELAYED_ORDER', $reqId, "Order #{$reqId} delayed ({$delayReason}); redelivery set to {$normalizedDt}", 0);
            header("Location: {$self}?tab=tracking&msg=order_delayed_rescheduled");
            exit;
        }
    }
    header("Location: {$self}?tab=tracking&msg=invalid_transit_action");
    exit;
}

// Accept / Reject / Admin Lock Override on Queue & Cross-Branch Transfer Requests
if (isset($_POST['action']) && in_array($_POST['action'], ['approve_request', 'reject_request', 'admin_unlock_request'], true)) {
    if (!hash_equals((string)$_SESSION['csrf_token'], (string)($_POST['csrf_token'] ?? ''))) {
        die('Invalid CSRF token.');
    }

    $reqId  = (int)($_POST['req_id'] ?? 0);
    $reason = trim((string)($_POST['rejection_reason'] ?? ''));

    if ($_POST['action'] === 'admin_unlock_request') {
        if (!$isAdminUser) {
            header('Location: ?tab=queues&msg=error_admin_only');
            exit;
        }
        $overrideBranchId = (int)($_POST['override_branch_id'] ?? $makatiBranchId);
        $upd = $pdo->prepare(
            "UPDATE dbo.stock_requests
             SET is_locked = 0,
                 status = 'Pending',
                 branch_id = :ul_bid,
                 accepted_by_branch_id = NULL,
                 accepted_by_branch_name = NULL,
                 accepted_by_role = NULL,
                 accepted_at = NULL,
                 updated_at = SYSDATETIME()
             WHERE id = :ul_id"
        );
        $upd->execute([':ul_bid' => $overrideBranchId, ':ul_id' => $reqId]);
        header('Location: ?tab=queues&msg=request_unlocked');
        exit;
    }

    if ($_POST['action'] === 'reject_request' && $reason === '') {
        header('Location: ?tab=queues&msg=missing_reject_reason');
        exit;
    }

    $reqStmt = $pdo->prepare('SELECT * FROM dbo.stock_requests WHERE id = :qr_id');
    $reqStmt->execute([':qr_id' => $reqId]);
    $reqRow = $reqStmt->fetch(PDO::FETCH_ASSOC);

    if ($reqRow) {
        $pdo->beginTransaction();
        try {
            $newStatus = ($_POST['action'] === 'approve_request') ? 'Approved' : 'Rejected';
            $actorRole = (string)($_SESSION['role'] ?? $_SESSION['role_name'] ?? 'Operations');

            if ($newStatus === 'Approved') {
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
                    ':ap_id'   => $reqId,
                ]);

                $markN = $pdo->prepare('UPDATE dbo.branch_notifications SET is_seen = 1, is_read = 1 WHERE related_request_id = :n_req_id');
                $markN->execute([':n_req_id' => $reqId]);

                if (!empty($reqRow['source_branch_id']) && (int)$reqRow['source_branch_id'] !== $makatiBranchId && function_exists('createPortalNotification')) {
                    $itemLbl = (string)($reqRow['paper_item_name'] ?? 'Stock Item');
                    $qLbl    = (int)($reqRow['quantity'] ?? 0);
                    createPortalNotification(
                        $pdo,
                        (int)$reqRow['source_branch_id'],
                        'TRANSFER_ACCEPTED',
                        'Stock Request Accepted & Locked by Makati',
                        "Makati ({$activePersonnel}) accepted and locked your replenishment request for {$qLbl} unit(s) of {$itemLbl}.",
                        $makatiBranchId,
                        !empty($reqRow['item_id']) ? (int)$reqRow['item_id'] : null,
                        $reqId,
                        null,
                        'OTHER_BRANCH_STOCK'
                    );
                }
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
                    ':rj_id'     => $reqId,
                ]);
            }

            $targetItemId = (int)($reqRow['item_id'] ?? 0);
            $reqQty       = max(0, (int)($reqRow['quantity'] ?? 0));
            if ($newStatus === 'Approved' && $targetItemId > 0 && $reqQty > 0 && function_exists('deductItemStockSafely')) {
                deductItemStockSafely($pdo, $targetItemId, $reqQty);
                logMakatiTx($pdo, 'DEDUCTED_STOCK', $reqId, "Approved request #{$reqId} by {$activePersonnel} (Qty: {$reqQty})", -$reqQty);
            }

            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('Makati queue action error: ' . $e->getMessage());
        }
    }

    header('Location: ?tab=queues&msg=' . ($_POST['action'] === 'approve_request' ? 'request_approved' : 'request_rejected'));
    exit;
}

if (isset($_POST['action']) && $_POST['action'] === 'bulk_approve') {
    if (!hash_equals((string)$_SESSION['csrf_token'], (string)($_POST['csrf_token'] ?? ''))) {
        die('Invalid CSRF token.');
    }
    $refTab = $_POST['tab'] ?? 'queues';
    $ids = $_POST['request_ids'] ?? [];
    if (is_array($ids) && !empty($ids)) {
        foreach ($ids as $rawId) {
            $reqId = (int)$rawId;
            $pdo->beginTransaction();
            try {
                $reqStmt = $pdo->prepare("SELECT * FROM dbo.stock_requests WITH (UPDLOCK, ROWLOCK) WHERE id = :ba_id AND status = 'Pending'");
                $reqStmt->execute([':ba_id' => $reqId]);
                $reqRow = $reqStmt->fetch(PDO::FETCH_ASSOC);
                if ($reqRow) {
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
                        ':ba_upd_id' => $reqId,
                    ]);
                    $targetItemId = (int)($reqRow['item_id'] ?? 0);
                    $reqQty = max(0, (int)($reqRow['quantity'] ?? 0));
                    if ($targetItemId > 0 && $reqQty > 0 && function_exists('deductItemStockSafely')) {
                        deductItemStockSafely($pdo, $targetItemId, $reqQty);
                        logMakatiTx($pdo, 'DEDUCTED_STOCK', $reqId, "Bulk approved request #{$reqId} by {$activePersonnel}", -$reqQty);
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
            $stmt = $pdo->prepare("IF NOT EXISTS (SELECT 1 FROM {$tbl} WHERE name = :cfg_chk) INSERT INTO {$tbl} (name) VALUES (:cfg_ins)");
            $stmt->execute([':cfg_chk' => $val, ':cfg_ins' => $val]);
        }
        header("Location: {$self}?tab=markings&msg={$mCode}");
        exit;
    }
}

foreach (['delete_category' => ['dbo.categories', 'cat_deleted'], 'delete_size' => ['dbo.sizes', 'size_deleted'], 'delete_marking' => ['dbo.markings', 'marking_deleted']] as $act => [$tbl, $mCode]) {
    if (isset($_GET['action']) && $_GET['action'] === $act) {
        $stmt = $pdo->prepare("DELETE FROM {$tbl} WHERE id = :cfg_del_id");
        $stmt->execute([':cfg_del_id' => (int)$_GET['id']]);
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
    if ($qty > 0) {
        logMakatiTx($pdo, 'ADDED_STOCK', $newId, "Added item {$itemName} ({$sku}) qty {$qty} by {$activePersonnel}", $qty);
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
    if ($oldQty !== $qty) {
        $diff = $qty - $oldQty;
        logMakatiTx($pdo, $diff > 0 ? 'ADDED_STOCK' : 'DEDUCTED_STOCK', $id, "Updated item {$itemName} from {$oldQty} to {$qty} by {$activePersonnel}", $diff);
    }
    header("Location: {$self}?tab=inventory&msg=item_updated");
    exit;
}

if (isset($_GET['action']) && $_GET['action'] === 'delete_item') {
    $stmt = $pdo->prepare('DELETE FROM dbo.items WHERE id = :del_it_id');
    $stmt->execute([':del_it_id' => (int)$_GET['id']]);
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
    header('Location: ?tab=inventory&msg=error_catalog');
    exit;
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

// Multi-item Stock Request Submission (Pop-up modal)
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
              priority, target_date, status, batch_reference, request_type, paper_item_name, special_cut_size,
              width, height, unit, marking, care_of, receiving_status, created_at, updated_at)
             VALUES
             (:sr_item_id, :sr_req_by, :sr_cid, :sr_bid, :sr_sbid, :sr_qty, :sr_purpose, :sr_remarks, :sr_saddr,
              :sr_prio, :sr_tdate, 'Pending', :sr_bref, :sr_rtype, :sr_pname, :sr_csize,
              :sr_w, :sr_h, :sr_unit, :sr_mark, :sr_co, 'For Receiving', SYSDATETIME(), SYSDATETIME())"
        );

        $getNewReqId = $pdo->prepare('SELECT TOP (1) id FROM dbo.stock_requests WHERE batch_reference = :sr_find_bref ORDER BY id DESC');

        $shortageWarnings = [];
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

            $stmt->execute([
                ':sr_item_id'  => ($r_type === 'STANDARD' && $iid > 0) ? $iid : null,
                ':sr_req_by'   => $requested_by,
                ':sr_cid'      => $company_id > 0 ? $company_id : null,
                ':sr_bid'      => $sourceBranchId,
                ':sr_sbid'     => $sourceBranchId,
                ':sr_qty'      => $qty,
                ':sr_purpose'  => $purpose,
                ':sr_remarks'  => $remarksMsg !== '' ? $remarksMsg : null,
                ':sr_saddr'    => $resolvedShipAddr !== '' ? substr($resolvedShipAddr, 0, 495) : null,
                ':sr_prio'     => $priority,
                ':sr_tdate'    => $target_date,
                ':sr_bref'     => $batch_ref,
                ':sr_rtype'    => $r_type,
                ':sr_pname'    => $pName,
                ':sr_csize'    => ($r_type === 'SPECIAL') ? trim((string)($cut_sizes[$i] ?? '')) : null,
                ':sr_w'        => ($r_type === 'SPECIAL' && !empty($widths[$i])) ? (float)$widths[$i] : null,
                ':sr_h'        => ($r_type === 'SPECIAL' && !empty($heights[$i])) ? (float)$heights[$i] : null,
                ':sr_unit'     => ($r_type === 'SPECIAL') ? trim((string)($units[$i] ?? 'in')) : null,
                ':sr_mark'     => $marking !== '' ? $marking : null,
                ':sr_co'       => $careOf !== '' ? $careOf : null,
            ]);

            $newReqId = (int)($pdo->lastInsertId() ?: 0);
            if ($newReqId <= 0) {
                $getNewReqId->execute([':sr_find_bref' => $batch_ref]);
                $newReqId = (int)($getNewReqId->fetchColumn() ?: 0);
            }

            if ($r_type === 'STANDARD' && $iid > 0 && function_exists('deductItemStockSafely')) {
                deductItemStockSafely($pdo, $iid, $qty);
            }
            if (function_exists('processShortfallAndAutoTransfer') && $r_type === 'STANDARD' && $iid > 0) {
                $shortInfo = processShortfallAndAutoTransfer(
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
                if (!empty($shortInfo['is_short'])) {
                    $shortageWarnings[] = "{$label}: Stock was {$shortInfo['local_qty']} (short by {$shortInfo['shortfall']}).";
                }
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
            $pdo->commit();
            if (!empty($shortageWarnings)) {
                $_SESSION['flash_shortage_warnings'] = $shortageWarnings;
            }
            header('Location: ?tab=queues&msg=success_request');
            exit;
        }
        $pdo->rollBack();
        header('Location: ?tab=inventory&msg=empty_request');
        exit;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('Makati request error: ' . $e->getMessage());
        $_SESSION['last_request_error'] = $e->getMessage();
        header('Location: ?tab=inventory&msg=error_request');
        exit;
    }
}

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
    WHERE r.status = 'Pending'
    ORDER BY CASE r.priority WHEN 'Rush' THEN 1 WHEN '2-3 Days' THEN 2 ELSE 3 END, r.id ASC
")->fetchAll(PDO::FETCH_ASSOC);

$queues_data = $queue_requests;

$production_data = $pdo->query("
    SELECT r.*, c.company_name, COALESCE(r.shipping_address, c.shipping_address) AS effective_shipping_address,
           COALESCE(sb.name, b.name, 'Makati') AS source_branch_name,
           COALESCE(i.item_name, r.paper_item_name, 'Paper Item') AS item_name,
           COALESCE(i.sku, 'PROD') AS sku
    FROM dbo.stock_requests r
    LEFT JOIN dbo.companies c ON r.company_id = c.id
    LEFT JOIN dbo.items i ON r.item_id = i.id
    LEFT JOIN dbo.branches sb ON r.source_branch_id = sb.id
    LEFT JOIN dbo.branches b ON r.branch_id = b.id
    WHERE r.request_type = 'FOR_PRODUCTION' OR r.production_status IN ('For Production', 'Done & For Delivery', 'Ready for Delivery')
    ORDER BY r.created_at DESC
")->fetchAll(PDO::FETCH_ASSOC);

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
$query_results = $rStmt->fetchAll(PDO::FETCH_ASSOC);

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

$unseenNotifCount = function_exists('countUnseenNotifications') ? countUnseenNotifications($branchNotifications) : 0;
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
    SELECT r.item_id, r.quantity, r.status, r.created_at, r.target_date, r.updated_at, r.priority,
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
    $rType  = (string)($q_req['request_type'] ?? 'STANDARD');
    if ($rType === 'SPECIAL' || $avail < $reqQty) {
        $item_key  = !empty($q_req['item_id']) ? 'ITEM_' . $q_req['item_id'] : 'SPEC_' . $q_req['id'];
        $dim_label = ($rType === 'SPECIAL') ? ' (' . ($q_req['width'] ?? '') . 'x' . ($q_req['height'] ?? '') . ' ' . ($q_req['unit'] ?? '') . ')' : '';
        $shortage  = ($rType === 'SPECIAL') ? $reqQty : max(0, $reqQty - $avail);
        if (!isset($production_items[$item_key])) {
            $production_items[$item_key] = [
                'name'            => ($q_req['item_name'] ?? 'Item') . $dim_label,
                'sku'             => $q_req['sku'] ?? 'SPECIAL',
                'type'            => $rType,
                'requested_qty'   => $reqQty,
                'available_stock' => $avail,
                'shortage_qty'    => $shortage,
                'rush_count'      => (($q_req['priority'] ?? '') === 'Rush') ? 1 : 0,
            ];
        } else {
            $production_items[$item_key]['requested_qty'] += $reqQty;
            $production_items[$item_key]['shortage_qty'] = ($rType !== 'SPECIAL')
                ? max(0, $production_items[$item_key]['requested_qty'] - $production_items[$item_key]['available_stock'])
                : ($production_items[$item_key]['shortage_qty'] + $reqQty);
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
$completed_orders = $compStmt->fetchAll(PDO::FETCH_ASSOC);

$sort_stage1 = $_GET['sort_stage1'] ?? 'priority';
$stage1Order = "CASE r.priority WHEN 'Rush' THEN 1 WHEN '2-3 Days' THEN 2 ELSE 3 END, COALESCE(r.target_date, r.created_at) ASC";
if ($sort_stage1 === 'date_asc') {
    $stage1Order = "COALESCE(r.target_date, r.created_at) ASC, CASE r.priority WHEN 'Rush' THEN 1 WHEN '2-3 Days' THEN 2 ELSE 3 END";
} elseif ($sort_stage1 === 'date_desc') {
    $stage1Order = "COALESCE(r.target_date, r.created_at) DESC, CASE r.priority WHEN 'Rush' THEN 1 WHEN '2-3 Days' THEN 2 ELSE 3 END";
}

$approved_orders = $pdo->query("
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

$scheduled_orders = $pdo->query("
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

$shipped_orders = $pdo->query("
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

$git_logs = $pdo->query('SELECT TOP (100) * FROM dbo.transaction_logs ORDER BY id DESC')->fetchAll(PDO::FETCH_ASSOC);

$pending_req_count = count($queue_requests);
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
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Makati Inventory Hub — Central System</title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    <style>
        :root {
            --sidebar-bg: #081120;
            --sidebar-hover: rgba(255, 255, 255, 0.06);
            --sidebar-text: #cbd5e1;
            --sidebar-active-text: #ffffff;
            --primary: #2563eb;
            --primary-hover: #1d4ed8;
            --bg: #f8fafc;
            --card-bg: #ffffff;
            --text-main: #0f172a;
            --text-muted: #64748b;
            --border-color: #cbd5e1;
            --danger: #ef4444;
            --danger-bg: #fef2f2;
            --warning: #d97706;
            --warning-bg: #fffbeb;
            --success: #059669;
            --success-bg: #ecfdf5;
            --shadow-sm: 0 1px 3px 0 rgba(0, 0, 0, 0.05), 0 1px 2px 0 rgba(0, 0, 0, 0.03);
            --radius: 8px;
        }

        * { box-sizing: border-box; margin: 0; padding: 0; font-family: 'Inter', sans-serif; }

        body {
            background-color: var(--bg);
            color: var(--text-main);
            display: flex;
            min-height: 100vh;
            -webkit-font-smoothing: antialiased;
            overflow-x: hidden;
        }

        .mobile-header {
            display: none;
            position: fixed;
            top: 0; left: 0; right: 0;
            height: 60px;
            background: #081120;
            border-bottom: 1px solid rgba(255, 255, 255, 0.08);
            padding: 0 16px;
            align-items: center;
            justify-content: space-between;
            z-index: 1100;
        }

        .mobile-header h3 { font-size: 1rem; font-weight: 700; color: #ffffff; }
        .menu-toggle-btn { background: none; border: none; font-size: 1.3rem; cursor: pointer; color: #ffffff; }

        .sidebar {
            width: 265px;
            background: linear-gradient(180deg, #091326 0%, #060d1a 100%);
            color: var(--sidebar-text);
            display: flex;
            flex-direction: column;
            flex-shrink: 0;
            border-right: 1px solid rgba(255, 255, 255, 0.06);
            transition: transform 0.3s ease;
            z-index: 1200;
        }

        @media (min-width: 769px) {
            .sidebar {
                position: sticky;
                top: 0;
                height: 100vh;
                overflow-y: auto;
            }
        }

        .sidebar-brand {
            padding: 20px 18px;
            font-size: 1.05rem;
            font-weight: 700;
            color: #ffffff;
            background-color: transparent;
            border-bottom: 1px solid rgba(255, 255, 255, 0.06);
            display: flex;
            align-items: center;
            gap: 12px;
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

        .sidebar-menu { list-style: none; padding: 14px 12px; flex-grow: 1; display: flex; flex-direction: column; gap: 4px; }

        .sidebar-menu li a {
            display: flex;
            align-items: center;
            justify-content: space-between;
            padding: 11px 14px;
            color: var(--sidebar-text);
            text-decoration: none;
            font-weight: 500;
            font-size: 0.875rem;
            border-radius: 8px;
            transition: all 0.18s ease;
        }

        .sidebar-menu li a .menu-content { display: flex; align-items: center; gap: 12px; }

        .sidebar-menu li a .menu-content svg {
            width: 16px;
            height: 16px;
            stroke: currentColor;
            stroke-width: 2;
            fill: none;
            flex-shrink: 0;
            color: #94a3b8;
            opacity: 0.9;
        }

        .sidebar-menu li a:hover { background-color: var(--sidebar-hover); color: #ffffff; }
        .sidebar-menu li a:hover .menu-content svg { color: #ffffff; }

        .sidebar-menu li.active a {
            background-color: var(--primary);
            color: var(--sidebar-active-text);
            font-weight: 600;
            box-shadow: 0 4px 12px rgba(37, 99, 235, 0.35);
        }
        .sidebar-menu li.active a .menu-content svg { opacity: 1; color: #ffffff; stroke: #ffffff; }
        .sidebar-menu li.active .nav-badge { background: rgba(255, 255, 255, 0.2); color: #ffffff; }

        .nav-badge, .nav-badge-rush { font-size: 0.7rem; font-weight: 700; padding: 2px 8px; border-radius: 20px; }
        .nav-badge { background: rgba(148, 163, 184, 0.18); color: #e2e8f0; }
        .nav-badge-rush { background: rgba(239, 68, 68, 0.22); color: #fca5a5; }

        .sidebar-backup-item { margin-top: 8px; padding-top: 4px; }
        .sidebar-backup-link {
            background-color: rgba(16, 185, 129, 0.1) !important;
            border: 1px solid rgba(16, 185, 129, 0.35);
            color: #34d399 !important;
            font-weight: 600 !important;
            justify-content: flex-start !important;
        }
        .sidebar-backup-link:hover { background-color: rgba(16, 185, 129, 0.18) !important; color: #6ee7b7 !important; }
        .sidebar-backup-link .menu-content svg { color: #34d399 !important; }

        .sidebar-user-footer {
            margin-top: auto;
            padding: 16px 14px 8px;
            border-top: 1px solid rgba(255, 255, 255, 0.08);
            display: flex;
            align-items: center;
            gap: 12px;
        }

        .sidebar-user-avatar {
            width: 30px;
            height: 30px;
            background: #06b6d4;
            color: #081120;
            border-radius: 50%;
            display: flex;
            align-items: center;
            justify-content: center;
            flex-shrink: 0;
        }

        .sidebar-logout-link {
            color: #f87171 !important;
            font-weight: 500 !important;
            padding-top: 8px !important;
            padding-bottom: 8px !important;
        }
        .sidebar-logout-link:hover { background-color: rgba(239, 68, 68, 0.12) !important; color: #fca5a5 !important; }
        .sidebar-logout-link .menu-content svg { color: #f87171 !important; }

        .main-content { flex-grow: 1; padding: 24px 28px; width: 100%; max-width: 100%; overflow-x: hidden; }

        .top-utility-bar {
            display: flex;
            flex-wrap: wrap;
            justify-content: space-between;
            align-items: center;
            gap: 10px;
            margin-bottom: 16px;
            padding-bottom: 10px;
            border-bottom: 1px solid var(--border-color);
        }

        header { margin-bottom: 20px; }
        header h1 { font-size: 1.4rem; font-weight: 700; color: var(--text-main); letter-spacing: -0.5px; }
        header p { color: var(--text-muted); font-size: 0.85rem; margin-top: 4px; }

        .alert {
            padding: 12px 16px;
            border-radius: var(--radius);
            margin-bottom: 16px;
            font-weight: 500;
            font-size: 0.85rem;
            box-shadow: var(--shadow-sm);
        }
        .alert-success { background-color: var(--success-bg); color: var(--success); border: 1px solid #a7f3d0; }
        .alert-danger { background-color: var(--danger-bg); color: var(--danger); border: 1px solid #fca5a5; }
        .alert-warning { background-color: var(--warning-bg); color: #92400e; border: 1px solid #fde68a; }
        .alert-info { background-color: #eff6ff; color: #1d4ed8; border: 1px solid #bfdbfe; }

        .stats-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(160px, 1fr)); gap: 14px; margin-bottom: 20px; }
        .stat-card { background: var(--card-bg); padding: 16px; border-radius: var(--radius); border: 1px solid var(--border-color); box-shadow: var(--shadow-sm); }
        .stat-card span { font-size: 0.72rem; color: var(--text-muted); font-weight: 600; text-transform: uppercase; }
        .stat-card h3 { margin-top: 6px; font-size: 1.35rem; font-weight: 700; color: var(--text-main); font-variant-numeric: tabular-nums; }

        .toolbar { display: flex; flex-wrap: wrap; justify-content: space-between; align-items: center; gap: 10px; margin-bottom: 12px; }
        .toolbar h2 { font-size: 1.05rem; font-weight: 600; color: var(--text-main); }

        .btn {
            background-color: var(--primary);
            color: white;
            border: none;
            padding: 7px 12px;
            border-radius: 6px;
            cursor: pointer;
            font-weight: 500;
            font-size: 0.8rem;
            text-decoration: none;
            display: inline-flex;
            align-items: center;
            gap: 5px;
            transition: all 0.2s;
            box-shadow: var(--shadow-sm);
            white-space: nowrap;
        }
        .btn:hover { background-color: var(--primary-hover); }
        .btn-success { background-color: var(--success); }
        .btn-success:hover { background-color: #047857; }
        .btn-danger { background-color: var(--danger); }
        .btn-danger:hover { background-color: #dc2626; }
        .btn-warning { background-color: #ffffff; color: #334155; border: 1px solid var(--border-color); }
        .btn-warning:hover { background-color: #f8fafc; }
        .btn-info { background-color: #0284c7; color: #ffffff; }
        .btn-info:hover { background-color: #0369a1; }

        .catalog-grid { display: grid; grid-template-columns: 1fr; gap: 16px; margin-bottom: 16px; }
        .catalog-card { background: var(--card-bg); border: 1px solid var(--border-color); border-radius: var(--radius); padding: 14px; }
        .catalog-card h4 { font-size: 0.88rem; margin-bottom: 10px; color: var(--text-main); }
        .inline-form-row { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; }
        .inline-form-row input, .inline-form-row select { padding: 7px 10px; border: 1px solid var(--border-color); border-radius: 6px; font-size: 0.8rem; background: #fff; }

        .split-inventory-container { display: grid; grid-template-columns: 1fr 1fr; gap: 20px; align-items: start; }
        .three-col-container { display: grid; grid-template-columns: repeat(3, 1fr); gap: 16px; align-items: start; }
        .three-screen-container { display: grid; grid-template-columns: 1.2fr 240px 240px; gap: 12px; align-items: start; }
        .split-col { min-width: 0; }

        .excel-table-card {
            background: var(--card-bg);
            border-radius: 10px;
            border: 1px solid var(--border-color);
            box-shadow: var(--shadow-sm);
            width: 100%;
            max-height: 540px;
            overflow: auto;
            margin-bottom: 20px;
        }

        .excel-grid {
            width: 100%;
            border-collapse: separate;
            border-spacing: 0;
            text-align: left;
            font-size: 0.8rem;
            font-variant-numeric: tabular-nums;
        }

        .excel-grid th, .excel-grid td {
            padding: 7px 9px;
            border-right: 1px solid var(--border-color);
            border-bottom: 1px solid var(--border-color);
            vertical-align: middle;
        }

        .excel-grid th {
            position: sticky;
            top: 0;
            z-index: 10;
            background-color: #f1f5f9;
            color: #334155;
            font-weight: 600;
            text-transform: uppercase;
            font-size: 0.7rem;
            letter-spacing: 0.4px;
            box-shadow: inset 0 -1px 0 var(--border-color);
        }

        .excel-grid td { background-color: #ffffff; }
        .excel-grid tbody tr:nth-child(even) td { background-color: #fafafa; }
        .excel-grid tbody tr:hover td { background-color: #f1f5f9; }

        .excel-grid th:first-child {
            left: 0;
            z-index: 12;
            background-color: #f1f5f9;
            box-shadow: inset -1px 0 var(--border-color), inset 0 -1px 0 var(--border-color);
        }

        .excel-grid td:first-child {
            position: sticky;
            left: 0;
            z-index: 5;
            background-color: #ffffff;
            box-shadow: inset -1px 0 var(--border-color);
        }

        .excel-grid tbody tr:nth-child(even) td:first-child { background-color: #fafafa; }
        .excel-grid tbody tr:hover td:first-child { background-color: #f1f5f9; }
        .excel-grid th:last-child, .excel-grid td:last-child { border-right: 0; }
        .excel-grid tbody tr:last-child td { border-bottom: 0; }

        code { font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace; font-size: 0.75rem; background: #f1f5f9; padding: 2px 4px; border-radius: 4px; color: #334155; border: 1px solid #cbd5e1; }

        .badge { padding: 2px 6px; border-radius: 8px; font-size: 0.68rem; font-weight: 600; display: inline-flex; align-items: center; gap: 4px; white-space: nowrap; }
        .badge-success { background-color: var(--success-bg); color: var(--success); }
        .badge-warning { background-color: var(--warning-bg); color: var(--warning); }
        .badge-danger { background-color: var(--danger-bg); color: var(--danger); }
        .badge-normal { background-color: #eff6ff; color: #2563eb; border: 1px solid #bfdbfe; }
        .badge-replenish { background-color: #fff7ed; color: #c2410c; border: 1px solid #fdba74; font-weight: 700; }
        .badge-special { background-color: #fef08a; color: #854d0e; font-weight: 700; padding: 2px 5px; border-radius: 4px; font-size: 0.65rem; border: 1px solid #fde047; }
        .badge-mark { background-color: #f3e8ff; color: #6b21a8; border: 1px solid #d8b4fe; padding: 2px 5px; border-radius: 4px; font-size: 0.65rem; font-weight: 600; }
        .badge-co { color: #0369a1; font-size: 0.75rem; font-weight: 600; }
        .ship-addr-text { color: #475569; font-size: 0.73rem; display: inline-block; margin-top: 2px; }
        .priority-rush { background-color: #fef2f2; color: #dc2626; border: 1px solid #fca5a5; font-weight: 700; }
        .priority-normal { background-color: #eff6ff; color: #2563eb; border: 1px solid #bfdbfe; }
        .priority-wait { background-color: #f1f5f9; color: #64748b; border: 1px solid #cbd5e1; }
        .branch-badge { color: #7e22ce; font-weight: 700; }

        .notif-panel { position: relative; display: inline-block; }
        .notif-dropdown {
            display: none;
            position: absolute;
            right: 0;
            top: 110%;
            width: 440px;
            max-height: 460px;
            overflow-y: auto;
            background: #ffffff;
            border: 1px solid var(--border-color);
            border-radius: var(--radius);
            box-shadow: 0 10px 25px rgba(15, 23, 42, 0.15);
            z-index: 1500;
            padding: 10px;
        }
        .notif-dropdown.open { display: block; }
        .notif-item { padding: 8px 10px; border-radius: 6px; border: 1px solid #e2e8f0; margin-bottom: 8px; font-size: 0.78rem; }
        .notif-unseen { background: #eff6ff; border-left: 3px solid var(--primary); font-weight: 600; }
        .notif-seen { background: #ffffff; border-left: 3px solid #cbd5e1; color: var(--text-muted); }

        .pagination { display: flex; flex-wrap: wrap; justify-content: center; align-items: center; gap: 6px; padding: 10px; background: #f8fafc; border-top: 1px solid var(--border-color); }
        .pagination a, .pagination span { padding: 4px 8px; font-size: 0.78rem; font-weight: 500; border-radius: 4px; text-decoration: none; border: 1px solid var(--border-color); color: var(--text-main); background: #ffffff; }
        .pagination .active { background: var(--primary); color: white; border-color: var(--primary); }

        .modal { display: none; position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(15, 23, 42, 0.5); backdrop-filter: blur(4px); justify-content: center; align-items: center; z-index: 2000; padding: 16px; }
        .modal-content { background: var(--card-bg); padding: 24px; border-radius: var(--radius); width: 100%; max-width: 700px; max-height: 90vh; overflow-y: auto; border: 1px solid var(--border-color); }
        .modal-content h3 { margin-bottom: 16px; font-size: 1.15rem; font-weight: 700; color: var(--text-main); }
        .form-group { margin-bottom: 13px; }
        .form-group label { display: block; margin-bottom: 5px; font-size: 0.8rem; font-weight: 600; color: #475569; }
        .form-group input, .form-group select, .form-group textarea { width: 100%; padding: 9px 12px; border: 1px solid var(--border-color); border-radius: 6px; font-size: 0.85rem; color: var(--text-main); background-color: #fff; }
        .form-group input:read-only { background-color: #f8fafc; color: var(--text-muted); }
        .item-line-card { border: 1px solid #cbd5e1; background: #f8fafc; border-radius: 8px; padding: 12px; margin-bottom: 12px; }
        .modal-actions { margin-top: 20px; display: flex; justify-content: flex-end; gap: 8px; }

        @media print {
            .sidebar, .toolbar, .alert, .modal, .no-print, .mobile-header, .top-utility-bar { display: none !important; }
            .main-content { padding: 0 !important; margin: 0 !important; width: 100% !important; }
        }
        @media (max-width: 1200px) { .catalog-grid, .three-screen-container, .split-inventory-container, .three-col-container { grid-template-columns: 1fr !important; } }
        @media (max-width: 768px) {
            .mobile-header { display: flex; }
            body { flex-direction: column; padding-top: 60px; }
            .sidebar { position: fixed; top: 60px; left: -265px; height: calc(100vh - 60px); width: 265px; background: linear-gradient(180deg, #091326 0%, #060d1a 100%); transition: transform 0.3s ease; }
            .sidebar.mobile-open { transform: translateX(265px); }
            .main-content { padding: 14px; margin-left: 0 !important; }
        }
    </style>
</head>
<body>

<div class="mobile-header no-print">
    <h3>Makati Hub</h3>
    <button class="menu-toggle-btn" onclick="toggleMobileMenu()">☰</button>
</div>

<div class="sidebar no-print" id="sidebarNav">
    <div class="sidebar-brand">
        <span class="brand-logo-mark">
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2">
                <path d="M21 16V8a2 2 0 0 0-1-1.73l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.73l7 4a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 16z"></path>
            </svg>
        </span>
        <span>Makati Inventory Hub</span>
    </div>
    <ul class="sidebar-menu">
        <li class="<?php echo $tab === 'inventory' ? 'active' : ''; ?>">
            <a href="<?php echo $self; ?>?tab=inventory">
                <span class="menu-content">
                    <svg viewBox="0 0 24 24"><path d="M21 16V8a2 2 0 0 0-1-1.73l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.73l7 4a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 16z"></path></svg>
                    Items &amp; Stocks
                </span>
            </a>
        </li>

        <li class="<?php echo $tab === 'queues' ? 'active' : ''; ?>">
            <a href="<?php echo $self; ?>?tab=queues">
                <span class="menu-content">
                    <svg viewBox="0 0 24 24"><polyline points="22 12 18 12 15 21 9 3 6 12 2 12"></polyline></svg>
                    Queue &amp; Production
                </span>
                <?php if ($pending_req_count > 0): ?>
                    <span class="nav-badge"><?php echo $pending_req_count; ?></span>
                <?php endif; ?>
            </a>
        </li>

        <li class="<?php echo $tab === 'production' ? 'active' : ''; ?>">
            <a href="<?php echo $self; ?>?tab=production">
                <span class="menu-content">
                    <svg viewBox="0 0 24 24"><rect x="2" y="7" width="20" height="14" rx="2"></rect><path d="M16 21V5a2 2 0 0 0-2-2h-4a2 2 0 0 0-2 2v16"></path></svg>
                    For Production
                </span>
                <?php if (!empty($production_data)): ?><span class="nav-badge"><?php echo count($production_data); ?></span><?php endif; ?>
            </a>
        </li>

        <li class="<?php echo $tab === 'special_cut' ? 'active' : ''; ?>">
            <a href="<?php echo $self; ?>?tab=special_cut">
                <span class="menu-content">
                    <svg viewBox="0 0 24 24"><circle cx="6" cy="6" r="3"></circle><circle cx="6" cy="18" r="3"></circle><line x1="20" y1="4" x2="8.12" y2="15.88"></line></svg>
                    Special Cut Orders
                </span>
                <?php if (!empty($special_cut_orders)): ?><span class="nav-badge"><?php echo count($special_cut_orders); ?></span><?php endif; ?>
            </a>
        </li>

        <li class="<?php echo $tab === 'tracking' ? 'active' : ''; ?>">
            <a href="<?php echo $self; ?>?tab=tracking">
                <span class="menu-content">
                    <svg viewBox="0 0 24 24"><rect x="1" y="3" width="15" height="13"></rect><polygon points="16 8 20 8 23 11 23 16 16 16 16 8"></polygon></svg>
                    Shipping &amp; Tracking
                </span>
            </a>
        </li>

        <li class="<?php echo $tab === 'completed' ? 'active' : ''; ?>">
            <a href="<?php echo $self; ?>?tab=completed">
                <span class="menu-content">
                    <svg viewBox="0 0 24 24"><path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"></path><polyline points="22 4 12 14.01 9 11.01"></polyline></svg>
                    Complete Items
                </span>
                <?php if ($completed_count > 0): ?><span class="nav-badge"><?php echo $completed_count; ?></span><?php endif; ?>
            </a>
        </li>

        <li class="<?php echo $tab === 'history' ? 'active' : ''; ?>">
            <a href="<?php echo $self; ?>?tab=history">
                <span class="menu-content">
                    <svg viewBox="0 0 24 24"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path></svg>
                    Request History &amp; Queries
                </span>
            </a>
        </li>

        <li class="<?php echo $tab === 'general_info' ? 'active' : ''; ?>">
            <a href="<?php echo $self; ?>?tab=general_info">
                <span class="menu-content">
                    <svg viewBox="0 0 24 24"><circle cx="12" cy="12" r="10"></circle><line x1="12" y1="16" x2="12" y2="12"></line></svg>
                    General Information
                </span>
            </a>
        </li>

        <li class="<?php echo $tab === 'markings' ? 'active' : ''; ?>">
            <a href="<?php echo $self; ?>?tab=markings">
                <span class="menu-content">
                    <svg viewBox="0 0 24 24"><path d="M4 15s1-1 4-1 5 2 8 2 4-1 4-1V3s-1 1-4 1-5-2-8-2-4 1-4 1z"></path></svg>
                    Markings &amp; Config
                </span>
            </a>
        </li>

        <li class="sidebar-backup-item">
            <a href="<?php echo $self; ?>?action=export_csv" class="sidebar-backup-link">
                <span class="menu-content">
                    <svg viewBox="0 0 24 24"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path><polyline points="14 2 14 8 20 8"></polyline></svg>
                    Generate Backup CSV
                </span>
            </a>
        </li>

        <li class="sidebar-user-footer">
            <div class="sidebar-user-avatar">
                <svg width="16" height="16" viewBox="0 0 24 24" fill="currentColor">
                    <path d="M12 12a4.5 4.5 0 1 0 0-9 4.5 4.5 0 0 0 0 9zm0 2c-4.42 0-8 2.24-8 5v1h16v-1c0-2.76-3.58-5-8-5z"></path>
                </svg>
            </div>
            <div style="line-height: 1.25;">
                <span style="display: block; font-weight: 700; color: #ffffff; font-size: 0.85rem;">
                    <?php echo htmlspecialchars((string)($_SESSION['full_name'] ?? $_SESSION['name'] ?? $_SESSION['username'] ?? 'Makati User')); ?>
                </span>
                <span style="font-size: 0.72rem; color: #94a3b8;">
                    Makati Hub
                </span>
            </div>
        </li>

        <li>
            <a href="makati_login.php?action=logout" class="sidebar-logout-link">
                <span class="menu-content">
                    <svg viewBox="0 0 24 24"><path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"></path><polyline points="16 17 21 12 16 7"></polyline><line x1="21" y1="12" x2="9" y2="12"></line></svg>
                    Logout
                </span>
            </a>
        </li>
    </ul>
</div>

<div class="main-content">

    <div class="top-utility-bar no-print">
        <div style="display:flex; align-items:center; gap:8px; flex-wrap:wrap;">
            <a href="../index.php" class="btn btn-warning">← Back to Dashboard</a>
            <button type="button" class="btn btn-success" onclick="openModal('addRequestModal')">+ File a Stock Request</button>
            <span class="badge badge-normal">
                <?php echo $canSeeAllBranches ? 'Makati Hub (Cross-Branch View Enabled)' : 'Makati Hub (Makati Branch Scope)'; ?>
            </span>
        </div>

        <div class="notif-panel">
            <button type="button" class="btn btn-warning" onclick="toggleNotifDropdown()">
                🔔 Notifications <?php if ($unseenNotifCount > 0): ?><span class="nav-badge-rush"><?php echo $unseenNotifCount; ?></span><?php endif; ?>
            </button>
            <div id="notifDropdown" class="notif-dropdown">
                <div class="toolbar" style="margin-bottom:8px;">
                    <strong style="font-size:0.82rem;">Notifications &amp; Branch Requests (<?php echo count($branchNotifications); ?>)</strong>
                    <?php if ($unseenNotifCount > 0): ?>
                        <form method="POST" style="display:inline;">
                            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars((string)$_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8'); ?>">
                            <input type="hidden" name="action" value="mark_all_seen">
                            <button type="submit" class="btn btn-warning" style="padding:3px 7px; font-size:0.7rem;">Mark all seen</button>
                        </form>
                    <?php endif; ?>
                </div>
                <?php if (empty($branchNotifications)): ?>
                    <p style="font-size:0.8rem; color:var(--text-muted); padding:10px 0;">No notifications.</p>
                <?php else: ?>
                    <?php foreach ($branchNotifications as $bn): ?>
                        <?php
                        $seen     = !empty($bn['is_seen']) || !empty($bn['is_read']);
                        $relReqId = (int)($bn['related_request_id'] ?? 0);
                        $relStat  = (string)($bn['related_request_status'] ?? '');
                        ?>
                        <div class="notif-item <?php echo $seen ? 'notif-seen' : 'notif-unseen'; ?>">
                            <div style="display:flex; justify-content:space-between; gap:6px;">
                                <strong><?php echo htmlspecialchars((string)($bn['title'] ?? 'Notification')); ?></strong>
                                <?php if (!empty($bn['source_branch_name'])): ?>
                                    <span class="badge badge-normal">From: <?php echo htmlspecialchars((string)$bn['source_branch_name']); ?></span>
                                <?php endif; ?>
                            </div>
                            <div style="margin-top:3px;"><?php echo htmlspecialchars((string)($bn['message'] ?? '')); ?></div>
                            <div style="margin-top:6px; display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:4px;">
                                <small><?php echo htmlspecialchars((string)($bn['created_at'] ?? '')); ?></small>
                                <div style="display:flex; gap:4px; align-items:center;">
                                    <?php if ($relReqId > 0 && $relStat === 'Pending' && $canAcceptStock): ?>
                                        <form method="POST" style="display:inline;">
                                            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars((string)$_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8'); ?>">
                                            <input type="hidden" name="action" value="approve_request">
                                            <input type="hidden" name="req_id" value="<?php echo $relReqId; ?>">
                                            <button type="submit" class="btn btn-success" style="padding:2px 7px; font-size:0.68rem;">✓ Accept &amp; Lock</button>
                                        </form>
                                    <?php elseif ($relReqId > 0 && $relStat !== '' && $relStat !== 'Pending'): ?>
                                        <span class="badge badge-success"><?php echo htmlspecialchars($relStat); ?></span>
                                    <?php endif; ?>

                                    <?php if (!$seen): ?>
                                        <form method="POST" style="display:inline;">
                                            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars((string)$_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8'); ?>">
                                            <input type="hidden" name="action" value="mark_seen">
                                            <input type="hidden" name="notif_id" value="<?php echo (int)$bn['id']; ?>">
                                            <button type="submit" class="btn" style="padding:2px 6px; font-size:0.68rem;">Seen</button>
                                        </form>
                                    <?php else: ?>
                                        <span class="badge badge-success">Seen</span>
                                    <?php endif; ?>

                                    <form method="POST" style="display:inline;">
                                        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars((string)$_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8'); ?>">
                                        <input type="hidden" name="action" value="dismiss_notification">
                                        <input type="hidden" name="notif_id" value="<?php echo (int)$bn['id']; ?>">
                                        <button type="submit" class="btn btn-danger" style="padding:2px 6px; font-size:0.68rem;">✕</button>
                                    </form>
                                </div>
                            </div>
                        </div>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <?php if (!empty($flashWarnings)): ?>
        <div class="alert alert-warning no-print">
            <strong>Shortage / Routing Notice:</strong>
            <ul style="margin-left:18px; margin-top:4px;">
                <?php foreach ($flashWarnings as $fw): ?><li><?php echo htmlspecialchars((string)$fw); ?></li><?php endforeach; ?>
            </ul>
        </div>
    <?php endif; ?>

    <?php if ($msg !== ''): ?>
        <?php $isErrMsg = strpos($msg, 'error') === 0 || strpos($msg, 'missing') === 0 || strpos($msg, 'validation') === 0 || strpos($msg, 'invalid') === 0 || $msg === 'not_found'; ?>
        <div class="alert <?php echo $isErrMsg ? 'alert-danger' : 'alert-success'; ?> no-print">
            <?php echo $isErrMsg ? 'Action failed:' : 'Action completed:'; ?> <strong><?php echo htmlspecialchars($msg); ?></strong>
            <?php if (!empty($_SESSION['import_summary'])): ?> — <?php echo htmlspecialchars((string)$_SESSION['import_summary']); unset($_SESSION['import_summary']); ?><?php endif; ?>
            <?php if (!empty($_SESSION['import_error_detail'])): ?> — <?php echo htmlspecialchars((string)$_SESSION['import_error_detail']); unset($_SESSION['import_error_detail']); ?><?php endif; ?>
            <?php if (!empty($_SESSION['last_manual_request_msg'])): ?> — <?php echo htmlspecialchars((string)$_SESSION['last_manual_request_msg']); unset($_SESSION['last_manual_request_msg']); ?><?php endif; ?>
            <?php if (!empty($_SESSION['last_request_error'])): ?> — <?php echo htmlspecialchars((string)$_SESSION['last_request_error']); unset($_SESSION['last_request_error']); ?><?php endif; ?>
        </div>
    <?php endif; ?>

    <div class="stats-grid no-print">
        <div class="stat-card"><span>Total Visible Items</span><h3><?php echo number_format(count($items)); ?></h3></div>
        <div class="stat-card"><span>Pending Queue</span><h3 style="color: var(--warning);"><?php echo $pending_req_count; ?></h3></div>
        <div class="stat-card"><span>For Production</span><h3 style="color: #c2410c;"><?php echo count($production_items); ?></h3></div>
        <div class="stat-card"><span>Deducted Today</span><h3 style="color: var(--danger);">-<?php echo number_format($total_deducted_today); ?></h3></div>
        <div class="stat-card"><span>Available Stocks</span><h3 style="color: var(--primary);"><?php echo number_format($total_stock); ?></h3></div>
    </div>

    <?php if ($tab === 'inventory'): ?>
        <header>
            <h1>Inventory Management (Makati Hub)</h1>
            <p>Manage Makati regular items and roll items in the split view below, or import items using the downloadable CSV/Excel template.</p>
        </header>

        <div class="catalog-grid">
            <div class="catalog-card">
                <div class="toolbar" style="margin-bottom:8px;">
                    <h4 style="margin-bottom:0;">Import Inventory Excel / CSV (<code>InventoryItemID, InventoryItemDescription, InventoryCategoryID</code>)</h4>
                    <a href="<?php echo $self; ?>?action=download_inventory_template" class="btn btn-warning">⬇ Download Form Template (CSV/Excel)</a>
                </div>
                <form method="POST" enctype="multipart/form-data" class="inline-form-row">
                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars((string)$_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8'); ?>">
                    <input type="hidden" name="catalog_action" value="import_items_excel">
                    <input type="file" name="item_excel" accept=".xls,.xlsx,.csv" required style="flex:1; min-width:150px;">
                    <input type="number" name="default_import_qty" value="0" min="0" style="width:70px;">
                    <button type="submit" class="btn btn-success">Import</button>
                </form>
            </div>
        </div>

        <form method="GET" class="inline-form-row" style="margin-bottom:14px;">
            <input type="hidden" name="tab" value="inventory">
            <input type="text" name="q" value="<?php echo htmlspecialchars($search_query); ?>" placeholder="Search SKU or item description..." style="flex:1; min-width:180px;">
            <?php if ($canSeeAllBranches): ?>
                <select name="filter_branch_id">
                    <option value="">All Branches</option>
                    <?php foreach ($allBranchesList as $br): ?>
                        <option value="<?php echo (int)$br['id']; ?>" <?php echo ($filterBranchId === (int)$br['id']) ? 'selected' : ''; ?>>
                            <?php echo htmlspecialchars((string)$br['name']); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            <?php endif; ?>
            <button type="submit" class="btn">Filter</button>
        </form>

        <div class="split-inventory-container">
            <div class="split-col">
                <div class="toolbar">
                    <h2>Regular Items</h2>
                    <button type="button" class="btn" onclick="openModal('addItemModal')">+ Add Item</button>
                </div>
                <div class="excel-table-card">
                    <table class="excel-grid">
                        <thead><tr><th>SKU ID</th><th>Item Description</th><th>Qty</th><th>Actions</th></tr></thead>
                        <tbody>
                            <?php if (empty($regular_items)): ?>
                                <tr><td colspan="4" style="text-align:center; color:var(--text-muted); padding:24px;">No regular items.</td></tr>
                            <?php else: ?>
                                <?php foreach ($regular_items as $item): ?>
                                    <tr>
                                        <td><code><?php echo htmlspecialchars((string)($item['sku'] ?? 'N/A')); ?></code></td>
                                        <td>
                                            <strong><?php echo htmlspecialchars((string)$item['item_name']); ?></strong>
                                            <?php if ((int)($item['quantity'] ?? 0) < (int)($item['safety_stock'] ?? 15)): ?>
                                                <span class="badge badge-danger">Low Stock</span>
                                            <?php endif; ?>
                                        </td>
                                        <td><strong><?php echo number_format((int)($item['quantity'] ?? 0)); ?></strong></td>
                                        <td>
                                            <div style="display:flex; gap:3px;">
                                                <button type="button" class="btn btn-warning" style="padding:3px 5px; font-size:0.68rem;"
                                                        onclick="openEditModal(<?php echo (int)$item['id']; ?>, '<?php echo htmlspecialchars((string)$item['item_name'], ENT_QUOTES); ?>', '<?php echo htmlspecialchars((string)($item['sku'] ?? ''), ENT_QUOTES); ?>', '<?php echo htmlspecialchars((string)($item['category'] ?? 'General'), ENT_QUOTES); ?>', '<?php echo htmlspecialchars((string)($item['size'] ?? 'Standard'), ENT_QUOTES); ?>', <?php echo (int)($item['quantity'] ?? 0); ?>, 0, '')">Edit</button>
                                                <a href="<?php echo $self; ?>?action=delete_item&id=<?php echo (int)$item['id']; ?>" class="btn btn-danger" style="padding:3px 5px; font-size:0.68rem;" onclick="return confirm('Delete this item?')">Del</a>
                                            </div>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>

            <div class="split-col">
                <div class="toolbar">
                    <h2 style="color:#0369a1;">Roll Items</h2>
                    <button type="button" class="btn btn-success" onclick="openModal('addRollItemModal')">+ Add Roll</button>
                </div>
                <div class="excel-table-card">
                    <table class="excel-grid">
                        <thead><tr><th>SKU ID</th><th>Roll Description</th><th>Qty</th><th>Actions</th></tr></thead>
                        <tbody>
                            <?php if (empty($roll_items)): ?>
                                <tr><td colspan="4" style="text-align:center; color:var(--text-muted); padding:24px;">No roll items.</td></tr>
                            <?php else: ?>
                                <?php foreach ($roll_items as $roll): ?>
                                    <tr>
                                        <td><code><?php echo htmlspecialchars((string)($roll['sku'] ?? 'N/A')); ?></code></td>
                                        <td><strong><?php echo htmlspecialchars((string)$roll['item_name']); ?></strong></td>
                                        <td><strong><?php echo number_format((int)($roll['quantity'] ?? 0)); ?></strong></td>
                                        <td>
                                            <div style="display:flex; gap:3px;">
                                                <button type="button" class="btn btn-warning" style="padding:3px 5px; font-size:0.68rem;"
                                                        onclick="openEditModal(<?php echo (int)$roll['id']; ?>, '<?php echo htmlspecialchars((string)$roll['item_name'], ENT_QUOTES); ?>', '<?php echo htmlspecialchars((string)($roll['sku'] ?? ''), ENT_QUOTES); ?>', '<?php echo htmlspecialchars((string)($roll['category'] ?? 'General'), ENT_QUOTES); ?>', 'Standard', <?php echo (int)($roll['quantity'] ?? 0); ?>, 1, '<?php echo htmlspecialchars((string)($roll['roll_length'] ?? ''), ENT_QUOTES); ?>')">Edit</button>
                                                <a href="<?php echo $self; ?>?action=delete_item&id=<?php echo (int)$roll['id']; ?>" class="btn btn-danger" style="padding:3px 5px; font-size:0.68rem;" onclick="return confirm('Delete this roll item?')">Del</a>
                                            </div>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>

    <?php elseif ($tab === 'queues'): ?>
        <header>
            <h1>3-Screen Live Operations Dashboard (Makati)</h1>
            <p>1st Screen: Queue List | 2nd Screen: Live Stock Viewer (Ordered Items Only) | 3rd Screen: Items Needed for Production.</p>
        </header>

        <div class="three-screen-container">
            <div class="screen-col">
                <form action="<?php echo $self; ?>" method="POST" id="bulkApproveForm">
                    <input type="hidden" name="action" value="bulk_approve">
                    <input type="hidden" name="tab" value="queues">
                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars((string)$_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8'); ?>">

                    <div class="toolbar">
                        <h2>1st: Queue List (<?php echo count($queues_data); ?>)</h2>
                        <div style="display:flex; gap:4px;">
                            <?php if (!empty($queues_data) && $canAcceptStock): ?>
                                <button type="submit" class="btn btn-success" style="padding:5px 8px; font-size:0.75rem;" onclick="return confirm('Approve all selected?')">✓ Approve</button>
                            <?php endif; ?>
                            <button type="button" class="btn" style="padding:5px 8px; font-size:0.75rem;" onclick="openModal('addRequestModal')">+ New</button>
                        </div>
                    </div>

                    <div class="excel-table-card">
                        <table class="excel-grid">
                            <thead>
                                <tr>
                                    <th style="width:24px; text-align:center;"><input type="checkbox" id="selectAll" onclick="toggleSelectAll(this)"></th>
                                    <th>Item ID</th>
                                    <th>Inventory Item Description</th>
                                    <th>Size &amp; Quality</th>
                                    <th style="text-align:center;">Qty</th>
                                    <th>Status</th>
                                    <th>Action</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (empty($queues_data)): ?>
                                    <tr><td colspan="7" style="text-align:center; color:var(--text-muted); padding:20px;">Queue is empty!</td></tr>
                                <?php else: ?>
                                    <?php foreach ($queues_data as $req): ?>
                                        <?php
                                        $reqTypeStr  = (string)($req['request_type'] ?? 'STANDARD');
                                        $isReplenish = isReplenishmentOrder($req);
                                        $srcBrLabel  = (string)($req['source_branch_name'] ?: ($req['branch_name'] ?? 'Makati'));
                                        $tgtBrLabel  = (string)($req['target_branch_name'] ?? 'Makati');
                                        $shipAddr    = trim((string)($req['effective_shipping_address'] ?? ''));
                                        ?>
                                        <tr>
                                            <td style="text-align:center;">
                                                <input type="checkbox" name="request_ids[]" value="<?php echo (int)$req['id']; ?>" class="rowCheckbox">
                                            </td>
                                            <td><code><?php echo htmlspecialchars((string)($req['sku'] ?? 'N/A')); ?></code></td>
                                            <td>
                                                <strong><?php echo htmlspecialchars((string)$req['item_name']); ?></strong>
                                                <?php echo getReplenishmentBadgeHtml($req); ?>
                                                <?php if ($isReplenish): ?>
                                                    <br><small style="color:#c2410c;"><strong>Replenishment Request:</strong> <?php echo htmlspecialchars($srcBrLabel); ?> → <?php echo htmlspecialchars($tgtBrLabel); ?></small>
                                                <?php endif; ?>
                                                <br>
                                                <small style="color:var(--text-muted);">
                                                    <?php echo !empty($req['company_name']) ? '<strong>' . htmlspecialchars((string)$req['company_name']) . '</strong> • ' : ''; ?>
                                                    <?php echo htmlspecialchars((string)($req['requested_by'] ?? '')); ?> (<?php echo htmlspecialchars($srcBrLabel); ?>)
                                                </small>
                                                <?php if ($shipAddr !== ''): ?>
                                                    <br><span class="ship-addr-text">📍 Ship To: <?php echo htmlspecialchars($shipAddr); ?></span>
                                                <?php endif; ?>
                                                <?php if (!empty($req['care_of'])): ?>
                                                    <br><span class="badge-co">c/o <?php echo htmlspecialchars((string)$req['care_of']); ?></span>
                                                <?php endif; ?>
                                            </td>
                                            <td>
                                                <?php if ($reqTypeStr === 'SPECIAL'): ?>
                                                    <span class="badge-special">✂️ <?php echo htmlspecialchars((string)($req['width'] ?? '')) . ' x ' . htmlspecialchars((string)($req['height'] ?? '')) . ' ' . htmlspecialchars((string)($req['unit'] ?? '')); ?></span><br>
                                                <?php endif; ?>
                                                <small style="color:var(--text-muted);">
                                                    Target: <strong><?php echo !empty($req['target_date']) ? date('M d, Y', strtotime((string)$req['target_date'])) : date('M d, Y', strtotime((string)$req['created_at'])); ?></strong>
                                                </small>
                                                <?php if (($req['priority'] ?? '') === 'Rush'): ?>
                                                    <br><span class="badge priority-rush">🚨 RUSH</span>
                                                <?php endif; ?>
                                            </td>
                                            <td style="text-align:center;"><strong><?php echo number_format((int)($req['quantity'] ?? 0)); ?></strong></td>
                                            <td>
                                                <?php if (!empty($req['is_locked']) && !empty($req['accepted_by_branch_name'])): ?>
                                                    <span class="badge badge-success">🔒 <?php echo htmlspecialchars((string)$req['accepted_by_branch_name']); ?></span>
                                                <?php else: ?>
                                                    <span class="badge badge-warning"><?php echo htmlspecialchars((string)($req['status'] ?? 'Pending')); ?></span>
                                                <?php endif; ?>
                                            </td>
                                            <td>
                                                <?php if ((string)($req['status'] ?? '') === 'Pending' && $canAcceptStock): ?>
                                                    <div style="display:flex; flex-direction:column; gap:4px;">
                                                        <button type="submit" form="acceptForm_<?php echo (int)$req['id']; ?>" class="btn btn-success" style="padding:2px 7px; font-size:0.7rem;">
                                                            <?php echo $isReplenish ? '✓ Accept & Lock' : '✓ Accept'; ?>
                                                        </button>
                                                        <div style="display:inline-flex; gap:3px; align-items:center;">
                                                            <input type="text" form="rejectForm_<?php echo (int)$req['id']; ?>" name="rejection_reason" placeholder="Reason" required style="width:76px; padding:2px 5px; font-size:0.68rem; border:1px solid var(--border-color); border-radius:4px;">
                                                            <button type="submit" form="rejectForm_<?php echo (int)$req['id']; ?>" class="btn btn-danger" style="padding:2px 6px; font-size:0.7rem;">✕</button>
                                                        </div>
                                                    </div>
                                                <?php elseif ($isAdminUser): ?>
                                                    <div style="display:inline-flex; gap:3px; align-items:center;">
                                                        <select form="unlockForm_<?php echo (int)$req['id']; ?>" name="override_branch_id" style="padding:2px; font-size:0.68rem; border:1px solid var(--border-color); border-radius:4px;">
                                                            <?php foreach ($allBranchesList as $ab): ?>
                                                                <option value="<?php echo (int)$ab['id']; ?>"><?php echo htmlspecialchars((string)$ab['name']); ?></option>
                                                            <?php endforeach; ?>
                                                        </select>
                                                        <button type="submit" form="unlockForm_<?php echo (int)$req['id']; ?>" class="btn btn-warning" style="padding:2px 5px; font-size:0.68rem;">Unlock</button>
                                                    </div>
                                                <?php else: ?>
                                                    <span class="badge badge-normal"><?php echo htmlspecialchars((string)($req['status'] ?? '')); ?></span>
                                                <?php endif; ?>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </form>

                <?php foreach ($queues_data as $req): ?>
                    <form id="acceptForm_<?php echo (int)$req['id']; ?>" action="<?php echo $self; ?>" method="POST" style="display:none;">
                        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars((string)$_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8'); ?>">
                        <input type="hidden" name="action" value="approve_request">
                        <input type="hidden" name="req_id" value="<?php echo (int)$req['id']; ?>">
                    </form>
                    <form id="rejectForm_<?php echo (int)$req['id']; ?>" action="<?php echo $self; ?>" method="POST" style="display:none;">
                        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars((string)$_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8'); ?>">
                        <input type="hidden" name="action" value="reject_request">
                        <input type="hidden" name="req_id" value="<?php echo (int)$req['id']; ?>">
                    </form>
                    <form id="unlockForm_<?php echo (int)$req['id']; ?>" action="<?php echo $self; ?>" method="POST" style="display:none;">
                        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars((string)$_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8'); ?>">
                        <input type="hidden" name="action" value="admin_unlock_request">
                        <input type="hidden" name="req_id" value="<?php echo (int)$req['id']; ?>">
                    </form>
                <?php endforeach; ?>
            </div>

            <div class="screen-col">
                <div class="toolbar" style="margin-bottom:6px;"><h2>2nd: Stock Levels</h2></div>
                <input type="text" id="stockSearchInput" onkeyup="filterStockList()" placeholder="🔍 Search SKU..." style="width:100%; padding:5px 8px; border-radius:4px; border:1px solid var(--border-color); font-size:0.78rem; margin-bottom:8px;">
                <div class="excel-table-card" style="max-height:520px; overflow-y:auto;">
                    <table class="excel-grid" id="stockSearchTable">
                        <thead><tr><th>Item Description</th><th style="text-align:right; width:82px;">Avail</th></tr></thead>
                        <tbody>
                            <?php if (empty($stock_level_items)): ?>
                                <tr><td colspan="2" style="text-align:center; padding:16px; color:var(--text-muted);">No ordered items yet.</td></tr>
                            <?php else: ?>
                                <?php foreach ($stock_level_items as $it): ?>
                                    <?php $qVal = (int)($it['quantity'] ?? 0); ?>
                                    <tr>
                                        <td style="padding:6px 8px; vertical-align:top;">
                                            <strong style="font-size:0.78rem; display:block; line-height:1.2;"><?php echo htmlspecialchars((string)$it['item_name']); ?></strong>
                                            <code style="font-size:0.68rem; padding:1px 3px;"><?php echo htmlspecialchars((string)($it['sku'] ?? 'N/A')); ?></code>
                                        </td>
                                        <td style="text-align:right; padding:6px 8px;">
                                            <div>
                                                <span class="badge <?php echo ($qVal <= 0) ? 'badge-danger' : (($qVal < 5) ? 'badge-warning' : 'badge-success'); ?>" style="font-size:0.72rem; padding:2px 6px;">
                                                    <?php echo $qVal; ?>
                                                </span>
                                            </div>
                                            <div style="margin-top:4px;">
                                                <button type="button" class="btn btn-info" style="font-size:0.66rem; padding:3px 6px; width:100%; justify-content:center;"
                                                        onclick="viewItemOrders(<?php echo (int)$it['id']; ?>, this.getAttribute('data-name'))"
                                                        data-name="<?php echo htmlspecialchars((string)$it['item_name'], ENT_QUOTES, 'UTF-8'); ?>">
                                                    Orders
                                                </button>
                                            </div>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>

            <div class="screen-col">
                <div class="toolbar" style="margin-bottom:6px;"><h2 style="color:#c2410c;">3rd: For Production</h2></div>
                <div class="excel-table-card" style="max-height:520px; overflow-y:auto;">
                    <table class="excel-grid">
                        <thead><tr><th>Item Details</th><th style="text-align:right; width:75px;">Needed Qty</th></tr></thead>
                        <tbody>
                            <?php if (empty($production_items)): ?>
                                <tr><td colspan="2" style="text-align:center; padding:16px; color:var(--success);">All requests covered.</td></tr>
                            <?php else: ?>
                                <?php foreach ($production_items as $p_item): ?>
                                    <tr>
                                        <td><strong><?php echo htmlspecialchars((string)$p_item['name']); ?></strong></td>
                                        <td style="text-align:right;"><strong style="color:#c2410c;">+<?php echo number_format((int)$p_item['shortage_qty']); ?></strong></td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>

    <?php elseif ($tab === 'production'): ?>
        <header>
            <h1>For Production (Bookpaper &amp; Carbonless — Makati)</h1>
            <p>Mark items as Done &amp; For Delivery; this updates both production status and the live order status.</p>
        </header>
        <div class="excel-table-card">
            <table class="excel-grid">
                <thead>
                    <tr><th>Prod ID</th><th>Batch Ref</th><th>Item</th><th>Qty For Production</th><th>Production Status</th><th>Order Status</th><th>Action</th></tr>
                </thead>
                <tbody>
                    <?php if (empty($production_data)): ?>
                        <tr><td colspan="7" style="text-align:center; color:var(--text-muted); padding:28px;">No items currently For Production.</td></tr>
                    <?php else: ?>
                        <?php foreach ($production_data as $pd): ?>
                            <?php
                            $pStat  = (string)($pd['production_status'] ?? 'For Production');
                            $oStat  = (string)($pd['status'] ?? 'Pending');
                            $isDone = in_array($pStat, ['Done & For Delivery', 'Ready for Delivery'], true) || $oStat === 'Ready for Delivery';
                            ?>
                            <tr>
                                <td><code>#PRD-<?php echo (int)$pd['id']; ?></code></td>
                                <td><code><?php echo htmlspecialchars((string)($pd['batch_reference'] ?? 'N/A')); ?></code></td>
                                <td>
                                    <strong><?php echo htmlspecialchars((string)$pd['item_name']); ?></strong>
                                    <?php echo getReplenishmentBadgeHtml($pd); ?>
                                    <?php if (!empty($pd['effective_shipping_address'])): ?>
                                        <br><span class="ship-addr-text">📍 Ship To: <?php echo htmlspecialchars((string)$pd['effective_shipping_address']); ?></span>
                                    <?php endif; ?>
                                </td>
                                <td><strong><?php echo number_format((int)($pd['quantity'] ?? 0)); ?></strong></td>
                                <td><span class="badge <?php echo $isDone ? 'badge-success' : 'badge-warning'; ?>"><?php echo htmlspecialchars($isDone ? 'Done & For Delivery' : $pStat); ?></span></td>
                                <td><span class="badge <?php echo $isDone ? 'badge-normal' : 'badge-warning'; ?>"><?php echo htmlspecialchars($oStat); ?></span></td>
                                <td>
                                    <?php if (!$isDone): ?>
                                        <form method="POST" style="display:inline;">
                                            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars((string)$_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8'); ?>">
                                            <input type="hidden" name="action" value="mark_ready_for_delivery">
                                            <input type="hidden" name="prod_req_id" value="<?php echo (int)$pd['id']; ?>">
                                            <button type="submit" class="btn btn-success" style="padding:3px 8px; font-size:0.72rem;">Done &amp; For Delivery</button>
                                        </form>
                                    <?php else: ?>
                                        <span class="badge badge-success">Done &amp; For Delivery</span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>

    <?php elseif ($tab === 'special_cut'): ?>
        <header>
            <h1>Special Cut Orders</h1>
            <p>Monitors all orders and requests categorized under Special Cut items or custom dimensions.</p>
        </header>
        <div class="excel-table-card">
            <table class="excel-grid">
                <thead>
                    <tr><th>Inventory Item ID</th><th>Inventory Item Description</th><th>Size &amp; Quality</th><th>Req ID</th><th>Branch / Company</th><th>Requested By</th><th>Marking</th><th>Qty</th><th>Timer</th></tr>
                </thead>
                <tbody>
                    <?php if (empty($special_cut_orders)): ?>
                        <tr><td colspan="9" style="text-align:center; color:var(--text-muted); padding:28px;">No Special Cut orders found.</td></tr>
                    <?php else: ?>
                        <?php foreach ($special_cut_orders as $sc): ?>
                            <tr>
                                <td><code><?php echo htmlspecialchars((string)($sc['sku'] ?? 'SPECIAL')); ?></code></td>
                                <td><strong><?php echo htmlspecialchars((string)$sc['item_name']); ?></strong><?php echo getReplenishmentBadgeHtml($sc); ?></td>
                                <td><span class="badge-special">✂️ <?php echo htmlspecialchars((string)($sc['width'] ?? '')) . ' x ' . htmlspecialchars((string)($sc['height'] ?? '')) . ' ' . htmlspecialchars((string)($sc['unit'] ?? '')); ?></span></td>
                                <td><code>#REQ-<?php echo (int)$sc['id']; ?></code></td>
                                <td>
                                    <span class="branch-badge"><?php echo htmlspecialchars((string)($sc['branch'] ?? 'Makati')); ?></span>
                                    <?php if (!empty($sc['company_name'])): ?><br><small><?php echo htmlspecialchars((string)$sc['company_name']); ?></small><?php endif; ?>
                                    <?php if (!empty($sc['effective_shipping_address'])): ?><br><span class="ship-addr-text">📍 <?php echo htmlspecialchars((string)$sc['effective_shipping_address']); ?></span><?php endif; ?>
                                </td>
                                <td><strong><?php echo htmlspecialchars((string)($sc['requested_by'] ?? '')); ?></strong><?php if (!empty($sc['care_of'])): ?><br><span class="badge-co">c/o <?php echo htmlspecialchars((string)$sc['care_of']); ?></span><?php endif; ?></td>
                                <td><?php echo !empty($sc['marking']) ? '<span class="badge-mark">' . htmlspecialchars((string)$sc['marking']) . '</span>' : '-'; ?></td>
                                <td><strong><?php echo number_format((int)($sc['quantity'] ?? 0)); ?></strong></td>
                                <td><?php echo getMakatiCountdownBadge($sc); ?></td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>

    <?php elseif ($tab === 'tracking'): ?>
        <header>
            <h1>Shipping &amp; Tracking (3-Stage Workflow)</h1>
            <p>1) Schedule within each order's allowed timeframe, 2) Ship physical items, 3) Confirm Delivered or record Delay reason &amp; redelivery time.</p>
        </header>
        <div class="toolbar" style="justify-content:flex-end;">
            <a href="<?php echo $self; ?>?action=export_shipping_excel" class="btn btn-success">📊 Generate Excel Report</a>
        </div>
        <div class="three-col-container">
            <div class="split-col">
                <div class="toolbar">
                    <h2 style="color:#d97706;">📅 Stage 1: Schedule</h2>
                    <form action="<?php echo $self; ?>" method="GET" style="margin:0;">
                        <input type="hidden" name="tab" value="tracking">
                        <select name="sort_stage1" onchange="this.form.submit()" style="padding:4px; font-size:0.75rem; border-radius:4px; border:1px solid var(--border-color);">
                            <option value="priority" <?php echo $sort_stage1 === 'priority' ? 'selected' : ''; ?>>Sort: Priority</option>
                            <option value="date_asc" <?php echo $sort_stage1 === 'date_asc' ? 'selected' : ''; ?>>Sort: Nearest Date</option>
                            <option value="date_desc" <?php echo $sort_stage1 === 'date_desc' ? 'selected' : ''; ?>>Sort: Furthest Date</option>
                        </select>
                    </form>
                </div>
                <div class="excel-table-card">
                    <table class="excel-grid">
                        <thead><tr><th>Tracking &amp; Window</th><th>Item &amp; Address</th><th>Schedule Date</th></tr></thead>
                        <tbody>
                            <?php if (empty($approved_orders)): ?>
                                <tr><td colspan="3" style="text-align:center; color:var(--text-muted); padding:20px;">No pending items to schedule.</td></tr>
                            <?php else: ?>
                                <?php foreach ($approved_orders as $req): ?>
                                    <?php $tf = getMakatiTimeframeBounds($req); ?>
                                    <tr>
                                        <td>
                                            <code>#TRK-<?php echo (int)$req['id']; ?></code><br>
                                            <small style="color:var(--text-muted);">Allowed: <strong><?php echo htmlspecialchars($tf['min']); ?></strong> to <strong><?php echo htmlspecialchars($tf['max']); ?></strong></small>
                                        </td>
                                        <td>
                                            <strong><?php echo htmlspecialchars((string)$req['item_name']); ?></strong> (x<?php echo (int)$req['quantity']; ?>)
                                            <?php echo getReplenishmentBadgeHtml($req); ?>
                                            <?php if (!empty($req['effective_shipping_address'])): ?>
                                                <br><span class="ship-addr-text">📍 <?php echo htmlspecialchars((string)$req['effective_shipping_address']); ?></span>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <form method="POST" action="?tab=tracking" style="display:flex; flex-direction:column; gap:4px;">
                                                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars((string)$_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8'); ?>">
                                                <input type="hidden" name="action" value="schedule_request_custom">
                                                <input type="hidden" name="req_id" value="<?php echo (int)$req['id']; ?>">
                                                <input type="date" name="scheduled_date"
                                                       min="<?php echo htmlspecialchars($tf['min'], ENT_QUOTES, 'UTF-8'); ?>"
                                                       max="<?php echo htmlspecialchars($tf['max'], ENT_QUOTES, 'UTF-8'); ?>"
                                                       value="<?php echo htmlspecialchars($tf['min'], ENT_QUOTES, 'UTF-8'); ?>"
                                                       required style="padding:3px 5px; font-size:0.72rem; border:1px solid var(--border-color); border-radius:4px;">
                                                <button type="submit" class="btn btn-warning" style="padding:3px 7px; font-size:0.7rem; justify-content:center;">Confirm Schedule</button>
                                            </form>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>

            <div class="split-col">
                <div class="toolbar"><h2 style="color:#059669;">📦 Stage 2: Ship Item</h2></div>
                <div class="excel-table-card">
                    <table class="excel-grid">
                        <thead><tr><th>Tracking &amp; Date</th><th>Item &amp; Address</th><th style="text-align:center;">Action</th></tr></thead>
                        <tbody>
                            <?php if (empty($scheduled_orders)): ?>
                                <tr><td colspan="3" style="text-align:center; color:var(--text-muted); padding:20px;">No scheduled items ready.</td></tr>
                            <?php else: ?>
                                <?php foreach ($scheduled_orders as $req): ?>
                                    <tr>
                                        <td>
                                            <code>#TRK-<?php echo (int)$req['id']; ?></code><br>
                                            <small>Sched: <strong><?php echo htmlspecialchars((string)($req['scheduled_date'] ?? $req['target_date'] ?? '')); ?></strong></small>
                                        </td>
                                        <td>
                                            <strong><?php echo htmlspecialchars((string)$req['item_name']); ?></strong> (x<?php echo (int)$req['quantity']; ?>)
                                            <?php echo getReplenishmentBadgeHtml($req); ?>
                                            <?php if (!empty($req['effective_shipping_address'])): ?>
                                                <br><span class="ship-addr-text">📍 <?php echo htmlspecialchars((string)$req['effective_shipping_address']); ?></span>
                                            <?php endif; ?>
                                        </td>
                                        <td style="text-align:center;"><a href="<?php echo $self; ?>?action=ship_request&id=<?php echo (int)$req['id']; ?>" class="btn btn-success">Ship Out</a></td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>

            <div class="split-col">
                <div class="toolbar"><h2 style="color:#0369a1;">🚚 Stage 3: In Transit</h2></div>
                <div class="excel-table-card">
                    <table class="excel-grid">
                        <thead><tr><th>Tracking &amp; Status</th><th>Item &amp; Address</th><th>Delivery Confirmation</th></tr></thead>
                        <tbody>
                            <?php if (empty($shipped_orders)): ?>
                                <tr><td colspan="3" style="text-align:center; color:var(--text-muted); padding:20px;">No shipping records found.</td></tr>
                            <?php else: ?>
                                <?php foreach ($shipped_orders as $req): ?>
                                    <?php $isDelayed = ((string)($req['status'] ?? '') === 'Delayed'); ?>
                                    <tr>
                                        <td>
                                            <code>#TRK-<?php echo (int)$req['id']; ?></code><br>
                                            <span class="badge <?php echo $isDelayed ? 'badge-danger' : 'badge-normal'; ?>"><?php echo htmlspecialchars((string)($req['status'] ?? 'Shipped')); ?></span>
                                            <?php if ($isDelayed && !empty($req['delay_reason'])): ?>
                                                <br><small style="color:#dc2626;">Reason: <?php echo htmlspecialchars((string)$req['delay_reason']); ?></small>
                                            <?php endif; ?>
                                            <?php if (!empty($req['redelivery_date'])): ?>
                                                <br><small style="color:#0369a1;">Redelivery: <strong><?php echo htmlspecialchars((string)$req['redelivery_date']); ?></strong></small>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <strong><?php echo htmlspecialchars((string)$req['item_name']); ?></strong> (x<?php echo (int)$req['quantity']; ?>)
                                            <?php echo getReplenishmentBadgeHtml($req); ?>
                                            <?php if (!empty($req['effective_shipping_address'])): ?>
                                                <br><span class="ship-addr-text">📍 <?php echo htmlspecialchars((string)$req['effective_shipping_address']); ?></span>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <button type="button" class="btn btn-info" style="padding:4px 8px; font-size:0.72rem;"
                                                    onclick="openTransitModal(<?php echo (int)$req['id']; ?>, '<?php echo htmlspecialchars((string)$req['item_name'], ENT_QUOTES); ?>', '<?php echo htmlspecialchars((string)($req['delay_reason'] ?? ''), ENT_QUOTES); ?>', '<?php echo htmlspecialchars(str_replace(' ', 'T', substr((string)($req['redelivery_date'] ?? ''), 0, 16)), ENT_QUOTES); ?>')">
                                                Confirm Status
                                            </button>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>

    <?php elseif ($tab === 'completed'): ?>
        <header>
            <h1>Completed &amp; Delivered Items (Makati Hub)</h1>
            <p>Showing only orders that have been confirmed as Completed or Delivered.</p>
        </header>
        <div class="excel-table-card">
            <table class="excel-grid">
                <thead>
                    <tr><th>Tracking ID</th><th>Company &amp; Details</th><th>Marking &amp; Info</th><th>Qty</th><th>Audit Trail</th><th>Status</th></tr>
                </thead>
                <tbody>
                    <?php if (empty($completed_orders)): ?>
                        <tr><td colspan="6" style="text-align:center; color:var(--text-muted); padding:28px;">No completed or delivered records yet.</td></tr>
                    <?php else: ?>
                        <?php foreach ($completed_orders as $comp_item): ?>
                            <tr>
                                <td><code>#TRK-<?php echo (int)$comp_item['id']; ?></code></td>
                                <td>
                                    <strong><?php echo htmlspecialchars((string)$comp_item['item_name']); ?></strong><?php echo getReplenishmentBadgeHtml($comp_item); ?><br>
                                    <span class="branch-badge"><?php echo htmlspecialchars((string)($comp_item['branch'] ?? 'Makati')); ?></span>
                                    <?php if (!empty($comp_item['company_name'])): ?><br><small>🏢 <?php echo htmlspecialchars((string)$comp_item['company_name']); ?></small><?php endif; ?>
                                    <?php if (!empty($comp_item['effective_shipping_address'])): ?><br><span class="ship-addr-text">📍 <?php echo htmlspecialchars((string)$comp_item['effective_shipping_address']); ?></span><?php endif; ?>
                                </td>
                                <td>
                                    <?php echo !empty($comp_item['marking']) ? '<span class="badge-mark">' . htmlspecialchars((string)$comp_item['marking']) . '</span>' : '<small style="color:var(--text-muted);">No Marking</small>'; ?>
                                    <?php if (!empty($comp_item['care_of'])): ?><br><span class="badge-co">c/o <?php echo htmlspecialchars((string)$comp_item['care_of']); ?></span><?php endif; ?>
                                </td>
                                <td><strong><?php echo number_format((int)($comp_item['quantity'] ?? 0)); ?></strong></td>
                                <td>
                                    <?php if (!empty($comp_item['approved_by'])): ?><small style="display:block;">✔️ Approved: <strong><?php echo htmlspecialchars((string)$comp_item['approved_by']); ?></strong></small><?php endif; ?>
                                    <?php if (!empty($comp_item['confirmed_by'])): ?><small style="display:block;">📅 Scheduled: <strong><?php echo htmlspecialchars((string)$comp_item['confirmed_by']); ?></strong></small><?php endif; ?>
                                    <?php if (!empty($comp_item['shipped_by'])): ?><small style="display:block;">🚚 Shipped: <strong><?php echo htmlspecialchars((string)$comp_item['shipped_by']); ?></strong></small><?php endif; ?>
                                    <?php if (!empty($comp_item['received_by'])): ?><small style="display:block;">📦 Delivered By: <strong><?php echo htmlspecialchars((string)$comp_item['received_by']); ?></strong></small><?php endif; ?>
                                </td>
                                <td><span class="badge badge-success"><?php echo htmlspecialchars((string)($comp_item['status'] ?? 'Delivered')); ?></span></td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
            <?php if ($total_pages_completed > 1): ?>
                <div class="pagination">
                    <?php for ($i = 1; $i <= $total_pages_completed; $i++): ?>
                        <?php if ($i === $page_completed): ?><span class="active"><?php echo $i; ?></span>
                        <?php else: ?><a href="<?php echo $self; ?>?tab=completed&page_completed=<?php echo $i; ?>"><?php echo $i; ?></a><?php endif; ?>
                    <?php endfor; ?>
                </div>
            <?php endif; ?>
        </div>

    <?php elseif ($tab === 'history'): ?>
        <header>
            <h1>Stock Request History &amp; Company Queries</h1>
            <p>Manage companies/customers (including optional shipping address) and filter request history.</p>
        </header>

        <div class="catalog-grid">
            <div class="catalog-card">
                <h4>Add Company / Customer (Shipping Address is Optional)</h4>
                <form method="POST" class="inline-form-row">
                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars((string)$_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8'); ?>">
                    <input type="hidden" name="action" value="add_company_with_address">
                    <input type="number" name="external_customer_id" placeholder="Cust ID" style="width:90px;">
                    <input type="text" name="company_name" placeholder="Company / Customer Name" required style="flex:1; min-width:160px;">
                    <input type="text" name="shipping_address" placeholder="Shipping Address (Optional)" style="flex:1.4; min-width:190px;">
                    <button type="submit" class="btn">+ Add Company</button>
                </form>
            </div>

            <div class="catalog-card">
                <h4>Companies / Customers Directory (Click Edit to Add or Update Shipping Address)</h4>
                <div class="excel-table-card" style="max-height:220px; margin-bottom:0;">
                    <table class="excel-grid">
                        <thead><tr><th>Cust ID</th><th>Company / Customer Name</th><th>Shipping Address</th><th style="width:80px;">Action</th></tr></thead>
                        <tbody>
                            <?php if (empty($companies_list)): ?>
                                <tr><td colspan="4" style="text-align:center; color:var(--text-muted); padding:16px;">No companies/customers yet.</td></tr>
                            <?php else: ?>
                                <?php foreach ($companies_list as $cmp): ?>
                                    <tr>
                                        <td><code><?php echo htmlspecialchars((string)($cmp['external_customer_id'] ?? 'N/A')); ?></code></td>
                                        <td><strong><?php echo htmlspecialchars((string)$cmp['company_name']); ?></strong></td>
                                        <td>
                                            <?php if (!empty($cmp['shipping_address'])): ?>
                                                <span><?php echo htmlspecialchars((string)$cmp['shipping_address']); ?></span>
                                            <?php else: ?>
                                                <small style="color:var(--text-muted);">No shipping address set (optional)</small>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <button type="button" class="btn btn-warning" style="padding:3px 7px; font-size:0.7rem;"
                                                    onclick="openEditCompanyModal(<?php echo (int)$cmp['id']; ?>, '<?php echo htmlspecialchars((string)($cmp['external_customer_id'] ?? ''), ENT_QUOTES); ?>', '<?php echo htmlspecialchars((string)$cmp['company_name'], ENT_QUOTES); ?>', '<?php echo htmlspecialchars((string)($cmp['shipping_address'] ?? ''), ENT_QUOTES); ?>')">
                                                Edit
                                            </button>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>

            <div class="catalog-card">
                <div class="toolbar" style="margin-bottom:8px;">
                    <h4 style="margin-bottom:0;">Import Customers Excel / CSV (<code>CustomerID, CustomerName, ShippingAddress</code>)</h4>
                    <a href="<?php echo $self; ?>?action=download_customer_template" class="btn btn-warning">⬇ Download Form Template (CSV/Excel)</a>
                </div>
                <form method="POST" enctype="multipart/form-data" class="inline-form-row">
                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars((string)$_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8'); ?>">
                    <input type="hidden" name="catalog_action" value="import_companies_excel">
                    <input type="file" name="customer_excel" accept=".xls,.xlsx,.csv" required style="flex:1; min-width:150px;">
                    <button type="submit" class="btn btn-success">Import</button>
                </form>
            </div>
        </div>

        <div class="excel-table-card" style="padding:14px;">
            <form method="GET" class="inline-form-row">
                <input type="hidden" name="tab" value="history">
                <select name="q_company">
                    <option value="">All Companies</option>
                    <?php foreach ($companies_list as $comp): ?>
                        <option value="<?php echo (int)$comp['id']; ?>" <?php echo ($q_company === (string)$comp['id']) ? 'selected' : ''; ?>>
                            <?php echo htmlspecialchars((string)$comp['company_name']); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
                <select name="q_status">
                    <option value="">All Statuses</option>
                    <option value="Pending" <?php echo $q_status === 'Pending' ? 'selected' : ''; ?>>Pending</option>
                    <option value="Approved" <?php echo $q_status === 'Approved' ? 'selected' : ''; ?>>Approved</option>
                    <option value="Scheduled" <?php echo $q_status === 'Scheduled' ? 'selected' : ''; ?>>Scheduled</option>
                    <option value="Shipped" <?php echo $q_status === 'Shipped' ? 'selected' : ''; ?>>Shipped</option>
                    <option value="Delayed" <?php echo $q_status === 'Delayed' ? 'selected' : ''; ?>>Delayed</option>
                    <option value="Ready for Delivery" <?php echo $q_status === 'Ready for Delivery' ? 'selected' : ''; ?>>Ready for Delivery</option>
                    <option value="Delivered" <?php echo $q_status === 'Delivered' ? 'selected' : ''; ?>>Delivered</option>
                    <option value="Completed" <?php echo $q_status === 'Completed' ? 'selected' : ''; ?>>Completed</option>
                    <option value="Rejected" <?php echo $q_status === 'Rejected' ? 'selected' : ''; ?>>Rejected</option>
                </select>
                <input type="text" name="q_search" value="<?php echo htmlspecialchars($q_search); ?>" placeholder="Search company, address, batch, item..." style="flex:1; min-width:160px;">
                <button type="submit" class="btn">Filter</button>
                <a href="<?php echo $self; ?>?tab=history" class="btn btn-warning">Reset</a>
            </form>
        </div>

        <div class="excel-table-card">
            <table class="excel-grid">
                <thead><tr><th>Req ID</th><th>Batch Ref</th><th>Company &amp; Shipping Address</th><th>Item Description</th><th>Requested By</th><th>Qty</th><th>Status</th><th>Timer</th></tr></thead>
                <tbody>
                    <?php if (empty($query_results)): ?>
                        <tr><td colspan="8" style="text-align:center; color:var(--text-muted); padding:28px;">No matching request history records found.</td></tr>
                    <?php else: ?>
                        <?php foreach ($query_results as $qr): ?>
                            <tr>
                                <td><code>#REQ-<?php echo (int)$qr['id']; ?></code></td>
                                <td><code><?php echo htmlspecialchars((string)($qr['batch_reference'] ?? 'N/A')); ?></code></td>
                                <td>
                                    <strong><?php echo htmlspecialchars((string)($qr['company_name'] ?? 'N/A')); ?></strong>
                                    <?php if (!empty($qr['effective_shipping_address'])): ?>
                                        <br><span class="ship-addr-text">📍 <?php echo htmlspecialchars((string)$qr['effective_shipping_address']); ?></span>
                                    <?php endif; ?>
                                </td>
                                <td><strong><?php echo htmlspecialchars((string)$qr['item_name']); ?></strong><?php echo getReplenishmentBadgeHtml($qr); ?></td>
                                <td><?php echo htmlspecialchars((string)($qr['requested_by'] ?? '')); ?></td>
                                <td><strong><?php echo number_format((int)($qr['quantity'] ?? 0)); ?></strong></td>
                                <td><span class="badge badge-success"><?php echo htmlspecialchars((string)($qr['status'] ?? '')); ?></span></td>
                                <td><?php echo getMakatiCountdownBadge($qr); ?></td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
            <?php if ($total_queries_pages > 1): ?>
                <div class="pagination">
                    <?php for ($i = 1; $i <= $total_queries_pages; $i++): ?>
                        <?php if ($i === $q_page): ?><span class="active"><?php echo $i; ?></span>
                        <?php else: ?><a href="<?php echo $self; ?>?tab=history&q_company=<?php echo urlencode($q_company); ?>&q_status=<?php echo urlencode($q_status); ?>&q_search=<?php echo urlencode($q_search); ?>&q_page=<?php echo $i; ?>"><?php echo $i; ?></a><?php endif; ?>
                    <?php endfor; ?>
                </div>
            <?php endif; ?>
        </div>

    <?php elseif ($tab === 'general_info'): ?>
        <header>
            <h1>General Information Transaction</h1>
            <p>Spreadsheet ledger tracking added stocks, requests, and deducted inventory stocks.</p>
        </header>
        <div class="excel-table-card">
            <table class="excel-grid">
                <thead><tr><th style="width:80px;">Log ID</th><th style="width:200px;">Transaction Type</th><th>Description / Details</th><th style="width:120px; text-align:right;">Qty Impact</th><th style="width:165px;">Timestamp</th></tr></thead>
                <tbody>
                    <?php if (empty($git_logs)): ?>
                        <tr><td colspan="5" style="text-align:center; color:var(--text-muted); padding:28px;">No transaction logs recorded yet.</td></tr>
                    <?php else: ?>
                        <?php foreach ($git_logs as $log): ?>
                            <tr>
                                <td><code>#<?php echo (int)$log['id']; ?></code></td>
                                <td><span class="badge badge-normal"><?php echo htmlspecialchars((string)$log['transaction_type']); ?></span></td>
                                <td><?php echo htmlspecialchars((string)$log['description']); ?></td>
                                <td style="text-align:right;"><strong><?php echo (int)$log['quantity_change'] > 0 ? '+' . number_format((int)$log['quantity_change']) : number_format((int)$log['quantity_change']); ?></strong></td>
                                <td><?php echo date('M d, Y h:i A', strtotime((string)$log['created_at'])); ?></td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>

    <?php elseif ($tab === 'markings'): ?>
        <header>
            <h1>Markings &amp; Configuration</h1>
            <p>Manage categories, sizes, and request markings.</p>
        </header>
        <div class="three-col-container">
            <div class="split-col">
                <div class="excel-table-card" style="padding:14px;">
                    <form method="POST" class="inline-form-row" style="margin-bottom:10px;">
                        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars((string)$_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8'); ?>">
                        <input type="hidden" name="action" value="add_category">
                        <input type="text" name="category_name" placeholder="New category" required style="flex:1;">
                        <button type="submit" class="btn">+ Add</button>
                    </form>
                    <table class="excel-grid">
                        <thead><tr><th>Category</th><th style="width:70px;">Action</th></tr></thead>
                        <tbody>
                            <?php foreach ($categories as $cat): ?>
                                <tr>
                                    <td><strong><?php echo htmlspecialchars((string)$cat['name']); ?></strong></td>
                                    <td><a href="<?php echo $self; ?>?action=delete_category&id=<?php echo (int)$cat['id']; ?>&tab=markings" class="btn btn-danger" style="padding:2px 6px; font-size:0.68rem;">Del</a></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>

            <div class="split-col">
                <div class="excel-table-card" style="padding:14px;">
                    <form method="POST" class="inline-form-row" style="margin-bottom:10px;">
                        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars((string)$_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8'); ?>">
                        <input type="hidden" name="action" value="add_size">
                        <input type="text" name="size_name" placeholder="New size" required style="flex:1;">
                        <button type="submit" class="btn">+ Add</button>
                    </form>
                    <table class="excel-grid">
                        <thead><tr><th>Size</th><th style="width:70px;">Action</th></tr></thead>
                        <tbody>
                            <?php foreach ($sizes_list as $sz): ?>
                                <tr>
                                    <td><?php echo htmlspecialchars((string)$sz['name']); ?></td>
                                    <td><a href="<?php echo $self; ?>?action=delete_size&id=<?php echo (int)$sz['id']; ?>&tab=markings" class="btn btn-danger" style="padding:2px 6px; font-size:0.68rem;">Del</a></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>

            <div class="split-col">
                <div class="excel-table-card" style="padding:14px;">
                    <form method="POST" class="inline-form-row" style="margin-bottom:10px;">
                        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars((string)$_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8'); ?>">
                        <input type="hidden" name="action" value="add_marking">
                        <input type="text" name="marking_name" placeholder="New marking" required style="flex:1;">
                        <button type="submit" class="btn">+ Add</button>
                    </form>
                    <table class="excel-grid">
                        <thead><tr><th>Marking</th><th style="width:70px;">Action</th></tr></thead>
                        <tbody>
                            <?php foreach ($markings_list as $mk): ?>
                                <tr>
                                    <td><span class="badge-mark"><?php echo htmlspecialchars((string)$mk['name']); ?></span></td>
                                    <td><a href="<?php echo $self; ?>?action=delete_marking&id=<?php echo (int)$mk['id']; ?>&tab=markings" class="btn btn-danger" style="padding:2px 6px; font-size:0.68rem;">Del</a></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    <?php endif; ?>

</div>

<!-- EDIT COMPANY / CUSTOMER MODAL (WITH SHIPPING ADDRESS) -->
<div id="editCompanyModal" class="modal">
    <div class="modal-content" style="max-width: 520px;">
        <h3>Edit Company / Customer Details</h3>
        <form action="?tab=history" method="POST">
            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars((string)$_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8'); ?>">
            <input type="hidden" name="action" value="update_company_details">
            <input type="hidden" name="company_id" id="edit_cmp_id">

            <div class="form-group">
                <label>Customer ID (Optional)</label>
                <input type="number" name="external_customer_id" id="edit_cmp_ext_id" placeholder="e.g. 8317">
            </div>
            <div class="form-group">
                <label>Company / Customer Name</label>
                <input type="text" name="company_name" id="edit_cmp_name" required>
            </div>
            <div class="form-group">
                <label>Shipping Address (Optional)</label>
                <textarea name="shipping_address" id="edit_cmp_shipping_address" rows="3" placeholder="Enter street, building, city, or delivery address..."></textarea>
            </div>

            <div class="modal-actions">
                <button type="button" class="btn btn-warning" onclick="closeModal('editCompanyModal')">Cancel</button>
                <button type="submit" class="btn btn-success">Save Changes</button>
            </div>
        </form>
    </div>
</div>

<!-- ORDER QUEUE & HISTORY MODAL -->
<div id="viewOrdersModal" class="modal">
    <div class="modal-content" style="max-width: 800px;">
        <h3 style="margin-bottom: 5px;">Order Queue &amp; History</h3>
        <p style="font-size: 0.85rem; color: var(--text-muted); margin-bottom: 15px;" id="viewOrdersItemName"></p>

        <h4 style="color: #c2410c; margin-bottom: 8px; font-size: 0.95rem;">🔥 New / Queued Orders (Pending)</h4>
        <div class="excel-table-card" style="max-height: 240px; overflow-y: auto; margin-bottom: 18px;">
            <table class="excel-grid">
                <thead>
                    <tr>
                        <th style="text-align:center;">Priority</th>
                        <th>Date</th>
                        <th>Branch / Company</th>
                        <th style="text-align:center;">Qty</th>
                        <th style="text-align:center;">Status</th>
                    </tr>
                </thead>
                <tbody id="viewOrdersNewTableBody"></tbody>
            </table>
        </div>

        <h4 style="color: #059669; margin-bottom: 8px; font-size: 0.95rem;">✅ Previous Orders (Approved/Done)</h4>
        <div class="excel-table-card" style="max-height: 240px; overflow-y: auto;">
            <table class="excel-grid">
                <thead>
                    <tr>
                        <th>Date</th>
                        <th>Branch / Company</th>
                        <th style="text-align:center;">Qty</th>
                        <th style="text-align:center;">Status &amp; User</th>
                    </tr>
                </thead>
                <tbody id="viewOrdersPreviousTableBody"></tbody>
            </table>
        </div>

        <div class="modal-actions">
            <button type="button" class="btn btn-warning" onclick="closeModal('viewOrdersModal')">Close Menu</button>
        </div>
    </div>
</div>

<!-- ADD REGULAR ITEM MODAL -->
<div id="addItemModal" class="modal">
    <div class="modal-content">
        <h3>Add Regular Item</h3>
        <form action="<?php echo $self; ?>" method="POST">
            <input type="hidden" name="action" value="create_item">
            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars((string)$_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8'); ?>">
            <div class="form-group"><label>Item Name</label><input type="text" name="item_name" required></div>
            <div class="form-group"><label>SKU Preview</label><input type="text" value="<?php echo htmlspecialchars($next_preview_sku); ?>" readonly></div>
            <div class="form-group"><label>Category</label><input type="text" name="category" value="Copy Paper" required></div>
            <div class="form-group"><label>Size</label><input type="text" name="size" value="Standard" required></div>
            <div class="form-group"><label>Initial Quantity</label><input type="number" name="quantity" min="0" value="0" required></div>
            <div class="modal-actions">
                <button type="button" class="btn btn-warning" onclick="closeModal('addItemModal')">Cancel</button>
                <button type="submit" class="btn">Save Item</button>
            </div>
        </form>
    </div>
</div>

<!-- ADD ROLL ITEM MODAL -->
<div id="addRollItemModal" class="modal">
    <div class="modal-content">
        <h3>Add Roll Item</h3>
        <form action="<?php echo $self; ?>" method="POST">
            <input type="hidden" name="action" value="create_item">
            <input type="hidden" name="is_roll" value="1">
            <input type="hidden" name="size" value="Roll">
            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars((string)$_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8'); ?>">
            <div class="form-group"><label>Roll Item Name</label><input type="text" name="item_name" required></div>
            <div class="form-group"><label>Category</label><input type="text" name="category" value="Special Paper" required></div>
            <div class="form-group"><label>Roll Length (Meters)</label><input type="number" step="0.01" name="roll_length" required></div>
            <div class="form-group"><label>Initial Quantity</label><input type="number" name="quantity" min="0" value="0" required></div>
            <div class="modal-actions">
                <button type="button" class="btn btn-warning" onclick="closeModal('addRollItemModal')">Cancel</button>
                <button type="submit" class="btn btn-success">Save Roll Item</button>
            </div>
        </form>
    </div>
</div>

<!-- EDIT ITEM MODAL -->
<div id="editItemModal" class="modal">
    <div class="modal-content">
        <h3>Edit Item Details</h3>
        <form action="<?php echo $self; ?>" method="POST">
            <input type="hidden" name="action" value="update_item">
            <input type="hidden" name="id" id="edit_id">
            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars((string)$_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8'); ?>">
            <div class="form-group"><label>Item Name</label><input type="text" name="item_name" id="edit_name" required></div>
            <div class="form-group"><label>SKU</label><input type="text" id="edit_sku" readonly></div>
            <div class="form-group"><label>Category</label><input type="text" name="category" id="edit_category" required></div>
            <div class="form-group"><label><input type="checkbox" name="is_roll" id="edit_is_roll" value="1"> Roll Item</label></div>
            <div class="form-group"><label>Roll Length (Meters)</label><input type="number" step="0.01" name="roll_length" id="edit_roll_length"></div>
            <div class="form-group"><label>Size</label><input type="text" name="size" id="edit_size"></div>
            <div class="form-group"><label>Quantity</label><input type="number" name="quantity" id="edit_quantity" min="0" required></div>
            <div class="modal-actions">
                <button type="button" class="btn btn-warning" onclick="closeModal('editItemModal')">Cancel</button>
                <button type="submit" class="btn">Update Item</button>
            </div>
        </form>
    </div>
</div>

<!-- FILE A STOCK REQUEST MODAL -->
<div id="addRequestModal" class="modal">
    <div class="modal-content">
        <h3>File a Stock Request</h3>
        <form action="<?php echo $self; ?>" method="POST">
            <input type="hidden" name="action" value="submit_bulk_request">
            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars((string)$_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8'); ?>">

            <div class="form-group">
                <label>Branch / Hub Source</label>
                <select name="source_branch_id">
                    <?php foreach ($allBranchesList as $br): ?>
                        <?php $isMkt = (stripos((string)$br['name'], 'makati') !== false); ?>
                        <option value="<?php echo (int)$br['id']; ?>" <?php echo $isMkt ? 'selected' : ''; ?>>
                            <?php echo htmlspecialchars((string)$br['name']); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div id="requestLineItemsContainer">
                <div class="item-line-card request-line-row">
                    <div class="form-group">
                        <label>Request Type</label>
                        <select name="request_types[]" onchange="toggleRequestRowType(this)">
                            <option value="STANDARD" selected>Standard Inventory Item</option>
                            <option value="SPECIAL">Special Cut</option>
                        </select>
                    </div>

                    <div class="form-group standard-item-box">
                        <label>Select Standard Item</label>
                        <select name="item_ids[]">
                            <option value="">-- Select Item --</option>
                            <?php foreach ($items as $it): ?>
                                <option value="<?php echo (int)$it['id']; ?>">
                                    [<?php echo htmlspecialchars((string)($it['sku'] ?? 'N/A')); ?>] <?php echo htmlspecialchars((string)$it['item_name']); ?> (Qty: <?php echo (int)$it['quantity']; ?>)
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="special-item-box" style="display:none;">
                        <div class="form-group">
                            <label>Paper / Cut Item Name</label>
                            <input type="text" name="paper_names[]" placeholder="e.g. Special Cut Bookpaper">
                        </div>
                        <div style="display:grid; grid-template-columns:1fr 1fr 1fr; gap:8px;">
                            <div class="form-group"><label>Width</label><input type="number" step="0.01" name="widths[]" placeholder="Width"></div>
                            <div class="form-group"><label>Height</label><input type="number" step="0.01" name="heights[]" placeholder="Height"></div>
                            <div class="form-group"><label>Unit</label><input type="text" name="units[]" value="in" placeholder="in / cm"></div>
                        </div>
                        <input type="hidden" name="cut_sizes[]" value="">
                    </div>

                    <div class="form-group" style="margin-bottom:0;">
                        <label>Quantity</label>
                        <input type="number" name="quantities[]" min="1" value="1" required>
                    </div>
                </div>
            </div>

            <div style="margin-bottom:14px;">
                <button type="button" class="btn btn-warning" onclick="addRequestItemRow()">+ Add Another Item</button>
            </div>

            <div class="form-group">
                <label>Marking / Handling Tag</label>
                <select name="global_marking">
                    <option value="">-- None / Standard --</option>
                    <?php foreach ($markings_list as $mk): ?>
                        <option value="<?php echo htmlspecialchars((string)$mk['name'], ENT_QUOTES, 'UTF-8'); ?>">
                            <?php echo htmlspecialchars((string)$mk['name']); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="form-group">
                <label>c/o Salesperson / Account</label>
                <input type="text" name="care_of" placeholder="e.g. Juan Dela Cruz">
            </div>

            <div class="form-group">
                <label>Remarks / Message (Optional)</label>
                <textarea name="remarks_message" rows="3" placeholder="Enter message or instructions..."></textarea>
            </div>

            <div class="form-group">
                <label>Priority Level / Schedule Queue</label>
                <select name="priority">
                    <option value="Rush">Rush</option>
                    <option value="2-3 Days" selected>Standard (Within 2-3 Days)</option>
                    <option value="Willing to Wait">Willing to Wait</option>
                </select>
            </div>

            <div class="form-group">
                <label>Target / Order Date</label>
                <input type="date" name="target_date" value="<?php echo date('Y-m-d'); ?>" required>
            </div>

            <div class="form-group">
                <label>Requested By (Personnel)</label>
                <input type="text" name="requested_by" value="<?php echo htmlspecialchars($activePersonnel, ENT_QUOTES, 'UTF-8'); ?>" readonly>
            </div>

            <div class="form-group">
                <label>Company</label>
                <select name="company_id">
                    <option value="">-- Select or enter new below --</option>
                    <?php foreach ($companies_list as $c): ?>
                        <option value="<?php echo (int)$c['id']; ?>"><?php echo htmlspecialchars((string)$c['company_name']); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="form-group"><label>Or New Company Name</label><input type="text" name="new_company"></div>

            <div class="form-group">
                <label>Shipping Address (Optional)</label>
                <input type="text" name="shipping_address" placeholder="Optional — can also be added/edited later">
            </div>

            <div class="form-group">
                <label>Purpose / Remarks</label>
                <textarea name="purpose" rows="2" placeholder="e.g. Urgent customer order"></textarea>
            </div>

            <div class="modal-actions">
                <button type="button" class="btn btn-warning" onclick="closeModal('addRequestModal')">Cancel</button>
                <button type="submit" class="btn btn-success">Submit Request</button>
            </div>
        </form>
    </div>
</div>

<!-- IN TRANSIT CONFIRMATION MODAL -->
<div id="transitResolutionModal" class="modal">
    <div class="modal-content" style="max-width: 500px;">
        <h3>Confirm Transit Status</h3>
        <p style="font-size:0.85rem; color:var(--text-muted); margin-bottom:14px;" id="transitItemLabel"></p>
        <form action="?tab=tracking" method="POST">
            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars((string)$_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8'); ?>">
            <input type="hidden" name="action" value="resolve_transit_order">
            <input type="hidden" name="req_id" id="transit_req_id">

            <div class="form-group">
                <label>Delivery Outcome</label>
                <select name="transit_outcome" id="transit_outcome" onchange="toggleTransitDelayFields()">
                    <option value="delivered">Successfully Delivered</option>
                    <option value="delayed">Delayed — Reschedule Redelivery</option>
                </select>
            </div>

            <div id="deliveredFieldsBox">
                <div class="form-group">
                    <label>Manifest / Delivery Reference (Optional)</label>
                    <input type="text" name="manifesting_code" placeholder="e.g. DR-2026-001">
                </div>
            </div>

            <div id="delayedFieldsBox" style="display:none;">
                <div class="form-group">
                    <label>Reason for Delay</label>
                    <textarea name="delay_reason" id="transit_delay_reason" rows="2" placeholder="e.g. Heavy traffic / Truck breakdown / Customer rescheduled"></textarea>
                </div>
                <div class="form-group">
                    <label>New Redelivery Date &amp; Time</label>
                    <input type="datetime-local" name="redelivery_date" id="transit_redelivery_date">
                </div>
            </div>

            <div class="modal-actions">
                <button type="button" class="btn btn-warning" onclick="closeModal('transitResolutionModal')">Cancel</button>
                <button type="submit" class="btn btn-success">Save Status</button>
            </div>
        </form>
    </div>
</div>

<script>
const itemOrdersMap = <?php echo json_encode($item_orders_map, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP); ?>;

function toggleSelectAll(source) {
    const checkboxes = document.getElementsByClassName('rowCheckbox');
    for (let i = 0; i < checkboxes.length; i++) {
        checkboxes[i].checked = source.checked;
    }
}

function openEditCompanyModal(id, extId, name, shippingAddr) {
    document.getElementById('edit_cmp_id').value = id;
    document.getElementById('edit_cmp_ext_id').value = extId || '';
    document.getElementById('edit_cmp_name').value = name || '';
    document.getElementById('edit_cmp_shipping_address').value = shippingAddr || '';
    openModal('editCompanyModal');
}

function viewItemOrders(itemId, itemName) {
    const orders = itemOrdersMap[itemId] || [];
    const newTbody = document.getElementById('viewOrdersNewTableBody');
    const prevTbody = document.getElementById('viewOrdersPreviousTableBody');
    document.getElementById('viewOrdersItemName').textContent = itemName || '';

    let newHtml = '';
    let prevHtml = '';

    orders.forEach(o => {
        const comp = o.company_name ? o.company_name : (o.branch || 'Branch');
        const addrHtml = o.effective_shipping_address ? `<br><small style="color:#475569;">📍 ${o.effective_shipping_address}</small>` : '';
        const isRepl = ['AUTO_TRANSFER', 'MANUAL_TRANSFER', 'REPLENISHMENT'].includes((o.request_type || '').toUpperCase())
            || Number(o.is_auto_transfer) === 1
            || /replenishment/i.test(o.marking || '')
            || /replenishment/i.test(o.purpose || '');
        const replBadge = isRepl ? ' <span class="badge badge-replenish">🔁 FOR REPLENISHMENT</span>' : '';

        const dateToUse = o.target_date || o.created_at;
        const dateObj = new Date(dateToUse);
        const formattedDate = Number.isNaN(dateObj.getTime())
            ? (dateToUse || '')
            : dateObj.toLocaleDateString(undefined, { year: 'numeric', month: 'short', day: 'numeric' });

        if (o.status === 'Pending') {
            let prioBadge = '<span class="badge priority-wait">Wait</span>';
            if (o.priority === 'Rush') prioBadge = '<span class="badge priority-rush">RUSH</span>';
            else if (o.priority === '2-3 Days') prioBadge = '<span class="badge priority-normal">2-3 Days</span>';

            newHtml += `<tr>
                <td style="text-align:center;">${prioBadge}${replBadge}</td>
                <td style="white-space:nowrap;">${formattedDate}</td>
                <td>
                    <strong style="color:#1e293b;">${comp}</strong>${addrHtml}<br>
                    <small style="color:var(--text-muted);">Req by: ${o.requested_by || ''}</small>
                </td>
                <td style="text-align:center;"><strong>${o.quantity}</strong></td>
                <td style="text-align:center;"><span class="badge badge-warning">Pending</span></td>
            </tr>`;
        } else {
            let statBadge = '<span class="badge badge-success">' + (o.status || 'Done') + '</span>' + replBadge;
            if (o.status === 'Rejected') {
                statBadge = '<span class="badge badge-danger">Rejected</span>' + replBadge;
            }
            if (o.approved_by) statBadge += `<br><small style="color:#0369a1;">Appr: ${o.approved_by}</small>`;
            if (o.confirmed_by) statBadge += `<br><small style="color:#d97706;">Conf: ${o.confirmed_by}</small>`;
            if (o.shipped_by) statBadge += `<br><small style="color:#059669;">Ship: ${o.shipped_by}</small>`;

            prevHtml += `<tr>
                <td style="white-space:nowrap;">${formattedDate}</td>
                <td>
                    <strong style="color:#1e293b;">${comp}</strong>${addrHtml}<br>
                    <small style="color:var(--text-muted);">Req by: ${o.requested_by || ''}</small>
                </td>
                <td style="text-align:center;"><strong>${o.quantity}</strong></td>
                <td style="text-align:center;">${statBadge}</td>
            </tr>`;
        }
    });

    newTbody.innerHTML = newHtml || '<tr><td colspan="5" style="text-align:center; padding:18px; color:var(--text-muted);">No orders are currently in the queue.</td></tr>';
    prevTbody.innerHTML = prevHtml || '<tr><td colspan="4" style="text-align:center; padding:18px; color:var(--text-muted);">No previous (approved/rejected) orders found.</td></tr>';

    openModal('viewOrdersModal');
}

function openModal(id) { document.getElementById(id).style.display = 'flex'; }
function closeModal(id) { document.getElementById(id).style.display = 'none'; }
function toggleMobileMenu() { document.getElementById('sidebarNav').classList.toggle('mobile-open'); }
function toggleNotifDropdown() { document.getElementById('notifDropdown').classList.toggle('open'); }
function openEditModal(id, name, sku, cat, sz, qty, isRoll, rollLen) {
    document.getElementById('edit_id').value = id;
    document.getElementById('edit_name').value = name;
    document.getElementById('edit_sku').value = sku;
    document.getElementById('edit_category').value = cat;
    document.getElementById('edit_size').value = sz;
    document.getElementById('edit_quantity').value = qty;
    document.getElementById('edit_is_roll').checked = (Number(isRoll) === 1);
    document.getElementById('edit_roll_length').value = rollLen || '';
    openModal('editItemModal');
}
function filterStockList() {
    const input = document.getElementById('stockSearchInput');
    if (!input) return;
    const filter = input.value.toLowerCase();
    document.querySelectorAll('#stockSearchTable tbody tr').forEach(tr => {
        tr.style.display = tr.textContent.toLowerCase().includes(filter) ? '' : 'none';
    });
}
function toggleRequestRowType(selectEl) {
    const card = selectEl.closest('.request-line-row');
    if (!card) return;
    const isSpecial = selectEl.value === 'SPECIAL';
    card.querySelector('.standard-item-box').style.display = isSpecial ? 'none' : 'block';
    card.querySelector('.special-item-box').style.display = isSpecial ? 'block' : 'none';
}
function addRequestItemRow() {
    const container = document.getElementById('requestLineItemsContainer');
    const firstRow = container.querySelector('.request-line-row');
    if (!firstRow) return;
    const clone = firstRow.cloneNode(true);
    clone.querySelectorAll('input').forEach(inp => {
        if (inp.name === 'quantities[]') inp.value = '1';
        else if (inp.name === 'units[]') inp.value = 'in';
        else inp.value = '';
    });
    clone.querySelectorAll('select').forEach(sel => {
        if (sel.name === 'request_types[]') {
            sel.value = 'STANDARD';
            toggleRequestRowType(sel);
        } else {
            sel.selectedIndex = 0;
        }
    });
    const removeBtn = document.createElement('button');
    removeBtn.type = 'button';
    removeBtn.className = 'btn btn-danger';
    removeBtn.style.cssText = 'padding:3px 8px; font-size:0.72rem; margin-bottom:8px;';
    removeBtn.textContent = 'Remove Item';
    removeBtn.onclick = () => clone.remove();
    clone.prepend(removeBtn);
    container.appendChild(clone);
}
function openTransitModal(id, name, delayReason, redeliveryDt) {
    document.getElementById('transit_req_id').value = id;
    document.getElementById('transitItemLabel').textContent = 'Order #TRK-' + id + ' — ' + name;
    document.getElementById('transit_outcome').value = delayReason ? 'delayed' : 'delivered';
    document.getElementById('transit_delay_reason').value = delayReason || '';
    document.getElementById('transit_redelivery_date').value = redeliveryDt || '';
    toggleTransitDelayFields();
    openModal('transitResolutionModal');
}
function toggleTransitDelayFields() {
    const isDelayed = document.getElementById('transit_outcome').value === 'delayed';
    document.getElementById('delayedFieldsBox').style.display = isDelayed ? 'block' : 'none';
    document.getElementById('deliveredFieldsBox').style.display = isDelayed ? 'none' : 'block';
}
function updateLiveCountdowns() {
    document.querySelectorAll('.live-countdown').forEach(el => {
        const target = new Date(el.getAttribute('data-target')).getTime();
        const diff = target - Date.now();
        if (Number.isNaN(target)) { el.textContent = 'No Date'; return; }
        if (diff < 0) {
            const d = Math.floor(Math.abs(diff) / 86400000);
            const h = Math.floor((Math.abs(diff) % 86400000) / 3600000);
            el.innerHTML = `<span class="badge badge-danger">Delayed (${d}d ${h}h)</span>`;
        } else {
            const d = Math.floor(diff / 86400000);
            const h = Math.floor((diff % 86400000) / 3600000);
            el.innerHTML = `<span class="badge badge-warning">${d}d ${h}h left</span>`;
        }
    });
}
setInterval(updateLiveCountdowns, 1000);
window.addEventListener('DOMContentLoaded', updateLiveCountdowns);
</script>
</body>
</html>