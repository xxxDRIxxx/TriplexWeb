<?php
declare(strict_types=1);

// =========================================================
// FILE: bicutan_backend.php (MS SQL / PDO sqlsrv Version)
// =========================================================
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/portal_helpers.php';
require_once __DIR__ . '/../includes/catalog_actions.php';

$is_valid_user = !empty($_SESSION['logged_in']) && !empty($_SESSION['user_id']);

// Dynamic redirect guard to prevent redirect loops on the login page
if (defined('IS_LOGIN_PAGE')) {
    if ($is_valid_user) {
        header('Location: bicutan_front.php');
        exit;
    }
} else {
    if (basename((string)($_SERVER['PHP_SELF'] ?? '')) !== 'logout.php') {
        if (!$is_valid_user) {
            header('Location: bicutan_login.php');
            exit;
        }
        // Bicutan is branch_id = 2; Admin & IT Support also pass via requireBranchAccess
        requireBranchAccess(2, '../index.php');
    }
}

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && !defined('IS_LOGIN_PAGE')) {
    if (empty($_POST['csrf_token']) || !hash_equals((string)$_SESSION['csrf_token'], (string)$_POST['csrf_token'])) {
        die('Invalid CSRF token. Please refresh the page and try again.');
    }
}

ini_set('display_errors', '0');
ini_set('display_startup_errors', '0');
error_reporting(E_ALL);
date_default_timezone_set('Asia/Manila');

try {
    $pdo = getDbConnection();
    ensurePortalSchema($pdo);
} catch (Throwable $e) {
    error_log('Bicutan DB connection failed: ' . $e->getMessage());
    die('Database connection failed. Please try again later.');
}

// =========================================================
// T-SQL TABLE ENSURE & SAFE COLUMN CHECKS
// =========================================================
$bicutanTsqlDdl = [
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
    "IF OBJECT_ID('dbo.markings', 'U') IS NULL
     CREATE TABLE dbo.markings (
         id INT IDENTITY(1,1) PRIMARY KEY,
         name NVARCHAR(255) NOT NULL UNIQUE
     )",
    "IF OBJECT_ID('dbo.stock_requests', 'U') IS NULL
     CREATE TABLE dbo.stock_requests (
         id INT IDENTITY(1,1) PRIMARY KEY,
         item_id INT NULL,
         company_id INT NULL,
         batch_reference NVARCHAR(60) NULL,
         requested_by NVARCHAR(255) NOT NULL,
         branch NVARCHAR(100) NOT NULL DEFAULT 'Bicutan',
         quantity INT NOT NULL,
         purpose NVARCHAR(MAX) NULL,
         priority NVARCHAR(50) NOT NULL DEFAULT 'Willing to Wait',
         target_date DATE NULL,
         pickup_date DATE NULL,
         status NVARCHAR(50) NOT NULL DEFAULT 'Pending',
         request_type NVARCHAR(50) NOT NULL DEFAULT 'STANDARD',
         paper_item_name NVARCHAR(255) NULL,
         paper_type NVARCHAR(255) NULL,
         original_size NVARCHAR(100) NULL,
         special_cut_size NVARCHAR(100) NULL,
         width DECIMAL(10,2) NULL,
         height DECIMAL(10,2) NULL,
         unit NVARCHAR(50) NULL,
         marking NVARCHAR(100) NULL,
         care_of NVARCHAR(255) NULL,
         special_instructions NVARCHAR(MAX) NULL,
         remarks NVARCHAR(MAX) NULL,
         manifesting_code NVARCHAR(100) NULL,
         receiving_status NVARCHAR(50) NOT NULL DEFAULT 'For Receiving',
         approved_by NVARCHAR(255) NULL,
         confirmed_by NVARCHAR(255) NULL,
         shipped_by NVARCHAR(255) NULL,
         received_by NVARCHAR(255) NULL,
         approved_at DATETIME2 NULL,
         confirmed_at DATETIME2 NULL,
         shipped_at DATETIME2 NULL,
         received_at DATETIME2 NULL,
         created_at DATETIME2 NOT NULL DEFAULT SYSDATETIME(),
         updated_at DATETIME2 NOT NULL DEFAULT SYSDATETIME()
     )",
    "IF OBJECT_ID('dbo.transaction_logs', 'U') IS NULL
     CREATE TABLE dbo.transaction_logs (
         id INT IDENTITY(1,1) PRIMARY KEY,
         transaction_type NVARCHAR(50) NOT NULL,
         reference_id INT NULL,
         description NVARCHAR(MAX) NOT NULL,
         quantity_change INT NOT NULL DEFAULT 0,
         created_at DATETIME2 NOT NULL DEFAULT SYSDATETIME()
     )",
];

foreach ($bicutanTsqlDdl as $sql) {
    $pdo->exec($sql);
}

$itemExtraCols = [
    ['category', 'NVARCHAR(255) NULL'],
    ['size', "NVARCHAR(100) NOT NULL DEFAULT 'Standard'"],
    ['is_roll', 'BIT NOT NULL DEFAULT 0'],
    ['roll_length', 'DECIMAL(10,2) NULL'],
    ['price', 'DECIMAL(10,2) NOT NULL DEFAULT 0.00'],
];
$colCheckStmt = $pdo->prepare("SELECT COL_LENGTH('dbo.items', :col)");
foreach ($itemExtraCols as [$colName, $colDef]) {
    $colCheckStmt->execute([':col' => $colName]);
    if ($colCheckStmt->fetchColumn() === null) {
        $pdo->exec("ALTER TABLE dbo.items ADD [{$colName}] {$colDef}");
    }
}

$reqExtraCols = [
    ['company_id', 'INT NULL'],
    ['batch_reference', 'NVARCHAR(60) NULL'],
    ['branch', "NVARCHAR(100) NOT NULL DEFAULT 'Bicutan'"],
    ['target_date', 'DATE NULL'],
    ['pickup_date', 'DATE NULL'],
    ['request_type', "NVARCHAR(50) NOT NULL DEFAULT 'STANDARD'"],
    ['paper_item_name', 'NVARCHAR(255) NULL'],
    ['special_cut_size', 'NVARCHAR(100) NULL'],
    ['width', 'DECIMAL(10,2) NULL'],
    ['height', 'DECIMAL(10,2) NULL'],
    ['unit', 'NVARCHAR(50) NULL'],
    ['marking', 'NVARCHAR(100) NULL'],
    ['care_of', 'NVARCHAR(255) NULL'],
    ['remarks', 'NVARCHAR(MAX) NULL'],
    ['manifesting_code', 'NVARCHAR(100) NULL'],
    ['receiving_status', "NVARCHAR(50) NOT NULL DEFAULT 'For Receiving'"],
    ['approved_by', 'NVARCHAR(255) NULL'],
    ['confirmed_by', 'NVARCHAR(255) NULL'],
    ['shipped_by', 'NVARCHAR(255) NULL'],
    ['received_by', 'NVARCHAR(255) NULL'],
    ['approved_at', 'DATETIME2 NULL'],
    ['confirmed_at', 'DATETIME2 NULL'],
    ['shipped_at', 'DATETIME2 NULL'],
    ['received_at', 'DATETIME2 NULL'],
    ['updated_at', 'DATETIME2 NOT NULL DEFAULT SYSDATETIME()'],
];
$reqColStmt = $pdo->prepare("SELECT COL_LENGTH('dbo.stock_requests', :col)");
foreach ($reqExtraCols as [$colName, $colDef]) {
    $reqColStmt->execute([':col' => $colName]);
    if ($reqColStmt->fetchColumn() === null) {
        $pdo->exec("ALTER TABLE dbo.stock_requests ADD [{$colName}] {$colDef}");
    }
}

// Seed default categories, sizes, and markings if empty
if ((int)$pdo->query('SELECT COUNT(*) FROM dbo.categories')->fetchColumn() === 0) {
    $insCat = $pdo->prepare('INSERT INTO dbo.categories (name) VALUES (:name)');
    foreach (['Copy Paper', 'Special Paper', 'Supplies'] as $c) {
        $insCat->execute([':name' => $c]);
    }
}

if ((int)$pdo->query('SELECT COUNT(*) FROM dbo.sizes')->fetchColumn() === 0) {
    $insSize = $pdo->prepare('INSERT INTO dbo.sizes (name) VALUES (:name)');
    foreach (['Standard', 'Short (8.5 x 11 inches)', 'Long (8.5 x 13 inches)', 'A4 (8.27 x 11.69 inches)', 'Special Cut'] as $s) {
        $insSize->execute([':name' => $s]);
    }
}

if ((int)$pdo->query('SELECT COUNT(*) FROM dbo.markings')->fetchColumn() === 0) {
    $insMark = $pdo->prepare('INSERT INTO dbo.markings (name) VALUES (:name)');
    foreach (['Home Carry', 'Deliver', 'Pick-up'] as $m) {
        $insMark->execute([':name' => $m]);
    }
}

$activeBranchName  = 'Bicutan';
$bicutanBranchId   = getBranchIdByName($pdo, 'Bicutan');
$canSeeAllBranches = canViewAllBranchesInventory();

// Handle Single Add & Excel Import for Companies / Customers and Inventory Items
if (!defined('IS_LOGIN_PAGE')) {
    $catalogMsg = handleCatalogPostAction($pdo, $activeBranchName);
    if ($catalogMsg !== null) {
        $redirectTab = in_array($_POST['catalog_action'] ?? '', ['add_single_item', 'import_items_excel'], true)
            ? 'items'
            : 'history';
        header('Location: bicutan_front.php?tab=' . urlencode($redirectTab) . '&msg=' . urlencode($catalogMsg));
        exit;
    }
}

$self       = 'bicutan_front.php';
$active_tab = isset($_GET['tab']) ? (string)$_GET['tab'] : 'items';
if ($active_tab === 'my_orders') {
    $active_tab = 'all_requests'; // Combined into unified Request History & Company Queries
}

// =========================================================
// HELPER FUNCTIONS
// =========================================================
function generateSKU(PDO $pdo): string
{
    $maxId = (int)($pdo->query('SELECT ISNULL(MAX(id), 0) FROM dbo.items')->fetchColumn() ?? 0);
    $nextId = $maxId + 1;
    $chk = $pdo->prepare('SELECT TOP 1 id FROM dbo.items WHERE sku = :sku');

    do {
        $sku = 'TRX-' . str_pad((string)$nextId, 6, '0', STR_PAD_LEFT);
        $chk->execute([':sku' => $sku]);
        if ($chk->fetchColumn() === false) {
            return $sku;
        }
        $nextId++;
    } while (true);
}

function getCountdownBadge(array $req): string
{
    $status = (string)($req['status'] ?? 'Pending');
    if (in_array($status, ['Approved', 'Scheduled'], true)) {
        return '<span class="badge badge-success">Approved / Done</span>';
    }
    if ($status === 'Rejected') {
        return '<span class="badge badge-danger">Rejected</span>';
    }
    if (in_array($status, ['Shipped', 'Completed', 'Shipping Already Accepted'], true)) {
        return '<span class="badge badge-success">Delivered / Shipped</span>';
    }

    $refDate = !empty($req['target_date']) ? (string)$req['target_date'] : (!empty($req['pickup_date']) ? (string)$req['pickup_date'] : null);
    if (!empty($refDate)) {
        $targetDatetime = $refDate . ' 23:59:59';
    } else {
        $limitDays = 3;
        if (($req['priority'] ?? '') === 'Rush') {
            $limitDays = 1;
        } elseif (($req['priority'] ?? '') === '2-3 Days') {
            $limitDays = 3;
        }
        $baseTime = !empty($req['created_at']) ? strtotime((string)$req['created_at']) : time();
        $targetDatetime = date('Y-m-d 23:59:59', strtotime("+{$limitDays} days", $baseTime ?: time()));
    }

    return '<span class="live-countdown" data-target="' . htmlspecialchars($targetDatetime, ENT_QUOTES, 'UTF-8') . '">...</span>';
}

// =========================================================
// SHIPPING WORKFLOW ACTIONS (3 STAGES)
// =========================================================
if (isset($_GET['action']) && $_GET['action'] === 'schedule_request') {
    $req_id      = (int)($_GET['id'] ?? 0);
    $active_user = (string)($_SESSION['name'] ?? $_SESSION['username'] ?? 'Bicutan User');

    $stmt = $pdo->prepare(
        "UPDATE dbo.stock_requests
         SET status = 'Scheduled', confirmed_by = :user, confirmed_at = SYSDATETIME(), updated_at = SYSDATETIME()
         WHERE id = :id AND status = 'Approved'"
    );
    $stmt->execute([':user' => $active_user, ':id' => $req_id]);
    logSecurityEvent($pdo, 'SCHEDULE_REQUEST', "Scheduled request #{$req_id} by {$active_user}");

    header('Location: ' . $self . '?tab=shipping&msg=req_scheduled');
    exit;
}

if (isset($_GET['action']) && $_GET['action'] === 'ship_request') {
    $req_id      = (int)($_GET['id'] ?? 0);
    $active_user = (string)($_SESSION['name'] ?? $_SESSION['username'] ?? 'Bicutan User');

    $stmt = $pdo->prepare(
        "UPDATE dbo.stock_requests
         SET status = 'Shipped', shipped_by = :user, shipped_at = SYSDATETIME(), updated_at = SYSDATETIME()
         WHERE id = :id AND status = 'Scheduled'"
    );
    $stmt->execute([':user' => $active_user, ':id' => $req_id]);
    logSecurityEvent($pdo, 'SHIP_REQUEST', "Shipped request #{$req_id} by {$active_user}");

    header('Location: ' . $self . '?tab=shipping&msg=req_shipped');
    exit;
}

if (isset($_GET['action']) && $_GET['action'] === 'receive_request') {
    $req_id      = (int)($_GET['id'] ?? 0);
    $active_user = (string)($_SESSION['name'] ?? $_SESSION['username'] ?? 'Bicutan User');

    $stmt = $pdo->prepare(
        "UPDATE dbo.stock_requests
         SET status = 'Completed', received_by = :user, received_at = SYSDATETIME(), updated_at = SYSDATETIME()
         WHERE id = :id AND status = 'Shipped'"
    );
    $stmt->execute([':user' => $active_user, ':id' => $req_id]);
    logSecurityEvent($pdo, 'RECEIVE_REQUEST', "Completed/received request #{$req_id} by {$active_user}");

    header('Location: ' . $self . '?tab=shipping&msg=req_received');
    exit;
}

// =========================================================
// EXPORT CSV ACTIONS
// =========================================================
if (isset($_GET['action']) && $_GET['action'] === 'export_backup_csv') {
    logSecurityEvent($pdo, 'EXPORT_BACKUP_CSV', 'Exported Bicutan system backup CSV');
    $filename = 'System_Backup_All_Transactions_' . date('Y_m_d_H_i_s') . '.csv';
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');

    $output = fopen('php://output', 'w');
    fputs($output, "\xEF\xBB\xBF");
    fputcsv($output, [
        'Transaction / Reference ID', 'Company / Branch Name', 'Requester Name', 'Approved By',
        'Confirmed By', 'Shipped By', 'Received By', 'Quantity (Orders)', 'Item ID / SKU',
        'Item Name', 'Size / Dimensions', 'Markings', 'Request Date & Time',
        'Approval Date & Time', 'Current Status', 'Priority', 'c/o Salesperson', 'Remarks',
    ]);

    $rows = $pdo->query(
        "SELECT r.*, c.company_name,
                COALESCE(i.item_name, r.paper_item_name, 'Special Cut Item') AS item_name_disp,
                COALESCE(i.sku, 'SPECIAL') AS sku_disp
         FROM dbo.stock_requests r
         LEFT JOIN dbo.items i ON r.item_id = i.id
         LEFT JOIN dbo.companies c ON r.company_id = c.id
         ORDER BY r.id DESC"
    )->fetchAll();

    foreach ($rows as $row) {
        $companyLabel = !empty($row['company_name']) ? (string)$row['company_name'] : (string)($row['branch'] ?? 'Bicutan');
        $sizeLabel = (($row['request_type'] ?? '') === 'SPECIAL')
            ? ($row['width'] ?? '') . 'x' . ($row['height'] ?? '') . ' ' . ($row['unit'] ?? '')
            : 'Standard';

        fputcsv($output, [
            '#REQ-' . $row['id'],
            $companyLabel,
            $row['requested_by'] ?? 'N/A',
            $row['approved_by'] ?? 'N/A',
            $row['confirmed_by'] ?? 'N/A',
            $row['shipped_by'] ?? 'N/A',
            $row['received_by'] ?? 'N/A',
            $row['quantity'] ?? 0,
            $row['sku_disp'],
            $row['item_name_disp'],
            $sizeLabel,
            $row['marking'] ?? 'N/A',
            !empty($row['created_at']) ? date('M d, Y h:i A', strtotime((string)$row['created_at'])) : 'N/A',
            !empty($row['approved_at']) ? date('M d, Y h:i A', strtotime((string)$row['approved_at'])) : 'N/A',
            $row['status'] ?? '',
            $row['priority'] ?? '',
            $row['care_of'] ?? 'N/A',
            $row['remarks'] ?? 'N/A',
        ]);
    }
    fclose($output);
    exit;
}

if (isset($_GET['action']) && $_GET['action'] === 'export_shipping_excel') {
    logSecurityEvent($pdo, 'EXPORT_SHIPPING_CSV', 'Exported Bicutan shipping report CSV');
    $filename = 'Bicutan_Shipping_Report_' . date('Y_m_d') . '.csv';
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');

    $output = fopen('php://output', 'w');
    fputs($output, "\xEF\xBB\xBF");
    fputcsv($output, ['Request Number', 'SKU ID', 'Item Description', 'Quantity', 'Branch / Company', 'Approved By', 'Confirmed By', 'Shipped By', 'Received By', 'Status', 'Updated Date']);

    $rows = $pdo->query(
        "SELECT r.id, r.quantity, r.status, r.updated_at, r.approved_by, r.confirmed_by, r.shipped_by, r.received_by,
                c.company_name, r.branch,
                COALESCE(i.item_name, r.paper_item_name, 'Special Cut Item') AS item_name,
                COALESCE(i.sku, 'SPECIAL') AS sku
         FROM dbo.stock_requests r
         LEFT JOIN dbo.items i ON r.item_id = i.id
         LEFT JOIN dbo.companies c ON r.company_id = c.id
         WHERE r.status IN ('Shipped', 'Shipping Already Accepted', 'Approved', 'Completed')
         ORDER BY r.updated_at DESC"
    )->fetchAll();

    foreach ($rows as $row) {
        fputcsv($output, [
            '#TRK-' . $row['id'],
            $row['sku'],
            $row['item_name'],
            $row['quantity'],
            !empty($row['company_name']) ? $row['company_name'] : ($row['branch'] ?? 'Bicutan'),
            $row['approved_by'] ?? 'N/A',
            $row['confirmed_by'] ?? 'N/A',
            $row['shipped_by'] ?? 'N/A',
            $row['received_by'] ?? 'N/A',
            ($row['status'] === 'Shipping Already Accepted') ? 'Accepted' : $row['status'],
            !empty($row['updated_at']) ? date('M d, Y h:i A', strtotime((string)$row['updated_at'])) : 'N/A',
        ]);
    }
    fclose($output);
    exit;
}

// =========================================================
// CATEGORIES, SIZES, MARKINGS & ITEMS CRUD
// =========================================================
if (isset($_POST['action']) && $_POST['action'] === 'add_category') {
    $cat_name = trim((string)($_POST['category_name'] ?? ''));
    if ($cat_name !== '') {
        $stmt = $pdo->prepare('IF NOT EXISTS (SELECT 1 FROM dbo.categories WHERE name = :name) INSERT INTO dbo.categories (name) VALUES (:name)');
        $stmt->execute([':name' => $cat_name]);
        logSecurityEvent($pdo, 'ADD_CATEGORY', "Added category '{$cat_name}' in Bicutan");
    }
    header('Location: ' . $self . '?tab=categories_markings&msg=cat_added');
    exit;
}

if (isset($_GET['action']) && $_GET['action'] === 'delete_category') {
    $cat_id = (int)($_GET['id'] ?? 0);
    $stmt = $pdo->prepare('DELETE FROM dbo.categories WHERE id = :id');
    $stmt->execute([':id' => $cat_id]);
    logSecurityEvent($pdo, 'DELETE_CATEGORY', "Deleted category #{$cat_id} in Bicutan");
    header('Location: ' . $self . '?tab=categories_markings&msg=cat_deleted');
    exit;
}

if (isset($_POST['action']) && $_POST['action'] === 'add_size') {
    $size_name = trim((string)($_POST['size_name'] ?? ''));
    if ($size_name !== '') {
        $stmt = $pdo->prepare('IF NOT EXISTS (SELECT 1 FROM dbo.sizes WHERE name = :name) INSERT INTO dbo.sizes (name) VALUES (:name)');
        $stmt->execute([':name' => $size_name]);
        logSecurityEvent($pdo, 'ADD_SIZE', "Added size '{$size_name}' in Bicutan");
    }
    header('Location: ' . $self . '?tab=categories_markings&msg=size_added');
    exit;
}

if (isset($_GET['action']) && $_GET['action'] === 'delete_size') {
    $size_id = (int)($_GET['id'] ?? 0);
    $stmt = $pdo->prepare('DELETE FROM dbo.sizes WHERE id = :id');
    $stmt->execute([':id' => $size_id]);
    logSecurityEvent($pdo, 'DELETE_SIZE', "Deleted size #{$size_id} in Bicutan");
    header('Location: ' . $self . '?tab=categories_markings&msg=size_deleted');
    exit;
}

if (isset($_POST['action']) && $_POST['action'] === 'add_marking') {
    $m_name = trim((string)($_POST['marking_name'] ?? ''));
    if ($m_name !== '') {
        $stmt = $pdo->prepare('IF NOT EXISTS (SELECT 1 FROM dbo.markings WHERE name = :name) INSERT INTO dbo.markings (name) VALUES (:name)');
        $stmt->execute([':name' => $m_name]);
        logSecurityEvent($pdo, 'ADD_MARKING', "Added marking '{$m_name}' in Bicutan");
    }
    header('Location: ' . $self . '?tab=categories_markings&msg=marking_added');
    exit;
}

if (isset($_GET['action']) && $_GET['action'] === 'delete_marking') {
    $m_id = (int)($_GET['id'] ?? 0);
    $stmt = $pdo->prepare('DELETE FROM dbo.markings WHERE id = :id');
    $stmt->execute([':id' => $m_id]);
    logSecurityEvent($pdo, 'DELETE_MARKING', "Deleted marking #{$m_id} in Bicutan");
    header('Location: ' . $self . '?tab=categories_markings&msg=marking_deleted');
    exit;
}

if (isset($_POST['action']) && $_POST['action'] === 'create_item') {
    $item_name   = trim((string)($_POST['item_name'] ?? ''));
    $category    = trim((string)($_POST['category'] ?? ''));
    $size        = trim((string)($_POST['size'] ?? 'Standard'));
    $is_roll     = isset($_POST['is_roll']) ? 1 : 0;
    $roll_length = ($is_roll && !empty($_POST['roll_length'])) ? (float)$_POST['roll_length'] : null;
    $quantity    = max(0, (int)($_POST['quantity'] ?? 0));
    $price       = 0.00;
    $active_user = (string)($_SESSION['name'] ?? $_SESSION['username'] ?? 'Bicutan User');

    if ($category !== '') {
        $cStmt = $pdo->prepare('IF NOT EXISTS (SELECT 1 FROM dbo.categories WHERE name = :name) INSERT INTO dbo.categories (name) VALUES (:name)');
        $cStmt->execute([':name' => $category]);
    }
    if ($size !== '') {
        $sStmt = $pdo->prepare('IF NOT EXISTS (SELECT 1 FROM dbo.sizes WHERE name = :name) INSERT INTO dbo.sizes (name) VALUES (:name)');
        $sStmt->execute([':name' => $size]);
    }

    $sku = generateSKU($pdo);
    $stmt = $pdo->prepare(
        'INSERT INTO dbo.items (item_name, sku, category, size, is_roll, roll_length, branch_id, quantity, price, updated_at)
         VALUES (:name, :sku, :cat, :sz, :is_roll, :roll_len, :branch_id, :qty, :price, SYSDATETIME());
         SELECT CAST(SCOPE_IDENTITY() AS INT);'
    );
    $stmt->execute([
        ':name'      => $item_name,
        ':sku'       => $sku,
        ':cat'       => $category,
        ':sz'        => $size,
        ':is_roll'   => $is_roll,
        ':roll_len'  => $roll_length,
        ':branch_id' => $bicutanBranchId,
        ':qty'       => $quantity,
        ':price'     => $price,
    ]);
    $newItemId = (int)$stmt->fetchColumn();

    if ($quantity > 0) {
        $logDesc = "Added new stock item: {$item_name} (SKU: {$sku}) with initial qty: {$quantity} by {$active_user}";
        $logStmt = $pdo->prepare(
            "INSERT INTO dbo.transaction_logs (transaction_type, reference_id, description, quantity_change)
             VALUES ('ADDED_STOCK', :ref_id, :descr, :qty_chg)"
        );
        $logStmt->execute([':ref_id' => $newItemId, ':descr' => $logDesc, ':qty_chg' => $quantity]);
    }

    logSecurityEvent($pdo, 'ADD_ITEM', "Created item '{$item_name}' ({$sku}) qty {$quantity} in Bicutan");
    header('Location: ' . $self . '?tab=items&msg=item_added');
    exit;
}

if (isset($_POST['action']) && $_POST['action'] === 'update_item') {
    $id          = (int)($_POST['id'] ?? 0);
    $item_name   = trim((string)($_POST['item_name'] ?? ''));
    $category    = trim((string)($_POST['category'] ?? ''));
    $size        = trim((string)($_POST['size'] ?? 'Standard'));
    $is_roll     = isset($_POST['is_roll']) ? 1 : 0;
    $roll_length = ($is_roll && !empty($_POST['roll_length'])) ? (float)$_POST['roll_length'] : null;
    $quantity    = max(0, (int)($_POST['quantity'] ?? 0));
    $price       = 0.00;
    $active_user = (string)($_SESSION['name'] ?? $_SESSION['username'] ?? 'Bicutan User');

    $oldStmt = $pdo->prepare('SELECT quantity, item_name, sku FROM dbo.items WHERE id = :id');
    $oldStmt->execute([':id' => $id]);
    $oldData = $oldStmt->fetch();

    $stmt = $pdo->prepare(
        'UPDATE dbo.items
         SET item_name = :name, category = :cat, size = :sz, is_roll = :is_roll,
             roll_length = :roll_len, quantity = :qty, price = :price, updated_at = SYSDATETIME()
         WHERE id = :id'
    );
    $stmt->execute([
        ':name'     => $item_name,
        ':cat'      => $category,
        ':sz'       => $size,
        ':is_roll'  => $is_roll,
        ':roll_len' => $roll_length,
        ':qty'      => $quantity,
        ':price'    => $price,
        ':id'       => $id,
    ]);

    if ($oldData && (int)$oldData['quantity'] !== $quantity) {
        $diff = $quantity - (int)$oldData['quantity'];
        $type = ($diff > 0) ? 'ADDED_STOCK' : 'DEDUCTED_STOCK';
        $logDesc = "Updated item stock ({$item_name}): adjusted from {$oldData['quantity']} to {$quantity} by {$active_user}";
        $logStmt = $pdo->prepare(
            'INSERT INTO dbo.transaction_logs (transaction_type, reference_id, description, quantity_change)
             VALUES (:ttype, :ref_id, :descr, :qty_chg)'
        );
        $logStmt->execute([':ttype' => $type, ':ref_id' => $id, ':descr' => $logDesc, ':qty_chg' => $diff]);
    }

    logSecurityEvent($pdo, 'UPDATE_ITEM', "Updated item #{$id} ({$item_name}) qty to {$quantity}");
    header('Location: ' . $self . '?tab=items&msg=item_updated');
    exit;
}

if (isset($_GET['action']) && $_GET['action'] === 'delete_item') {
    $id = (int)($_GET['id'] ?? 0);
    $stmt = $pdo->prepare('DELETE FROM dbo.items WHERE id = :id');
    $stmt->execute([':id' => $id]);
    logSecurityEvent($pdo, 'DELETE_ITEM', "Deleted item #{$id} in Bicutan");
    header('Location: ' . $self . '?tab=items&msg=item_deleted');
    exit;
}

// =========================================================
// REQUEST CREATION & APPROVAL WORKFLOW
// =========================================================
if (isset($_POST['action']) && $_POST['action'] === 'create_request') {
    $item_id          = !empty($_POST['item_id']) ? (int)$_POST['item_id'] : null;
    $active_user      = (string)($_SESSION['name'] ?? $_SESSION['username'] ?? 'Bicutan User');
    $branch           = trim((string)($_POST['branch'] ?? 'Bicutan'));
    $req_qty          = max(1, (int)($_POST['quantity'] ?? 1));
    $purpose          = trim((string)($_POST['purpose'] ?? ''));
    $priority         = trim((string)($_POST['priority'] ?? 'Willing to Wait'));
    $target_date      = !empty($_POST['target_date']) ? (string)$_POST['target_date'] : null;
    $pickup_date      = !empty($_POST['pickup_date']) ? (string)$_POST['pickup_date'] : null;
    $marking          = trim((string)($_POST['marking'] ?? ''));
    $care_of          = trim((string)($_POST['care_of'] ?? ''));
    $remarks          = trim((string)($_POST['remarks'] ?? ''));
    $request_type     = trim((string)($_POST['request_type'] ?? 'STANDARD'));
    $paper_item_name  = trim((string)($_POST['paper_item_name'] ?? ''));
    $special_cut_size = trim((string)($_POST['special_cut_size'] ?? ''));
    $width            = !empty($_POST['width']) ? (float)$_POST['width'] : null;
    $height           = !empty($_POST['height']) ? (float)$_POST['height'] : null;
    $unit             = trim((string)($_POST['unit'] ?? ''));

    $stmt = $pdo->prepare(
        'INSERT INTO dbo.stock_requests
         (item_id, requested_by, branch, quantity, purpose, priority, target_date, pickup_date,
          request_type, paper_item_name, special_cut_size, width, height, unit, marking, care_of, remarks)
         VALUES
         (:item_id, :req_by, :branch, :qty, :purpose, :prio, :t_date, :p_date,
          :req_type, :p_name, :cut_sz, :w, :h, :unit, :mark, :c_of, :rem);
         SELECT CAST(SCOPE_IDENTITY() AS INT);'
    );
    $stmt->execute([
        ':item_id'  => $item_id,
        ':req_by'   => $active_user,
        ':branch'   => $branch,
        ':qty'      => $req_qty,
        ':purpose'  => $purpose,
        ':prio'     => $priority,
        ':t_date'   => $target_date,
        ':p_date'   => $pickup_date,
        ':req_type' => $request_type,
        ':p_name'   => $paper_item_name !== '' ? $paper_item_name : null,
        ':cut_sz'   => $special_cut_size !== '' ? $special_cut_size : null,
        ':w'        => $width,
        ':h'        => $height,
        ':unit'     => $unit !== '' ? $unit : null,
        ':mark'     => $marking !== '' ? $marking : null,
        ':c_of'     => $care_of !== '' ? $care_of : null,
        ':rem'      => $remarks !== '' ? $remarks : null,
    ]);
    $newReqId = (int)$stmt->fetchColumn();

    $logDesc = "Stock request submitted by {$active_user} (c/o {$care_of}) from {$branch} (Qty: {$req_qty})";
    $logStmt = $pdo->prepare(
        "INSERT INTO dbo.transaction_logs (transaction_type, reference_id, description, quantity_change)
         VALUES ('MAKATI_REQUEST', :ref_id, :descr, :qty_chg)"
    );
    $logStmt->execute([':ref_id' => $newReqId, ':descr' => $logDesc, ':qty_chg' => $req_qty]);

    logSecurityEvent($pdo, 'CREATE_REQUEST', "Created request #{$newReqId} for {$branch} (Qty: {$req_qty})");
    $redirectTab = (string)($_POST['redirect_tab'] ?? 'queue');
    header('Location: ' . $self . '?tab=' . urlencode($redirectTab) . '&msg=req_created');
    exit;
}

if (isset($_GET['action']) && $_GET['action'] === 'approve_request') {
    $req_id      = (int)($_GET['id'] ?? 0);
    $ref_tab     = (string)($_GET['tab'] ?? 'queue');
    $active_user = (string)($_SESSION['name'] ?? $_SESSION['username'] ?? 'Bicutan User');

    $reqStmt = $pdo->prepare(
        "SELECT r.*, i.quantity AS stock_qty, i.item_name
         FROM dbo.stock_requests r
         LEFT JOIN dbo.items i ON r.item_id = i.id
         WHERE r.id = :id AND r.status = 'Pending'"
    );
    $reqStmt->execute([':id' => $req_id]);
    $request = $reqStmt->fetch();

    if ($request) {
        $canApprove = true;
        if (!empty($request['item_id']) && (int)$request['item_id'] > 0 && ($request['request_type'] ?? '') !== 'SPECIAL') {
            if ((int)($request['stock_qty'] ?? 0) >= (int)$request['quantity']) {
                $deductStmt = $pdo->prepare('UPDATE dbo.items SET quantity = quantity - :qty, updated_at = SYSDATETIME() WHERE id = :id');
                $deductStmt->execute([':qty' => (int)$request['quantity'], ':id' => (int)$request['item_id']]);
            } else {
                $canApprove = false;
            }
        }

        if ($canApprove) {
            $appStmt = $pdo->prepare(
                "UPDATE dbo.stock_requests
                 SET status = 'Approved', approved_by = :user, approved_at = SYSDATETIME(), updated_at = SYSDATETIME()
                 WHERE id = :id"
            );
            $appStmt->execute([':user' => $active_user, ':id' => $req_id]);

            $itemLabel = (string)($request['item_name'] ?? $request['paper_item_name'] ?? 'Special Item');
            $logDesc   = "Approved request #{$req_id} from {$request['branch']} by {$active_user}. Deducted stocks for: {$itemLabel}";
            $negQty    = -abs((int)$request['quantity']);
            $logStmt   = $pdo->prepare(
                "INSERT INTO dbo.transaction_logs (transaction_type, reference_id, description, quantity_change)
                 VALUES ('DEDUCTED_STOCK', :ref_id, :descr, :qty_chg)"
            );
            $logStmt->execute([':ref_id' => $req_id, ':descr' => $logDesc, ':qty_chg' => $negQty]);

            logSecurityEvent($pdo, 'APPROVE_REQUEST', "Approved stock request #{$req_id} ({$itemLabel})");
            header('Location: ' . $self . '?tab=' . urlencode($ref_tab) . '&msg=req_approved');
            exit;
        }

        header('Location: ' . $self . '?tab=' . urlencode($ref_tab) . '&msg=insufficient_stock');
        exit;
    }

    header('Location: ' . $self . '?tab=' . urlencode($ref_tab));
    exit;
}

if (isset($_POST['action']) && $_POST['action'] === 'bulk_approve') {
    $ref_tab     = (string)($_POST['tab'] ?? 'queue');
    $active_user = (string)($_SESSION['name'] ?? $_SESSION['username'] ?? 'Bicutan User');

    if (!empty($_POST['request_ids']) && is_array($_POST['request_ids'])) {
        $successCount    = 0;
        $failedStockCnt  = 0;

        $fetchReq = $pdo->prepare(
            "SELECT r.*, i.quantity AS stock_qty, i.item_name
             FROM dbo.stock_requests r
             LEFT JOIN dbo.items i ON r.item_id = i.id
             WHERE r.id = :id AND r.status = 'Pending'"
        );
        $deductStock = $pdo->prepare('UPDATE dbo.items SET quantity = quantity - :qty, updated_at = SYSDATETIME() WHERE id = :id');
        $approveReq  = $pdo->prepare(
            "UPDATE dbo.stock_requests
             SET status = 'Approved', approved_by = :user, approved_at = SYSDATETIME(), updated_at = SYSDATETIME()
             WHERE id = :id"
        );
        $insertLog   = $pdo->prepare(
            "INSERT INTO dbo.transaction_logs (transaction_type, reference_id, description, quantity_change)
             VALUES ('DEDUCTED_STOCK', :ref_id, :descr, :qty_chg)"
        );

        foreach ($_POST['request_ids'] as $rawId) {
            $reqId = (int)$rawId;
            $fetchReq->execute([':id' => $reqId]);
            $request = $fetchReq->fetch();
            if (!$request) {
                continue;
            }

            $canApprove = true;
            if (!empty($request['item_id']) && (int)$request['item_id'] > 0 && ($request['request_type'] ?? '') !== 'SPECIAL') {
                if ((int)($request['stock_qty'] ?? 0) >= (int)$request['quantity']) {
                    $deductStock->execute([':qty' => (int)$request['quantity'], ':id' => (int)$request['item_id']]);
                } else {
                    $canApprove = false;
                }
            }

            if ($canApprove) {
                $approveReq->execute([':user' => $active_user, ':id' => $reqId]);
                $itemLabel = (string)($request['item_name'] ?? $request['paper_item_name'] ?? 'Special Item');
                $logDesc   = "Bulk approved request #{$reqId} from {$request['branch']} by {$active_user}. Deducted stocks for: {$itemLabel}";
                $insertLog->execute([':ref_id' => $reqId, ':descr' => $logDesc, ':qty_chg' => -abs((int)$request['quantity'])]);
                $successCount++;
            } else {
                $failedStockCnt++;
            }
        }

        logSecurityEvent($pdo, 'BULK_APPROVE', "Bulk approved {$successCount} requests ({$failedStockCnt} insufficient stock)");
        header('Location: ' . $self . '?tab=' . urlencode($ref_tab) . '&msg=' . ($failedStockCnt > 0 ? 'bulk_partial_stock' : 'bulk_approved'));
        exit;
    }

    header('Location: ' . $self . '?tab=' . urlencode($ref_tab));
    exit;
}

if (isset($_GET['action']) && $_GET['action'] === 'reject_request') {
    $req_id      = (int)($_GET['id'] ?? 0);
    $ref_tab     = (string)($_GET['tab'] ?? 'queue');
    $active_user = (string)($_SESSION['name'] ?? $_SESSION['username'] ?? 'Bicutan User');

    $stmt = $pdo->prepare("UPDATE dbo.stock_requests SET status = 'Rejected', updated_at = SYSDATETIME() WHERE id = :id AND status = 'Pending'");
    $stmt->execute([':id' => $req_id]);

    $logStmt = $pdo->prepare(
        "INSERT INTO dbo.transaction_logs (transaction_type, reference_id, description, quantity_change)
         VALUES ('REJECTED_REQUEST', :ref_id, :descr, 0)"
    );
    $logStmt->execute([':ref_id' => $req_id, ':descr' => "Rejected request #{$req_id} by {$active_user}"]);
    logSecurityEvent($pdo, 'REJECT_REQUEST', "Rejected request #{$req_id} by {$active_user}");

    header('Location: ' . $self . '?tab=' . urlencode($ref_tab) . '&msg=req_rejected');
    exit;
}

// =========================================================
// DATA FETCHING QUERIES (WITH BRANCH VISIBILITY & COMBINED HISTORY)
// =========================================================
$categories    = $pdo->query('SELECT * FROM dbo.categories ORDER BY name ASC')->fetchAll();
$sizes_list    = $pdo->query('SELECT * FROM dbo.sizes ORDER BY name ASC')->fetchAll();
$markings_list = $pdo->query('SELECT * FROM dbo.markings ORDER BY name ASC')->fetchAll();
$companies_list = $pdo->query('SELECT * FROM dbo.companies ORDER BY company_name ASC')->fetchAll();
$branches_list  = $pdo->query('SELECT id, name FROM dbo.branches ORDER BY name ASC')->fetchAll();

// Branch filter: Bicutan (and Admin/IT) can see other branches' inventory; other branches see only their own
$filterBranchId = isset($_GET['filter_branch_id']) && $_GET['filter_branch_id'] !== ''
    ? (int)$_GET['filter_branch_id']
    : 0;

if ($canSeeAllBranches) {
    if ($filterBranchId > 0) {
        $invListStmt = $pdo->prepare(
            "SELECT i.*, COALESCE(b.name, 'Bicutan') AS branch_name
             FROM dbo.items i
             LEFT JOIN dbo.branches b ON i.branch_id = b.id
             WHERE i.branch_id = :bid
             ORDER BY i.id DESC"
        );
        $invListStmt->execute([':bid' => $filterBranchId]);
        $items = $invListStmt->fetchAll();
    } else {
        $items = $pdo->query(
            "SELECT i.*, COALESCE(b.name, 'Bicutan') AS branch_name
             FROM dbo.items i
             LEFT JOIN dbo.branches b ON i.branch_id = b.id
             ORDER BY i.id DESC"
        )->fetchAll();
    }
} else {
    $invListStmt = $pdo->prepare(
        "SELECT i.*, COALESCE(b.name, 'Bicutan') AS branch_name
         FROM dbo.items i
         LEFT JOIN dbo.branches b ON i.branch_id = b.id
         WHERE i.branch_id = :bid
         ORDER BY i.id DESC"
    );
    $invListStmt->execute([':bid' => $bicutanBranchId]);
    $items = $invListStmt->fetchAll();
}

$ordersRows = $pdo->query(
    "SELECT r.item_id, r.quantity, r.status, r.created_at, r.target_date, r.updated_at,
            r.priority, r.approved_by, r.shipped_by, r.confirmed_by, r.received_by,
            c.company_name, r.branch, r.requested_by
     FROM dbo.stock_requests r
     LEFT JOIN dbo.companies c ON r.company_id = c.id
     WHERE r.item_id IS NOT NULL
     ORDER BY CASE r.priority WHEN 'Rush' THEN 1 WHEN '2-3 Days' THEN 2 WHEN 'Willing to Wait' THEN 3 ELSE 4 END ASC,
              COALESCE(r.target_date, CAST(r.created_at AS DATE)) ASC"
)->fetchAll();

$item_orders_map = [];
foreach ($ordersRows as $row) {
    $item_orders_map[(int)$row['item_id']][] = $row;
}

$regular_items = [];
$roll_items    = [];
foreach ($items as $it) {
    if (!empty($it['is_roll']) && (int)$it['is_roll'] === 1) {
        $roll_items[] = $it;
    } else {
        $regular_items[] = $it;
    }
}

$next_preview_sku = generateSKU($pdo);

$queue_requests = $pdo->query(
    "SELECT r.*, c.company_name,
            COALESCE(i.item_name, r.paper_item_name, 'Special Cut Item') AS item_name,
            COALESCE(i.sku, 'SPECIAL') AS sku,
            COALESCE(i.quantity, 0) AS available_stock
     FROM dbo.stock_requests r
     LEFT JOIN dbo.items i ON r.item_id = i.id
     LEFT JOIN dbo.companies c ON r.company_id = c.id
     WHERE r.status = 'Pending'
     ORDER BY CASE r.priority WHEN 'Rush' THEN 1 WHEN '2-3 Days' THEN 2 WHEN 'Willing to Wait' THEN 3 ELSE 4 END ASC, r.id ASC"
)->fetchAll();

$production_items = [];
foreach ($queue_requests as $qReq) {
    $isSpecial = (($qReq['request_type'] ?? '') === 'SPECIAL');
    $avail     = (int)($qReq['available_stock'] ?? 0);
    $reqQty    = (int)($qReq['quantity'] ?? 0);

    if ($isSpecial || $avail < $reqQty) {
        $itemKey = !empty($qReq['item_id']) ? 'ITEM_' . (int)$qReq['item_id'] : 'SPEC_' . (int)$qReq['id'];
        $dimLabel = $isSpecial ? ' (' . ($qReq['width'] ?? '') . 'x' . ($qReq['height'] ?? '') . ' ' . ($qReq['unit'] ?? '') . ')' : '';

        if (!isset($production_items[$itemKey])) {
            $shortage = $isSpecial ? $reqQty : max(0, $reqQty - $avail);
            $production_items[$itemKey] = [
                'name'            => (string)$qReq['item_name'] . $dimLabel,
                'sku'             => (string)$qReq['sku'],
                'type'            => (string)($qReq['request_type'] ?? 'STANDARD'),
                'requested_qty'   => $reqQty,
                'available_stock' => $avail,
                'shortage_qty'    => $shortage,
                'rush_count'      => (($qReq['priority'] ?? '') === 'Rush') ? 1 : 0,
            ];
        } else {
            $production_items[$itemKey]['requested_qty'] += $reqQty;
            $production_items[$itemKey]['shortage_qty'] = $isSpecial
                ? ($production_items[$itemKey]['shortage_qty'] + $reqQty)
                : max(0, $production_items[$itemKey]['requested_qty'] - $production_items[$itemKey]['available_stock']);
            if (($qReq['priority'] ?? '') === 'Rush') {
                $production_items[$itemKey]['rush_count']++;
            }
        }
    }
}

$special_cut_orders = $pdo->query(
    "SELECT r.*, c.company_name,
            COALESCE(i.item_name, r.paper_item_name, 'Special Cut Item') AS item_name,
            COALESCE(i.sku, 'SPECIAL') AS sku,
            COALESCE(i.quantity, 0) AS available_stock
     FROM dbo.stock_requests r
     LEFT JOIN dbo.items i ON r.item_id = i.id
     LEFT JOIN dbo.companies c ON r.company_id = c.id
     WHERE r.request_type = 'SPECIAL' OR i.category LIKE '%Special Cut%' OR i.size LIKE '%Special Cut%' OR r.purpose LIKE '%Special Cut%'
     ORDER BY r.id DESC"
)->fetchAll();

// Combined Request History & Company Queries
$q_company    = trim((string)($_GET['q_company'] ?? ''));
$q_search     = trim((string)($_GET['q_search'] ?? $_GET['search_name'] ?? ''));
$q_status     = trim((string)($_GET['q_status'] ?? ''));
$history_page = isset($_GET['h_page']) ? max(1, (int)$_GET['h_page']) : 1;
$history_limit = 10;
$history_offset = ($history_page - 1) * $history_limit;

$histWhere  = ' WHERE 1=1 ';
$histParams = [];
if ($q_company !== '') {
    $histWhere .= ' AND r.company_id = :q_comp ';
    $histParams[':q_comp'] = (int)$q_company;
}
if ($q_status !== '') {
    $histWhere .= ' AND r.status = :q_stat ';
    $histParams[':q_stat'] = $q_status;
}
if ($q_search !== '') {
    $histWhere .= ' AND (r.requested_by LIKE :qs1 OR r.branch LIKE :qs2 OR c.company_name LIKE :qs3 OR r.care_of LIKE :qs4 OR i.item_name LIKE :qs5 OR r.paper_item_name LIKE :qs6) ';
    $likeQ = '%' . $q_search . '%';
    for ($k = 1; $k <= 6; $k++) {
        $histParams[":qs{$k}"] = $likeQ;
    }
}

$histCountStmt = $pdo->prepare(
    "SELECT COUNT(*)
     FROM dbo.stock_requests r
     LEFT JOIN dbo.items i ON r.item_id = i.id
     LEFT JOIN dbo.companies c ON r.company_id = c.id
     {$histWhere}"
);
$histCountStmt->execute($histParams);
$history_total_records = (int)$histCountStmt->fetchColumn();
$history_total_pages   = max(1, (int)ceil($history_total_records / $history_limit));

$histDataStmt = $pdo->prepare(
    "SELECT r.*, c.company_name,
            COALESCE(i.item_name, r.paper_item_name, 'Special Cut Item') AS item_name,
            COALESCE(i.sku, 'SPECIAL') AS sku,
            COALESCE(i.quantity, 0) AS available_stock
     FROM dbo.stock_requests r
     LEFT JOIN dbo.items i ON r.item_id = i.id
     LEFT JOIN dbo.companies c ON r.company_id = c.id
     {$histWhere}
     ORDER BY r.id DESC
     OFFSET :hoffset ROWS FETCH NEXT :hlimit ROWS ONLY"
);
foreach ($histParams as $k => $v) {
    $histDataStmt->bindValue($k, $v, is_int($v) ? PDO::PARAM_INT : PDO::PARAM_STR);
}
$histDataStmt->bindValue(':hoffset', $history_offset, PDO::PARAM_INT);
$histDataStmt->bindValue(':hlimit', $history_limit, PDO::PARAM_INT);
$histDataStmt->execute();
$all_requests = $histDataStmt->fetchAll();

// Company summary for combined history & queries view
$companySummaryRows = $pdo->query(
    'SELECT c.id, c.external_customer_id, c.company_name,
            COUNT(r.id) AS total_requests,
            ISNULL(SUM(r.quantity), 0) AS total_qty
     FROM dbo.companies c
     LEFT JOIN dbo.stock_requests r ON c.id = r.company_id
     GROUP BY c.id, c.external_customer_id, c.company_name
     ORDER BY c.company_name ASC'
)->fetchAll();

// General Information Transaction Logs
$filter_type  = trim((string)($_GET['filter_type'] ?? ''));
$filter_start = trim((string)($_GET['filter_start'] ?? ''));
$filter_end   = trim((string)($_GET['filter_end'] ?? ''));

$gitSql    = 'SELECT TOP (100) * FROM dbo.transaction_logs WHERE 1=1 ';
$gitParams = [];
if ($filter_type !== '') {
    $gitSql .= ' AND transaction_type = :ftype ';
    $gitParams[':ftype'] = $filter_type;
}
if ($filter_start !== '') {
    $gitSql .= ' AND CAST(created_at AS DATE) >= :fstart ';
    $gitParams[':fstart'] = $filter_start;
}
if ($filter_end !== '') {
    $gitSql .= ' AND CAST(created_at AS DATE) <= :fend ';
    $gitParams[':fend'] = $filter_end;
}
$gitSql .= ' ORDER BY id DESC';
$gitStmt = $pdo->prepare($gitSql);
$gitStmt->execute($gitParams);
$git_logs = $gitStmt->fetchAll();

// Dashboard KPI counters
$pending_req_count = count($queue_requests);
$rush_count = 0;
foreach ($queue_requests as $qr) {
    if (($qr['priority'] ?? '') === 'Rush') {
        $rush_count++;
    }
}

$total_stock = 0;
foreach ($items as $item) {
    $total_stock += (int)($item['quantity'] ?? 0);
}

$today_str = date('Y-m-d');
$deductStmt = $pdo->prepare(
    "SELECT ISNULL(SUM(ABS(quantity_change)), 0)
     FROM dbo.transaction_logs
     WHERE (transaction_type = 'DEDUCTED_STOCK' OR quantity_change < 0)
       AND CAST(created_at AS DATE) = :today"
);
$deductStmt->execute([':today' => $today_str]);
$total_deducted_today = (int)$deductStmt->fetchColumn();

// Shipping 3-stage pagination
$limit_shipping    = 10;
$page_approved     = isset($_GET['page_approved']) ? max(1, (int)$_GET['page_approved']) : 1;
$page_scheduled    = isset($_GET['page_scheduled']) ? max(1, (int)$_GET['page_scheduled']) : 1;
$page_shipped      = isset($_GET['page_shipped']) ? max(1, (int)$_GET['page_shipped']) : 1;
$offset_approved   = ($page_approved - 1) * $limit_shipping;
$offset_scheduled  = ($page_scheduled - 1) * $limit_shipping;
$offset_shipped    = ($page_shipped - 1) * $limit_shipping;

$sort_stage1 = (string)($_GET['sort_stage1'] ?? 'priority');
$stage1Order = "CASE r.priority WHEN 'Rush' THEN 1 WHEN '2-3 Days' THEN 2 WHEN 'Willing to Wait' THEN 3 ELSE 4 END ASC, COALESCE(r.target_date, CAST(r.created_at AS DATE)) ASC";
if ($sort_stage1 === 'date_asc') {
    $stage1Order = "COALESCE(r.target_date, CAST(r.created_at AS DATE)) ASC, CASE r.priority WHEN 'Rush' THEN 1 WHEN '2-3 Days' THEN 2 WHEN 'Willing to Wait' THEN 3 ELSE 4 END ASC";
} elseif ($sort_stage1 === 'date_desc') {
    $stage1Order = "COALESCE(r.target_date, CAST(r.created_at AS DATE)) DESC, CASE r.priority WHEN 'Rush' THEN 1 WHEN '2-3 Days' THEN 2 WHEN 'Willing to Wait' THEN 3 ELSE 4 END ASC";
}

$total_pages_approved = max(1, (int)ceil((int)$pdo->query("SELECT COUNT(*) FROM dbo.stock_requests WHERE status = 'Approved'")->fetchColumn() / $limit_shipping));
$appStmt = $pdo->prepare(
    "SELECT r.*, c.company_name,
            COALESCE(i.item_name, r.paper_item_name, 'Special Cut Item') AS item_name,
            COALESCE(i.sku, 'SPECIAL') AS sku
     FROM dbo.stock_requests r
     LEFT JOIN dbo.items i ON r.item_id = i.id
     LEFT JOIN dbo.companies c ON r.company_id = c.id
     WHERE r.status = 'Approved'
     ORDER BY {$stage1Order}
     OFFSET :off ROWS FETCH NEXT :lim ROWS ONLY"
);
$appStmt->bindValue(':off', $offset_approved, PDO::PARAM_INT);
$appStmt->bindValue(':lim', $limit_shipping, PDO::PARAM_INT);
$appStmt->execute();
$approved_orders = $appStmt->fetchAll();

$total_pages_scheduled = max(1, (int)ceil((int)$pdo->query("SELECT COUNT(*) FROM dbo.stock_requests WHERE status = 'Scheduled'")->fetchColumn() / $limit_shipping));
$schStmt = $pdo->prepare(
    "SELECT r.*, c.company_name,
            COALESCE(i.item_name, r.paper_item_name, 'Special Cut Item') AS item_name,
            COALESCE(i.sku, 'SPECIAL') AS sku
     FROM dbo.stock_requests r
     LEFT JOIN dbo.items i ON r.item_id = i.id
     LEFT JOIN dbo.companies c ON r.company_id = c.id
     WHERE r.status = 'Scheduled'
     ORDER BY CASE r.priority WHEN 'Rush' THEN 1 WHEN '2-3 Days' THEN 2 WHEN 'Willing to Wait' THEN 3 ELSE 4 END ASC,
              COALESCE(r.target_date, CAST(r.updated_at AS DATE)) ASC
     OFFSET :off ROWS FETCH NEXT :lim ROWS ONLY"
);
$schStmt->bindValue(':off', $offset_scheduled, PDO::PARAM_INT);
$schStmt->bindValue(':lim', $limit_shipping, PDO::PARAM_INT);
$schStmt->execute();
$scheduled_orders = $schStmt->fetchAll();

$total_pages_shipped = max(1, (int)ceil((int)$pdo->query("SELECT COUNT(*) FROM dbo.stock_requests WHERE status IN ('Shipped', 'Shipping Already Accepted')")->fetchColumn() / $limit_shipping));
$shpStmt = $pdo->prepare(
    "SELECT r.*, c.company_name,
            COALESCE(i.item_name, r.paper_item_name, 'Special Cut Item') AS item_name,
            COALESCE(i.sku, 'SPECIAL') AS sku
     FROM dbo.stock_requests r
     LEFT JOIN dbo.items i ON r.item_id = i.id
     LEFT JOIN dbo.companies c ON r.company_id = c.id
     WHERE r.status IN ('Shipped', 'Shipping Already Accepted')
     ORDER BY r.updated_at DESC
     OFFSET :off ROWS FETCH NEXT :lim ROWS ONLY"
);
$shpStmt->bindValue(':off', $offset_shipped, PDO::PARAM_INT);
$shpStmt->bindValue(':lim', $limit_shipping, PDO::PARAM_INT);
$shpStmt->execute();
$shipped_orders = $shpStmt->fetchAll();

$page_completed   = isset($_GET['page_completed']) ? max(1, (int)$_GET['page_completed']) : 1;
$limit_completed  = 10;
$offset_completed = ($page_completed - 1) * $limit_completed;

$completed_count       = (int)$pdo->query("SELECT COUNT(*) FROM dbo.stock_requests WHERE status IN ('Approved', 'Scheduled', 'Shipped', 'Shipping Already Accepted', 'Completed', 'Delivered')")->fetchColumn();
$total_pages_completed = max(1, (int)ceil($completed_count / $limit_completed));

$cmpStmt = $pdo->prepare(
    "SELECT r.*, c.company_name,
            COALESCE(i.item_name, r.paper_item_name, 'Special Cut Item') AS item_name,
            COALESCE(i.sku, 'SPECIAL') AS sku
     FROM dbo.stock_requests r
     LEFT JOIN dbo.items i ON r.item_id = i.id
     LEFT JOIN dbo.companies c ON r.company_id = c.id
     WHERE r.status IN ('Approved', 'Scheduled', 'Shipped', 'Shipping Already Accepted', 'Completed', 'Delivered')
     ORDER BY r.updated_at DESC
     OFFSET :off ROWS FETCH NEXT :lim ROWS ONLY"
);
$cmpStmt->bindValue(':off', $offset_completed, PDO::PARAM_INT);
$cmpStmt->bindValue(':lim', $limit_completed, PDO::PARAM_INT);
$cmpStmt->execute();
$completed_orders = $cmpStmt->fetchAll();