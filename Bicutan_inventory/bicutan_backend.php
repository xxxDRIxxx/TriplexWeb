<?php
declare(strict_types=1);

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

$sessionBranch = strtolower(trim((string)($_SESSION['branch'] ?? '')));
$sessionRole   = strtolower(trim((string)($_SESSION['role'] ?? $_SESSION['role_name'] ?? '')));
$isGlobalAdmin = in_array($sessionRole, ['admin', 'it support', 'it', 'it supp'], true);

if (empty($_SESSION['logged_in']) || ($sessionBranch !== 'bicutan' && strpos($sessionBranch, 'bicutan') === false && !$isGlobalAdmin)) {
    header('Location: bicutan_login.php');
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

// 30-second inactivity/login timeout for Bicutan branch only
if (function_exists('enforceBicutanThirtySecondTimeout')) {
    enforceBicutanThirtySecondTimeout('bicutan_login.php?timeout=1');
} else {
    $nowTs = time();
    $lastAct = isset($_SESSION['bicutan_last_activity']) ? (int)$_SESSION['bicutan_last_activity'] : $nowTs;
    if (($nowTs - $lastAct) > 30) {
        $_SESSION = [];
        session_destroy();
        session_start();
        header('Location: bicutan_login.php?timeout=1');
        exit;
    }
    $_SESSION['bicutan_last_activity'] = $nowTs;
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
];
foreach ($ddlStatements as $sql) {
    $pdo->exec($sql);
}

$markCount = (int)$pdo->query('SELECT COUNT(*) FROM dbo.markings')->fetchColumn();
if ($markCount === 0) {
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
    'request_type'            => "NVARCHAR(50) NOT NULL DEFAULT 'STANDARD'",
    'paper_item_name'         => 'NVARCHAR(255) NULL',
    'special_cut_size'        => 'NVARCHAR(100) NULL',
    'width'                   => 'DECIMAL(10,2) NULL',
    'height'                  => 'DECIMAL(10,2) NULL',
    'unit'                    => 'NVARCHAR(50) NULL',
    'marking'                 => 'NVARCHAR(100) NULL',
    'care_of'                 => 'NVARCHAR(255) NULL',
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

$bicutanBranchId   = getBranchIdByName($pdo, 'Bicutan');
$canSeeAllBranches = canViewAllBranchesInventory();
$currentUserId     = isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null;

$msg = isset($_GET['msg']) ? (string)$_GET['msg'] : '';
$tab = isset($_GET['tab']) ? (string)$_GET['tab'] : 'create';
if ($tab === 'queries') {
    $tab = 'history';
}
$search_query = isset($_GET['q']) ? trim((string)$_GET['q']) : '';

if ($search_query !== '') {
    logQueryActivity($pdo, 'Bicutan Inventory', ['q' => $search_query]);
}

// =========================================================
// MARK NOTIFICATION AS SEEN (KEEP IN LIST, DO NOT HIGHLIGHT)
// =========================================================
if (isset($_POST['action']) && in_array($_POST['action'], ['mark_seen', 'dismiss_notification'], true)) {
    $notifId = (int)($_POST['notif_id'] ?? 0);
    if ($notifId > 0) {
        markNotificationSeen($pdo, $notifId);
        logSecurityEvent($pdo, 'MARK_SEEN_NOTIFICATION', "Marked notification #{$notifId} as seen in Bicutan");
    }
    header('Location: ?tab=' . urlencode($tab));
    exit;
}

if (isset($_POST['action']) && $_POST['action'] === 'mark_all_seen') {
    markAllNotificationsSeen($pdo, (int)$bicutanBranchId, $currentUserId);
    logSecurityEvent($pdo, 'MARK_ALL_SEEN_NOTIFICATIONS', "Marked all notifications as seen in Bicutan");
    header('Location: ?tab=' . urlencode($tab));
    exit;
}

// =========================================================
// FOR PRODUCTION: TAG AS DONE & READY FOR DELIVERY
// =========================================================
if (isset($_POST['action']) && $_POST['action'] === 'mark_ready_for_delivery') {
    if (!hash_equals((string)$_SESSION['csrf_token'], (string)($_POST['csrf_token'] ?? ''))) {
        die('Invalid CSRF token.');
    }
    $prodId = (int)($_POST['prod_req_id'] ?? 0);
    if ($prodId > 0) {
        $pStmt = $pdo->prepare("SELECT * FROM dbo.stock_requests WHERE id = :id");
        $pStmt->execute([':id' => $prodId]);
        $pRow = $pStmt->fetch(PDO::FETCH_ASSOC);

        if ($pRow) {
            $upd = $pdo->prepare(
                "UPDATE dbo.stock_requests
                 SET production_status = 'Ready for Delivery',
                     status = 'Ready for Delivery',
                     receiving_status = 'Ready for Delivery',
                     updated_at = SYSDATETIME()
                 WHERE id = :id"
            );
            $upd->execute([':id' => $prodId]);

            if (!empty($pRow['source_branch_id'])) {
                $itemLabel = (string)($pRow['paper_item_name'] ?? 'Production Item');
                $qtyVal    = (int)($pRow['quantity'] ?? 0);
                createPortalNotification(
                    $pdo,
                    (int)$pRow['source_branch_id'],
                    'PRODUCTION_READY',
                    "Production Done — Ready for Delivery",
                    "Production for {$qtyVal} unit(s) of {$itemLabel} (#{$prodId}) in Bicutan is DONE and Ready for Delivery.",
                    (int)$bicutanBranchId,
                    !empty($pRow['item_id']) ? (int)$pRow['item_id'] : null,
                    $prodId,
                    null,
                    'PRODUCTION'
                );
            }
            logSecurityEvent($pdo, 'PRODUCTION_READY_FOR_DELIVERY', "Marked production request #{$prodId} as Done & Ready for Delivery");
        }
    }
    header('Location: ?tab=production&msg=production_ready');
    exit;
}

// =========================================================
// MANUAL REQUEST STOCK FROM OTHER BRANCHES (BELOW MIN THRESHOLD)
// =========================================================
if (isset($_POST['action']) && $_POST['action'] === 'manual_request_other_branches') {
    if (!hash_equals((string)$_SESSION['csrf_token'], (string)($_POST['csrf_token'] ?? ''))) {
        die('Invalid CSRF token.');
    }
    $iid = (int)($_POST['item_id'] ?? 0);
    $reqQty = max(1, (int)($_POST['request_qty'] ?? 1));
    $actorName = (string)($_SESSION['name'] ?? $_SESSION['username'] ?? 'Bicutan User');

    $res = requestStockFromOtherBranchesManual($pdo, (int)$bicutanBranchId, $iid, $reqQty, $actorName);
    $_SESSION['last_manual_request_msg'] = $res['message'];
    logSecurityEvent($pdo, 'MANUAL_STOCK_REQUEST', $res['message']);
    header('Location: ?tab=inventory&msg=manual_stock_requested');
    exit;
}

// =========================================================
// ACCEPT / REJECT / ADMIN LOCK OVERRIDE ON QUEUE REQUESTS
// =========================================================
if (isset($_POST['action']) && in_array($_POST['action'], ['approve_request', 'reject_request', 'admin_unlock_request'], true)) {
    if (!hash_equals((string)$_SESSION['csrf_token'], (string)($_POST['csrf_token'] ?? ''))) {
        die('Invalid CSRF token.');
    }

    $reqId  = (int)($_POST['req_id'] ?? 0);
    $reason = trim((string)($_POST['rejection_reason'] ?? ''));

    if ($_POST['action'] === 'admin_unlock_request') {
        if (!isAdminOnlyRole()) {
            header('Location: ?tab=queues&msg=error_admin_only');
            exit;
        }
        $overrideBranchId = (int)($_POST['override_branch_id'] ?? $bicutanBranchId);
        $overrideBranchName = getBranchNameById($pdo, $overrideBranchId);
        $upd = $pdo->prepare(
            "UPDATE dbo.stock_requests
             SET is_locked = 0,
                 status = 'Pending',
                 branch_id = :bid,
                 accepted_by_branch_id = NULL,
                 accepted_by_branch_name = NULL,
                 accepted_by_role = NULL,
                 accepted_at = NULL,
                 updated_at = SYSDATETIME()
             WHERE id = :id"
        );
        $upd->execute([':bid' => $overrideBranchId, ':id' => $reqId]);
        logSecurityEvent($pdo, 'ADMIN_UNLOCK_REQUEST', "Admin unlocked request #{$reqId} and assigned to {$overrideBranchName}");
        header('Location: ?tab=queues&msg=request_unlocked');
        exit;
    }

    if (!canAcceptOrRejectBranchStock()) {
        logSecurityEvent($pdo, 'UNAUTHORIZED_QUEUE_ACTION', "Blocked queue action by role '{$_SESSION['role']}'");
        header('Location: ?tab=queues&msg=error_unauthorized');
        exit;
    }

    if ($_POST['action'] === 'reject_request' && $reason === '') {
        header('Location: ?tab=queues&msg=missing_reject_reason');
        exit;
    }

    $reqStmt = $pdo->prepare("SELECT * FROM dbo.stock_requests WHERE id = :id");
    $reqStmt->execute([':id' => $reqId]);
    $reqRow = $reqStmt->fetch(PDO::FETCH_ASSOC);

    if ($reqRow) {
        $isLocked = (int)($reqRow['is_locked'] ?? 0) === 1;
        $acceptedByBid = (int)($reqRow['accepted_by_branch_id'] ?? 0);

        if ($isLocked && $acceptedByBid > 0 && $acceptedByBid !== (int)$bicutanBranchId && !isAdminOnlyRole()) {
            header('Location: ?tab=queues&msg=error_locked_to_branch');
            exit;
        }

        $pdo->beginTransaction();
        try {
            $isTransfer = in_array((string)($reqRow['request_type'] ?? ''), ['AUTO_TRANSFER', 'MANUAL_TRANSFER'], true)
                || ((int)($reqRow['is_auto_transfer'] ?? 0) === 1);
            $newStatus = ($_POST['action'] === 'approve_request') ? 'Approved' : 'Rejected';
            $actorRole = (string)($_SESSION['role'] ?? $_SESSION['role_name'] ?? 'Operations');
            $acceptingBranchName = getBranchNameById($pdo, (int)$bicutanBranchId);

            if ($newStatus === 'Approved') {
                $upd = $pdo->prepare(
                    "UPDATE dbo.stock_requests
                     SET status = 'Approved',
                         is_locked = 1,
                         accepted_by_branch_id = :abid,
                         accepted_by_branch_name = :abname,
                         accepted_by_role = :arole,
                         accepted_at = SYSDATETIME(),
                         rejection_reason = NULL,
                         updated_at = SYSDATETIME()
                     WHERE id = :id"
                );
                $upd->execute([
                    ':abid'   => $bicutanBranchId,
                    ':abname' => $acceptingBranchName,
                    ':arole'  => $actorRole,
                    ':id'     => $reqId,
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

            if ($newStatus === 'Approved' && $targetItemId > 0 && $reqQty > 0) {
                deductItemStockSafely($pdo, $targetItemId, $reqQty);
            }

            if ($isTransfer && !empty($reqRow['source_branch_id'])) {
                $reqBranchId = (int)$reqRow['source_branch_id'];
                $itemLabel   = (string)($reqRow['paper_item_name'] ?? 'Requested Item');

                $respTitle = ($newStatus === 'Approved')
                    ? "Accepted by {$acceptingBranchName} (Locked)"
                    : "Stock Request {$newStatus} by {$acceptingBranchName}";
                $respMsg   = ($newStatus === 'Approved')
                    ? "Request (#{$reqId}) for {$reqQty} unit(s) of {$itemLabel} was ACCEPTED by {$acceptingBranchName} and locked to that branch."
                    : "Request (#{$reqId}) for {$reqQty} unit(s) of {$itemLabel} was REJECTED by {$acceptingBranchName}. Reason: {$reason}";

                createPortalNotification(
                    $pdo,
                    $reqBranchId,
                    'TRANSFER_RESPONSE',
                    $respTitle,
                    $respMsg,
                    (int)$bicutanBranchId,
                    $targetItemId > 0 ? $targetItemId : null,
                    $reqId,
                    null,
                    'OTHER_BRANCH_STOCK'
                );
            }

            $pdo->commit();
            logSecurityEvent($pdo, strtoupper($_POST['action']), "Bicutan processed request #{$reqId} -> {$newStatus}");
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

// =========================================================
// STOCK ADJUSTMENT (WITH LOW-STOCK NOTIFICATION CHECK)
// =========================================================
if (isset($_POST['action']) && $_POST['action'] === 'adjust_item_qty') {
    $itemId = (int)($_POST['item_id'] ?? 0);
    $newQty = max(0, (int)($_POST['quantity'] ?? 0));
    if ($itemId > 0) {
        $stmt = $pdo->prepare('UPDATE dbo.items SET quantity = :qty, updated_at = SYSDATETIME() WHERE id = :id');
        $stmt->execute([':qty' => $newQty, ':id' => $itemId]);
        checkAndNotifyLowStock($pdo, $itemId);
        logSecurityEvent($pdo, 'ADJUST_STOCK', "Adjusted item #{$itemId} stock to {$newQty} in Bicutan");
    }
    header('Location: ?tab=inventory&msg=stock_updated');
    exit;
}

$catalogResult = handleCatalogImportAndAdd($pdo, (int)$bicutanBranchId, 'Bicutan');
if ($catalogResult !== null) {
    $catAct = strtolower(trim((string)($_POST['catalog_action'] ?? '')));
    $isItemCat = in_array($catAct, ['add_single_item', 'import_items_excel', 'add_inventory_item', 'import_inventory_file', 'add_item_single', 'import_inventory'], true)
        || !empty($_FILES['inventory_import_file']['tmp_name'])
        || !empty($_FILES['item_excel']['tmp_name']);
    $redirectTab = $isItemCat ? 'inventory' : 'companies';
    header("Location: ?tab={$redirectTab}&msg=" . urlencode($catalogResult));
    exit;
}

if (isset($_GET['action']) && $_GET['action'] === 'export_csv') {
    $filename = 'bicutan_transactions_backup_' . date('Y-m-d') . '.csv';
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');

    $output = fopen('php://output', 'w');
    fputcsv($output, [
        'Transaction / Request Number', 'Company', 'Item ID / SKU', 'Item Name', 'Quantity',
        'Transaction Status', 'Production Status', 'Accepted By Branch', 'Locked',
        'Date Created', 'Date Received', 'Requested By', 'Manifest ID', 'Priority',
        'Request Type', 'Marking', 'Care Of', 'Special Cut Details', 'Rejection Reason',
    ]);

    $stmt = $pdo->query(
        "SELECT r.*, c.company_name, i.sku,
                COALESCE(i.item_name, r.paper_item_name, 'Special Cut') AS resolved_item_name
         FROM dbo.stock_requests r
         LEFT JOIN dbo.companies c ON r.company_id = c.id
         LEFT JOIN dbo.items i ON r.item_id = i.id
         ORDER BY r.created_at DESC"
    );
    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        $special_details = (($row['request_type'] ?? '') === 'SPECIAL')
            ? ($row['width'] ?? '') . 'x' . ($row['height'] ?? '') . ' ' . ($row['unit'] ?? '')
            : 'N/A';

        fputcsv($output, [
            $row['batch_reference'] ?? '',
            $row['company_name'] ?? 'N/A',
            $row['sku'] ?? 'SPECIAL',
            $row['resolved_item_name'] ?? 'N/A',
            $row['quantity'] ?? 0,
            $row['status'] ?? '',
            $row['production_status'] ?? '',
            $row['accepted_by_branch_name'] ?? '',
            !empty($row['is_locked']) ? 'YES' : 'NO',
            $row['created_at'] ?? '',
            $row['received_at'] ?? '',
            $row['requested_by'] ?? '',
            $row['manifesting_code'] ?? '',
            $row['priority'] ?? '',
            $row['request_type'] ?? '',
            $row['marking'] ?? '',
            $row['care_of'] ?? '',
            $special_details,
            $row['rejection_reason'] ?? '',
        ]);
    }
    fclose($output);
    logSecurityEvent($pdo, 'EXPORT_CSV', 'Exported Bicutan transactions CSV backup.');
    exit;
}

if (isset($_POST['action']) && $_POST['action'] === 'confirm_receiving') {
    $req_id = (int)($_POST['req_id'] ?? 0);
    $manifesting_code = trim((string)($_POST['manifesting_code'] ?? ''));

    if ($req_id > 0 && $manifesting_code !== '') {
        $stmt = $pdo->prepare(
            "UPDATE dbo.stock_requests
             SET manifesting_code = :code,
                 received_at = SYSDATETIME(),
                 updated_at = SYSDATETIME(),
                 receiving_status = 'Manifested',
                 status = 'Completed'
             WHERE id = :id AND status IN ('Approved', 'Shipped', 'Shipping Already Accepted', 'Ready for Delivery')"
        );
        $stmt->execute([':code' => $manifesting_code, ':id' => $req_id]);
        logSecurityEvent($pdo, 'CONFIRM_RECEIVING', "Bicutan received request #{$req_id} with Manifest ID '{$manifesting_code}'");
        header('Location: ?tab=tracking&msg=shipping_accepted');
        exit;
    }
    header('Location: ?tab=tracking&msg=validation_failed');
    exit;
}

if (isset($_POST['action']) && $_POST['action'] === 'add_marking') {
    $m_name = trim((string)($_POST['marking_name'] ?? ''));
    if ($m_name !== '') {
        $stmt = $pdo->prepare('IF NOT EXISTS (SELECT 1 FROM dbo.markings WHERE name = :name) INSERT INTO dbo.markings (name) VALUES (:name)');
        $stmt->execute([':name' => $m_name]);
        logSecurityEvent($pdo, 'ADD_MARKING', "Added marking '{$m_name}'");
    }
    header('Location: ?tab=markings&msg=marking_added');
    exit;
}

if (isset($_POST['action']) && $_POST['action'] === 'edit_marking') {
    $m_id   = (int)($_POST['marking_id'] ?? 0);
    $m_name = trim((string)($_POST['marking_name'] ?? ''));
    if ($m_id > 0 && $m_name !== '') {
        $stmt = $pdo->prepare('UPDATE dbo.markings SET name = :name WHERE id = :id');
        $stmt->execute([':name' => $m_name, ':id' => $m_id]);
        logSecurityEvent($pdo, 'EDIT_MARKING', "Updated marking #{$m_id} to '{$m_name}'");
    }
    header('Location: ?tab=markings&msg=marking_updated');
    exit;
}

if (isset($_GET['action']) && $_GET['action'] === 'delete_marking') {
    $m_id = (int)($_GET['id'] ?? 0);
    $stmt = $pdo->prepare('DELETE FROM dbo.markings WHERE id = :id');
    $stmt->execute([':id' => $m_id]);
    logSecurityEvent($pdo, 'DELETE_MARKING', "Deleted marking #{$m_id}");
    header('Location: ?tab=markings&msg=marking_deleted');
    exit;
}

if (isset($_POST['action']) && $_POST['action'] === 'add_salesperson') {
    $s_name = trim((string)($_POST['salesperson_name'] ?? ''));
    if ($s_name !== '') {
        $stmt = $pdo->prepare('IF NOT EXISTS (SELECT 1 FROM dbo.salespersons WHERE name = :name) INSERT INTO dbo.salespersons (name) VALUES (:name)');
        $stmt->execute([':name' => $s_name]);
        logSecurityEvent($pdo, 'ADD_SALESPERSON', "Added salesperson '{$s_name}'");
    }
    header('Location: ?tab=markings&msg=salesperson_added');
    exit;
}

if (isset($_POST['action']) && $_POST['action'] === 'edit_salesperson') {
    $s_id   = (int)($_POST['salesperson_id'] ?? 0);
    $s_name = trim((string)($_POST['salesperson_name'] ?? ''));
    if ($s_id > 0 && $s_name !== '') {
        $stmt = $pdo->prepare('UPDATE dbo.salespersons SET name = :name WHERE id = :id');
        $stmt->execute([':name' => $s_name, ':id' => $s_id]);
        logSecurityEvent($pdo, 'EDIT_SALESPERSON', "Updated salesperson #{$s_id} to '{$s_name}'");
    }
    header('Location: ?tab=markings&msg=salesperson_updated');
    exit;
}

if (isset($_GET['action']) && $_GET['action'] === 'delete_salesperson') {
    $s_id = (int)($_GET['id'] ?? 0);
    $stmt = $pdo->prepare('DELETE FROM dbo.salespersons WHERE id = :id');
    $stmt->execute([':id' => $s_id]);
    logSecurityEvent($pdo, 'DELETE_SALESPERSON', "Deleted salesperson #{$s_id}");
    header('Location: ?tab=markings&msg=salesperson_deleted');
    exit;
}

$companies_list   = $pdo->query('SELECT * FROM dbo.companies ORDER BY company_name ASC')->fetchAll();
$markings_list    = $pdo->query('SELECT * FROM dbo.markings ORDER BY name ASC')->fetchAll();
$salesperson_list = $pdo->query('SELECT * FROM dbo.salespersons ORDER BY name ASC')->fetchAll();
$allBranchesList  = $pdo->query('SELECT id, name FROM dbo.branches ORDER BY name ASC')->fetchAll();

// Order form items: Bicutan's own branch inventory
$ownOrderStmt = $pdo->prepare('SELECT i.*, b.name AS branch_name FROM dbo.items i LEFT JOIN dbo.branches b ON i.branch_id = b.id WHERE i.branch_id = :bid ORDER BY i.item_name ASC');
$ownOrderStmt->execute([':bid' => $bicutanBranchId]);
$items = $ownOrderStmt->fetchAll();

$itemNameLookup = [];
foreach ($items as $itRow) {
    $itemNameLookup[(int)$itRow['id']] = (string)$itRow['item_name'];
}

// =========================================================
// BULK REQUEST SUBMISSION + STOCK DEDUCTION + PRODUCTION / OTHER-BRANCH ROUTING
// =========================================================
if (isset($_POST['action']) && in_array($_POST['action'], ['submit_bicutan_request', 'submit_bulk_request'], true)) {
    if (!hash_equals((string)$_SESSION['csrf_token'], (string)($_POST['csrf_token'] ?? ''))) {
        die('Invalid CSRF token.');
    }

    $requested_by   = (string)($_SESSION['name'] ?? $_SESSION['username'] ?? 'Bicutan Hub User');
    $company_id     = isset($_POST['company_id']) && $_POST['company_id'] !== '' ? (int)$_POST['company_id'] : 0;
    $new_company    = isset($_POST['new_company']) ? trim((string)$_POST['new_company']) : '';
    $priority       = isset($_POST['priority']) ? (string)$_POST['priority'] : 'Willing to Wait';
    $target_date    = !empty($_POST['target_date']) ? (string)$_POST['target_date'] : date('Y-m-d', strtotime('+7 days'));
    $purpose        = 'Direct Request from Bicutan Hub';
    $global_marking = trim((string)($_POST['global_marking'] ?? ($_POST['marking'] ?? 'Standard')));

    $req_types   = $_POST['request_types'] ?? ['STANDARD'];
    $item_ids    = $_POST['item_ids'] ?? (isset($_POST['item_id']) ? [(int)$_POST['item_id']] : []);
    $paper_names = $_POST['paper_names'] ?? [];
    $cut_sizes   = $_POST['cut_sizes'] ?? [];
    $widths      = $_POST['widths'] ?? [];
    $heights     = $_POST['heights'] ?? [];
    $units       = $_POST['units'] ?? [];
    $quantities  = $_POST['quantities'] ?? (isset($_POST['quantity']) ? [(int)$_POST['quantity']] : []);

    if (empty($quantities)) {
        header('Location: ?tab=create&msg=validation_failed');
        exit;
    }

    for ($i = 0, $n = count($quantities); $i < $n; $i++) {
        $qty    = (int)($quantities[$i] ?? 0);
        $r_type = strtoupper(trim((string)($req_types[$i] ?? 'STANDARD')));
        $c_of   = trim((string)($_SESSION['name'] ?? $_SESSION['username'] ?? 'Bicutan Hub User'));

        if ($qty <= 0) {
            header('Location: ?tab=create&msg=invalid_qty');
            exit;
        }
        if ($c_of === '') {
            header('Location: ?tab=create&msg=missing_care_of');
            exit;
        }
        if ($r_type === 'STANDARD' && (int)($item_ids[$i] ?? 0) <= 0) {
            header('Location: ?tab=create&msg=missing_item');
            exit;
        }
        if ($r_type === 'SPECIAL') {
            $p_name = trim((string)($paper_names[$i] ?? ''));
            $w      = (float)($widths[$i] ?? 0);
            $h      = (float)($heights[$i] ?? 0);
            if ($p_name === '' || $w <= 0 || $h <= 0) {
                header('Location: ?tab=create&msg=missing_special_details');
                exit;
            }
        }
    }

    $pdo->beginTransaction();
    try {
        if ($company_id === 0 && $new_company !== '') {
            $chk_stmt = $pdo->prepare('SELECT TOP (1) id FROM dbo.companies WHERE LOWER(company_name) = LOWER(:company_name)');
            $chk_stmt->execute([':company_name' => $new_company]);
            $existingId = $chk_stmt->fetchColumn();

            if ($existingId !== false) {
                $company_id = (int)$existingId;
            } else {
                $ins_comp = $pdo->prepare(
                    'INSERT INTO dbo.companies (company_name, branch_id, created_by)
                     VALUES (:company_name, :branch_id, :created_by)'
                );
                $ins_comp->execute([
                    ':company_name' => $new_company,
                    ':branch_id'    => $bicutanBranchId,
                    ':created_by'   => $requested_by,
                ]);
                $company_id = (int)($pdo->lastInsertId() ?: 0);
                if ($company_id <= 0) {
                    $chk_stmt->execute([':company_name' => $new_company]);
                    $company_id = (int)($chk_stmt->fetchColumn() ?: 0);
                }
            }
        }

        $batch_ref = 'REQ-BCT-' . strtoupper(substr(uniqid(), -6)) . '-' . date('ymd');

        $trans_stmt = $pdo->prepare(
            "INSERT INTO dbo.request_transactions (batch_reference, company_id, requested_by, priority, target_date, status)
             VALUES (:batch_reference, :company_id, :requested_by, :priority, :target_date, 'Pending')"
        );
        $trans_stmt->execute([
            ':batch_reference' => $batch_ref,
            ':company_id'      => $company_id > 0 ? $company_id : null,
            ':requested_by'    => $requested_by,
            ':priority'        => $priority,
            ':target_date'     => $target_date,
        ]);

        $stmt = $pdo->prepare(
            "INSERT INTO dbo.stock_requests
             (item_id, requested_by, company_id, branch_id, quantity, purpose, priority, target_date,
              status, batch_reference, request_type, paper_item_name, special_cut_size,
              width, height, unit, marking, care_of, receiving_status, created_at, updated_at)
             VALUES
             (:item_id, :requested_by, :company_id, :branch_id, :quantity, :purpose, :priority, :target_date,
              'Pending', :batch_reference, :request_type, :paper_item_name, :special_cut_size,
              :width, :height, :unit, :marking, :care_of, 'For Receiving', SYSDATETIME(), SYSDATETIME())"
        );

        $getLastReqStmt = $pdo->prepare(
            "SELECT TOP (1) id FROM dbo.stock_requests WHERE batch_reference = :bref ORDER BY id DESC"
        );

        $shortageWarnings = [];
        $success_count    = 0;

        for ($i = 0, $n = count($quantities); $i < $n; $i++) {
            $r_type = strtoupper(trim((string)($req_types[$i] ?? 'STANDARD')));
            $qty    = (int)$quantities[$i];
            $c_of   = trim((string)($_SESSION['name'] ?? $_SESSION['username'] ?? 'Bicutan Hub User'));
            $iid    = ($r_type === 'STANDARD') ? (int)($item_ids[$i] ?? 0) : 0;
            $label  = ($r_type === 'STANDARD')
                ? ($itemNameLookup[$iid] ?? "Item #{$iid}")
                : trim((string)($paper_names[$i] ?? 'Special Cut'));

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
                ':care_of'          => $c_of,
            ]);

            $newReqId = (int)($pdo->lastInsertId() ?: 0);
            if ($newReqId <= 0) {
                $getLastReqStmt->execute([':bref' => $batch_ref]);
                $newReqId = (int)($getLastReqStmt->fetchColumn() ?: 0);
            }

            if ($r_type === 'STANDARD' && $iid > 0 && function_exists('deductItemStockSafely')) {
                deductItemStockSafely($pdo, $iid, $qty);
            }
            $success_count++;

            if ($r_type === 'STANDARD' && $iid > 0) {
                // Deduct available Bicutan stock immediately so inventory updates on order creation
                deductItemStockSafely($pdo, $iid, $qty);
            }

            if (function_exists('notifyOrderRequestStakeholders')) {
                notifyOrderRequestStakeholders(
                    $pdo,
                    (int)$bicutanBranchId,
                    'Bicutan',
                    $label,
                    $qty,
                    $newReqId,
                    $batch_ref,
                    $iid > 0 ? $iid : null
                );
            }

            if ($r_type === 'STANDARD' && $iid > 0 && function_exists('processShortfallAndAutoTransfer')) {
                $shortInfo = processShortfallAndAutoTransfer(
                    $pdo,
                    (int)$bicutanBranchId,
                    $iid,
                    $qty,
                    $newReqId,
                    $company_id,
                    $requested_by,
                    $priority,
                    $target_date,
                    $global_marking,
                    $c_of
                );

                if (!empty($shortInfo['is_short'])) {
                    if (($shortInfo['policy'] ?? '') === 'bicutan_production') {
                        $shortageWarnings[] = "{$label}: Bicutan stock was {$shortInfo['local_qty']} (short by {$shortInfo['shortfall']}). Order proceeded; remaining {$shortInfo['production_qty']} unit(s) tagged For Production in Bicutan.";
                    } elseif (!empty($shortInfo['donor_branches'])) {
                        $shortageWarnings[] = "{$label}: Bicutan stock was {$shortInfo['local_qty']} (short by {$shortInfo['shortfall']}). Order proceeded, and stock requests were sent to " . implode(', ', $shortInfo['donor_branches']) . ".";
                    } else {
                        $shortageWarnings[] = "{$label}: Bicutan stock was {$shortInfo['local_qty']} (short by {$shortInfo['shortfall']}). Order proceeded, but no other branch currently has surplus stock above safety threshold.";
                    }
                }
            }
        }

        if ($success_count > 0) {
            $pdo->commit();
            if (!empty($shortageWarnings)) {
                $_SESSION['flash_shortage_warnings'] = $shortageWarnings;
            }
            logSecurityEvent($pdo, 'CREATE_REQUEST', "Submitted Bicutan request batch {$batch_ref} ({$success_count} item(s))");
            header('Location: ?tab=create&msg=success_request');
            exit;
        }

        $pdo->rollBack();
        header('Location: ?tab=create&msg=empty_request');
        exit;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('Bicutan transaction error: ' . $e->getMessage());
        $_SESSION['last_request_error'] = $e->getMessage();
        header('Location: ?tab=create&msg=error_request');
        exit;
    }
}

$limit = 15;
$page_inventory = isset($_GET['p_inv']) ? max(1, (int)$_GET['p_inv']) : 1;
$offset_inventory = ($page_inventory - 1) * $limit;

$invWhere = ' WHERE 1=1 ';
$invParams = [];

if (!$canSeeAllBranches) {
    $invWhere .= ' AND i.branch_id = :own_branch_id ';
    $invParams[':own_branch_id'] = $bicutanBranchId;
} elseif (!empty($_GET['filter_branch'])) {
    $invWhere .= ' AND i.branch_id = :filter_branch ';
    $invParams[':filter_branch'] = (int)$_GET['filter_branch'];
}

if ($search_query !== '') {
    $invWhere .= ' AND (i.item_name LIKE :q1 OR i.sku LIKE :q2 OR CAST(i.external_item_id AS NVARCHAR(50)) LIKE :q3) ';
    $likeInv = '%' . $search_query . '%';
    $invParams[':q1'] = $likeInv;
    $invParams[':q2'] = $likeInv;
    $invParams[':q3'] = $likeInv;
}

$countInvStmt = $pdo->prepare("SELECT COUNT(*) FROM dbo.items i LEFT JOIN dbo.branches b ON i.branch_id = b.id {$invWhere}");
$countInvStmt->execute($invParams);
$total_inventory_records = (int)$countInvStmt->fetchColumn();
$total_inventory_pages = max(1, (int)ceil($total_inventory_records / $limit));

$invSql = "SELECT i.*, b.name AS branch_name
           FROM dbo.items i
           LEFT JOIN dbo.branches b ON i.branch_id = b.id
           {$invWhere}
           ORDER BY i.id DESC
           OFFSET :offset ROWS FETCH NEXT :limit ROWS ONLY";
$invStmt = $pdo->prepare($invSql);
foreach ($invParams as $k => $v) {
    $invStmt->bindValue($k, $v, is_int($v) ? PDO::PARAM_INT : PDO::PARAM_STR);
}
$invStmt->bindValue(':offset', $offset_inventory, PDO::PARAM_INT);
$invStmt->bindValue(':limit', $limit, PDO::PARAM_INT);
$invStmt->execute();
$branch_inventory = $invStmt->fetchAll();

$bicutanOwnCountStmt = $pdo->prepare('SELECT COUNT(*) FROM dbo.items WHERE branch_id = :bid');
$bicutanOwnCountStmt->execute([':bid' => $bicutanBranchId]);
$bicutanOwnItemCount = (int)$bicutanOwnCountStmt->fetchColumn();

$compSearch = trim((string)($_GET['c_search'] ?? ''));
$compPage   = max(1, (int)($_GET['p_comp'] ?? 1));
$compLimit  = 15;
$compOffset = ($compPage - 1) * $compLimit;

$compWhere = ' WHERE 1=1 ';
$compParams = [];
if ($compSearch !== '') {
    $compWhere .= ' AND (c.company_name LIKE :cs1 OR CAST(c.external_customer_id AS NVARCHAR(50)) LIKE :cs2) ';
    $compParams[':cs1'] = '%' . $compSearch . '%';
    $compParams[':cs2'] = '%' . $compSearch . '%';
}

$compCountStmt = $pdo->prepare("SELECT COUNT(*) FROM dbo.companies c {$compWhere}");
$compCountStmt->execute($compParams);
$total_companies = (int)$compCountStmt->fetchColumn();
$total_comp_pages = max(1, (int)ceil($total_companies / $compLimit));

$compStmt = $pdo->prepare(
    "SELECT c.*, b.name AS branch_name
     FROM dbo.companies c
     LEFT JOIN dbo.branches b ON c.branch_id = b.id
     {$compWhere}
     ORDER BY c.id DESC
     OFFSET :offset ROWS FETCH NEXT :limit ROWS ONLY"
);
foreach ($compParams as $k => $v) {
    $compStmt->bindValue($k, $v, PDO::PARAM_STR);
}
$compStmt->bindValue(':offset', $compOffset, PDO::PARAM_INT);
$compStmt->bindValue(':limit', $compLimit, PDO::PARAM_INT);
$compStmt->execute();
$paged_companies = $compStmt->fetchAll();

// =========================================================
// QUEUES TAB DATA (INCLUDES BICUTAN ORDERS & LOCKED/INCOMING REQUESTS)
// =========================================================
$queues_data = [];
if ($tab === 'queues') {
    $activeBranchId = isset($makatiBranchId) ? (int)$makatiBranchId : (int)$bicutanBranchId;
    $qStmt = $pdo->prepare(
        "SELECT r.*, c.company_name, sb.name AS source_branch_name,
                COALESCE(i.item_name, r.paper_item_name, 'Special Cut') AS item_name,
                COALESCE(i.sku, 'SPECIAL') AS sku
         FROM dbo.stock_requests r
         LEFT JOIN dbo.companies c ON r.company_id = c.id
         LEFT JOIN dbo.branches sb ON r.source_branch_id = sb.id
         LEFT JOIN dbo.items i ON r.item_id = i.id
         WHERE COALESCE(r.request_type, '') <> 'FOR_PRODUCTION'
           AND (
               r.branch_id = :bid
               OR r.source_branch_id = :sbid
               OR (r.is_locked = 1 AND r.accepted_by_branch_id = :abid)
           )
         ORDER BY CASE r.priority WHEN 'Rush' THEN 1 WHEN '2-3 Days' THEN 2 WHEN 'Willing to Wait' THEN 3 ELSE 4 END ASC, r.id DESC"
    );
    $qStmt->execute([
        ':bid'  => $activeBranchId,
        ':sbid' => $activeBranchId,
        ':abid' => $activeBranchId,
    ]);
    $queues_data = $qStmt->fetchAll(PDO::FETCH_ASSOC);
}

// =========================================================
// FOR PRODUCTION TAB DATA
// =========================================================
$production_data = [];
if ($tab === 'production') {
    $production_data = $pdo->query(
        "SELECT r.*, c.company_name, sb.name AS source_branch_name, b.name AS prod_branch_name,
                COALESCE(i.item_name, r.paper_item_name, 'Paper Item') AS item_name,
                COALESCE(i.sku, 'PROD') AS sku
         FROM dbo.stock_requests r
         LEFT JOIN dbo.companies c ON r.company_id = c.id
         LEFT JOIN dbo.branches sb ON r.source_branch_id = sb.id
         LEFT JOIN dbo.branches b ON r.branch_id = b.id
         LEFT JOIN dbo.items i ON r.item_id = i.id
         WHERE r.request_type = 'FOR_PRODUCTION' OR r.production_status IN ('For Production', 'Ready for Delivery')
         ORDER BY r.created_at DESC"
    )->fetchAll();
}

$q_company = (string)($_GET['q_company'] ?? ($_GET['view_company'] ?? ''));
$q_start   = (string)($_GET['q_start'] ?? '');
$q_end     = (string)($_GET['q_end'] ?? '');
$q_status  = (string)($_GET['q_status'] ?? '');
$q_search  = trim((string)($_GET['q_search'] ?? ($_GET['h_search'] ?? '')));
$q_page    = max(1, (int)($_GET['q_page'] ?? 1));
$q_limit   = 15;
$q_offset  = ($q_page - 1) * $q_limit;

$history_companies = [];
$query_results = [];
$total_queries_pages = 1;

if ($tab === 'history') {
    logQueryActivity($pdo, 'Bicutan History & Queries', [
        'company' => $q_company,
        'start'   => $q_start,
        'end'     => $q_end,
        'status'  => $q_status,
        'search'  => $q_search,
    ]);

    $hcSql = 'SELECT c.id, c.company_name,
                     COUNT(r.id) AS total_requests,
                     SUM(r.quantity) AS total_quantity,
                     MAX(r.created_at) AS latest_request
              FROM dbo.companies c
              JOIN dbo.stock_requests r ON c.id = r.company_id ';
    $hcParams = [];
    if ($q_search !== '') {
        $hcSql .= ' WHERE c.company_name LIKE :h_search ';
        $hcParams[':h_search'] = '%' . $q_search . '%';
    }
    $hcSql .= ' GROUP BY c.id, c.company_name ORDER BY MAX(r.created_at) DESC';
    $hcStmt = $pdo->prepare($hcSql);
    $hcStmt->execute($hcParams);
    $history_companies = $hcStmt->fetchAll();

    $where_sql = ' WHERE 1=1';
    $qParams = [];
    if ($q_company !== '') {
        $where_sql .= ' AND r.company_id = :q_company';
        $qParams[':q_company'] = (int)$q_company;
    }
    if ($q_start !== '') {
        $where_sql .= ' AND CAST(r.created_at AS DATE) >= :q_start';
        $qParams[':q_start'] = $q_start;
    }
    if ($q_end !== '') {
        $where_sql .= ' AND CAST(r.created_at AS DATE) <= :q_end';
        $qParams[':q_end'] = $q_end;
    }
    if ($q_status !== '') {
        $where_sql .= ' AND r.status = :q_status';
        $qParams[':q_status'] = $q_status;
    }
    if ($q_search !== '') {
        $where_sql .= ' AND (c.company_name LIKE :s1 OR r.batch_reference LIKE :s2 OR i.item_name LIKE :s3 OR r.paper_item_name LIKE :s4 OR r.marking LIKE :s5 OR r.care_of LIKE :s6)';
        $likeS = '%' . $q_search . '%';
        $qParams[':s1'] = $likeS;
        $qParams[':s2'] = $likeS;
        $qParams[':s3'] = $likeS;
        $qParams[':s4'] = $likeS;
        $qParams[':s5'] = $likeS;
        $qParams[':s6'] = $likeS;
    }

    $count_stmt = $pdo->prepare(
        "SELECT COUNT(*)
         FROM dbo.stock_requests r
         LEFT JOIN dbo.companies c ON r.company_id = c.id
         LEFT JOIN dbo.items i ON r.item_id = i.id
         {$where_sql}"
    );
    $count_stmt->execute($qParams);
    $total_queries_records = (int)$count_stmt->fetchColumn();
    $total_queries_pages = max(1, (int)ceil($total_queries_records / $q_limit));

    $data_sql = "SELECT r.*, c.company_name,
                        COALESCE(i.item_name, r.paper_item_name, 'Special Cut') AS item_name,
                        COALESCE(i.sku, 'SPECIAL') AS sku
                 FROM dbo.stock_requests r
                 LEFT JOIN dbo.companies c ON r.company_id = c.id
                 LEFT JOIN dbo.items i ON r.item_id = i.id
                 {$where_sql}
                 ORDER BY r.created_at DESC
                 OFFSET :q_offset ROWS FETCH NEXT :q_limit ROWS ONLY";
    $stmt = $pdo->prepare($data_sql);
    foreach ($qParams as $k => $v) {
        $stmt->bindValue($k, $v, is_int($v) ? PDO::PARAM_INT : PDO::PARAM_STR);
    }
    $stmt->bindValue(':q_offset', $q_offset, PDO::PARAM_INT);
    $stmt->bindValue(':q_limit', $q_limit, PDO::PARAM_INT);
    $stmt->execute();
    $query_results = $stmt->fetchAll();
}

$branchNotifications     = getBranchNotifications($pdo, (int)$bicutanBranchId, $currentUserId);
$productionNotifications = getBranchNotifications($pdo, (int)$bicutanBranchId, $currentUserId, 'PRODUCTION');
$otherBranchStockNotifs  = getBranchNotifications($pdo, (int)$bicutanBranchId, $currentUserId, 'OTHER_BRANCH_STOCK');
$unseenNotifCount        = countUnseenNotifications($branchNotifications);
$pendingReplenishments   = getPendingReplenishmentsForSourceBranch($pdo, (int)$bicutanBranchId);
$flashWarnings           = $_SESSION['flash_shortage_warnings'] ?? [];
unset($_SESSION['flash_shortage_warnings']);