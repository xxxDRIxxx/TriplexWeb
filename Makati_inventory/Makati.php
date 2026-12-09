<?php
declare(strict_types=1);

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

$sessionBranch = strtolower(trim((string)($_SESSION['branch'] ?? '')));
$sessionRole   = strtolower(trim((string)($_SESSION['role'] ?? $_SESSION['role_name'] ?? '')));
$isGlobalAdmin = in_array($sessionRole, ['admin', 'it support', 'it', 'it supp'], true);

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
require_once __DIR__ . '/../includes/portal_helpers.php';

try {
    $pdo = getDbConnection();
} catch (Throwable $e) {
    error_log('Database connection failed: ' . $e->getMessage());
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

$makatiBranchId    = function_exists('getBranchIdByName') ? getBranchIdByName($pdo, 'Makati') : 1;
$canSeeAllBranches = function_exists('canViewAllBranchesInventory') ? canViewAllBranchesInventory() : $isGlobalAdmin;
$canAcceptStock    = function_exists('canAcceptOrRejectBranchStock')
    ? canAcceptOrRejectBranchStock()
    : (function_exists('canApproveOrRejectQueues') ? canApproveOrRejectQueues() : $isGlobalAdmin);
$isAdminUser       = function_exists('isAdminOnlyRole') ? isAdminOnlyRole() : ($sessionRole === 'admin');
$currentUserId     = isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null;

$msg = isset($_GET['msg']) ? (string)$_GET['msg'] : '';
$tab = isset($_GET['tab']) ? (string)$_GET['tab'] : 'create';
if ($tab === 'queries') {
    $tab = 'history';
}
$search_query = isset($_GET['q']) ? trim((string)$_GET['q']) : '';

if ($search_query !== '' && function_exists('logQueryActivity')) {
    logQueryActivity($pdo, 'Makati Inventory', ['q' => $search_query]);
}

if (isset($_POST['action']) && in_array($_POST['action'], ['mark_seen', 'dismiss_notification'], true)) {
    $notifId = (int)($_POST['notif_id'] ?? 0);
    if ($notifId > 0 && function_exists('markNotificationSeen')) {
        markNotificationSeen($pdo, $notifId);
        if (function_exists('logSecurityEvent')) {
            logSecurityEvent($pdo, 'MARK_SEEN_NOTIFICATION', "Marked notification #{$notifId} as seen in Makati");
        }
    }
    header('Location: ?tab=' . urlencode($tab));
    exit;
}

if (isset($_POST['action']) && $_POST['action'] === 'mark_all_seen') {
    if (function_exists('markAllNotificationsSeen')) {
        markAllNotificationsSeen($pdo, (int)$makatiBranchId, $currentUserId);
        if (function_exists('logSecurityEvent')) {
            logSecurityEvent($pdo, 'MARK_ALL_SEEN_NOTIFICATIONS', "Marked all notifications as seen in Makati");
        }
    }
    header('Location: ?tab=' . urlencode($tab));
    exit;
}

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

            if (!empty($pRow['source_branch_id']) && function_exists('createPortalNotification')) {
                $itemLabel = (string)($pRow['paper_item_name'] ?? 'Production Item');
                $qtyVal    = (int)($pRow['quantity'] ?? 0);
                createPortalNotification(
                    $pdo,
                    (int)$pRow['source_branch_id'],
                    'PRODUCTION_READY',
                    "Production Done — Ready for Delivery",
                    "Production for {$qtyVal} unit(s) of {$itemLabel} (#{$prodId}) in Bicutan is DONE and Ready for Delivery.",
                    (int)$makatiBranchId,
                    !empty($pRow['item_id']) ? (int)$pRow['item_id'] : null,
                    $prodId,
                    null,
                    'PRODUCTION'
                );
            }
            if (function_exists('logSecurityEvent')) {
                logSecurityEvent($pdo, 'PRODUCTION_READY_FOR_DELIVERY', "Marked production request #{$prodId} as Done & Ready for Delivery");
            }
        }
    }
    header('Location: ?tab=production&msg=production_ready');
    exit;
}

if (isset($_POST['action']) && $_POST['action'] === 'manual_request_other_branches') {
    if (!hash_equals((string)$_SESSION['csrf_token'], (string)($_POST['csrf_token'] ?? ''))) {
        die('Invalid CSRF token.');
    }
    $iid = (int)($_POST['item_id'] ?? 0);
    $reqQty = max(1, (int)($_POST['request_qty'] ?? 1));
    $actorName = (string)($_SESSION['name'] ?? $_SESSION['username'] ?? 'Makati User');

    if (function_exists('requestStockFromOtherBranchesManual')) {
        $res = requestStockFromOtherBranchesManual($pdo, (int)$makatiBranchId, $iid, $reqQty, $actorName);
        $_SESSION['last_manual_request_msg'] = $res['message'];
        if (function_exists('logSecurityEvent')) {
            logSecurityEvent($pdo, 'MANUAL_STOCK_REQUEST', $res['message']);
        }
    }
    header('Location: ?tab=inventory&msg=manual_stock_requested');
    exit;
}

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
        $overrideBranchName = function_exists('getBranchNameById') ? getBranchNameById($pdo, $overrideBranchId) : 'Branch';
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
        if (function_exists('logSecurityEvent')) {
            logSecurityEvent($pdo, 'ADMIN_UNLOCK_REQUEST', "Admin unlocked request #{$reqId} and assigned to {$overrideBranchName}");
        }
        header('Location: ?tab=queues&msg=request_unlocked');
        exit;
    }

    if (!$canAcceptStock) {
        if (function_exists('logSecurityEvent')) {
            logSecurityEvent($pdo, 'UNAUTHORIZED_QUEUE_ACTION', "Blocked queue action by role '{$_SESSION['role']}'");
        }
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

        if ($isLocked && $acceptedByBid > 0 && $acceptedByBid !== (int)$makatiBranchId && !$isAdminUser) {
            header('Location: ?tab=queues&msg=error_locked_to_branch');
            exit;
        }

        $pdo->beginTransaction();
        try {
            $isTransfer = in_array((string)($reqRow['request_type'] ?? ''), ['AUTO_TRANSFER', 'MANUAL_TRANSFER'], true)
                || ((int)($reqRow['is_auto_transfer'] ?? 0) === 1);
            $newStatus = ($_POST['action'] === 'approve_request') ? 'Approved' : 'Rejected';
            $actorRole = (string)($_SESSION['role'] ?? $_SESSION['role_name'] ?? 'Operations');
            $acceptingBranchName = function_exists('getBranchNameById') ? getBranchNameById($pdo, (int)$makatiBranchId) : 'Makati';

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
                    ':abid'   => $makatiBranchId,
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

            if ($newStatus === 'Approved' && $targetItemId > 0 && $reqQty > 0 && function_exists('deductItemStockSafely')) {
                deductItemStockSafely($pdo, $targetItemId, $reqQty);
            }

            if ($isTransfer && !empty($reqRow['source_branch_id']) && function_exists('createPortalNotification')) {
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
                    (int)$makatiBranchId,
                    $targetItemId > 0 ? $targetItemId : null,
                    $reqId,
                    null,
                    'OTHER_BRANCH_STOCK'
                );
            }

            $pdo->commit();
            if (function_exists('logSecurityEvent')) {
                logSecurityEvent($pdo, strtoupper($_POST['action']), "Makati processed request #{$reqId} -> {$newStatus}");
            }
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

if (isset($_POST['action']) && $_POST['action'] === 'adjust_item_qty') {
    $itemId = (int)($_POST['item_id'] ?? 0);
    $newQty = max(0, (int)($_POST['quantity'] ?? 0));
    if ($itemId > 0) {
        $stmt = $pdo->prepare('UPDATE dbo.items SET quantity = :qty, updated_at = SYSDATETIME() WHERE id = :id');
        $stmt->execute([':qty' => $newQty, ':id' => $itemId]);
        if (function_exists('checkAndNotifyLowStock')) {
            checkAndNotifyLowStock($pdo, $itemId);
        }
        if (function_exists('logSecurityEvent')) {
            logSecurityEvent($pdo, 'ADJUST_STOCK', "Adjusted item #{$itemId} stock to {$newQty} in Makati");
        }
    }
    header('Location: ?tab=inventory&msg=stock_updated');
    exit;
}

$catalogResult = function_exists('handleCatalogPostAction') ? handleCatalogPostAction($pdo, 'Makati') : null;
if ($catalogResult !== null) {
    $catAct = strtolower(trim((string)($_POST['catalog_action'] ?? '')));
    $isItemCat = in_array($catAct, ['add_single_item', 'import_items_excel', 'add_inventory_item', 'import_inventory_file'], true)
        || !empty($_FILES['inventory_import_file']['tmp_name'])
        || !empty($_FILES['item_excel']['tmp_name']);
    $redirectTab = $isItemCat ? 'inventory' : 'companies';
    header("Location: ?tab={$redirectTab}&msg=" . urlencode($catalogResult));
    exit;
}

if (isset($_GET['action']) && $_GET['action'] === 'export_csv') {
    $filename = 'makati_transactions_backup_' . date('Y-m-d') . '.csv';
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
    if (function_exists('logSecurityEvent')) {
        logSecurityEvent($pdo, 'EXPORT_CSV', 'Exported Makati transactions CSV backup.');
    }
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
        if (function_exists('logSecurityEvent')) {
            logSecurityEvent($pdo, 'CONFIRM_RECEIVING', "Received request #{$req_id} with Manifest ID '{$manifesting_code}'");
        }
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
        if (function_exists('logSecurityEvent')) {
            logSecurityEvent($pdo, 'ADD_MARKING', "Added marking '{$m_name}'");
        }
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
        if (function_exists('logSecurityEvent')) {
            logSecurityEvent($pdo, 'EDIT_MARKING', "Updated marking #{$m_id} to '{$m_name}'");
        }
    }
    header('Location: ?tab=markings&msg=marking_updated');
    exit;
}

if (isset($_GET['action']) && $_GET['action'] === 'delete_marking') {
    $m_id = (int)($_GET['id'] ?? 0);
    $stmt = $pdo->prepare('DELETE FROM dbo.markings WHERE id = :id');
    $stmt->execute([':id' => $m_id]);
    if (function_exists('logSecurityEvent')) {
        logSecurityEvent($pdo, 'DELETE_MARKING', "Deleted marking #{$m_id}");
    }
    header('Location: ?tab=markings&msg=marking_deleted');
    exit;
}

if (isset($_POST['action']) && $_POST['action'] === 'add_salesperson') {
    $s_name = trim((string)($_POST['salesperson_name'] ?? ''));
    if ($s_name !== '') {
        $stmt = $pdo->prepare('IF NOT EXISTS (SELECT 1 FROM dbo.salespersons WHERE name = :name) INSERT INTO dbo.salespersons (name) VALUES (:name)');
        $stmt->execute([':name' => $s_name]);
        if (function_exists('logSecurityEvent')) {
            logSecurityEvent($pdo, 'ADD_SALESPERSON', "Added salesperson '{$s_name}'");
        }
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
        if (function_exists('logSecurityEvent')) {
            logSecurityEvent($pdo, 'EDIT_SALESPERSON', "Updated salesperson #{$s_id} to '{$s_name}'");
        }
    }
    header('Location: ?tab=markings&msg=salesperson_updated');
    exit;
}

if (isset($_GET['action']) && $_GET['action'] === 'delete_salesperson') {
    $s_id = (int)($_GET['id'] ?? 0);
    $stmt = $pdo->prepare('DELETE FROM dbo.salespersons WHERE id = :id');
    $stmt->execute([':id' => $s_id]);
    if (function_exists('logSecurityEvent')) {
        logSecurityEvent($pdo, 'DELETE_SALESPERSON', "Deleted salesperson #{$s_id}");
    }
    header('Location: ?tab=markings&msg=salesperson_deleted');
    exit;
}

$companies_list   = $pdo->query('SELECT * FROM dbo.companies ORDER BY company_name ASC')->fetchAll();
$markings_list    = $pdo->query('SELECT * FROM dbo.markings ORDER BY name ASC')->fetchAll();
$salesperson_list = $pdo->query('SELECT * FROM dbo.salespersons ORDER BY name ASC')->fetchAll();
$allBranchesList  = $pdo->query('SELECT id, name FROM dbo.branches ORDER BY name ASC')->fetchAll();

// Order form items: Makati's own branch inventory
$ownOrderStmt = $pdo->prepare('SELECT i.*, b.name AS branch_name FROM dbo.items i LEFT JOIN dbo.branches b ON i.branch_id = b.id WHERE i.branch_id = :bid ORDER BY i.item_name ASC');
$ownOrderStmt->execute([':bid' => $makatiBranchId]);
$items = $ownOrderStmt->fetchAll();

$itemNameLookup = [];
foreach ($items as $itRow) {
    $itemNameLookup[(int)$itRow['id']] = (string)$itRow['item_name'];
}

if (isset($_POST['action']) && $_POST['action'] === 'submit_bulk_request') {
    if (!hash_equals((string)$_SESSION['csrf_token'], (string)($_POST['csrf_token'] ?? ''))) {
        die('Invalid CSRF token.');
    }

    $requested_by   = (string)($_SESSION['name'] ?? $_SESSION['username'] ?? 'Makati Hub User');
    $company_id     = isset($_POST['company_id']) && $_POST['company_id'] !== '' ? (int)$_POST['company_id'] : 0;
    $new_company    = isset($_POST['new_company']) ? trim((string)$_POST['new_company']) : '';
    $priority       = isset($_POST['priority']) ? (string)$_POST['priority'] : 'Willing to Wait';
    $target_date    = !empty($_POST['target_date']) ? (string)$_POST['target_date'] : date('Y-m-d', strtotime('+7 days'));
    $purpose        = 'Direct Request from Makati Hub';
    $global_marking = trim((string)($_POST['global_marking'] ?? ''));

    if (($company_id === 0 && $new_company === '') || empty($target_date) || $global_marking === '') {
        header('Location: ?tab=create&msg=' . ($global_marking === '' ? 'missing_marking' : 'validation_failed'));
        exit;
    }

    $req_types   = $_POST['request_types'] ?? [];
    $item_ids    = $_POST['item_ids'] ?? [];
    $paper_names = $_POST['paper_names'] ?? [];
    $cut_sizes   = $_POST['cut_sizes'] ?? [];
    $widths      = $_POST['widths'] ?? [];
    $heights     = $_POST['heights'] ?? [];
    $units       = $_POST['units'] ?? [];
    $quantities  = $_POST['quantities'] ?? [];

    if (empty($quantities)) {
        header('Location: ?tab=create&msg=validation_failed');
        exit;
    }

    for ($i = 0, $n = count($quantities); $i < $n; $i++) {
        $qty    = (int)($quantities[$i] ?? 0);
        $r_type = (string)($req_types[$i] ?? 'STANDARD');
        $c_of   = trim((string)($_SESSION['name'] ?? $_SESSION['username'] ?? 'Makati Hub User'));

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
                    ':branch_id'    => $makatiBranchId,
                    ':created_by'   => $requested_by,
                ]);
                $company_id = (int)($pdo->lastInsertId() ?: 0);
                if ($company_id <= 0) {
                    $chk_stmt->execute([':company_name' => $new_company]);
                    $company_id = (int)($chk_stmt->fetchColumn() ?: 0);
                }
            }
        }

        $batch_ref = 'REQ-MKT-' . strtoupper(substr(uniqid(), -6)) . '-' . date('ymd');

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
            $c_of   = trim((string)($_SESSION['name'] ?? $_SESSION['username'] ?? 'Makati Hub User'));
            $iid    = ($r_type === 'STANDARD') ? (int)($item_ids[$i] ?? 0) : 0;
            $label  = ($r_type === 'STANDARD')
                ? ($itemNameLookup[$iid] ?? "Item #{$iid}")
                : trim((string)($paper_names[$i] ?? 'Special Cut'));

            $stmt->execute([
                ':item_id'          => ($r_type === 'STANDARD' && $iid > 0) ? $iid : null,
                ':requested_by'     => $requested_by,
                ':company_id'       => $company_id > 0 ? $company_id : null,
                ':branch_id'        => $makatiBranchId,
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

            if (function_exists('notifyOrderRequestStakeholders')) {
                notifyOrderRequestStakeholders(
                    $pdo,
                    (int)$makatiBranchId,
                    'Makati',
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
                    (int)$makatiBranchId,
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
                    $prodQty = (int)($shortInfo['production_qty'] ?? 0);
                    if (($shortInfo['policy'] ?? '') === 'bicutan_production') {
                        $shortageWarnings[] = "{$label}: Makati stock was {$shortInfo['local_qty']} (short by {$shortInfo['shortfall']}). Order proceeded; remaining {$prodQty} unit(s) tagged For Production in Bicutan.";
                    } elseif (!empty($shortInfo['donor_branches'])) {
                        $shortageWarnings[] = "{$label}: Makati stock was {$shortInfo['local_qty']} (short by {$shortInfo['shortfall']}). Order proceeded, and stock requests were sent to " . implode(', ', $shortInfo['donor_branches']) . ".";
                    } else {
                        $shortageWarnings[] = "{$label}: Makati stock was {$shortInfo['local_qty']} (short by {$shortInfo['shortfall']}). Order proceeded, but no other branch currently has surplus stock above safety threshold.";
                    }
                }
            }
        }

        if ($success_count > 0) {
            $pdo->commit();
            if (!empty($shortageWarnings)) {
                $_SESSION['flash_shortage_warnings'] = $shortageWarnings;
            }
            if (function_exists('logSecurityEvent')) {
                logSecurityEvent($pdo, 'CREATE_REQUEST', "Submitted request batch {$batch_ref} ({$success_count} item(s))");
            }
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
        error_log('Transaction error: ' . $e->getMessage());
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
    $invParams[':own_branch_id'] = $makatiBranchId;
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

$queues_data = [];
if ($tab === 'queues') {
    $makatiIdSafe = ($makatiBranchId > 0) ? (int)$makatiBranchId : 1;
    $sqlQueues = "SELECT r.*, c.company_name, sb.name AS source_branch_name, b.name AS target_branch_name,
                         COALESCE(i.item_name, r.paper_item_name, 'Special Cut') AS item_name,
                         COALESCE(i.sku, 'SPECIAL') AS sku
                  FROM dbo.stock_requests r
                  LEFT JOIN dbo.companies c ON r.company_id = c.id
                  LEFT JOIN dbo.branches sb ON r.source_branch_id = sb.id
                  LEFT JOIN dbo.branches b  ON r.branch_id = b.id
                  LEFT JOIN dbo.items i     ON r.item_id = i.id
                  WHERE COALESCE(r.request_type, 'STANDARD') <> 'FOR_PRODUCTION'
                    AND (r.status = 'Pending' OR (r.is_locked = 1 AND r.accepted_by_branch_id = :abid))";

    if (!$isGlobalAdmin && !$canSeeAllBranches) {
        $sqlQueues .= " AND (r.branch_id = :bid OR r.source_branch_id = :sbid OR r.branch_id IS NULL)";
    }
    $sqlQueues .= " ORDER BY r.id DESC";

    $qStmt = $pdo->prepare($sqlQueues);
    $paramsQueues = [':abid' => $makatiIdSafe];
    if (!$isGlobalAdmin && !$canSeeAllBranches) {
        $paramsQueues[':bid']  = $makatiIdSafe;
        $paramsQueues[':sbid'] = $makatiIdSafe;
    }
    $qStmt->execute($paramsQueues);
    $queues_data = $qStmt->fetchAll(PDO::FETCH_ASSOC);
}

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
    if (function_exists('logQueryActivity')) {
        logQueryActivity($pdo, 'Makati History & Queries', [
            'company' => $q_company,
            'start'   => $q_start,
            'end'     => $q_end,
            'status'  => $q_status,
            'search'  => $q_search,
        ]);
    }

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

$branchNotifications     = function_exists('getBranchNotifications') ? getBranchNotifications($pdo, (int)$makatiBranchId, $currentUserId) : [];
$productionNotifications = function_exists('getBranchNotifications') ? getBranchNotifications($pdo, (int)$makatiBranchId, $currentUserId, 'PRODUCTION') : [];
$otherBranchStockNotifs  = function_exists('getBranchNotifications') ? getBranchNotifications($pdo, (int)$makatiBranchId, $currentUserId, 'OTHER_BRANCH_STOCK') : [];
$unseenNotifCount        = function_exists('countUnseenNotifications') ? countUnseenNotifications($branchNotifications) : 0;
$flashWarnings           = $_SESSION['flash_shortage_warnings'] ?? [];
unset($_SESSION['flash_shortage_warnings']);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Inventory Request Hub - Makati Hub</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <style>
        :root { --sidebar-width: 260px; --sidebar-bg: #0f172a; --sidebar-color: #cbd5e1; --sidebar-hover-bg: #1e293b; --sidebar-active-bg: #2563eb; --sidebar-active-color: #ffffff; --primary-color: #2563eb; }
        body { background: #f1f5f9; font-family: 'Inter', system-ui, sans-serif; color: #334155; overflow-x: hidden; font-size: 0.88rem; }
        .sidebar { width: var(--sidebar-width); height: 100vh; position: fixed; top: 0; left: 0; background: var(--sidebar-bg); color: var(--sidebar-color); border-right: 1px solid #1e293b; box-shadow: 4px 0 15px rgba(0, 0, 0, 0.08); display: flex; flex-direction: column; z-index: 1000; }
        .sidebar-brand { padding: 20px; font-size: 1rem; font-weight: 700; color: #ffffff; border-bottom: 1px solid #1e293b; display: flex; align-items: center; gap: 12px; }
        .sidebar-menu { list-style: none; padding: 16px 12px; margin: 0; flex-grow: 1; overflow-y: auto; display: flex; flex-direction: column; }
        .sidebar-menu li a { display: flex; align-items: center; gap: 10px; padding: 10px 14px; color: var(--sidebar-color); text-decoration: none; font-weight: 500; font-size: 0.86rem; border-radius: 6px; margin-bottom: 4px; transition: all 0.15s ease; }
        .sidebar-menu li a:hover { background: var(--sidebar-hover-bg); color: #ffffff; }
        .sidebar-menu li.active a { background: var(--sidebar-active-bg); color: var(--sidebar-active-color); font-weight: 600; }
        .main-content { margin-left: var(--sidebar-width); padding: 24px 28px; }
        .card { border: 1px solid #cbd5e1; border-radius: 8px; background: #ffffff; box-shadow: 0 2px 4px -1px rgba(0, 0, 0, 0.03); }
        h2 { letter-spacing: -0.02em; color: #0f172a; font-size: 1.35rem; font-weight: 700; margin-bottom: 16px; }
        .table th { background: #f8fafc; color: #475569; font-weight: 600; font-size: 0.75rem; text-transform: uppercase; letter-spacing: 0.05em; border-bottom: 1px solid #cbd5e1; padding: 10px 12px; }
        .table td { padding: 10px 12px; color: #334155; font-size: 0.84rem; vertical-align: middle; }
        .btn-primary { background-color: #2563eb; border-color: #2563eb; border-radius: 6px; font-weight: 500; }
        .bic-badge { background-color: #eff6ff; color: #1d4ed8; border: 1px solid #dbeafe; font-family: monospace; font-weight: 600; padding: 3px 6px; border-radius: 4px; font-size: 0.75rem; }
        .badge-special { background-color: #fef08a; color: #854d0e; font-weight: 700; padding: 3px 6px; border-radius: 4px; font-size: 0.7rem; border: 1px solid #fde047; }
        .badge-success-soft { background-color: #f0fdf4; color: #166534; border: 1px solid #bbf7d0; padding: 3px 8px; border-radius: 4px; font-weight: 500; font-size: 0.75rem; }
        .badge-danger-soft { background-color: #fef2f2; color: #991b1b; border: 1px solid #fecaca; padding: 3px 8px; border-radius: 4px; font-weight: 500; font-size: 0.75rem; }
        .badge-warning-soft { background-color: #fffbeb; color: #92400e; border: 1px solid #fde68a; padding: 3px 8px; border-radius: 4px; font-weight: 500; font-size: 0.75rem; }
        .badge-rush { background-color: #fef2f2; color: #dc2626; border: 1px solid #fca5a5; font-weight: 700; padding: 2px 5px; border-radius: 4px; font-size: 0.7rem; }
        .badge-mark { background-color: #f3e8ff; color: #6b21a8; border: 1px solid #d8b4fe; padding: 3px 6px; border-radius: 4px; font-size: 0.72rem; font-weight: 600; display: inline-block; }
        .badge-co { background-color: #e0f2fe; color: #0369a1; border: 1px solid #bae6fd; padding: 3px 6px; border-radius: 4px; font-size: 0.72rem; font-weight: 600; display: inline-block; }
        .notif-unseen { background-color: #eff6ff !important; border-left: 4px solid #2563eb !important; font-weight: 600; }
        .notif-seen { background-color: #ffffff !important; border-left: 4px solid #e2e8f0 !important; color: #64748b !important; font-weight: 400; }
        @media print {
            .sidebar, .no-print { display: none !important; }
            .main-content { margin-left: 0 !important; padding: 0 !important; }
            .card { border: none !important; box-shadow: none !important; }
        }
    </style>
</head>
<body>

<div class="sidebar no-print">
    <div class="sidebar-brand"><i class="fa-solid fa-boxes-stacked text-info"></i> Makati Inventory Hub</div>
    <ul class="sidebar-menu">
        <li class="<?php echo $tab === 'create' ? 'active' : ''; ?>"><a href="?tab=create"><i class="fa-solid fa-cart-plus"></i> Create Request</a></li>
        <li class="<?php echo $tab === 'queues' ? 'active' : ''; ?>"><a href="?tab=queues"><i class="fa-solid fa-hourglass-half"></i> Queues</a></li>
        <li class="<?php echo $tab === 'production' ? 'active' : ''; ?>"><a href="?tab=production"><i class="fa-solid fa-industry"></i> For Production</a></li>
        <li class="<?php echo $tab === 'inventory' ? 'active' : ''; ?>"><a href="?tab=inventory"><i class="fa-solid fa-warehouse"></i> Inventory</a></li>
        <li class="<?php echo $tab === 'companies' ? 'active' : ''; ?>"><a href="?tab=companies"><i class="fa-solid fa-building"></i> Companies &amp; Customers</a></li>
        <li class="<?php echo $tab === 'tracking' ? 'active' : ''; ?>"><a href="?tab=tracking"><i class="fa-solid fa-truck-fast"></i> Tracking &amp; Receiving</a></li>
        <li class="<?php echo $tab === 'history' ? 'active' : ''; ?>"><a href="?tab=history"><i class="fa-solid fa-clock-rotate-left"></i> Request History &amp; Queries</a></li>
        <li class="<?php echo $tab === 'markings' ? 'active' : ''; ?>"><a href="?tab=markings"><i class="fa-solid fa-tags"></i> Markings Config</a></li>

        <li>
            <a href="?action=export_csv" class="text-success fw-bold" style="background-color: rgba(34, 197, 94, 0.12); border: 1px solid rgba(34, 197, 94, 0.35); margin-top: 10px;">
                <i class="fa-solid fa-file-csv"></i> Generate Backup CSV
            </a>
        </li>

        <li class="mt-auto px-3 py-2 small border-top border-secondary pt-3 d-flex align-items-center gap-2" style="color: #cbd5e1;">
            <i class="fa-solid fa-user-circle text-info fs-5"></i>
            <div style="line-height: 1.2;">
                <span class="d-block text-white fw-bold"><?php echo htmlspecialchars((string)($_SESSION['name'] ?? 'Makati User')); ?></span>
                <span style="font-size: 0.72rem; color: #94a3b8;">Makati Hub</span>
            </div>
        </li>
        <li><a href="makati_login.php?action=logout" class="text-danger"><i class="fa-solid fa-right-from-bracket"></i> Logout</a></li>
    </ul>
</div>

<div class="main-content">

    <div class="d-flex justify-content-between align-items-center mb-3 pb-2 border-bottom no-print">
        <a href="../index.php" class="btn btn-outline-secondary btn-sm">
            <i class="fa-solid fa-arrow-left me-1"></i> Back to Dashboard
        </a>

        <div class="dropdown">
            <button class="btn btn-outline-primary btn-sm position-relative" type="button" id="makatiNotifBtn" data-bs-toggle="dropdown" aria-expanded="false">
                <i class="fa-solid fa-bell me-1"></i> Notifications
                <?php if ($unseenNotifCount > 0): ?>
                    <span class="badge bg-danger ms-1"><?php echo $unseenNotifCount; ?></span>
                <?php endif; ?>
            </button>
            <ul class="dropdown-menu dropdown-menu-end shadow p-2" aria-labelledby="makatiNotifBtn" style="width:430px;max-height:500px;overflow-y:auto;">
                <li class="d-flex justify-content-between align-items-center px-2 py-1 bg-light border-bottom fw-bold small mb-2">
                    <span>Makati Notifications (<?php echo count($branchNotifications); ?>)</span>
                    <?php if ($unseenNotifCount > 0): ?>
                        <form method="POST" class="m-0">
                            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars((string)$_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8'); ?>">
                            <input type="hidden" name="action" value="mark_all_seen">
                            <button type="submit" class="btn btn-link btn-sm p-0 text-decoration-none">Mark all seen</button>
                        </form>
                    <?php endif; ?>
                </li>

                <li class="px-2 py-1 bg-warning bg-opacity-25 rounded small fw-bold mb-1">
                    <i class="fa-solid fa-industry me-1"></i> For Production Notifications (<?php echo count($productionNotifications); ?>)
                </li>
                <?php foreach ($productionNotifications as $pn): ?>
                    <?php $isSeen = !empty($pn['is_seen']) || !empty($pn['is_read']); ?>
                    <li class="px-2 py-2 mb-2 rounded border small <?php echo $isSeen ? 'notif-seen' : 'notif-unseen'; ?>">
                        <div class="d-flex justify-content-between align-items-start gap-2">
                            <div>
                                <span class="badge bg-warning text-dark">FOR PRODUCTION</span>
                                <strong class="ms-1"><?php echo htmlspecialchars((string)$pn['title']); ?></strong>
                                <div class="mt-1"><?php echo htmlspecialchars((string)$pn['message']); ?></div>
                            </div>
                            <?php if (!$isSeen): ?>
                                <form method="POST" class="m-0">
                                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars((string)$_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8'); ?>">
                                    <input type="hidden" name="action" value="mark_seen">
                                    <input type="hidden" name="notif_id" value="<?php echo (int)$pn['id']; ?>">
                                    <button type="submit" class="btn btn-sm btn-outline-primary py-0 px-2" style="font-size:0.7rem;" title="Mark as seen">Seen</button>
                                </form>
                            <?php else: ?>
                                <span class="badge bg-secondary-subtle text-secondary" style="font-size:0.7rem;">Seen</span>
                            <?php endif; ?>
                        </div>
                    </li>
                <?php endforeach; ?>

                <li class="px-2 py-1 bg-info bg-opacity-25 rounded small fw-bold mb-1 mt-2">
                    <i class="fa-solid fa-code-branch me-1"></i> Other-Branch Stock &amp; Threshold Notifications (<?php echo count($otherBranchStockNotifs); ?>)
                </li>
                <?php foreach ($otherBranchStockNotifs as $on): ?>
                    <?php $isSeen = !empty($on['is_seen']) || !empty($on['is_read']); ?>
                    <li class="px-2 py-2 mb-2 rounded border small <?php echo $isSeen ? 'notif-seen' : 'notif-unseen'; ?>">
                        <div class="d-flex justify-content-between align-items-start gap-2">
                            <div>
                                <span class="badge bg-info text-dark"><?php echo htmlspecialchars((string)$on['notif_type']); ?></span>
                                <strong class="ms-1"><?php echo htmlspecialchars((string)$on['title']); ?></strong>
                                <div class="mt-1"><?php echo htmlspecialchars((string)$on['message']); ?></div>
                            </div>
                            <?php if (!$isSeen): ?>
                                <form method="POST" class="m-0">
                                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars((string)$_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8'); ?>">
                                    <input type="hidden" name="action" value="mark_seen">
                                    <input type="hidden" name="notif_id" value="<?php echo (int)$on['id']; ?>">
                                    <button type="submit" class="btn btn-sm btn-outline-primary py-0 px-2" style="font-size:0.7rem;" title="Mark as seen">Seen</button>
                                </form>
                            <?php else: ?>
                                <span class="badge bg-secondary-subtle text-secondary" style="font-size:0.7rem;">Seen</span>
                            <?php endif; ?>
                        </div>
                    </li>
                <?php endforeach; ?>
            </ul>
        </div>
    </div>

    <?php if (!empty($_SESSION['last_manual_request_msg'])): ?>
        <div class="alert alert-info alert-dismissible fade show py-2 px-3 small mb-3 no-print">
            <?php echo htmlspecialchars((string)$_SESSION['last_manual_request_msg']); unset($_SESSION['last_manual_request_msg']); ?>
            <button type="button" class="btn-close btn-close-sm" data-bs-dismiss="alert"></button>
        </div>
    <?php endif; ?>

    <?php if (!empty($flashWarnings)): ?>
        <div class="alert alert-warning border-warning shadow-sm mb-3 no-print">
            <div class="fw-bold mb-1"><i class="fa-solid fa-triangle-exclamation text-warning me-1"></i> Insufficient Local Inventory — Routing Notice</div>
            <ul class="mb-0 small">
                <?php foreach ($flashWarnings as $fw): ?>
                    <li><?php echo htmlspecialchars($fw); ?></li>
                <?php endforeach; ?>
            </ul>
        </div>
    <?php endif; ?>

    <?php if ($msg === 'success_request'): ?>
        <div class="alert alert-success alert-dismissible fade show py-2 px-3 small mb-3 no-print">Request successfully logged, inventory updated, and routed!<button type="button" class="btn-close btn-close-sm" data-bs-dismiss="alert"></button></div>
    <?php elseif ($msg === 'production_ready'): ?>
        <div class="alert alert-success alert-dismissible fade show py-2 px-3 small mb-3 no-print">Production item tagged as <strong>Done &amp; Ready for Delivery</strong>!<button type="button" class="btn-close btn-close-sm" data-bs-dismiss="alert"></button></div>
    <?php elseif ($msg === 'stock_updated'): ?>
        <div class="alert alert-success alert-dismissible fade show py-2 px-3 small mb-3 no-print">Inventory stock updated!<button type="button" class="btn-close btn-close-sm" data-bs-dismiss="alert"></button></div>
    <?php elseif ($msg === 'error_request'): ?>
        <div class="alert alert-danger alert-dismissible fade show py-2 px-3 small mb-3 no-print">
            <strong>Request Error:</strong> <?php echo htmlspecialchars((string)($_SESSION['last_request_error'] ?? 'Could not submit request.')); ?>
            <?php unset($_SESSION['last_request_error']); ?>
            <button type="button" class="btn-close btn-close-sm" data-bs-dismiss="alert"></button>
        </div>
    <?php elseif ($msg === 'error_locked_to_branch'): ?>
        <div class="alert alert-danger alert-dismissible fade show py-2 px-3 small mb-3 no-print">This request is already accepted and locked to a branch. Only an Admin can change it.<button type="button" class="btn-close btn-close-sm" data-bs-dismiss="alert"></button></div>
    <?php elseif ($msg === 'request_unlocked'): ?>
        <div class="alert alert-success alert-dismissible fade show py-2 px-3 small mb-3 no-print">Admin unlocked and updated the branch assignment.<button type="button" class="btn-close btn-close-sm" data-bs-dismiss="alert"></button></div>
    <?php elseif ($msg === 'company_added'): ?>
        <div class="alert alert-success alert-dismissible fade show py-2 px-3 small mb-3 no-print">Company / Customer added successfully!<button type="button" class="btn-close btn-close-sm" data-bs-dismiss="alert"></button></div>
    <?php elseif ($msg === 'company_exists'): ?>
        <div class="alert alert-warning alert-dismissible fade show py-2 px-3 small mb-3 no-print">That Company / Customer already exists.<button type="button" class="btn-close btn-close-sm" data-bs-dismiss="alert"></button></div>
    <?php elseif ($msg === 'item_added'): ?>
        <div class="alert alert-success alert-dismissible fade show py-2 px-3 small mb-3 no-print">Inventory item added to Makati branch!<button type="button" class="btn-close btn-close-sm" data-bs-dismiss="alert"></button></div>
    <?php elseif ($msg === 'import_success'): ?>
        <div class="alert alert-success alert-dismissible fade show py-2 px-3 small mb-3 no-print"><strong>Import Complete:</strong> <?php echo htmlspecialchars((string)($_SESSION['import_summary'] ?? 'Records imported.')); ?><button type="button" class="btn-close btn-close-sm" data-bs-dismiss="alert"></button></div>
    <?php elseif ($msg === 'shipping_accepted'): ?>
        <div class="alert alert-success alert-dismissible fade show py-2 px-3 small mb-3 no-print">Shipment successfully received and stored with Manifesting Code!<button type="button" class="btn-close btn-close-sm" data-bs-dismiss="alert"></button></div>
    <?php elseif ($msg === 'request_approved'): ?>
        <div class="alert alert-success alert-dismissible fade show py-2 px-3 small mb-3 no-print">Request accepted and locked to branch.<button type="button" class="btn-close btn-close-sm" data-bs-dismiss="alert"></button></div>
    <?php elseif ($msg === 'request_rejected'): ?>
        <div class="alert alert-warning alert-dismissible fade show py-2 px-3 small mb-3 no-print">Request rejected with recorded reason.<button type="button" class="btn-close btn-close-sm" data-bs-dismiss="alert"></button></div>
    <?php elseif ($msg !== ''): ?>
        <div class="alert alert-warning alert-dismissible fade show py-2 px-3 small mb-3 no-print">Notice: <?php echo htmlspecialchars($msg); ?><button type="button" class="btn-close btn-close-sm" data-bs-dismiss="alert"></button></div>
    <?php endif; ?>

    <?php if ($tab === 'create'): ?>
        <h2 class="fw-bold"><i class="fa-solid fa-cart-plus text-primary"></i> Create Consolidated Request</h2>
        <div class="card p-4">
            <form method="POST" id="requestForm" onsubmit="return validateForm(event)">
                <input type="hidden" name="action" value="submit_bulk_request">
                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars((string)$_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8'); ?>">

                <div class="row g-3 mb-3">
                    <div class="col-md-6">
                        <label class="form-label">Company Master File <span class="text-danger">*</span></label>
                        <select name="company_id" id="company_select" class="form-select" required>
                            <option value="" disabled selected>-- Select Existing Company --</option>
                            <?php foreach ($companies_list as $comp): ?>
                                <option value="<?php echo (int)$comp['id']; ?>"><?php echo htmlspecialchars((string)$comp['company_name']); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label">Or Enter New Company Name</label>
                        <input type="text" name="new_company" id="new_company_input" class="form-control" placeholder="e.g., Triplex Corp">
                    </div>
                </div>

                <div class="row g-3 mb-3">
                    <div class="col-md-6">
                        <label class="form-label">Priority Level <span class="text-danger">*</span></label>
                        <select name="priority" id="priority_select" class="form-select" required>
                            <option value="Willing to Wait">Willing to Wait</option>
                            <option value="2-3 Days">2-3 Days</option>
                            <option value="Rush">Rush</option>
                        </select>
                    </div>
                    <div class="col-md-6">
                        <div class="d-flex justify-content-between align-items-center mb-1">
                            <label class="form-label mb-0">Target Date <span class="text-danger">*</span></label>
                            <div class="form-check form-switch m-0">
                                <input class="form-check-input" type="checkbox" id="auto_date_toggle" checked style="cursor:pointer;">
                                <label class="form-check-label text-muted" for="auto_date_toggle" style="font-size:0.8rem;">Auto-calculate</label>
                            </div>
                        </div>
                        <input type="date" name="target_date" id="target_date_input" class="form-control" required>
                    </div>
                </div>

                <hr class="text-muted my-3">

                <div class="d-flex justify-content-between align-items-center mb-2">
                    <label class="form-label mb-0 fw-semibold">Items to Request (Makati Inventory)</label>
                    <div class="dropdown">
                        <input type="hidden" name="global_marking" id="global_marking_input" value="" required>
                        <button class="btn btn-sm btn-outline-primary dropdown-toggle fw-semibold" type="button" id="markingDropdownBtn" data-bs-toggle="dropdown" aria-expanded="false">
                            <i class="fa-solid fa-tags"></i> <span id="selectedMarkingLabel">Select Batch Marking *</span>
                        </button>
                        <ul class="dropdown-menu dropdown-menu-end shadow-sm">
                            <li><h6 class="dropdown-header">Choose Request Marking:</h6></li>
                            <?php foreach ($markings_list as $mk): ?>
                                <li><a class="dropdown-item marking-option" href="#" data-value="<?php echo htmlspecialchars((string)$mk['name']); ?>"><i class="fa-solid fa-tag text-muted me-2"></i> <?php echo htmlspecialchars((string)$mk['name']); ?></a></li>
                            <?php endforeach; ?>
                        </ul>
                    </div>
                </div>

                <div id="markingErrorMsg" class="text-danger small mb-2 fw-semibold" style="display:none;">
                    <i class="fa-solid fa-triangle-exclamation"></i> Please select a Batch Marking before submitting.
                </div>

                <div id="request-items-container" class="p-3 bg-light border rounded-3 mb-3">
                    <div class="card p-3 bg-white border mb-3 item-row shadow-sm">
                        <div class="row g-3 align-items-center">
                            <div class="col-md-2">
                                <label class="text-muted" style="font-size:0.75rem;">Item Type <span class="text-danger">*</span></label>
                                <select name="request_types[]" class="form-select req-type-select" required>
                                    <option value="STANDARD">Standard Item</option>
                                    <option value="SPECIAL">Special Cut / Roll</option>
                                </select>
                            </div>
                            <div class="col-md-4 standard-fields">
                                <label class="text-muted" style="font-size:0.75rem;">Item Name <span class="text-danger">*</span></label>
                                <select name="item_ids[]" class="form-select" required>
                                    <option value="" disabled selected>-- Select Makati Item --</option>
                                    <?php foreach ($items as $i): ?>
                                        <option value="<?php echo (int)$i['id']; ?>"><?php echo htmlspecialchars((string)$i['item_name'] . ' (Qty: ' . (int)$i['quantity'] . ')'); ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="col-md-4 special-fields" style="display:none;">
                                <label class="text-muted" style="font-size:0.75rem;">Cut / Roll Details <span class="text-danger">*</span></label>
                                <div class="input-group">
                                    <input type="text" name="paper_names[]" class="form-control" placeholder="Material">
                                    <input type="number" step="0.01" min="0.01" name="widths[]" class="form-control text-center px-1" placeholder="W" style="max-width: 60px;">
                                    <input type="number" step="0.01" min="0.01" name="heights[]" class="form-control text-center px-1" placeholder="H" style="max-width: 60px;">
                                    <select name="units[]" class="form-select px-1" style="max-width: 75px;">
                                        <option value="Inches">in</option>
                                        <option value="CM">cm</option>
                                        <option value="MM">mm</option>
                                        <option value="Rolls">Rolls</option>
                                        <option value="Meters">m</option>
                                        <option value="Feet">ft</option>
                                        <option value="GSM">GSM</option>
                                    </select>
                                </div>
                                <input type="hidden" name="cut_sizes[]" value="">
                            </div>
                            <div class="col-md-4">
                                <label class="text-muted" style="font-size:0.75rem;">c/o Account (Automatic)</label>
                                <input type="text" name="care_ofs_text[]" class="form-control" value="<?php echo htmlspecialchars((string)($_SESSION['name'] ?? 'Makati User')); ?>" readonly style="background-color: #f8fafc; font-weight: 600; color: #0369a1;">
                            </div>
                            <div class="col-md-1">
                                <label class="text-muted" style="font-size:0.75rem;">Qty <span class="text-danger">*</span></label>
                                <input type="number" name="quantities[]" class="form-control text-center px-1" min="1" value="1" required>
                            </div>
                            <div class="col-md-1 text-end pt-4">
                                <button type="button" class="btn btn-outline-danger remove-row w-100" disabled><i class="fa-solid fa-trash"></i></button>
                            </div>
                        </div>
                    </div>
                </div>

                <button type="button" id="add-item-btn" class="btn btn-outline-secondary mb-3"><i class="fa-solid fa-plus"></i> Add Another Item</button>
                <div><button type="submit" class="btn btn-primary fw-semibold px-4 py-2">Submit Request Batch</button></div>
            </form>
        </div>

    <?php elseif ($tab === 'production'): ?>
        <h2 class="fw-bold"><i class="fa-solid fa-industry text-primary"></i> For Production (Bookpaper &amp; Carbonless — Bicutan)</h2>
        <div class="card p-4">
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0">
                    <thead><tr><th>Prod ID</th><th>Batch Ref</th><th>Requesting Branch</th><th>Item</th><th>Qty For Production</th><th>Status</th><th>Action</th></tr></thead>
                    <tbody>
                        <?php if (empty($production_data)): ?>
                            <tr><td colspan="7" class="text-center text-muted py-4">No Bookpaper or Carbonless shortfall items currently For Production.</td></tr>
                        <?php else: ?>
                            <?php foreach ($production_data as $pd): ?>
                                <?php $isReady = (($pd['production_status'] ?? '') === 'Ready for Delivery') || (($pd['status'] ?? '') === 'Ready for Delivery'); ?>
                                <tr>
                                    <td><code>#PRD-<?php echo (int)$pd['id']; ?></code></td>
                                    <td><span class="bic-badge"><?php echo htmlspecialchars((string)($pd['batch_reference'] ?? 'N/A')); ?></span></td>
                                    <td><strong><?php echo htmlspecialchars((string)($pd['source_branch_name'] ?? 'Makati')); ?></strong></td>
                                    <td><strong><?php echo htmlspecialchars((string)$pd['item_name']); ?></strong></td>
                                    <td><strong><?php echo number_format((float)($pd['quantity'] ?? 0)); ?></strong></td>
                                    <td>
                                        <?php if ($isReady): ?>
                                            <span class="badge bg-success"><i class="fa-solid fa-check me-1"></i> Done — Ready for Delivery</span>
                                        <?php else: ?>
                                            <span class="badge bg-warning text-dark">For Production (Bicutan)</span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <?php if (!$isReady): ?>
                                            <form method="POST" class="m-0">
                                                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars((string)$_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8'); ?>">
                                                <input type="hidden" name="action" value="mark_ready_for_delivery">
                                                <input type="hidden" name="prod_req_id" value="<?php echo (int)$pd['id']; ?>">
                                                <button type="submit" class="btn btn-sm btn-success fw-semibold">
                                                    <i class="fa-solid fa-check-circle me-1"></i> Done — Ready for Delivery
                                                </button>
                                            </form>
                                        <?php else: ?>
                                            <span class="badge-success-soft">Ready for Delivery</span>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>

    <?php elseif ($tab === 'queues'): ?>
        <h2 class="fw-bold"><i class="fa-solid fa-hourglass-half text-primary"></i> Pending &amp; Locked Queues</h2>
        <div class="card p-4">
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0">
                    <thead><tr><th>Req ID</th><th>Type</th><th>Company / Source</th><th>Requested Item &amp; Details</th><th>Marking</th><th>c/o Person</th><th>Qty</th><th>Branch Lock</th><th>Actions</th></tr></thead>
                    <tbody>
                        <?php if (empty($queues_data)): ?>
                            <tr><td colspan="9" class="text-center text-muted py-4">No pending requests in the queue.</td></tr>
                        <?php else: ?>
                            <?php foreach ($queues_data as $q): ?>
                                <?php
                                $isLocked = !empty($q['is_locked']);
                                $accBranch = (string)($q['accepted_by_branch_name'] ?? '');
                                $accBid = (int)($q['accepted_by_branch_id'] ?? 0);
                                $canActHere = $canAcceptStock && (!$isLocked || $accBid === (int)$makatiBranchId || $isAdminUser);
                                ?>
                                <tr>
                                    <td><code>#<?php echo (int)$q['id']; ?></code></td>
                                    <td>
                                        <?php if (in_array((string)($q['request_type'] ?? ''), ['AUTO_TRANSFER', 'MANUAL_TRANSFER'], true)): ?>
                                            <span class="badge bg-warning text-dark"><?php echo htmlspecialchars((string)$q['request_type']); ?></span>
                                        <?php elseif (($q['request_type'] ?? '') === 'SPECIAL'): ?>
                                            <span class="badge-special">SPECIAL</span>
                                        <?php else: ?>
                                            <span class="badge bg-secondary">Standard</span>
                                        <?php endif; ?>
                                    </td>
                                    <td><strong><?php echo htmlspecialchars((string)($q['source_branch_name'] ?: ($q['company_name'] ?? 'N/A'))); ?></strong></td>
                                    <td>
                                        <strong><?php echo htmlspecialchars((string)$q['item_name']); ?></strong>
                                        <?php if (($q['request_type'] ?? '') === 'SPECIAL'): ?>
                                            <br><small class="text-muted"><?php echo htmlspecialchars((string)($q['width'] ?? '')) . 'x' . htmlspecialchars((string)($q['height'] ?? '')) . ' ' . htmlspecialchars((string)($q['unit'] ?? '')); ?></small>
                                        <?php else: ?>
                                            <br><small class="text-muted"><code><?php echo htmlspecialchars((string)$q['sku']); ?></code></small>
                                        <?php endif; ?>
                                    </td>
                                    <td><?php echo !empty($q['marking']) ? "<span class='badge-mark'>" . htmlspecialchars((string)$q['marking']) . '</span>' : '-'; ?></td>
                                    <td><?php echo !empty($q['care_of']) ? "<span class='badge-co'>c/o " . htmlspecialchars((string)$q['care_of']) . '</span>' : '-'; ?></td>
                                    <td><strong><?php echo number_format((float)($q['quantity'] ?? 0)); ?></strong></td>
                                    <td>
                                        <?php if ($isLocked && $accBranch !== ''): ?>
                                            <span class="badge bg-success"><i class="fa-solid fa-lock me-1"></i> Accepted by <?php echo htmlspecialchars($accBranch); ?></span>
                                        <?php else: ?>
                                            <span class="badge bg-secondary">Open</span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <?php if ($canActHere && (string)$q['status'] === 'Pending'): ?>
                                            <form method="POST" class="d-inline">
                                                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars((string)$_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8'); ?>">
                                                <input type="hidden" name="action" value="approve_request">
                                                <input type="hidden" name="req_id" value="<?php echo (int)$q['id']; ?>">
                                                <button type="submit" class="btn btn-sm btn-success">Accept &amp; Lock</button>
                                            </form>
                                            <form method="POST" class="d-inline-flex gap-1 align-items-center">
                                                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars((string)$_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8'); ?>">
                                                <input type="hidden" name="action" value="reject_request">
                                                <input type="hidden" name="req_id" value="<?php echo (int)$q['id']; ?>">
                                                <input type="text" name="rejection_reason" class="form-control form-control-sm" placeholder="Reason..." required style="width:120px;">
                                                <button type="submit" class="btn btn-sm btn-danger">Reject</button>
                                            </form>
                                        <?php elseif ($isAdminUser): ?>
                                            <form method="POST" class="d-inline-flex gap-1 align-items-center">
                                                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars((string)$_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8'); ?>">
                                                <input type="hidden" name="action" value="admin_unlock_request">
                                                <input type="hidden" name="req_id" value="<?php echo (int)$q['id']; ?>">
                                                <select name="override_branch_id" class="form-select form-select-sm" style="width:125px;">
                                                    <?php foreach ($allBranchesList as $ab): ?>
                                                        <option value="<?php echo (int)$ab['id']; ?>"><?php echo htmlspecialchars((string)$ab['name']); ?></option>
                                                    <?php endforeach; ?>
                                                </select>
                                                <button type="submit" class="btn btn-sm btn-warning text-dark">Admin Override</button>
                                            </form>
                                        <?php else: ?>
                                            <span class="badge-warning-soft"><?php echo $isLocked ? 'Locked to Branch' : 'Pending (Ops/Log/Admin)'; ?></span>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>

    <?php elseif ($tab === 'inventory'): ?>
        <div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
            <div>
                <h2 class="fw-bold mb-0"><i class="fa-solid fa-warehouse text-primary"></i> Makati Branch Inventory</h2>
                <small class="text-muted">
                    <?php if ($canSeeAllBranches): ?>
                        Showing cross-branch inventory (Bicutan / Admin privilege).
                    <?php else: ?>
                        Restricted view: Makati branch sees only Makati inventory.
                    <?php endif; ?>
                </small>
            </div>
            <div class="d-flex gap-2">
                <button type="button" class="btn btn-primary btn-sm" data-bs-toggle="modal" data-bs-target="#addSingleItemModal">
                    <i class="fa-solid fa-plus"></i> Single Add Item
                </button>
                <button type="button" class="btn btn-success btn-sm" data-bs-toggle="modal" data-bs-target="#importItemsModal">
                    <i class="fa-solid fa-file-excel"></i> Import Items Excel
                </button>
            </div>
        </div>

        <div class="card p-3 mb-3">
            <form method="GET" class="row g-2 align-items-center">
                <input type="hidden" name="tab" value="inventory">
                <div class="col-md-<?php echo $canSeeAllBranches ? '7' : '10'; ?>">
                    <input type="text" name="q" class="form-control" placeholder="Search item description, SKU, or InventoryItemID..." value="<?php echo htmlspecialchars($search_query); ?>">
                </div>
                <?php if ($canSeeAllBranches): ?>
                    <div class="col-md-3">
                        <select name="filter_branch" class="form-select">
                            <option value="">All Branches</option>
                            <?php foreach ($pdo->query('SELECT id, name FROM dbo.branches ORDER BY name')->fetchAll() as $br): ?>
                                <option value="<?php echo (int)$br['id']; ?>" <?php echo ((string)($_GET['filter_branch'] ?? '') === (string)$br['id']) ? 'selected' : ''; ?>>
                                    <?php echo htmlspecialchars((string)$br['name']); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                <?php endif; ?>
                <div class="col-md-2 d-grid"><button type="submit" class="btn btn-primary">Search</button></div>
            </form>
        </div>

        <div class="card p-4">
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0">
                    <thead>
                        <tr>
                            <th>Item ID</th>
                            <th>SKU</th>
                            <th>Inventory Item Description</th>
                            <th>Branch</th>
                            <th class="text-center">On-Hand Qty</th>
                            <th class="text-center">Threshold</th>
                            <th>Adjust Stock</th>
                            <th>Request From Other Branches</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($branch_inventory)): ?>
                            <tr><td colspan="8" class="text-center text-muted py-4">No inventory items found for Makati branch. Use Single Add or Import Excel above.</td></tr>
                        <?php else: ?>
                            <?php foreach ($branch_inventory as $inv): ?>
                                <?php
                                $qtyVal  = (int)($inv['quantity'] ?? 0);
                                $thresh  = (int)($inv['safety_stock'] ?? 15);
                                $isBelow = $qtyVal < $thresh;
                                $isProdItem = function_exists('getItemReplenishmentPolicy') && (getItemReplenishmentPolicy((string)$inv['item_name']) === 'bicutan_production');
                                ?>
                                <tr>
                                    <td><code><?php echo htmlspecialchars((string)($inv['external_item_id'] ?? $inv['id'])); ?></code></td>
                                    <td><span class="bic-badge"><?php echo htmlspecialchars((string)($inv['sku'] ?? 'N/A')); ?></span></td>
                                    <td>
                                        <strong><?php echo htmlspecialchars((string)$inv['item_name']); ?></strong>
                                        <?php if ($isBelow): ?><span class="badge bg-danger ms-1">Low Stock</span><?php endif; ?>
                                    </td>
                                    <td><span class="badge bg-light text-dark border"><?php echo htmlspecialchars((string)($inv['branch_name'] ?? 'Makati')); ?></span></td>
                                    <td class="text-center"><strong class="<?php echo $isBelow ? 'text-danger' : ''; ?>"><?php echo number_format($qtyVal); ?></strong></td>
                                    <td class="text-center"><?php echo number_format($thresh); ?></td>
                                    <td>
                                        <form method="POST" class="d-inline-flex gap-1">
                                            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars((string)$_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8'); ?>">
                                            <input type="hidden" name="action" value="adjust_item_qty">
                                            <input type="hidden" name="item_id" value="<?php echo (int)$inv['id']; ?>">
                                            <input type="number" name="quantity" class="form-control form-control-sm" style="width:85px;" min="0" value="<?php echo $qtyVal; ?>">
                                            <button type="submit" class="btn btn-sm btn-outline-primary">Save</button>
                                        </form>
                                    </td>
                                    <td>
                                        <?php if ($isBelow && !$isProdItem): ?>
                                            <form method="POST" class="d-inline-flex gap-1 align-items-center">
                                                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars((string)$_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8'); ?>">
                                                <input type="hidden" name="action" value="manual_request_other_branches">
                                                <input type="hidden" name="item_id" value="<?php echo (int)$inv['id']; ?>">
                                                <input type="number" name="request_qty" class="form-control form-control-sm" style="width:70px;" min="1" value="<?php echo max(1, $thresh - $qtyVal); ?>">
                                                <button type="submit" class="btn btn-sm btn-outline-info">Request Stock</button>
                                            </form>
                                        <?php elseif ($isProdItem): ?>
                                            <span class="badge bg-warning text-dark">Bicutan Production</span>
                                        <?php else: ?>
                                            <span class="text-muted small">-</span>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
            <?php if ($total_inventory_pages > 1): ?>
                <nav class="mt-3"><ul class="pagination pagination-sm justify-content-center mb-0">
                    <?php
                    $startPage = max(1, $page_inventory - 4);
                    $endPage   = min($total_inventory_pages, $page_inventory + 4);
                    for ($i = $startPage; $i <= $endPage; $i++): ?>
                        <li class="page-item <?php echo ($page_inventory === $i) ? 'active' : ''; ?>">
                            <a class="page-link" href="?tab=inventory&q=<?php echo urlencode($search_query); ?>&p_inv=<?php echo $i; ?>"><?php echo $i; ?></a>
                        </li>
                    <?php endfor; ?>
                </ul></nav>
            <?php endif; ?>
        </div>

        <div class="modal fade" id="addSingleItemModal" tabindex="-1" aria-hidden="true">
            <div class="modal-dialog modal-dialog-centered">
                <div class="modal-content">
                    <form method="POST">
                        <input type="hidden" name="catalog_action" value="add_single_item">
                        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars((string)$_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8'); ?>">
                        <div class="modal-header">
                            <h5 class="modal-title fw-bold"><i class="fa-solid fa-box text-primary"></i> Single Add Inventory Item (Makati)</h5>
                            <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                        </div>
                        <div class="modal-body">
                            <div class="mb-3">
                                <label class="form-label">Inventory Item Description <span class="text-danger">*</span></label>
                                <input type="text" name="item_description" class="form-control" placeholder="e.g., COPYPAPER CACTUS 8-1/2 X 11, 70 GSM RM" required>
                            </div>
                            <div class="row g-2 mb-3">
                                <div class="col-md-6">
                                    <label class="form-label">Legacy InventoryItemID (Optional)</label>
                                    <input type="number" name="external_item_id" class="form-control" placeholder="e.g., 24413">
                                </div>
                                <div class="col-md-6">
                                    <label class="form-label">Category ID</label>
                                    <input type="number" name="category_id" class="form-control" value="2">
                                </div>
                            </div>
                            <div class="row g-2">
                                <div class="col-md-6">
                                    <label class="form-label">SKU (Auto-generated if blank)</label>
                                    <input type="text" name="sku" class="form-control" placeholder="e.g., MAK-24413">
                                </div>
                                <div class="col-md-6">
                                    <label class="form-label">Initial Stock Qty</label>
                                    <input type="number" name="quantity" class="form-control" min="0" value="0">
                                </div>
                            </div>
                        </div>
                        <div class="modal-footer">
                            <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                            <button type="submit" class="btn btn-primary">Save Item</button>
                        </div>
                    </form>
                </div>
            </div>
        </div>

        <div class="modal fade" id="importItemsModal" tabindex="-1" aria-hidden="true">
            <div class="modal-dialog modal-dialog-centered">
                <div class="modal-content">
                    <form method="POST" enctype="multipart/form-data">
                        <input type="hidden" name="catalog_action" value="import_items_excel">
                        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars((string)$_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8'); ?>">
                        <div class="modal-header">
                            <h5 class="modal-title fw-bold"><i class="fa-solid fa-file-excel text-success"></i> Import Inventory Items Excel</h5>
                            <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                        </div>
                        <div class="modal-body">
                            <p class="small text-muted mb-2">
                                Matches <code>tblInventoryItem.xls</code> format with columns:<br>
                                <strong>InventoryItemID</strong>, <strong>InventoryItemDescription</strong>, <strong>InventoryCategoryID</strong>
                            </p>
                            <div class="mb-3">
                                <label class="form-label">Select Excel / CSV File <span class="text-danger">*</span></label>
                                <input type="file" name="item_excel" class="form-control" accept=".xls,.xlsx,.csv" required>
                            </div>
                            <div class="mb-2">
                                <label class="form-label">Default Starting Quantity per Imported Item</label>
                                <input type="number" name="default_import_qty" class="form-control" min="0" value="0">
                            </div>
                        </div>
                        <div class="modal-footer">
                            <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                            <button type="submit" class="btn btn-success">Import Items</button>
                        </div>
                    </form>
                </div>
            </div>
        </div>

    <?php elseif ($tab === 'companies'): ?>
        <div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
            <div>
                <h2 class="fw-bold mb-0"><i class="fa-solid fa-building text-primary"></i> Companies &amp; Customers Master File</h2>
                <small class="text-muted">Total records: <strong><?php echo number_format($total_companies); ?></strong></small>
            </div>
            <div class="d-flex gap-2">
                <button type="button" class="btn btn-primary btn-sm" data-bs-toggle="modal" data-bs-target="#addSingleCompanyModal">
                    <i class="fa-solid fa-plus"></i> Single Add Company
                </button>
                <button type="button" class="btn btn-success btn-sm" data-bs-toggle="modal" data-bs-target="#importCompanyModal">
                    <i class="fa-solid fa-file-excel"></i> Import Customer Excel
                </button>
            </div>
        </div>

        <div class="card p-3 mb-3">
            <form method="GET" class="row g-2 align-items-center">
                <input type="hidden" name="tab" value="companies">
                <div class="col-md-10">
                    <input type="text" name="c_search" class="form-control" placeholder="Search company/customer name or CustomerID..." value="<?php echo htmlspecialchars($compSearch); ?>">
                </div>
                <div class="col-md-2 d-grid"><button type="submit" class="btn btn-primary">Search</button></div>
            </form>
        </div>

        <div class="card p-4">
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0">
                    <thead>
                        <tr>
                            <th>CustomerID</th>
                            <th>Company / Customer Name</th>
                            <th>Added Branch</th>
                            <th>Added By</th>
                            <th>Date Added</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($paged_companies)): ?>
                            <tr><td colspan="5" class="text-center text-muted py-4">No companies/customers yet. Use Single Add or Import Customer Excel.</td></tr>
                        <?php else: ?>
                            <?php foreach ($paged_companies as $c): ?>
                                <tr>
                                    <td><code><?php echo htmlspecialchars((string)($c['external_customer_id'] ?? $c['id'])); ?></code></td>
                                    <td><strong><?php echo htmlspecialchars((string)$c['company_name']); ?></strong></td>
                                    <td><span class="badge bg-light text-dark border"><?php echo htmlspecialchars((string)($c['branch_name'] ?? 'Makati')); ?></span></td>
                                    <td><?php echo htmlspecialchars((string)($c['created_by'] ?? 'System')); ?></td>
                                    <td><small class="text-muted"><?php echo !empty($c['created_at']) ? date('M d, Y', strtotime((string)$c['created_at'])) : 'N/A'; ?></small></td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
            <?php if ($total_comp_pages > 1): ?>
                <nav class="mt-3"><ul class="pagination pagination-sm justify-content-center mb-0">
                    <?php
                    $cStart = max(1, $compPage - 4);
                    $cEnd   = min($total_comp_pages, $compPage + 4);
                    for ($i = $cStart; $i <= $cEnd; $i++): ?>
                        <li class="page-item <?php echo ($compPage === $i) ? 'active' : ''; ?>">
                            <a class="page-link" href="?tab=companies&c_search=<?php echo urlencode($compSearch); ?>&p_comp=<?php echo $i; ?>"><?php echo $i; ?></a>
                        </li>
                    <?php endfor; ?>
                </ul></nav>
            <?php endif; ?>
        </div>

        <div class="modal fade" id="addSingleCompanyModal" tabindex="-1" aria-hidden="true">
            <div class="modal-dialog modal-dialog-centered">
                <div class="modal-content">
                    <form method="POST">
                        <input type="hidden" name="catalog_action" value="add_single_company">
                        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars((string)$_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8'); ?>">
                        <div class="modal-header">
                            <h5 class="modal-title fw-bold"><i class="fa-solid fa-building text-primary"></i> Single Add Company / Customer</h5>
                            <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                        </div>
                        <div class="modal-body">
                            <div class="mb-3">
                                <label class="form-label">Customer / Company Name <span class="text-danger">*</span></label>
                                <input type="text" name="company_name" class="form-control" placeholder="e.g., OOCL PHILIPPINES INC." required>
                            </div>
                            <div class="mb-2">
                                <label class="form-label">Legacy CustomerID (Optional)</label>
                                <input type="number" name="external_customer_id" class="form-control" placeholder="e.g., 8317">
                            </div>
                        </div>
                        <div class="modal-footer">
                            <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                            <button type="submit" class="btn btn-primary">Save Company</button>
                        </div>
                    </form>
                </div>
            </div>
        </div>

        <div class="modal fade" id="importCompanyModal" tabindex="-1" aria-hidden="true">
            <div class="modal-dialog modal-dialog-centered">
                <div class="modal-content">
                    <form method="POST" enctype="multipart/form-data">
                        <input type="hidden" name="catalog_action" value="import_companies_excel">
                        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars((string)$_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8'); ?>">
                        <div class="modal-header">
                            <h5 class="modal-title fw-bold"><i class="fa-solid fa-file-excel text-success"></i> Import Customer Excel</h5>
                            <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                        </div>
                        <div class="modal-body">
                            <p class="small text-muted mb-2">
                                Matches <code>tblCustomer.xls</code> format with columns:<br>
                                <strong>CustomerID</strong>, <strong>CustomerName</strong>
                            </p>
                            <div class="mb-2">
                                <label class="form-label">Select Excel / CSV File <span class="text-danger">*</span></label>
                                <input type="file" name="customer_excel" class="form-control" accept=".xls,.xlsx,.csv" required>
                            </div>
                        </div>
                        <div class="modal-footer">
                            <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                            <button type="submit" class="btn btn-success">Import Customers</button>
                        </div>
                    </form>
                </div>
            </div>
        </div>

    <?php elseif ($tab === 'tracking'): ?>
        <?php
        $incoming_items = $pdo->query(
            "SELECT r.*, c.company_name, COALESCE(i.item_name, r.paper_item_name, 'Special Cut') AS item_name
             FROM dbo.stock_requests r
             LEFT JOIN dbo.companies c ON r.company_id = c.id
             LEFT JOIN dbo.items i ON r.item_id = i.id
             WHERE r.status IN ('Approved', 'Shipped', 'Shipping Already Accepted', 'Ready for Delivery')
               AND (r.receiving_status IS NULL OR r.receiving_status != 'Manifested')
             ORDER BY CASE r.priority WHEN 'Rush' THEN 1 WHEN '2-3 Days' THEN 2 WHEN 'Willing to Wait' THEN 3 ELSE 4 END ASC, r.updated_at DESC"
        )->fetchAll();

        $manifested_items = $pdo->query(
            "SELECT r.*, c.company_name, COALESCE(i.item_name, r.paper_item_name, 'Special Cut') AS item_name
             FROM dbo.stock_requests r
             LEFT JOIN dbo.companies c ON r.company_id = c.id
             LEFT JOIN dbo.items i ON r.item_id = i.id
             WHERE r.receiving_status = 'Manifested' OR r.status = 'Completed'
             ORDER BY r.received_at DESC, r.updated_at DESC"
        )->fetchAll();
        ?>

        <h2 class="fw-bold"><i class="fa-solid fa-truck-fast text-primary"></i> Tracking &amp; Receiving Interface</h2>

        <div class="row g-4">
            <div class="col-xl-6">
                <div class="card p-4 h-100 shadow-sm">
                    <div class="d-flex justify-content-between align-items-center mb-3 pb-2 border-bottom">
                        <h5 class="fw-bold text-primary mb-0"><i class="fa-solid fa-box-arrow-down"></i> Incoming / For Receiving</h5>
                        <span class="badge bg-primary bg-opacity-10 text-primary border border-primary px-2 py-1"><?php echo count($incoming_items); ?> Items</span>
                    </div>
                    <div class="table-responsive">
                        <table class="table table-hover align-middle mb-0">
                            <thead><tr><th>Tracking ID</th><th>Company</th><th>Item &amp; Marking</th><th class="text-center">Qty</th><th>Status</th><th class="text-end">Action</th></tr></thead>
                            <tbody>
                                <?php if (empty($incoming_items)): ?>
                                    <tr><td colspan="6" class="text-center text-muted py-4">No incoming shipments waiting.</td></tr>
                                <?php else: ?>
                                    <?php foreach ($incoming_items as $inc): ?>
                                        <tr>
                                            <td><code>#TRK-<?php echo (int)$inc['id']; ?></code></td>
                                            <td><strong><?php echo htmlspecialchars((string)($inc['company_name'] ?? 'N/A')); ?></strong></td>
                                            <td>
                                                <div class="fw-semibold text-dark"><?php echo htmlspecialchars((string)$inc['item_name']); ?></div>
                                                <?php if (!empty($inc['marking'])): ?><span class="badge-mark"><?php echo htmlspecialchars((string)$inc['marking']); ?></span><?php endif; ?>
                                                <?php if (($inc['priority'] ?? '') === 'Rush'): ?><span class="badge-rush">Rush</span><?php endif; ?>
                                            </td>
                                            <td class="text-center"><strong><?php echo number_format((float)($inc['quantity'] ?? 0)); ?></strong></td>
                                            <td><span class="badge-success-soft"><?php echo htmlspecialchars((string)($inc['status'] ?? '')); ?></span></td>
                                            <td class="text-end">
                                                <button type="button" class="btn btn-sm btn-success py-1 px-3 fw-semibold" onclick="openReceiveModal(<?php echo (int)$inc['id']; ?>)">Receive</button>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>

            <div class="col-xl-6">
                <div class="card p-4 h-100 shadow-sm">
                    <div class="d-flex justify-content-between align-items-center mb-3 pb-2 border-bottom">
                        <h5 class="fw-bold text-success mb-0"><i class="fa-solid fa-clipboard-check"></i> Completed</h5>
                        <span class="badge bg-success bg-opacity-10 text-success border border-success px-2 py-1"><?php echo count($manifested_items); ?> Done</span>
                    </div>
                    <div class="table-responsive">
                        <table class="table table-hover align-middle mb-0">
                            <thead><tr><th>Manifest ID</th><th>Item Name</th><th>Company</th><th class="text-center">Qty</th><th>Date/Time</th></tr></thead>
                            <tbody>
                                <?php if (empty($manifested_items)): ?>
                                    <tr><td colspan="5" class="text-center text-muted py-4">No manifested items yet.</td></tr>
                                <?php else: ?>
                                    <?php foreach ($manifested_items as $man): ?>
                                        <tr>
                                            <td><code class="text-success fw-bold"><?php echo htmlspecialchars((string)($man['manifesting_code'] ?? 'N/A')); ?></code></td>
                                            <td><strong><?php echo htmlspecialchars((string)$man['item_name']); ?></strong></td>
                                            <td><?php echo htmlspecialchars((string)($man['company_name'] ?? 'N/A')); ?></td>
                                            <td class="text-center"><strong><?php echo number_format((float)($man['quantity'] ?? 0)); ?></strong></td>
                                            <td><small class="text-muted"><?php echo !empty($man['received_at']) ? date('M d, Y h:i A', strtotime((string)$man['received_at'])) : 'N/A'; ?></small></td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>

        <div class="modal fade" id="receiveModal" tabindex="-1" aria-hidden="true">
            <div class="modal-dialog modal-dialog-centered">
                <div class="modal-content">
                    <form method="POST" action="?tab=tracking">
                        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars((string)$_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8'); ?>">
                        <input type="hidden" name="action" value="confirm_receiving">
                        <input type="hidden" name="req_id" id="modal_req_id">
                        <div class="modal-header">
                            <h5 class="modal-title fs-5 fw-bold"><i class="fa-solid fa-barcode text-primary"></i> Enter Manifest ID</h5>
                            <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                        </div>
                        <div class="modal-body">
                            <label class="form-label">Manifest ID <span class="text-danger">*</span></label>
                            <input type="text" name="manifesting_code" class="form-control" placeholder="e.g. MAN-2026-XYZ" required autofocus>
                        </div>
                        <div class="modal-footer">
                            <button type="button" class="btn btn-secondary px-4" data-bs-dismiss="modal">Cancel</button>
                            <button type="submit" class="btn btn-primary px-4">Confirm</button>
                        </div>
                    </form>
                </div>
            </div>
        </div>

    <?php elseif ($tab === 'history'): ?>
        <div class="d-flex justify-content-between align-items-center mb-3">
            <h2 class="fw-bold mb-0"><i class="fa-solid fa-clock-rotate-left text-primary"></i> Request History &amp; Company Queries</h2>
            <button type="button" class="btn btn-outline-secondary btn-sm no-print" onclick="window.print()"><i class="fa-solid fa-print"></i> Print</button>
        </div>

        <div class="card p-4 mb-3 no-print">
            <form method="GET" class="row g-3 align-items-end">
                <input type="hidden" name="tab" value="history">
                <div class="col-md-3">
                    <label class="form-label">Company Filter</label>
                    <select name="q_company" class="form-select">
                        <option value="">All Companies</option>
                        <?php foreach ($companies_list as $comp): ?>
                            <option value="<?php echo (int)$comp['id']; ?>" <?php echo ($q_company === (string)$comp['id']) ? 'selected' : ''; ?>>
                                <?php echo htmlspecialchars((string)$comp['company_name']); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-2">
                    <label class="form-label">Start Date</label>
                    <input type="date" name="q_start" class="form-control" value="<?php echo htmlspecialchars($q_start); ?>">
                </div>
                <div class="col-md-2">
                    <label class="form-label">End Date</label>
                    <input type="date" name="q_end" class="form-control" value="<?php echo htmlspecialchars($q_end); ?>">
                </div>
                <div class="col-md-2">
                    <label class="form-label">Keywords</label>
                    <input type="text" name="q_search" class="form-control" placeholder="Company, batch, item..." value="<?php echo htmlspecialchars($q_search); ?>">
                </div>
                <div class="col-md-2">
                    <label class="form-label">Status</label>
                    <select name="q_status" class="form-select">
                        <option value="">All</option>
                        <option value="Pending" <?php echo ($q_status === 'Pending') ? 'selected' : ''; ?>>Pending</option>
                        <option value="Approved" <?php echo ($q_status === 'Approved') ? 'selected' : ''; ?>>Approved</option>
                        <option value="Shipped" <?php echo ($q_status === 'Shipped') ? 'selected' : ''; ?>>Shipped</option>
                        <option value="Ready for Delivery" <?php echo ($q_status === 'Ready for Delivery') ? 'selected' : ''; ?>>Ready for Delivery</option>
                        <option value="Completed" <?php echo ($q_status === 'Completed') ? 'selected' : ''; ?>>Completed</option>
                        <option value="Rejected" <?php echo ($q_status === 'Rejected') ? 'selected' : ''; ?>>Rejected</option>
                    </select>
                </div>
                <div class="col-md-1 d-grid">
                    <button type="submit" class="btn btn-primary" title="Filter"><i class="fa-solid fa-filter"></i></button>
                </div>
            </form>
        </div>

        <div class="card p-4 mb-4">
            <h6 class="fw-bold text-secondary mb-3"><i class="fa-solid fa-building"></i> Company Summary (Click a company to filter line items)</h6>
            <div class="table-responsive">
                <table class="table table-sm table-hover align-middle mb-0">
                    <thead><tr><th>Company Name</th><th class="text-center">Total Requests</th><th class="text-center">Total Qty</th><th>Latest Order</th><th class="text-end no-print">Action</th></tr></thead>
                    <tbody>
                        <?php if (empty($history_companies)): ?>
                            <tr><td colspan="5" class="text-center text-muted py-3">No company history found.</td></tr>
                        <?php else: ?>
                            <?php foreach ($history_companies as $hc): ?>
                                <tr class="<?php echo ($q_company === (string)$hc['id']) ? 'table-primary' : ''; ?>">
                                    <td><strong><?php echo htmlspecialchars((string)$hc['company_name']); ?></strong></td>
                                    <td class="text-center"><span class="badge bg-secondary bg-opacity-10 text-secondary"><?php echo (int)$hc['total_requests']; ?></span></td>
                                    <td class="text-center"><span class="badge bg-primary bg-opacity-10 text-primary fw-semibold"><?php echo number_format((float)($hc['total_quantity'] ?? 0)); ?></span></td>
                                    <td><small class="text-muted"><?php echo !empty($hc['latest_request']) ? date('M d, Y h:i A', strtotime((string)$hc['latest_request'])) : 'N/A'; ?></small></td>
                                    <td class="text-end no-print">
                                        <?php if ($q_company === (string)$hc['id']): ?>
                                            <a href="?tab=history" class="btn btn-sm btn-outline-secondary">Show All</a>
                                        <?php else: ?>
                                            <a href="?tab=history&q_company=<?php echo (int)$hc['id']; ?>" class="btn btn-sm btn-outline-primary"><i class="fa-solid fa-eye"></i> Filter</a>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>

        <div class="card p-4">
            <h6 class="fw-bold text-secondary mb-3"><i class="fa-solid fa-list-check"></i> Request Line Items &amp; Queries</h6>
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0">
                    <thead><tr><th>Req ID</th><th>Batch Ref</th><th>Company</th><th>Item Details</th><th>Marking</th><th>c/o</th><th>Qty</th><th>Status</th><th>Date</th></tr></thead>
                    <tbody>
                        <?php if (empty($query_results)): ?>
                            <tr><td colspan="9" class="text-center text-muted py-4">No requests match your filters.</td></tr>
                        <?php else: ?>
                            <?php foreach ($query_results as $qr): ?>
                                <tr>
                                    <td><code>#<?php echo (int)$qr['id']; ?></code></td>
                                    <td><span class="bic-badge"><?php echo htmlspecialchars((string)($qr['batch_reference'] ?? 'N/A')); ?></span></td>
                                    <td><strong><?php echo htmlspecialchars((string)($qr['company_name'] ?? 'N/A')); ?></strong></td>
                                    <td>
                                        <strong><?php echo htmlspecialchars((string)$qr['item_name']); ?></strong>
                                        <?php if (($qr['request_type'] ?? '') === 'SPECIAL'): ?>
                                            <br><span class="badge-special">SPECIAL</span> <small class="text-muted"><?php echo htmlspecialchars((string)($qr['width'] ?? '')) . 'x' . htmlspecialchars((string)($qr['height'] ?? '')) . ' ' . htmlspecialchars((string)($qr['unit'] ?? '')); ?></small>
                                        <?php endif; ?>
                                        <?php if (!empty($qr['rejection_reason'])): ?>
                                            <br><small class="text-danger">Reason: <?php echo htmlspecialchars((string)$qr['rejection_reason']); ?></small>
                                        <?php endif; ?>
                                    </td>
                                    <td><?php echo !empty($qr['marking']) ? "<span class='badge-mark'>" . htmlspecialchars((string)$qr['marking']) . '</span>' : '-'; ?></td>
                                    <td><?php echo !empty($qr['care_of']) ? "<span class='badge-co'>c/o " . htmlspecialchars((string)$qr['care_of']) . '</span>' : '-'; ?></td>
                                    <td><?php echo number_format((float)($qr['quantity'] ?? 0)); ?></td>
                                    <td>
                                        <?php
                                        $qst = (string)($qr['status'] ?? 'Pending');
                                        if (in_array($qst, ['Approved', 'Shipped', 'Completed', 'Ready for Delivery'], true)): ?><span class="badge-success-soft"><?php echo htmlspecialchars($qst); ?></span>
                                        <?php elseif ($qst === 'Rejected'): ?><span class="badge-danger-soft"><?php echo htmlspecialchars($qst); ?></span>
                                        <?php else: ?><span class="badge-warning-soft"><?php echo htmlspecialchars($qst); ?></span><?php endif; ?>
                                    </td>
                                    <td><small class="text-muted"><?php echo !empty($qr['created_at']) ? date('M d, Y', strtotime((string)$qr['created_at'])) : 'N/A'; ?></small></td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>

            <?php if ($total_queries_pages > 1): ?>
                <nav class="mt-3"><ul class="pagination pagination-sm justify-content-center mb-0">
                    <?php
                    $qs_array = ['tab' => 'history', 'q_company' => $q_company, 'q_start' => $q_start, 'q_end' => $q_end, 'q_search' => $q_search, 'q_status' => $q_status];
                    for ($i = 1; $i <= $total_queries_pages; $i++): $qs_array['q_page'] = $i; ?>
                        <li class="page-item <?php echo ($q_page === $i) ? 'active' : ''; ?>"><a class="page-link" href="?<?php echo http_build_query($qs_array); ?>"><?php echo $i; ?></a></li>
                    <?php endfor; ?>
                </ul></nav>
            <?php endif; ?>
        </div>

    <?php elseif ($tab === 'markings'): ?>
        <h2 class="fw-bold"><i class="fa-solid fa-tags text-primary"></i> Markings &amp; Salespersons Config</h2>
        <div class="row g-4">
            <div class="col-md-6">
                <div class="card p-4 mb-3">
                    <form action="?tab=markings" method="POST">
                        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars((string)$_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8'); ?>">
                        <input type="hidden" name="action" value="add_marking">
                        <label class="form-label">Add New Marking Tag</label>
                        <div class="input-group">
                            <input type="text" name="marking_name" class="form-control" placeholder="e.g. Jumbo Roll, Deliver" required>
                            <button type="submit" class="btn btn-primary px-4">Add</button>
                        </div>
                    </form>
                </div>
                <div class="card p-4">
                    <table class="table table-hover align-middle mb-0">
                        <thead><tr><th>Marking Name</th><th style="width:100px;" class="text-center">Action</th></tr></thead>
                        <tbody>
                            <?php foreach ($markings_list as $mk): ?>
                                <tr>
                                    <td><span class="badge-mark"><?php echo htmlspecialchars((string)$mk['name']); ?></span></td>
                                    <td class="text-center">
                                        <button type="button" class="btn btn-sm btn-outline-primary px-2" onclick="openEditMarkingModal(<?php echo (int)$mk['id']; ?>, '<?php echo htmlspecialchars((string)$mk['name'], ENT_QUOTES); ?>')"><i class="fa-solid fa-pen"></i></button>
                                        <a href="?action=delete_marking&id=<?php echo (int)$mk['id']; ?>&tab=markings" class="btn btn-sm btn-outline-danger px-2" onclick="return confirm('Delete?')"><i class="fa-solid fa-trash"></i></a>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>

            <div class="col-md-6">
                <div class="card p-4 mb-3">
                    <form action="?tab=markings" method="POST">
                        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars((string)$_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8'); ?>">
                        <input type="hidden" name="action" value="add_salesperson">
                        <label class="form-label">Add Salesperson / Account Person</label>
                        <div class="input-group">
                            <input type="text" name="salesperson_name" class="form-control" placeholder="e.g. Juan Dela Cruz" required>
                            <button type="submit" class="btn btn-primary px-4">Add</button>
                        </div>
                    </form>
                </div>
                <div class="card p-4">
                    <table class="table table-hover align-middle mb-0">
                        <thead><tr><th>Person Name</th><th style="width:100px;" class="text-center">Action</th></tr></thead>
                        <tbody>
                            <?php if (empty($salesperson_list)): ?>
                                <tr><td colspan="2" class="text-muted text-center py-3">No names yet.</td></tr>
                            <?php else: ?>
                                <?php foreach ($salesperson_list as $sp): ?>
                                    <tr>
                                        <td><span class="badge-co">c/o <?php echo htmlspecialchars((string)$sp['name']); ?></span></td>
                                        <td class="text-center">
                                            <button type="button" class="btn btn-sm btn-outline-primary px-2" onclick="openEditSalesModal(<?php echo (int)$sp['id']; ?>, '<?php echo htmlspecialchars((string)$sp['name'], ENT_QUOTES); ?>')"><i class="fa-solid fa-pen"></i></button>
                                            <a href="?action=delete_salesperson&id=<?php echo (int)$sp['id']; ?>&tab=markings" class="btn btn-sm btn-outline-danger px-2" onclick="return confirm('Delete?')"><i class="fa-solid fa-trash"></i></a>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>

        <div class="modal fade" id="editMarkingModal" tabindex="-1" aria-hidden="true">
            <div class="modal-dialog modal-dialog-centered">
                <div class="modal-content">
                    <form action="?tab=markings" method="POST">
                        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars((string)$_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8'); ?>">
                        <input type="hidden" name="action" value="edit_marking">
                        <input type="hidden" name="marking_id" id="edit_marking_id">
                        <div class="modal-header"><h5 class="modal-title fw-bold">Edit Marking Tag</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
                        <div class="modal-body"><label class="form-label">Marking Name</label><input type="text" name="marking_name" id="edit_marking_name" class="form-control" required></div>
                        <div class="modal-footer"><button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button><button type="submit" class="btn btn-primary">Save</button></div>
                    </form>
                </div>
            </div>
        </div>

        <div class="modal fade" id="editSalesModal" tabindex="-1" aria-hidden="true">
            <div class="modal-dialog modal-dialog-centered">
                <div class="modal-content">
                    <form action="?tab=markings" method="POST">
                        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars((string)$_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8'); ?>">
                        <input type="hidden" name="action" value="edit_salesperson">
                        <input type="hidden" name="salesperson_id" id="edit_salesperson_id">
                        <div class="modal-header"><h5 class="modal-title fw-bold">Edit Salesperson Name</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
                        <div class="modal-body"><label class="form-label">Name</label><input type="text" name="salesperson_name" id="edit_salesperson_name" class="form-control" required></div>
                        <div class="modal-footer"><button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button><button type="submit" class="btn btn-primary">Save</button></div>
                    </form>
                </div>
            </div>
        </div>
    <?php endif; ?>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script>
    const companySelect = document.getElementById('company_select');
    const newCompanyInput = document.getElementById('new_company_input');

    companySelect?.addEventListener('change', function() {
        if (this.value !== "") { newCompanyInput.value = ""; newCompanyInput.removeAttribute('required'); }
        else { newCompanyInput.setAttribute('required', 'required'); }
    });

    newCompanyInput?.addEventListener('input', function() {
        if (this.value.trim() !== "") { companySelect.value = ""; companySelect.removeAttribute('required'); }
        else { companySelect.setAttribute('required', 'required'); }
    });

    document.querySelectorAll('.marking-option').forEach(item => {
        item.addEventListener('click', function(e) {
            e.preventDefault();
            const val = this.getAttribute('data-value');
            document.getElementById('global_marking_input').value = val;
            document.getElementById('selectedMarkingLabel').textContent = val;
            const errorMsg = document.getElementById('markingErrorMsg');
            if (errorMsg) errorMsg.style.display = 'none';
            document.getElementById('markingDropdownBtn').classList.remove('border-danger');
        });
    });

    function validateForm(event) {
        const markingInput = document.getElementById('global_marking_input');
        const errorMsg = document.getElementById('markingErrorMsg');
        const markingBtn = document.getElementById('markingDropdownBtn');
        if (!markingInput.value || markingInput.value.trim() === "") {
            event.preventDefault();
            if (errorMsg) errorMsg.style.display = 'block';
            if (markingBtn) { markingBtn.classList.add('border-danger'); markingBtn.focus(); }
            return false;
        }
        return true;
    }

    const targetDateInput = document.getElementById('target_date_input');
    const autoDateToggle = document.getElementById('auto_date_toggle');
    const prioritySelect = document.getElementById('priority_select');

    function updateTargetDate() {
        if (!autoDateToggle || !autoDateToggle.checked) return;
        const today = new Date();
        let daysToAdd = 7;
        if (prioritySelect.value === '2-3 Days') daysToAdd = 3;
        else if (prioritySelect.value === 'Rush') daysToAdd = 1;
        today.setDate(today.getDate() + daysToAdd);
        targetDateInput.value = today.toISOString().split('T')[0];
    }

    prioritySelect?.addEventListener('change', updateTargetDate);
    autoDateToggle?.addEventListener('change', function() {
        if (this.checked) { targetDateInput.setAttribute('readonly', 'readonly'); updateTargetDate(); }
        else { targetDateInput.removeAttribute('readonly'); }
    });
    if (autoDateToggle && autoDateToggle.checked && targetDateInput) {
        targetDateInput.setAttribute('readonly', 'readonly'); updateTargetDate();
    }

    function openReceiveModal(reqId) {
        document.getElementById('modal_req_id').value = reqId;
        new bootstrap.Modal(document.getElementById('receiveModal')).show();
    }

    function bindRowEvents(row) {
        row.querySelector('.req-type-select').addEventListener('change', function() {
            const isSpecial = this.value === 'SPECIAL';
            row.querySelector('.standard-fields').style.display = isSpecial ? 'none' : 'block';
            row.querySelector('.special-fields').style.display = isSpecial ? 'block' : 'none';
            const itemSelect = row.querySelector('select[name="item_ids[]"]');
            const paperInput = row.querySelector('input[name="paper_names[]"]');
            const widthInput = row.querySelector('input[name="widths[]"]');
            const heightInput = row.querySelector('input[name="heights[]"]');
            if (isSpecial) {
                itemSelect.removeAttribute('required'); itemSelect.value = '';
                paperInput.setAttribute('required', 'required');
                widthInput.setAttribute('required', 'required');
                heightInput.setAttribute('required', 'required');
            } else {
                itemSelect.setAttribute('required', 'required');
                paperInput.removeAttribute('required'); paperInput.value = '';
                widthInput.removeAttribute('required'); widthInput.value = '';
                heightInput.removeAttribute('required'); heightInput.value = '';
            }
        });
        row.querySelector('.remove-row').addEventListener('click', function() { row.remove(); });
    }

    document.querySelectorAll('.item-row').forEach(bindRowEvents);

    document.getElementById('add-item-btn')?.addEventListener('click', function() {
        const container = document.getElementById('request-items-container');
        const template = container.querySelector('.item-row').cloneNode(true);
        template.querySelector('input[name="quantities[]"]').value = '1';
        template.querySelector('.req-type-select').value = 'STANDARD';
        template.querySelector('.standard-fields').style.display = 'block';
        template.querySelector('.special-fields').style.display = 'none';
        const itemSelect = template.querySelector('select[name="item_ids[]"]');
        itemSelect.selectedIndex = 0;
        itemSelect.setAttribute('required', 'required');
        template.querySelectorAll('input[type="text"]:not([name="care_ofs_text[]"]), input[type="number"]:not([name="quantities[]"])').forEach(i => i.value = '');
        template.querySelector('.remove-row').removeAttribute('disabled');
        bindRowEvents(template);
        container.appendChild(template);
    });

    function openEditMarkingModal(id, name) {
        document.getElementById('edit_marking_id').value = id;
        document.getElementById('edit_marking_name').value = name;
        new bootstrap.Modal(document.getElementById('editMarkingModal')).show();
    }

    function openEditSalesModal(id, name) {
        document.getElementById('edit_salesperson_id').value = id;
        document.getElementById('edit_salesperson_name').value = name;
        new bootstrap.Modal(document.getElementById('editSalesModal')).show();
    }
</script>
</body>
</html>