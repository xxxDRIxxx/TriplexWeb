<?php
declare(strict_types=1);

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

$sessionBranch = strtolower(trim((string)($_SESSION['branch'] ?? '')));
$sessionRole   = strtolower(trim((string)($_SESSION['role'] ?? $_SESSION['role_name'] ?? '')));
$isGlobalAdmin = in_array($sessionRole, ['admin', 'it support', 'it', 'it supp'], true);

if (empty($_SESSION['logged_in']) || (!in_array($sessionBranch, ['bicutan', 'makati bicutan hub'], true) && !$isGlobalAdmin)) {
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

try {
    $pdo = getDbConnection();
} catch (Throwable $e) {
    error_log('Bicutan DB connection error: ' . $e->getMessage());
    die('Database connection error.');
}

ensurePortalSchema($pdo);
ensureNotificationSchema($pdo);

$bicutanBranchId   = getBranchIdByName($pdo, 'Bicutan');
$canSeeAllBranches = canViewAllBranchesInventory();
$msg               = isset($_GET['msg']) ? (string)$_GET['msg'] : '';
$tab               = isset($_GET['tab']) ? (string)$_GET['tab'] : 'create';
$search_query      = isset($_GET['q']) ? trim((string)$_GET['q']) : '';

if ($search_query !== '') {
    logQueryActivity($pdo, 'Bicutan Inventory', ['q' => $search_query]);
}

if (isset($_POST['action']) && $_POST['action'] === 'dismiss_notification') {
    $notifId = (int)($_POST['notif_id'] ?? 0);
    if ($notifId > 0) {
        $stmt = $pdo->prepare("UPDATE dbo.branch_notifications SET is_read = 1 WHERE id = :id AND target_branch_id = :bid");
        $stmt->execute([':id' => $notifId, ':bid' => $bicutanBranchId]);
        logSecurityEvent($pdo, 'DISMISS_NOTIFICATION', "Dismissed notification #{$notifId} in Bicutan");
    }
    header('Location: bicutan_front.php?tab=' . urlencode($tab));
    exit;
}

if (isset($_POST['action']) && in_array($_POST['action'], ['approve_request', 'reject_request'], true)) {
    if (!canApproveOrRejectQueues()) {
        logSecurityEvent($pdo, 'UNAUTHORIZED_QUEUE_ACTION', "Blocked Bicutan queue action by role '{$_SESSION['role']}'");
        header('Location: bicutan_front.php?tab=queues&msg=error_unauthorized');
        exit;
    }

    $reqId  = (int)($_POST['req_id'] ?? 0);
    $reason = trim((string)($_POST['rejection_reason'] ?? ''));

    if ($_POST['action'] === 'reject_request' && $reason === '') {
        header('Location: bicutan_front.php?tab=queues&msg=missing_reject_reason');
        exit;
    }

    $reqStmt = $pdo->prepare("SELECT * FROM dbo.stock_requests WHERE id = :id AND status = 'Pending'");
    $reqStmt->execute([':id' => $reqId]);
    $reqRow = $reqStmt->fetch(PDO::FETCH_ASSOC);

    if ($reqRow) {
        $pdo->beginTransaction();
        try {
            $isAutoTransfer = ((int)($reqRow['is_auto_transfer'] ?? 0) === 1) || (($reqRow['request_type'] ?? '') === 'AUTO_TRANSFER');
            $newStatus      = ($_POST['action'] === 'approve_request') ? 'Approved' : 'Rejected';

            $upd = $pdo->prepare(
                "UPDATE dbo.stock_requests
                 SET status = :st,
                     rejection_reason = :reason,
                     updated_at = SYSDATETIME()
                 WHERE id = :id"
            );
            $upd->execute([
                ':st'     => $newStatus,
                ':reason' => $newStatus === 'Rejected' ? substr($reason, 0, 495) : null,
                ':id'     => $reqId,
            ]);

            $targetItemId = (int)($reqRow['item_id'] ?? 0);
            $reqQty       = max(0, (int)($reqRow['quantity'] ?? 0));

            if ($newStatus === 'Approved' && $targetItemId > 0 && $reqQty > 0) {
                deductItemStockSafely($pdo, $targetItemId, $reqQty);
            }

            if ($isAutoTransfer && !empty($reqRow['source_branch_id'])) {
                $donorBranchId = (int)$reqRow['branch_id'];
                $reqBranchId   = (int)$reqRow['source_branch_id'];
                $itemLabel     = (string)($reqRow['paper_item_name'] ?? 'Requested Item');

                $respTitle = "Auto-Transfer Request {$newStatus}";
                $respMsg   = $newStatus === 'Approved'
                    ? "Your automatic cross-branch request (#{$reqId}) for {$reqQty} unit(s) of {$itemLabel} was APPROVED and stock was deducted."
                    : "Your automatic cross-branch request (#{$reqId}) for {$reqQty} unit(s) of {$itemLabel} was REJECTED. Reason: {$reason}";

                $notif = $pdo->prepare(
                    "INSERT INTO dbo.branch_notifications
                     (target_branch_id, source_branch_id, item_id, related_request_id, notif_type, title, message)
                     VALUES (:tbid, :sbid, :iid, :rid, 'TRANSFER_RESPONSE', :title, :msg)"
                );
                $notif->execute([
                    ':tbid'  => $reqBranchId,
                    ':sbid'  => $donorBranchId,
                    ':iid'   => $targetItemId > 0 ? $targetItemId : null,
                    ':rid'   => $reqId,
                    ':title' => $respTitle,
                    ':msg'   => $respMsg,
                ]);
            }

            $pdo->commit();
            logSecurityEvent($pdo, strtoupper($_POST['action']), "Bicutan set request #{$reqId} to {$newStatus}");
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('Bicutan queue action error: ' . $e->getMessage());
        }
    }

    header('Location: bicutan_front.php?tab=queues&msg=' . ($_POST['action'] === 'approve_request' ? 'request_approved' : 'request_rejected'));
    exit;
}

if (isset($_POST['action']) && $_POST['action'] === 'adjust_item_qty') {
    $itemId = (int)($_POST['item_id'] ?? 0);
    $newQty = max(0, (int)($_POST['quantity'] ?? 0));
    if ($itemId > 0) {
        $stmt = $pdo->prepare('UPDATE dbo.items SET quantity = :qty, updated_at = SYSDATETIME() WHERE id = :id');
        $stmt->execute([':qty' => $newQty, ':id' => $itemId]);
        checkAndNotifyLowStock($pdo, $itemId);
        logSecurityEvent($pdo, 'ADJUST_STOCK', "Adjusted item #{$itemId} stock to {$newQty} in Bicutan");
    }
    header('Location: bicutan_front.php?tab=inventory&msg=stock_updated');
    exit;
}

if (isset($_POST['action']) && $_POST['action'] === 'submit_bicutan_request') {
    if (!hash_equals((string)$_SESSION['csrf_token'], (string)($_POST['csrf_token'] ?? ''))) {
        die('Invalid CSRF token.');
    }

    $requested_by = (string)($_SESSION['name'] ?? $_SESSION['username'] ?? 'Bicutan User');
    $company_id   = (int)($_POST['company_id'] ?? 0);
    $new_company  = trim((string)($_POST['new_company'] ?? ''));
    $item_id      = (int)($_POST['item_id'] ?? 0);
    $qty          = max(1, (int)($_POST['quantity'] ?? 1));
    $priority     = (string)($_POST['priority'] ?? 'Willing to Wait');
    $target_date  = !empty($_POST['target_date']) ? (string)$_POST['target_date'] : date('Y-m-d', strtotime('+7 days'));
    $marking      = trim((string)($_POST['marking'] ?? 'Deliver'));

    $pdo->beginTransaction();
    try {
        if ($company_id === 0 && $new_company !== '') {
            $chk = $pdo->prepare('SELECT TOP (1) id FROM dbo.companies WHERE LOWER(company_name) = LOWER(:cname)');
            $chk->execute([':cname' => $new_company]);
            $existing = $chk->fetchColumn();
            if ($existing !== false) {
                $company_id = (int)$existing;
            } else {
                $insC = $pdo->prepare(
                    'INSERT INTO dbo.companies (company_name, branch_id, created_by)
                     VALUES (:cname, :bid, :cby)'
                );
                $insC->execute([':cname' => $new_company, ':bid' => $bicutanBranchId, ':cby' => $requested_by]);
                $company_id = (int)($pdo->lastInsertId() ?: 0);
                if ($company_id <= 0) {
                    $chk->execute([':cname' => $new_company]);
                    $company_id = (int)($chk->fetchColumn() ?: 0);
                }
            }
        }

        $batchRef = 'REQ-BIC-' . strtoupper(substr(uniqid(), -6)) . '-' . date('ymd');
        $insReq = $pdo->prepare(
            "INSERT INTO dbo.stock_requests
             (batch_reference, company_id, branch_id, requested_by, request_type, item_id,
              marking, care_of, quantity, priority, target_date, status, receiving_status, created_at, updated_at)
             VALUES
             (:batch, :cid, :bid, :req_by, 'STANDARD', :iid,
              :mk, :co, :qty, :prio, :tdate, 'Pending', 'For Receiving', SYSDATETIME(), SYSDATETIME())"
        );
        $insReq->execute([
            ':batch'  => $batchRef,
            ':cid'    => $company_id > 0 ? $company_id : null,
            ':bid'    => $bicutanBranchId,
            ':req_by' => $requested_by,
            ':iid'    => $item_id > 0 ? $item_id : null,
            ':mk'     => $marking,
            ':co'     => $requested_by,
            ':qty'    => $qty,
            ':prio'   => $priority,
            ':tdate'  => $target_date,
        ]);

        $getLastReq = $pdo->prepare("SELECT TOP (1) id FROM dbo.stock_requests WHERE batch_reference = :bref ORDER BY id DESC");
        $getLastReq->execute([':bref' => $batchRef]);
        $newReqId = (int)($pdo->lastInsertId() ?: ($getLastReq->fetchColumn() ?: 0));

        $shortageWarnings = [];
        if ($item_id > 0) {
            $shortInfo = processShortfallAndAutoTransfer(
                $pdo,
                (int)$bicutanBranchId,
                $item_id,
                $qty,
                $newReqId,
                $company_id,
                $requested_by,
                $priority,
                $target_date,
                $marking,
                $requested_by
            );

            if ($shortInfo['is_short']) {
                $iNameStmt = $pdo->prepare('SELECT item_name FROM dbo.items WHERE id = :id');
                $iNameStmt->execute([':id' => $item_id]);
                $label = (string)($iNameStmt->fetchColumn() ?: "Item #{$item_id}");
                if (!empty($shortInfo['donor_branches'])) {
                    $shortageWarnings[] = "Order proceeded for {$label} (Bicutan stock: {$shortInfo['local_qty']}, short by {$shortInfo['shortfall']}). Pending replenishment request sent to other branch(es) with surplus: " . implode(', ', $shortInfo['donor_branches']) . ".";
                } else {
                    $shortageWarnings[] = "Order proceeded for {$label} (Bicutan stock: {$shortInfo['local_qty']}, short by {$shortInfo['shortfall']}). No other branch currently has surplus stock above threshold.";
                }
            }
        }

        $pdo->commit();
        if (!empty($shortageWarnings)) {
            $_SESSION['flash_shortage_warnings'] = $shortageWarnings;
        }
        logSecurityEvent($pdo, 'CREATE_REQUEST', "Submitted Bicutan request batch {$batchRef}");
        header('Location: bicutan_front.php?tab=create&msg=success_request');
        exit;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('Bicutan request error: ' . $e->getMessage());
        $_SESSION['last_request_error'] = $e->getMessage();
        header('Location: bicutan_front.php?tab=create&msg=error_request');
        exit;
    }
}

$catalogResult = handleCatalogPostAction($pdo, 'Bicutan');
if ($catalogResult !== null) {
    header('Location: bicutan_front.php?tab=inventory&msg=' . urlencode($catalogResult));
    exit;
}

$branches_list  = $pdo->query('SELECT id, name FROM dbo.branches ORDER BY name ASC')->fetchAll();
$companies_list = $pdo->query('SELECT id, company_name FROM dbo.companies ORDER BY company_name ASC')->fetchAll();
$markings_list  = $pdo->query('SELECT id, name FROM dbo.markings ORDER BY name ASC')->fetchAll();

$invWhere = ' WHERE 1=1 ';
$invParams = [];
if (!$canSeeAllBranches) {
    $invWhere .= ' AND i.branch_id = :bid ';
    $invParams[':bid'] = $bicutanBranchId;
} elseif (!empty($_GET['filter_branch'])) {
    $invWhere .= ' AND i.branch_id = :fbranch ';
    $invParams[':fbranch'] = (int)$_GET['filter_branch'];
}
if ($search_query !== '') {
    $invWhere .= ' AND (i.item_name LIKE :q1 OR i.sku LIKE :q2) ';
    $invParams[':q1'] = '%' . $search_query . '%';
    $invParams[':q2'] = '%' . $search_query . '%';
}

$invStmt = $pdo->prepare(
    "SELECT i.*, b.name AS branch_name
     FROM dbo.items i
     LEFT JOIN dbo.branches b ON i.branch_id = b.id
     {$invWhere}
     ORDER BY b.name ASC, i.id DESC"
);
$invStmt->execute($invParams);
$branch_inventory = $invStmt->fetchAll();

$itemsStmt = $pdo->prepare('SELECT i.*, b.name AS branch_name FROM dbo.items i LEFT JOIN dbo.branches b ON i.branch_id = b.id WHERE i.branch_id = :bid ORDER BY i.item_name ASC');
$itemsStmt->execute([':bid' => $bicutanBranchId]);
$items = $itemsStmt->fetchAll();

$qStmt = $pdo->prepare(
    "SELECT r.*, c.company_name, sb.name AS source_branch_name,
            COALESCE(i.item_name, r.paper_item_name, 'Special Cut') AS item_name,
            COALESCE(i.sku, 'SPECIAL') AS sku
     FROM dbo.stock_requests r
     LEFT JOIN dbo.companies c ON r.company_id = c.id
     LEFT JOIN dbo.branches sb ON r.source_branch_id = sb.id
     LEFT JOIN dbo.items i ON r.item_id = i.id
     WHERE r.status = 'Pending' AND (r.branch_id = :bid OR r.branch_id IS NULL)
     ORDER BY r.created_at ASC"
);
$qStmt->execute([':bid' => $bicutanBranchId]);
$queues_data = $qStmt->fetchAll();

$branchNotifications   = getBranchUnreadNotifications($pdo, (int)$bicutanBranchId);
$pendingReplenishments = getPendingReplenishmentsForSourceBranch($pdo, (int)$bicutanBranchId);
$flashWarnings         = $_SESSION['flash_shortage_warnings'] ?? [];
unset($_SESSION['flash_shortage_warnings']);