<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/portal_helpers.php';

$pdo = getDbConnection();

requireLogin();
if (!isItOrAdminRole()) {
    $userBranch = strtolower(trim((string)($_SESSION['branch'] ?? '')));
    if ($userBranch !== 'makati' && $userBranch !== 'makati bicutan hub') {
        header('Location: ../index.php?error=branch_restricted');
        exit;
    }
}

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

if (!function_exists('e')) {
    function e(?string $value): string
    {
        return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
    }
}

ensurePortalSchema($pdo);

$makatiBranchId = getBranchIdByName($pdo, 'Makati');
$canManageQueues = canApproveOrRejectQueues();
$msg = (string)($_GET['msg'] ?? '');
$tab = (string)($_GET['tab'] ?? 'create');
$allowedTabs = ['create', 'queues', 'inventory', 'companies', 'tracking', 'history', 'queries', 'markings'];
if (!in_array($tab, $allowedTabs, true)) {
    $tab = 'create';
}

// Handle catalog single-add & CSV/XLSX imports
$catalogResult = handleCatalogImportAndAdd($pdo, $makatiBranchId, 'Makati');
if ($catalogResult !== null) {
    $targetTab = ($catalogResult === 'company_added' || strpos((string)($_POST['catalog_action'] ?? ''), 'company_customer') !== false)
        ? 'companies'
        : 'inventory';
    header('Location: ?tab=' . $targetTab . '&msg=' . urlencode($catalogResult));
    exit;
}

// Handle POST actions on Makati.php
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !empty($_POST['action'])) {
    $action = (string)$_POST['action'];
    $actor  = (string)($_SESSION['name'] ?? $_SESSION['full_name'] ?? $_SESSION['username'] ?? 'Makati User');

    try {
        if ($action === 'approve_request') {
            if (!$canManageQueues) {
                logSecurityEvent($pdo, 'UNAUTHORIZED_QUEUE_ACTION', "Blocked approve attempt on request in Makati");
                header('Location: ?tab=queues&msg=error_unauthorized');
                exit;
            }
            $reqId = (int)($_POST['req_id'] ?? 0);
            if ($reqId > 0) {
                $stmt = $pdo->prepare(
                    "UPDATE dbo.stock_requests
                     SET status = 'Approved',
                         rejection_reason = NULL,
                         updated_at = SYSDATETIME()
                     WHERE id = :id AND status = 'Pending'"
                );
                $stmt->execute([':id' => $reqId]);
                logSecurityEvent($pdo, 'APPROVE_REQUEST', "Approved stock request #{$reqId} in Makati");
                header('Location: ?tab=queues&msg=request_approved');
                exit;
            }
            header('Location: ?tab=queues&msg=validation_failed');
            exit;
        }

        if ($action === 'reject_request') {
            if (!$canManageQueues) {
                logSecurityEvent($pdo, 'UNAUTHORIZED_QUEUE_ACTION', "Blocked reject attempt on request in Makati");
                header('Location: ?tab=queues&msg=error_unauthorized');
                exit;
            }
            $reqId  = (int)($_POST['req_id'] ?? 0);
            $reason = trim((string)($_POST['rejection_reason'] ?? ''));
            if ($reqId <= 0 || $reason === '') {
                header('Location: ?tab=queues&msg=missing_reject_reason');
                exit;
            }
            $stmt = $pdo->prepare(
                "UPDATE dbo.stock_requests
                 SET status = 'Rejected',
                     rejection_reason = :reason,
                     updated_at = SYSDATETIME()
                 WHERE id = :id AND status = 'Pending'"
            );
            $stmt->execute([
                ':reason' => substr($reason, 0, 495),
                ':id'     => $reqId,
            ]);
            logSecurityEvent($pdo, 'REJECT_REQUEST', "Rejected stock request #{$reqId} in Makati — Reason: {$reason}");
            header('Location: ?tab=queues&msg=request_rejected');
            exit;
        }

        if ($action === 'confirm_receiving') {
            $reqId = (int)($_POST['req_id'] ?? 0);
            $manCode = trim((string)($_POST['manifesting_code'] ?? ''));
            if ($reqId > 0 && $manCode !== '') {
                $stmt = $pdo->prepare(
                    "UPDATE dbo.stock_requests
                     SET receiving_status = 'Manifested',
                         status = 'Completed',
                         manifesting_code = :code,
                         received_at = SYSDATETIME(),
                         updated_at = SYSDATETIME()
                     WHERE id = :id"
                );
                $stmt->execute([':code' => $manCode, ':id' => $reqId]);
                logSecurityEvent($pdo, 'CONFIRM_RECEIVING', "Received request #{$reqId} with Manifest ID '{$manCode}' in Makati");
                header('Location: ?tab=tracking&msg=shipping_accepted');
                exit;
            }
            header('Location: ?tab=tracking&msg=validation_failed');
            exit;
        }

        if ($action === 'add_marking') {
            $mName = trim((string)($_POST['marking_name'] ?? ''));
            if ($mName !== '') {
                $stmt = $pdo->prepare('INSERT INTO dbo.markings (name) VALUES (:name)');
                $stmt->execute([':name' => $mName]);
                logSecurityEvent($pdo, 'ADD_MARKING', "Added marking '{$mName}' in Makati");
                header('Location: ?tab=markings&msg=marking_added');
                exit;
            }
        }

        if ($action === 'edit_marking') {
            $mId   = (int)($_POST['marking_id'] ?? 0);
            $mName = trim((string)($_POST['marking_name'] ?? ''));
            if ($mId > 0 && $mName !== '') {
                $stmt = $pdo->prepare('UPDATE dbo.markings SET name = :name WHERE id = :id');
                $stmt->execute([':name' => $mName, ':id' => $mId]);
                logSecurityEvent($pdo, 'EDIT_MARKING', "Updated marking #{$mId} to '{$mName}' in Makati");
                header('Location: ?tab=markings&msg=marking_updated');
                exit;
            }
        }

        if ($action === 'add_salesperson') {
            $sName = trim((string)($_POST['salesperson_name'] ?? ''));
            if ($sName !== '') {
                $stmt = $pdo->prepare('INSERT INTO dbo.salespersons (name) VALUES (:name)');
                $stmt->execute([':name' => $sName]);
                logSecurityEvent($pdo, 'ADD_SALESPERSON', "Added salesperson '{$sName}' in Makati");
                header('Location: ?tab=markings&msg=salesperson_added');
                exit;
            }
        }

        if ($action === 'edit_salesperson') {
            $sId   = (int)($_POST['salesperson_id'] ?? 0);
            $sName = trim((string)($_POST['salesperson_name'] ?? ''));
            if ($sId > 0 && $sName !== '') {
                $stmt = $pdo->prepare('UPDATE dbo.salespersons SET name = :name WHERE id = :id');
                $stmt->execute([':name' => $sName, ':id' => $sId]);
                logSecurityEvent($pdo, 'EDIT_SALESPERSON', "Updated salesperson #{$sId} to '{$sName}' in Makati");
                header('Location: ?tab=markings&msg=salesperson_updated');
                exit;
            }
        }

        if ($action === 'submit_bulk_request') {
            $companyId     = (int)($_POST['company_id'] ?? 0);
            $newCompany    = trim((string)($_POST['new_company'] ?? ''));
            $priority      = trim((string)($_POST['priority'] ?? 'Willing to Wait'));
            $targetDate    = trim((string)($_POST['target_date'] ?? date('Y-m-d')));
            $marking       = trim((string)($_POST['global_marking'] ?? ''));
            $requestedById = isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : 0;

            if ($requestedById <= 0) {
                $requestedById = (int)($pdo->query('SELECT TOP 1 id FROM dbo.users ORDER BY id ASC')->fetchColumn() ?: 1);
            }

            if ($marking === '') {
                header('Location: ?tab=create&msg=missing_marking');
                exit;
            }

            if ($newCompany !== '') {
                $chkC = $pdo->prepare('SELECT TOP 1 id FROM dbo.companies WHERE LOWER(company_name) = LOWER(:name)');
                $chkC->execute([':name' => $newCompany]);
                $existingC = $chkC->fetchColumn();
                if ($existingC !== false) {
                    $companyId = (int)$existingC;
                } else {
                    $insC = $pdo->prepare(
                        'INSERT INTO dbo.companies (company_name, branch_id, created_by)
                         VALUES (:name, :bid, :by);
                         SELECT CAST(SCOPE_IDENTITY() AS INT);'
                    );
                    $insC->execute([':name' => $newCompany, ':bid' => $makatiBranchId, ':by' => $actor]);
                    $companyId = (int)$insC->fetchColumn();
                }
            }

            if ($companyId <= 0) {
                header('Location: ?tab=create&msg=validation_failed');
                exit;
            }

            $reqTypes   = $_POST['request_types'] ?? [];
            $itemIds    = $_POST['item_ids'] ?? [];
            $paperNames = $_POST['paper_names'] ?? [];
            $widths     = $_POST['widths'] ?? [];
            $heights    = $_POST['heights'] ?? [];
            $units      = $_POST['units'] ?? [];
            $careOfs    = $_POST['care_ofs_text'] ?? [];
            $quantities = $_POST['quantities'] ?? [];

            if (empty($reqTypes)) {
                header('Location: ?tab=create&msg=empty_request');
                exit;
            }

            $batchRef = 'MAK-' . date('Ymd-His') . '-' . strtoupper(substr(bin2hex(random_bytes(2)), 0, 4));
            $insReq = $pdo->prepare(
                "INSERT INTO dbo.stock_requests
                 (batch_reference, company_id, branch_id, requested_by, request_type, item_id, paper_item_name, width, height, unit, marking, care_of, quantity, priority, target_date, status, created_at, updated_at)
                 VALUES (:batch, :cid, :bid, :req_by, :rtype, :iid, :pname, :w, :h, :u, :mk, :co, :qty, :prio, :tdate, 'Pending', SYSDATETIME(), SYSDATETIME())"
            );

            $pdo->beginTransaction();
            $rowCount = count($reqTypes);
            for ($idx = 0; $idx < $rowCount; $idx++) {
                $rType = strtoupper(trim((string)($reqTypes[$idx] ?? 'STANDARD')));
                $qty   = (int)($quantities[$idx] ?? 0);
                $co    = trim((string)($careOfs[$idx] ?? $actor));

                if ($qty <= 0) {
                    $pdo->rollBack();
                    header('Location: ?tab=create&msg=invalid_qty');
                    exit;
                }
                if ($co === '') {
                    $pdo->rollBack();
                    header('Location: ?tab=create&msg=missing_care_of');
                    exit;
                }

                $iid   = null;
                $pname = null;
                $w     = null;
                $h     = null;
                $u     = null;

                if ($rType === 'SPECIAL') {
                    $pname = trim((string)($paperNames[$idx] ?? ''));
                    $w     = is_numeric($widths[$idx] ?? null) ? (float)$widths[$idx] : null;
                    $h     = is_numeric($heights[$idx] ?? null) ? (float)$heights[$idx] : null;
                    $u     = trim((string)($units[$idx] ?? 'Inches'));
                    if ($pname === '' || $w === null || $w <= 0 || $h === null || $h <= 0) {
                        $pdo->rollBack();
                        header('Location: ?tab=create&msg=missing_special_details');
                        exit;
                    }
                } else {
                    $iid = (int)($itemIds[$idx] ?? 0);
                    if ($iid <= 0) {
                        $pdo->rollBack();
                        header('Location: ?tab=create&msg=missing_item');
                        exit;
                    }
                }

                $insReq->execute([
                    ':batch'  => $batchRef,
                    ':cid'    => $companyId,
                    ':bid'    => $makatiBranchId,
                    ':req_by' => $requestedById,
                    ':rtype'  => $rType,
                    ':iid'    => $iid,
                    ':pname'  => $pname,
                    ':w'      => $w,
                    ':h'      => $h,
                    ':u'      => $u,
                    ':mk'     => $marking,
                    ':co'     => $co,
                    ':qty'    => $qty,
                    ':prio'   => $priority,
                    ':tdate'  => $targetDate,
                ]);
            }
            $pdo->commit();

            logSecurityEvent($pdo, 'SUBMIT_REQUEST_BATCH', "Submitted batch {$batchRef} ({$rowCount} items) in Makati");
            header('Location: ?tab=queues&msg=success_request');
            exit;
        }
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('Makati POST error: ' . $e->getMessage());
        $_SESSION['import_error_detail'] = $e->getMessage();
        header('Location: ?tab=' . $tab . '&msg=error_import');
        exit;
    }
}

// Handle GET delete actions
if ($_SERVER['REQUEST_METHOD'] === 'GET' && !empty($_GET['action'])) {
    $gAction = (string)$_GET['action'];
    $gId     = (int)($_GET['id'] ?? 0);
    if ($gAction === 'delete_marking' && $gId > 0) {
        $pdo->prepare('DELETE FROM dbo.markings WHERE id = :id')->execute([':id' => $gId]);
        logSecurityEvent($pdo, 'DELETE_MARKING', "Deleted marking #{$gId} in Makati");
        header('Location: ?tab=markings&msg=marking_deleted');
        exit;
    }
    if ($gAction === 'delete_salesperson' && $gId > 0) {
        $pdo->prepare('DELETE FROM dbo.salespersons WHERE id = :id')->execute([':id' => $gId]);
        logSecurityEvent($pdo, 'DELETE_SALESPERSON', "Deleted salesperson #{$gId} in Makati");
        header('Location: ?tab=markings&msg=salesperson_deleted');
        exit;
    }
}

// Load reference lists
$companies_list = $pdo->query('SELECT id, external_customer_id, company_name, branch_id FROM dbo.companies ORDER BY company_name ASC')->fetchAll(PDO::FETCH_ASSOC);
$items          = $pdo->query('SELECT id, external_item_id, sku, item_name, category_id, branch_id, quantity FROM dbo.items ORDER BY item_name ASC')->fetchAll(PDO::FETCH_ASSOC);

$markings_list = [];
try {
    $markings_list = $pdo->query('SELECT id, name FROM dbo.markings ORDER BY name ASC')->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    $markings_list = [];
}

$salesperson_list = [];
try {
    $salesperson_list = $pdo->query('SELECT id, name FROM dbo.salespersons ORDER BY name ASC')->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    $salesperson_list = [];
}

// Tab-specific data queries
$queues_data = [];
if ($tab === 'queues') {
    $qStmt = $pdo->query(
        "SELECT r.id, r.batch_reference, r.request_type, r.item_id, r.paper_item_name,
                r.width, r.height, r.unit, r.marking, r.care_of, r.quantity, r.status, r.rejection_reason, r.created_at,
                c.company_name,
                COALESCE(i.item_name, r.paper_item_name, 'Special Cut') AS item_name,
                i.sku
         FROM dbo.stock_requests r
         LEFT JOIN dbo.companies c ON r.company_id = c.id
         LEFT JOIN dbo.items i ON r.item_id = i.id
         WHERE r.status = 'Pending'
         ORDER BY r.id DESC"
    );
    $queues_data = $qStmt ? $qStmt->fetchAll(PDO::FETCH_ASSOC) : [];
}

$search_query = trim((string)($_GET['q'] ?? ''));
$page_inventory = max(1, (int)($_GET['p_inv'] ?? 1));
$per_page_inv = 25;
$approved_inventory = [];
$total_inventory_pages = 1;

if ($tab === 'inventory') {
    $whereInv = [];
    $paramsInv = [];
    if ($search_query !== '') {
        $whereInv[] = '(i.item_name LIKE :q OR i.sku LIKE :q2)';
        $paramsInv[':q']  = '%' . $search_query . '%';
        $paramsInv[':q2'] = '%' . $search_query . '%';
        logQueryActivity($pdo, 'Makati Inventory', ['q' => $search_query]);
    }
    $sqlWhereInv = !empty($whereInv) ? ('WHERE ' . implode(' AND ', $whereInv)) : '';

    $cntStmt = $pdo->prepare("SELECT COUNT(*) FROM dbo.items i {$sqlWhereInv}");
    $cntStmt->execute($paramsInv);
    $totalInvRows = (int)$cntStmt->fetchColumn();
    $total_inventory_pages = max(1, (int)ceil($totalInvRows / $per_page_inv));
    $offsetInv = ($page_inventory - 1) * $per_page_inv;

    $invSql = "SELECT i.id, i.external_item_id, i.sku, i.item_name, i.category_id, i.branch_id, i.quantity,
                      COALESCE(b.name, 'Triplex Master') AS company,
                      'Approved' AS approval_status
               FROM dbo.items i
               LEFT JOIN dbo.branches b ON i.branch_id = b.id
               {$sqlWhereInv}
               ORDER BY i.id DESC
               OFFSET {$offsetInv} ROWS FETCH NEXT {$per_page_inv} ROWS ONLY";
    $invStmt = $pdo->prepare($invSql);
    $invStmt->execute($paramsInv);
    $approved_inventory = $invStmt->fetchAll(PDO::FETCH_ASSOC);
}

$view_company_id = (int)($_GET['view_company'] ?? 0);
$target_company_name = '';
$company_orders = [];
$history_search = trim((string)($_GET['h_search'] ?? ''));
$history_companies = [];

if ($tab === 'history') {
    if ($view_company_id > 0) {
        $cStmt = $pdo->prepare('SELECT TOP 1 company_name FROM dbo.companies WHERE id = :id');
        $cStmt->execute([':id' => $view_company_id]);
        $target_company_name = (string)($cStmt->fetchColumn() ?: 'Company');

        $oStmt = $pdo->prepare(
            "SELECT r.id, r.batch_reference, r.request_type, r.marking, r.care_of, r.quantity, r.status, r.rejection_reason, r.created_at,
                    COALESCE(i.item_name, r.paper_item_name, 'Special Cut') AS item_name
             FROM dbo.stock_requests r
             LEFT JOIN dbo.items i ON r.item_id = i.id
             WHERE r.company_id = :cid
             ORDER BY r.id DESC"
        );
        $oStmt->execute([':cid' => $view_company_id]);
        $company_orders = $oStmt->fetchAll(PDO::FETCH_ASSOC);
    } else {
        $hSql = "SELECT c.id, c.company_name,
                        COUNT(r.id) AS total_requests,
                        COALESCE(SUM(r.quantity), 0) AS total_quantity,
                        MAX(r.created_at) AS latest_request
                 FROM dbo.companies c
                 LEFT JOIN dbo.stock_requests r ON c.id = r.company_id";
        $hParams = [];
        if ($history_search !== '') {
            $hSql .= ' WHERE c.company_name LIKE :hs';
            $hParams[':hs'] = '%' . $history_search . '%';
            logQueryActivity($pdo, 'Makati History', ['h_search' => $history_search]);
        }
        $hSql .= ' GROUP BY c.id, c.company_name ORDER BY c.company_name ASC';
        $hStmt = $pdo->prepare($hSql);
        $hStmt->execute($hParams);
        $history_companies = $hStmt->fetchAll(PDO::FETCH_ASSOC);
    }
}

$q_company = (string)($_GET['q_company'] ?? '');
$q_start   = (string)($_GET['q_start'] ?? '');
$q_end     = (string)($_GET['q_end'] ?? '');
$q_search  = trim((string)($_GET['q_search'] ?? ''));
$q_status  = (string)($_GET['q_status'] ?? '');
$q_page    = max(1, (int)($_GET['q_page'] ?? 1));
$per_page_q = 25;
$query_results = [];
$total_queries_pages = 1;

if ($tab === 'queries') {
    $whereQ = [];
    $paramsQ = [];
    if ($q_company !== '' && ctype_digit($q_company)) {
        $whereQ[] = 'r.company_id = :cid';
        $paramsQ[':cid'] = (int)$q_company;
    }
    if ($q_start !== '') {
        $whereQ[] = 'CAST(r.created_at AS DATE) >= :qstart';
        $paramsQ[':qstart'] = $q_start;
    }
    if ($q_end !== '') {
        $whereQ[] = 'CAST(r.created_at AS DATE) <= :qend';
        $paramsQ[':qend'] = $q_end;
    }
    if ($q_status !== '') {
        $whereQ[] = 'r.status = :qstatus';
        $paramsQ[':qstatus'] = $q_status;
    }
    if ($q_search !== '') {
        $whereQ[] = '(c.company_name LIKE :qs1 OR i.item_name LIKE :qs2 OR r.paper_item_name LIKE :qs3 OR r.marking LIKE :qs4)';
        $likeQ = '%' . $q_search . '%';
        $paramsQ[':qs1'] = $likeQ;
        $paramsQ[':qs2'] = $likeQ;
        $paramsQ[':qs3'] = $likeQ;
        $paramsQ[':qs4'] = $likeQ;
    }

    logQueryActivity($pdo, 'Makati Queries', [
        'company' => $q_company,
        'start'   => $q_start,
        'end'     => $q_end,
        'search'  => $q_search,
        'status'  => $q_status,
    ]);

    $sqlWhereQ = !empty($whereQ) ? ('WHERE ' . implode(' AND ', $whereQ)) : '';
    $cntQ = $pdo->prepare(
        "SELECT COUNT(*)
         FROM dbo.stock_requests r
         LEFT JOIN dbo.companies c ON r.company_id = c.id
         LEFT JOIN dbo.items i ON r.item_id = i.id
         {$sqlWhereQ}"
    );
    $cntQ->execute($paramsQ);
    $totalQRows = (int)$cntQ->fetchColumn();
    $total_queries_pages = max(1, (int)ceil($totalQRows / $per_page_q));
    $offsetQ = ($q_page - 1) * $per_page_q;

    $qListSql = "SELECT r.id, r.request_type, r.width, r.height, r.unit, r.marking, r.care_of, r.quantity, r.status, r.rejection_reason, r.created_at,
                        c.company_name,
                        COALESCE(i.item_name, r.paper_item_name, 'Special Cut') AS item_name
                 FROM dbo.stock_requests r
                 LEFT JOIN dbo.companies c ON r.company_id = c.id
                 LEFT JOIN dbo.items i ON r.item_id = i.id
                 {$sqlWhereQ}
                 ORDER BY r.id DESC
                 OFFSET {$offsetQ} ROWS FETCH NEXT {$per_page_q} ROWS ONLY";
    $qListStmt = $pdo->prepare($qListSql);
    $qListStmt->execute($paramsQ);
    $query_results = $qListStmt->fetchAll(PDO::FETCH_ASSOC);
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Makati Inventory Hub</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css" rel="stylesheet">
    <style>
        body { background-color: #f4f7fb; font-family: system-ui, -apple-system, "Segoe UI", Roboto, sans-serif; }
        .sidebar { width: 250px; min-height: 100vh; background: #ffffff; border-right: 1px solid #e5e9f0; position: fixed; top: 0; left: 0; padding: 20px 14px; z-index: 100; }
        .sidebar .nav-link { color: #334155; font-weight: 500; border-radius: 8px; padding: 10px 12px; margin-bottom: 4px; display: flex; align-items: center; gap: 10px; }
        .sidebar .nav-link.active { background: #eff6ff; color: #2563eb; font-weight: 600; }
        .main-content { margin-left: 250px; padding: 28px; }
        .card { border: 1px solid #e5e9f0; border-radius: 12px; }
        .bic-badge { background: #eef2ff; color: #3730a3; font-family: monospace; font-size: 0.78rem; padding: 3px 7px; border-radius: 5px; font-weight: 600; }
        .badge-mark { background: #e0f2fe; color: #0369a1; font-size: 0.75rem; padding: 3px 8px; border-radius: 999px; font-weight: 600; }
        .badge-co { background: #f1f5f9; color: #334155; font-size: 0.75rem; padding: 3px 8px; border-radius: 999px; }
        .badge-special { background: #fef3c7; color: #92400e; font-size: 0.7rem; padding: 2px 6px; border-radius: 4px; font-weight: 700; }
        .badge-rush { background: #fee2e2; color: #991b1b; font-size: 0.7rem; padding: 2px 6px; border-radius: 4px; font-weight: 700; }
        .badge-success-soft { background: #dcfce7; color: #166534; font-size: 0.78rem; padding: 4px 9px; border-radius: 999px; font-weight: 600; }
        .badge-warning-soft { background: #fef9c3; color: #854d0e; font-size: 0.78rem; padding: 4px 9px; border-radius: 999px; font-weight: 600; }
        .badge-danger-soft { background: #fee2e2; color: #991b1b; font-size: 0.78rem; padding: 4px 9px; border-radius: 999px; font-weight: 600; }
        @media print { .sidebar, .no-print { display: none !important; } .main-content { margin-left: 0 !important; } }
    </style>
</head>
<body>

<div class="sidebar no-print">
    <div class="d-flex align-items-center gap-2 px-2 pb-3 mb-3 border-bottom">
        <i class="fa-solid fa-boxes-stacked text-primary fs-5"></i>
        <span class="fw-bold text-dark">Makati Inventory Hub</span>
    </div>
    <nav class="nav flex-column">
        <a class="nav-link <?php echo $tab === 'create' ? 'active' : ''; ?>" href="?tab=create"><i class="fa-solid fa-cart-plus"></i> Create Request</a>
        <a class="nav-link <?php echo $tab === 'queues' ? 'active' : ''; ?>" href="?tab=queues"><i class="fa-solid fa-hourglass-half"></i> Queues</a>
        <a class="nav-link <?php echo $tab === 'inventory' ? 'active' : ''; ?>" href="?tab=inventory"><i class="fa-solid fa-warehouse"></i> Inventory</a>
        <a class="nav-link <?php echo $tab === 'companies' ? 'active' : ''; ?>" href="?tab=companies"><i class="fa-solid fa-building"></i> Companies &amp; Customers</a>
        <a class="nav-link <?php echo $tab === 'tracking' ? 'active' : ''; ?>" href="?tab=tracking"><i class="fa-solid fa-truck-fast"></i> Tracking &amp; Receiving</a>
        <a class="nav-link <?php echo $tab === 'history' ? 'active' : ''; ?>" href="?tab=history"><i class="fa-solid fa-clock-rotate-left"></i> Request History</a>
        <a class="nav-link <?php echo $tab === 'queries' ? 'active' : ''; ?>" href="?tab=queries"><i class="fa-solid fa-magnifying-glass-chart"></i> Queries</a>
        <a class="nav-link <?php echo $tab === 'markings' ? 'active' : ''; ?>" href="?tab=markings"><i class="fa-solid fa-tags"></i> Markings Config</a>
        <hr class="my-2">
        <a class="nav-link text-primary" href="../index.php"><i class="fa-solid fa-arrow-left"></i> Main Hub Dashboard</a>
        <a class="nav-link text-danger" href="../logout.php"><i class="fa-solid fa-right-from-bracket"></i> Logout</a>
    </nav>
</div>

<div class="main-content">

    <!-- ALERT MESSAGES -->
    <?php if ($msg === 'success_request'): ?>
        <div class="alert alert-success alert-dismissible fade show border-0 bg-success bg-opacity-10 text-success py-2 px-3 small mb-3 no-print" role="alert">Request successfully logged and consolidated!<button type="button" class="btn-close btn-close-sm" data-bs-dismiss="alert"></button></div>
    <?php elseif ($msg === 'request_approved'): ?>
        <div class="alert alert-success alert-dismissible fade show border-0 bg-success bg-opacity-10 text-success py-2 px-3 small mb-3 no-print" role="alert">Queue request approved!<button type="button" class="btn-close btn-close-sm" data-bs-dismiss="alert"></button></div>
    <?php elseif ($msg === 'request_rejected'): ?>
        <div class="alert alert-warning alert-dismissible fade show border-0 bg-warning bg-opacity-10 text-warning py-2 px-3 small mb-3 no-print" role="alert">Queue request rejected with reason logged.<button type="button" class="btn-close btn-close-sm" data-bs-dismiss="alert"></button></div>
    <?php elseif ($msg === 'missing_reject_reason'): ?>
        <div class="alert alert-danger alert-dismissible fade show border-0 bg-danger bg-opacity-10 text-danger py-2 px-3 small mb-3 no-print" role="alert"><strong>Reason required:</strong> Please enter a reason before rejecting a request.<button type="button" class="btn-close btn-close-sm" data-bs-dismiss="alert"></button></div>
    <?php elseif ($msg === 'error_unauthorized'): ?>
        <div class="alert alert-danger alert-dismissible fade show border-0 bg-danger bg-opacity-10 text-danger py-2 px-3 small mb-3 no-print" role="alert"><strong>Access Restricted:</strong> Only <strong>Admin</strong> or <strong>Operations</strong> accounts can approve or reject queue requests.<button type="button" class="btn-close btn-close-sm" data-bs-dismiss="alert"></button></div>
    <?php elseif ($msg === 'import_success'): ?>
        <div class="alert alert-success alert-dismissible fade show border-0 bg-success bg-opacity-10 text-success py-2 px-3 small mb-3 no-print" role="alert"><strong>Import Complete:</strong> <?php echo e((string)($_SESSION['import_summary'] ?? 'Records imported.')); unset($_SESSION['import_summary']); ?><button type="button" class="btn-close btn-close-sm" data-bs-dismiss="alert"></button></div>
    <?php elseif ($msg === 'company_added'): ?>
        <div class="alert alert-success alert-dismissible fade show border-0 bg-success bg-opacity-10 text-success py-2 px-3 small mb-3 no-print" role="alert">Company / Customer successfully added!<button type="button" class="btn-close btn-close-sm" data-bs-dismiss="alert"></button></div>
    <?php elseif ($msg === 'item_added'): ?>
        <div class="alert alert-success alert-dismissible fade show border-0 bg-success bg-opacity-10 text-success py-2 px-3 small mb-3 no-print" role="alert">Inventory item successfully added!<button type="button" class="btn-close btn-close-sm" data-bs-dismiss="alert"></button></div>
    <?php elseif ($msg === 'error_duplicate'): ?>
        <div class="alert alert-warning alert-dismissible fade show border-0 bg-warning bg-opacity-10 text-warning py-2 px-3 small mb-3 no-print" role="alert">That company/customer name already exists.<button type="button" class="btn-close btn-close-sm" data-bs-dismiss="alert"></button></div>
    <?php elseif ($msg === 'error_wrong_columns'): ?>
        <div class="alert alert-warning alert-dismissible fade show border-0 bg-warning bg-opacity-10 text-warning py-2 px-3 small mb-3 no-print" role="alert"><strong>Column Mismatch:</strong> <?php echo e((string)($_SESSION['import_error_detail'] ?? 'Uploaded file headers do not match this import form.')); unset($_SESSION['import_error_detail']); ?><button type="button" class="btn-close btn-close-sm" data-bs-dismiss="alert"></button></div>
    <?php elseif ($msg === 'error_parser'): ?>
        <div class="alert alert-danger alert-dismissible fade show border-0 bg-danger bg-opacity-10 text-danger py-2 px-3 small mb-3 no-print" role="alert">
            <strong>File Parse Error:</strong>
            <?php if (!empty($_SESSION['import_error_detail'])): ?>
                <?php echo e((string)$_SESSION['import_error_detail']); unset($_SESSION['import_error_detail']); ?>
            <?php else: ?>
                Unable to read the uploaded file. Upload a valid <code>.csv</code> or <code>.xlsx</code> file.
            <?php endif; ?>
            <button type="button" class="btn-close btn-close-sm" data-bs-dismiss="alert"></button>
        </div>
    <?php elseif (strpos($msg, 'error_') === 0): ?>
        <div class="alert alert-danger alert-dismissible fade show border-0 bg-danger bg-opacity-10 text-danger py-2 px-3 small mb-3 no-print" role="alert">
            Could not save or import record.
            <?php if (!empty($_SESSION['import_error_detail'])): ?>
                <strong>Detail:</strong> <?php echo e((string)$_SESSION['import_error_detail']); unset($_SESSION['import_error_detail']); ?>
            <?php else: ?>
                Please check the file format and required fields.
            <?php endif; ?>
            <button type="button" class="btn-close btn-close-sm" data-bs-dismiss="alert"></button>
        </div>
    <?php elseif ($msg === 'shipping_accepted'): ?>
        <div class="alert alert-success alert-dismissible fade show border-0 bg-success bg-opacity-10 text-success py-2 px-3 small mb-3 no-print" role="alert">Shipment successfully received and stored with Manifesting Code!<button type="button" class="btn-close btn-close-sm" data-bs-dismiss="alert"></button></div>
    <?php elseif ($msg === 'missing_marking'): ?>
        <div class="alert alert-danger alert-dismissible fade show border-0 bg-danger bg-opacity-10 text-danger py-2 px-3 small mb-3 no-print" role="alert"><strong>Bawal i-push through!</strong> Kailangang pumili muna ng <strong>Marking</strong> bago i-submit ang request batch.<button type="button" class="btn-close btn-close-sm" data-bs-dismiss="alert"></button></div>
    <?php elseif ($msg === 'missing_care_of'): ?>
        <div class="alert alert-danger alert-dismissible fade show border-0 bg-danger bg-opacity-10 text-danger py-2 px-3 small mb-3 no-print" role="alert"><strong>Bawal i-push through!</strong> Kailangang may napili o nakalagay na "c/o" sa lahat ng item.<button type="button" class="btn-close btn-close-sm" data-bs-dismiss="alert"></button></div>
    <?php elseif ($msg === 'missing_item'): ?>
        <div class="alert alert-danger alert-dismissible fade show border-0 bg-danger bg-opacity-10 text-danger py-2 px-3 small mb-3 no-print" role="alert"><strong>Bawal i-push through!</strong> Kailangang may napiling Item sa lahat ng Standard items.<button type="button" class="btn-close btn-close-sm" data-bs-dismiss="alert"></button></div>
    <?php elseif ($msg === 'missing_special_details'): ?>
        <div class="alert alert-danger alert-dismissible fade show border-0 bg-danger bg-opacity-10 text-danger py-2 px-3 small mb-3 no-print" role="alert"><strong>Bawal i-push through!</strong> Kumpletuhin ang Material Name, Width, at Height ng Special Cut / Roll items.<button type="button" class="btn-close btn-close-sm" data-bs-dismiss="alert"></button></div>
    <?php elseif ($msg === 'invalid_qty'): ?>
        <div class="alert alert-danger alert-dismissible fade show border-0 bg-danger bg-opacity-10 text-danger py-2 px-3 small mb-3 no-print" role="alert"><strong>Bawal i-push through!</strong> Dapat mas mataas sa 0 ang Quantity.<button type="button" class="btn-close btn-close-sm" data-bs-dismiss="alert"></button></div>
    <?php elseif ($msg === 'validation_failed' || $msg === 'empty_request'): ?>
        <div class="alert alert-warning alert-dismissible fade show border-0 bg-warning bg-opacity-10 text-warning py-2 px-3 small mb-3 no-print" role="alert">Please fill in all required fields / valid codes (including batch marking).<button type="button" class="btn-close btn-close-sm" data-bs-dismiss="alert"></button></div>
    <?php elseif (strpos($msg, 'added') !== false || strpos($msg, 'updated') !== false || strpos($msg, 'deleted') !== false): ?>
        <div class="alert alert-success alert-dismissible fade show border-0 bg-success bg-opacity-10 text-success py-2 px-3 small mb-3 no-print" role="alert">Configuration successfully saved!<button type="button" class="btn-close btn-close-sm" data-bs-dismiss="alert"></button></div>
    <?php endif; ?>

    <?php if ($tab === 'create'): ?>
        <h2 class="fw-bold"><i class="fa-solid fa-cart-plus text-primary"></i> Create Consolidated Request</h2>
        <div class="card p-4">
            <form method="POST" id="requestForm" onsubmit="return validateForm(event)">
                <input type="hidden" name="action" value="submit_bulk_request">
                <input type="hidden" name="csrf_token" value="<?php echo e($_SESSION['csrf_token'] ?? ''); ?>">

                <div class="row g-3 mb-3">
                    <div class="col-md-6">
                        <label class="form-label">Company Master File <span class="text-danger">*</span></label>
                        <select name="company_id" id="company_select" class="form-select">
                            <option value="" disabled selected>-- Select Existing Company --</option>
                            <?php foreach ($companies_list as $comp): ?>
                                <option value="<?php echo (int)$comp['id']; ?>"><?php echo e((string)$comp['company_name']); ?></option>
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
                        <input type="date" name="target_date" id="target_date_input" class="form-control" value="<?php echo e(date('Y-m-d')); ?>" required>
                    </div>
                </div>

                <hr class="text-muted my-3">

                <div class="d-flex justify-content-between align-items-center mb-2">
                    <label class="form-label mb-0 fw-semibold">Items to Request</label>
                    <div class="dropdown">
                        <input type="hidden" name="global_marking" id="global_marking_input" value="" required>
                        <button class="btn btn-sm btn-outline-primary dropdown-toggle fw-semibold" type="button" id="markingDropdownBtn" data-bs-toggle="dropdown" aria-expanded="false">
                            <i class="fa-solid fa-tags"></i> <span id="selectedMarkingLabel">Select Batch Marking *</span>
                        </button>
                        <ul class="dropdown-menu dropdown-menu-end shadow-sm" aria-labelledby="markingDropdownBtn">
                            <li><h6 class="dropdown-header">Choose Request Marking:</h6></li>
                            <?php foreach ($markings_list as $mk): ?>
                                <li><a class="dropdown-item marking-option" href="#" data-value="<?php echo e((string)$mk['name']); ?>"><i class="fa-solid fa-tag text-muted me-2"></i> <?php echo e((string)$mk['name']); ?></a></li>
                            <?php endforeach; ?>
                        </ul>
                    </div>
                </div>

                <div id="markingErrorMsg" class="text-danger small mb-2 fw-semibold" style="display:none;">
                    <i class="fa-solid fa-triangle-exclamation"></i> Kailangan mong pumili ng Marking bago i-submit ang request!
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
                                <select name="item_ids[]" class="form-select">
                                    <option value="" disabled selected>-- Select Item --</option>
                                    <?php foreach ($items as $i): ?>
                                        <option value="<?php echo (int)$i['id']; ?>"><?php echo e((string)$i['item_name']); ?></option>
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
                            </div>

                            <div class="col-md-4">
                                <label class="text-muted" style="font-size:0.75rem;">c/o Account (Automatic)</label>
                                <input type="text" name="care_ofs_text[]" class="form-control" value="<?php echo e((string)($_SESSION['name'] ?? $_SESSION['full_name'] ?? 'Makati User')); ?>" readonly style="background-color: #f8fafc; font-weight: 600; color: #0369a1;">
                            </div>

                            <div class="col-md-1">
                                <label class="text-muted" style="font-size:0.75rem;">Qty <span class="text-danger">*</span></label>
                                <input type="number" name="quantities[]" class="form-control text-center px-1" min="1" value="1" required>
                            </div>

                            <div class="col-md-1 text-end pt-4">
                                <button type="button" class="btn btn-outline-danger remove-row w-100" style="padding: 8px;" disabled><i class="fa-solid fa-trash"></i></button>
                            </div>
                        </div>
                    </div>
                </div>

                <button type="button" id="add-item-btn" class="btn btn-outline-secondary mb-3"><i class="fa-solid fa-plus"></i> Add Another Item</button>
                <div><button type="submit" id="submitBtn" class="btn btn-primary fw-semibold px-4 py-2">Submit Request Batch</button></div>
            </form>
        </div>

    <?php elseif ($tab === 'queues'): ?>
        <div class="d-flex justify-content-between align-items-center mb-3">
            <h2 class="fw-bold mb-0"><i class="fa-solid fa-hourglass-half text-primary"></i> Pending Queues</h2>
            <?php if (!$canManageQueues): ?>
                <span class="badge bg-secondary bg-opacity-10 text-secondary border px-3 py-2">Approvals require Admin or Operations role</span>
            <?php endif; ?>
        </div>
        <div class="card p-4">
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0">
                    <thead>
                        <tr>
                            <th>Req ID</th>
                            <th>Company</th>
                            <th>Requested Item &amp; Details</th>
                            <th>Marking</th>
                            <th>c/o Person</th>
                            <th>Qty</th>
                            <th>Status</th>
                            <th>Date Filed</th>
                            <th class="text-end">Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($queues_data)): ?>
                            <tr><td colspan="9" class="text-center text-muted py-4">No pending requests in the queue.</td></tr>
                        <?php else: ?>
                            <?php foreach ($queues_data as $q): ?>
                                <tr>
                                    <td><code>#<?php echo (int)$q['id']; ?></code></td>
                                    <td><strong><?php echo e((string)($q['company_name'] ?? 'N/A')); ?></strong></td>
                                    <td>
                                        <strong><?php echo e((string)($q['item_name'] ?? '')); ?></strong>
                                        <?php if (($q['request_type'] ?? '') === 'SPECIAL'): ?>
                                            <br><span class="badge-special">SPECIAL</span> <small class="text-muted"><?php echo e((string)($q['width'] ?? '')); ?>x<?php echo e((string)($q['height'] ?? '')); ?> <?php echo e((string)($q['unit'] ?? '')); ?></small>
                                        <?php else: ?>
                                            <br><small class="text-muted"><code><?php echo e((string)($q['sku'] ?? 'N/A')); ?></code></small>
                                        <?php endif; ?>
                                    </td>
                                    <td><?php if (!empty($q['marking'])): ?><span class="badge-mark"><?php echo e((string)$q['marking']); ?></span><?php else: ?><small class="text-muted">-</small><?php endif; ?></td>
                                    <td><?php if (!empty($q['care_of'])): ?><span class="badge-co">c/o <?php echo e((string)$q['care_of']); ?></span><?php else: ?><small class="text-muted">-</small><?php endif; ?></td>
                                    <td><?php echo number_format((int)$q['quantity']); ?></td>
                                    <td><span class="badge-warning-soft">Pending</span></td>
                                    <td><small class="text-muted"><?php echo !empty($q['created_at']) ? date('M d, Y', strtotime((string)$q['created_at'])) : 'N/A'; ?></small></td>
                                    <td class="text-end text-nowrap">
                                        <?php if ($canManageQueues): ?>
                                            <form method="POST" action="?tab=queues" class="d-inline">
                                                <input type="hidden" name="action" value="approve_request">
                                                <input type="hidden" name="req_id" value="<?php echo (int)$q['id']; ?>">
                                                <button type="submit" class="btn btn-sm btn-success py-1 px-2" onclick="return confirm('Approve request #<?php echo (int)$q['id']; ?>?')">Approve</button>
                                            </form>
                                            <button type="button" class="btn btn-sm btn-outline-danger py-1 px-2" onclick="openRejectModal(<?php echo (int)$q['id']; ?>)">Reject</button>
                                        <?php else: ?>
                                            <small class="text-muted">View only</small>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>

        <div class="modal fade" id="rejectQueueModal" tabindex="-1" aria-hidden="true">
            <div class="modal-dialog modal-dialog-centered">
                <div class="modal-content">
                    <form method="POST" action="?tab=queues" onsubmit="return validateRejectForm(event)">
                        <input type="hidden" name="action" value="reject_request">
                        <input type="hidden" name="req_id" id="reject_req_id">
                        <div class="modal-header">
                            <h5 class="modal-title fs-5 fw-bold text-danger"><i class="fa-solid fa-circle-xmark"></i> Reject Request</h5>
                            <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                        </div>
                        <div class="modal-body">
                            <label for="rejection_reason_input" class="form-label">Reason for Rejection <span class="text-danger">*</span></label>
                            <textarea name="rejection_reason" id="rejection_reason_input" rows="3" class="form-control" placeholder="State why this request is being rejected..." required></textarea>
                            <div id="rejectReasonError" class="text-danger small mt-1 fw-semibold" style="display:none;">
                                Please provide a reason before rejecting this request.
                            </div>
                        </div>
                        <div class="modal-footer">
                            <button type="button" class="btn btn-secondary px-4" data-bs-dismiss="modal">Cancel</button>
                            <button type="submit" class="btn btn-danger px-4">Confirm Reject</button>
                        </div>
                    </form>
                </div>
            </div>
        </div>

    <?php elseif ($tab === 'inventory'): ?>
        <h2 class="fw-bold"><i class="fa-solid fa-warehouse text-primary"></i> Approved Item Catalog (Bicutan Origin)</h2>

        <div class="row g-4 mb-3">
            <div class="col-md-6">
                <div class="card p-3 h-100">
                    <h6 class="fw-bold mb-2">Add Single Inventory Item</h6>
                    <form method="POST" action="?tab=inventory" class="row g-2">
                        <input type="hidden" name="catalog_action" value="add_inventory_item">
                        <div class="col-md-6">
                            <input type="text" name="item_description" class="form-control form-control-sm" placeholder="Item Description *" required>
                        </div>
                        <div class="col-md-3">
                            <input type="number" name="quantity" class="form-control form-control-sm" min="0" value="0" placeholder="Qty">
                        </div>
                        <div class="col-md-3 d-grid">
                            <button type="submit" class="btn btn-sm btn-primary">Add Item</button>
                        </div>
                    </form>
                </div>
            </div>
            <div class="col-md-6">
                <div class="card p-3 h-100">
                    <h6 class="fw-bold mb-2">Import Inventory Items (.csv / .xlsx)</h6>
                    <form method="POST" action="?tab=inventory" enctype="multipart/form-data" class="row g-2">
                        <input type="hidden" name="catalog_action" value="import_inventory_file">
                        <div class="col-md-6">
                            <input type="file" name="inventory_import_file" class="form-control form-control-sm" accept=".csv,.xlsx,.xls,.txt" required>
                        </div>
                        <div class="col-md-3">
                            <input type="number" name="default_qty" class="form-control form-control-sm" min="0" value="0" placeholder="Default Qty">
                        </div>
                        <div class="col-md-3 d-grid">
                            <button type="submit" class="btn btn-sm btn-success">Import</button>
                        </div>
                    </form>
                </div>
            </div>
        </div>

        <div class="card p-3 mb-3">
            <form method="GET" class="row g-2 align-items-center">
                <input type="hidden" name="tab" value="inventory">
                <div class="col-md-10"><input type="text" name="q" class="form-control" placeholder="Search items..." value="<?php echo e($search_query); ?>"></div>
                <div class="col-md-2 d-grid"><button type="submit" class="btn btn-primary">Search</button></div>
            </form>
        </div>

        <div class="card p-4">
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0">
                    <thead><tr><th>SKU</th><th>Item Name</th><th>Company Record</th><th class="text-center">Qty</th><th>Status</th></tr></thead>
                    <tbody>
                        <?php if (empty($approved_inventory)): ?>
                            <tr><td colspan="5" class="text-center text-muted py-4">No inventory items found.</td></tr>
                        <?php else: ?>
                            <?php foreach ($approved_inventory as $inv): ?>
                                <tr>
                                    <td><span class="bic-badge"><?php echo e((string)($inv['sku'] ?? 'N/A')); ?></span></td>
                                    <td><strong><?php echo e((string)($inv['item_name'] ?? '')); ?></strong></td>
                                    <td><span class="badge bg-light text-secondary border"><?php echo e((string)($inv['company'] ?? 'Triplex Master')); ?></span></td>
                                    <td class="text-center"><span class="badge bg-secondary bg-opacity-10 text-secondary"><?php echo (int)($inv['quantity'] ?? 0); ?></span></td>
                                    <td><span class="badge-success-soft"><i class="fa-solid fa-check-circle"></i> <?php echo e((string)($inv['approval_status'] ?? 'Approved')); ?></span></td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
            <?php if ($total_inventory_pages > 1): ?>
                <nav class="mt-3"><ul class="pagination pagination-sm justify-content-center mb-0">
                    <?php for ($i = 1; $i <= $total_inventory_pages; $i++): ?>
                        <li class="page-item <?php echo ($page_inventory === $i) ? 'active' : ''; ?>"><a class="page-link" href="?tab=inventory&q=<?php echo urlencode($search_query); ?>&p_inv=<?php echo $i; ?>"><?php echo $i; ?></a></li>
                    <?php endfor; ?>
                </ul></nav>
            <?php endif; ?>
        </div>

    <?php elseif ($tab === 'companies'): ?>
        <h2 class="fw-bold"><i class="fa-solid fa-building text-primary"></i> Companies &amp; Customers</h2>

        <div class="row g-4 mb-4">
            <div class="col-md-6">
                <div class="card p-4 h-100">
                    <h5 class="fw-bold mb-3">Add Single Company / Customer</h5>
                    <form method="POST" action="?tab=companies">
                        <input type="hidden" name="catalog_action" value="add_company_customer">
                        <div class="mb-3">
                            <label class="form-label">Customer / Company Name <span class="text-danger">*</span></label>
                            <input type="text" name="company_name" class="form-control" required>
                        </div>
                        <div class="mb-3">
                            <label class="form-label">External Customer ID (Optional)</label>
                            <input type="number" name="external_customer_id" class="form-control">
                        </div>
                        <button type="submit" class="btn btn-primary">Save Company / Customer</button>
                    </form>
                </div>
            </div>

            <div class="col-md-6">
                <div class="card p-4 h-100">
                    <h5 class="fw-bold mb-3">Import Companies / Customers (.csv / .xlsx)</h5>
                    <form method="POST" action="?tab=companies" enctype="multipart/form-data">
                        <input type="hidden" name="catalog_action" value="import_company_customer">
                        <div class="mb-3">
                            <label class="form-label">Spreadsheet File <span class="text-danger">*</span></label>
                            <input type="file" name="company_customer_file" class="form-control" accept=".csv,.xlsx,.xls,.txt" required>
                        </div>
                        <button type="submit" class="btn btn-success">Import File</button>
                    </form>
                </div>
            </div>
        </div>

        <div class="card p-4">
            <h5 class="fw-bold mb-3">Saved Companies &amp; Customers (<?php echo count($companies_list); ?>)</h5>
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0">
                    <thead><tr><th>ID</th><th>Ext ID</th><th>Company / Customer Name</th></tr></thead>
                    <tbody>
                        <?php if (empty($companies_list)): ?>
                            <tr><td colspan="3" class="text-center text-muted py-4">No companies or customers found.</td></tr>
                        <?php else: ?>
                            <?php foreach ($companies_list as $comp): ?>
                                <tr>
                                    <td><code>#<?php echo (int)$comp['id']; ?></code></td>
                                    <td><?php echo !empty($comp['external_customer_id']) ? (int)$comp['external_customer_id'] : '-'; ?></td>
                                    <td><strong><?php echo e((string)$comp['company_name']); ?></strong></td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>

    <?php elseif ($tab === 'tracking'): ?>
        <?php
        $leftStmt = $pdo->query("
            SELECT r.*, c.company_name, COALESCE(i.item_name, r.paper_item_name, 'Special Cut') AS item_name
            FROM dbo.stock_requests r
            LEFT JOIN dbo.companies c ON r.company_id = c.id
            LEFT JOIN dbo.items i ON r.item_id = i.id
            WHERE r.status IN ('Approved', 'Shipped', 'Shipping Already Accepted')
              AND (r.receiving_status IS NULL OR r.receiving_status <> 'Manifested')
            ORDER BY
                CASE r.priority
                    WHEN 'Rush' THEN 1
                    WHEN '2-3 Days' THEN 2
                    WHEN 'Willing to Wait' THEN 3
                    ELSE 4
                END,
                r.updated_at DESC
        ");
        $incoming_items = $leftStmt ? $leftStmt->fetchAll(PDO::FETCH_ASSOC) : [];

        $rightStmt = $pdo->query("
            SELECT r.*, c.company_name, COALESCE(i.item_name, r.paper_item_name, 'Special Cut') AS item_name
            FROM dbo.stock_requests r
            LEFT JOIN dbo.companies c ON r.company_id = c.id
            LEFT JOIN dbo.items i ON r.item_id = i.id
            WHERE r.receiving_status = 'Manifested' OR r.status = 'Completed'
            ORDER BY r.received_at DESC, r.updated_at DESC
        ");
        $manifested_items = $rightStmt ? $rightStmt->fetchAll(PDO::FETCH_ASSOC) : [];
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
                            <thead>
                                <tr>
                                    <th>Tracking ID</th>
                                    <th>Company</th>
                                    <th>Item &amp; Marking</th>
                                    <th class="text-center">Qty</th>
                                    <th>Status</th>
                                    <th class="text-end">Action</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (empty($incoming_items)): ?>
                                    <tr><td colspan="6" class="text-center text-muted py-4">No incoming shipments waiting.</td></tr>
                                <?php else: ?>
                                    <?php foreach ($incoming_items as $inc): ?>
                                        <tr>
                                            <td><code>#TRK-<?php echo (int)$inc['id']; ?></code></td>
                                            <td><strong><?php echo e((string)($inc['company_name'] ?? 'N/A')); ?></strong></td>
                                            <td>
                                                <div class="fw-semibold text-dark"><?php echo e((string)($inc['item_name'] ?? '')); ?></div>
                                                <div>
                                                    <?php if (!empty($inc['marking'])): ?><span class="badge-mark"><?php echo e((string)$inc['marking']); ?></span><?php endif; ?>
                                                    <?php if (($inc['priority'] ?? '') === 'Rush'): ?>
                                                        <span class="badge-rush">Rush</span>
                                                    <?php endif; ?>
                                                </div>
                                            </td>
                                            <td class="text-center"><strong><?php echo number_format((int)$inc['quantity']); ?></strong></td>
                                            <td>
                                                <?php if (($inc['status'] ?? '') === 'Shipped'): ?>
                                                    <span class="badge bg-primary bg-opacity-10 text-primary border border-primary py-1 px-2" style="font-size: 0.72rem;">Shipped</span>
                                                <?php elseif (($inc['status'] ?? '') === 'Approved'): ?>
                                                    <span class="badge bg-success bg-opacity-10 text-success border border-success py-1 px-2" style="font-size: 0.72rem;">Approved</span>
                                                <?php else: ?>
                                                    <span class="badge bg-warning bg-opacity-10 text-warning border border-warning py-1 px-2" style="font-size: 0.72rem;">Accepted</span>
                                                <?php endif; ?>
                                            </td>
                                            <td class="text-end">
                                                <button type="button" class="btn btn-sm btn-success py-1 px-3 fw-semibold" onclick="openReceiveModal(<?php echo (int)$inc['id']; ?>)">
                                                    Receive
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

            <div class="col-xl-6">
                <div class="card p-4 h-100 shadow-sm">
                    <div class="d-flex justify-content-between align-items-center mb-3 pb-2 border-bottom">
                        <h5 class="fw-bold text-success mb-0"><i class="fa-solid fa-clipboard-check"></i> Completed</h5>
                        <span class="badge bg-success bg-opacity-10 text-success border border-success px-2 py-1"><?php echo count($manifested_items); ?> Done</span>
                    </div>
                    <div class="table-responsive">
                        <table class="table table-hover align-middle mb-0">
                            <thead>
                                <tr>
                                    <th>Manifest ID</th>
                                    <th>Item Name</th>
                                    <th>Company</th>
                                    <th class="text-center">Qty</th>
                                    <th>Date/Time (PH Time)</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (empty($manifested_items)): ?>
                                    <tr><td colspan="5" class="text-center text-muted py-4">No manifested items yet.</td></tr>
                                <?php else: ?>
                                    <?php foreach ($manifested_items as $man): ?>
                                        <tr>
                                            <td><code class="text-success fw-bold"><?php echo e((string)($man['manifesting_code'] ?? 'N/A')); ?></code></td>
                                            <td><strong><?php echo e((string)($man['item_name'] ?? '')); ?></strong></td>
                                            <td><?php echo e((string)($man['company_name'] ?? 'N/A')); ?></td>
                                            <td class="text-center"><strong><?php echo number_format((int)$man['quantity']); ?></strong></td>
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
                        <input type="hidden" name="action" value="confirm_receiving">
                        <input type="hidden" name="req_id" id="modal_req_id">
                        <div class="modal-header">
                            <h5 class="modal-title fs-5 fw-bold"><i class="fa-solid fa-barcode text-primary"></i> Enter Manifest ID</h5>
                            <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                        </div>
                        <div class="modal-body">
                            <p class="text-muted mb-3">Please enter the valid <strong>Manifest ID</strong> to officially accept and store this item:</p>
                            <div class="mb-2">
                                <label class="form-label">Manifest ID <span class="text-danger">*</span></label>
                                <input type="text" name="manifesting_code" class="form-control" placeholder="e.g. MAN-2026-XYZ" required>
                            </div>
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
            <h2 class="fw-bold mb-0"><i class="fa-solid fa-clock-rotate-left text-primary"></i> Request History by Company</h2>
            <button type="button" class="btn btn-outline-secondary btn-sm no-print" onclick="window.print()"><i class="fa-solid fa-print"></i> Print</button>
        </div>

        <?php if ($view_company_id): ?>
            <div class="card p-4 mb-3 border-primary">
                <div class="d-flex justify-content-between align-items-center mb-3">
                    <div>
                        <h5 class="fw-bold text-primary mb-0"><i class="fa-solid fa-building"></i> Company: <?php echo e($target_company_name); ?></h5>
                        <small class="text-muted">Showing history line items.</small>
                    </div>
                    <a href="?tab=history" class="btn btn-outline-primary btn-sm px-3"><i class="fa-solid fa-arrow-left"></i> Back</a>
                </div>
                <div class="table-responsive">
                    <table class="table table-hover align-middle mt-2 mb-0">
                        <thead><tr><th>Req ID</th><th>Batch Ref</th><th>Item Details</th><th>Marking</th><th>c/o</th><th>Qty</th><th>Status</th><th>Date</th></tr></thead>
                        <tbody>
                            <?php if (empty($company_orders)): ?>
                                <tr><td colspan="8" class="text-center text-muted py-4">No orders found.</td></tr>
                            <?php else: ?>
                                <?php foreach ($company_orders as $ord): ?>
                                    <tr>
                                        <td><code>#<?php echo (int)$ord['id']; ?></code></td>
                                        <td><span class="bic-badge"><?php echo e((string)($ord['batch_reference'] ?? 'N/A')); ?></span></td>
                                        <td><strong><?php echo e((string)($ord['item_name'] ?? '')); ?></strong></td>
                                        <td><?php if (!empty($ord['marking'])): ?><span class="badge-mark"><?php echo e((string)$ord['marking']); ?></span><?php endif; ?></td>
                                        <td><?php if (!empty($ord['care_of'])): ?><span class="badge-co">c/o <?php echo e((string)$ord['care_of']); ?></span><?php endif; ?></td>
                                        <td><strong><?php echo number_format((int)$ord['quantity']); ?></strong></td>
                                        <td>
                                            <?php if (in_array($ord['status'] ?? '', ['Approved', 'Shipped', 'Completed'], true)): ?><span class="badge-success-soft">Done</span>
                                            <?php elseif (($ord['status'] ?? '') === 'Rejected'): ?>
                                                <span class="badge-danger-soft">Rejected</span>
                                                <?php if (!empty($ord['rejection_reason'])): ?>
                                                    <br><small class="text-danger"><?php echo e((string)$ord['rejection_reason']); ?></small>
                                                <?php endif; ?>
                                            <?php else: ?><span class="badge-warning-soft">Pending</span><?php endif; ?>
                                        </td>
                                        <td><small class="text-muted"><?php echo !empty($ord['created_at']) ? date('M d, Y', strtotime((string)$ord['created_at'])) : 'N/A'; ?></small></td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        <?php else: ?>
            <div class="card p-3 mb-3 no-print">
                <form method="GET" class="row g-2 align-items-center">
                    <input type="hidden" name="tab" value="history">
                    <div class="col-md-10"><input type="text" name="h_search" class="form-control" placeholder="Search company name..." value="<?php echo e($history_search); ?>"></div>
                    <div class="col-md-2 d-grid"><button type="submit" class="btn btn-primary">Filter</button></div>
                </form>
            </div>
            <div class="card p-4">
                <div class="table-responsive">
                    <table class="table table-hover align-middle mb-0">
                        <thead><tr><th>Company Name</th><th class="text-center">Total Requests</th><th class="text-center">Total Qty</th><th>Latest Order</th><th style="width:120px;" class="no-print">Action</th></tr></thead>
                        <tbody>
                            <?php if (empty($history_companies)): ?>
                                <tr><td colspan="5" class="text-center text-muted py-4">No history found.</td></tr>
                            <?php else: ?>
                                <?php foreach ($history_companies as $hc): ?>
                                    <tr>
                                        <td><strong><?php echo e((string)$hc['company_name']); ?></strong></td>
                                        <td class="text-center"><span class="badge bg-secondary bg-opacity-10 text-secondary"><?php echo (int)$hc['total_requests']; ?></span></td>
                                        <td class="text-center"><span class="badge bg-primary bg-opacity-10 text-primary fw-semibold"><?php echo number_format((int)$hc['total_quantity']); ?></span></td>
                                        <td><small class="text-muted"><?php echo !empty($hc['latest_request']) ? date('M d, Y h:i A', strtotime((string)$hc['latest_request'])) : 'N/A'; ?></small></td>
                                        <td class="no-print"><a href="?tab=history&view_company=<?php echo (int)$hc['id']; ?>" class="btn btn-sm btn-outline-primary px-3"><i class="fa-solid fa-eye"></i> View</a></td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        <?php endif; ?>

    <?php elseif ($tab === 'queries'): ?>
        <h2 class="fw-bold"><i class="fa-solid fa-magnifying-glass-chart text-primary"></i> Companies &amp; Queries</h2>
        <div class="card p-4 mb-3">
            <form method="GET" class="row g-3 align-items-end">
                <input type="hidden" name="tab" value="queries">
                <div class="col-md-3">
                    <label class="form-label">Company Filter</label>
                    <select name="q_company" class="form-select">
                        <option value="">All Companies</option>
                        <?php foreach ($companies_list as $comp): ?>
                            <option value="<?php echo (int)$comp['id']; ?>" <?php echo ($q_company === (string)$comp['id']) ? 'selected' : ''; ?>><?php echo e((string)$comp['company_name']); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-2">
                    <label class="form-label">Start Date</label>
                    <input type="date" name="q_start" class="form-control" value="<?php echo e($q_start); ?>">
                </div>
                <div class="col-md-2">
                    <label class="form-label">End Date</label>
                    <input type="date" name="q_end" class="form-control" value="<?php echo e($q_end); ?>">
                </div>
                <div class="col-md-2">
                    <label class="form-label">Keywords</label>
                    <input type="text" name="q_search" class="form-control" placeholder="Search..." value="<?php echo e($q_search); ?>">
                </div>
                <div class="col-md-2">
                    <label class="form-label">Status</label>
                    <select name="q_status" class="form-select">
                        <option value="">All</option>
                        <option value="Pending" <?php echo ($q_status === 'Pending') ? 'selected' : ''; ?>>Pending</option>
                        <option value="Approved" <?php echo ($q_status === 'Approved') ? 'selected' : ''; ?>>Approved</option>
                        <option value="Completed" <?php echo ($q_status === 'Completed') ? 'selected' : ''; ?>>Completed</option>
                        <option value="Rejected" <?php echo ($q_status === 'Rejected') ? 'selected' : ''; ?>>Rejected</option>
                    </select>
                </div>
                <div class="col-md-1 d-grid">
                    <button type="submit" class="btn btn-primary"><i class="fa-solid fa-filter"></i></button>
                </div>
            </form>
        </div>

        <div class="card p-4">
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0">
                    <thead><tr><th>Req ID</th><th>Company</th><th>Item Details</th><th>Marking</th><th>c/o</th><th>Qty</th><th>Status</th><th>Date</th></tr></thead>
                    <tbody>
                        <?php if (empty($query_results)): ?>
                            <tr><td colspan="8" class="text-center text-muted py-4">No data matches filters.</td></tr>
                        <?php else: ?>
                            <?php foreach ($query_results as $qr): ?>
                                <tr>
                                    <td><code>#<?php echo (int)$qr['id']; ?></code></td>
                                    <td><strong><?php echo e((string)($qr['company_name'] ?? 'N/A')); ?></strong></td>
                                    <td><strong><?php echo e((string)($qr['item_name'] ?? '')); ?></strong></td>
                                    <td><?php if (!empty($qr['marking'])): ?><span class="badge-mark"><?php echo e((string)$qr['marking']); ?></span><?php endif; ?></td>
                                    <td><?php if (!empty($qr['care_of'])): ?><span class="badge-co">c/o <?php echo e((string)$qr['care_of']); ?></span><?php endif; ?></td>
                                    <td><?php echo number_format((int)$qr['quantity']); ?></td>
                                    <td>
                                        <?php if (in_array($qr['status'] ?? '', ['Approved', 'Shipped', 'Completed'], true)): ?><span class="badge-success-soft"><?php echo e((string)$qr['status']); ?></span>
                                        <?php elseif (($qr['status'] ?? '') === 'Rejected'): ?>
                                            <span class="badge-danger-soft"><?php echo e((string)$qr['status']); ?></span>
                                            <?php if (!empty($qr['rejection_reason'])): ?>
                                                <br><small class="text-danger"><?php echo e((string)$qr['rejection_reason']); ?></small>
                                            <?php endif; ?>
                                        <?php else: ?><span class="badge-warning-soft"><?php echo e((string)$qr['status']); ?></span><?php endif; ?>
                                    </td>
                                    <td><small class="text-muted"><?php echo !empty($qr['created_at']) ? date('M d, Y', strtotime((string)$qr['created_at'])) : 'N/A'; ?></small></td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>

    <?php elseif ($tab === 'markings'): ?>
        <h2 class="fw-bold"><i class="fa-solid fa-tags text-primary"></i> Markings &amp; Salespersons Config</h2>
        <div class="row g-4">
            <div class="col-md-6">
                <div class="card p-4 mb-3">
                    <form action="?tab=markings" method="POST">
                        <input type="hidden" name="action" value="add_marking">
                        <label class="form-label">Add New Marking Tag</label>
                        <div class="input-group">
                            <input type="text" name="marking_name" class="form-control" placeholder="e.g. Jumbo Roll, Deliver" required>
                            <button type="submit" class="btn btn-primary px-4">Add</button>
                        </div>
                    </form>
                </div>
                <div class="card p-4">
                    <h5 class="fw-bold mb-3 text-secondary" style="font-size:0.95rem;">Existing Markings</h5>
                    <table class="table table-hover align-middle mb-0">
                        <thead><tr><th>Marking Name</th><th style="width:100px;" class="text-center">Action</th></tr></thead>
                        <tbody>
                            <?php foreach ($markings_list as $mk): ?>
                                <tr>
                                    <td><span class="badge-mark"><?php echo e((string)$mk['name']); ?></span></td>
                                    <td class="text-center">
                                        <button type="button" class="btn btn-sm btn-outline-primary px-2" onclick="openEditMarkingModal(<?php echo (int)$mk['id']; ?>, '<?php echo e((string)$mk['name']); ?>')"><i class="fa-solid fa-pen"></i></button>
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
                        <input type="hidden" name="action" value="add_salesperson">
                        <label class="form-label">Add Salesperson / Account Person</label>
                        <div class="input-group">
                            <input type="text" name="salesperson_name" class="form-control" placeholder="e.g. Juan Dela Cruz" required>
                            <button type="submit" class="btn btn-primary px-4">Add</button>
                        </div>
                    </form>
                </div>
                <div class="card p-4">
                    <h5 class="fw-bold mb-3 text-secondary" style="font-size:0.95rem;">Configured Account Persons</h5>
                    <table class="table table-hover align-middle mb-0">
                        <thead><tr><th>Person Name</th><th style="width:100px;" class="text-center">Action</th></tr></thead>
                        <tbody>
                            <?php if (empty($salesperson_list)): ?>
                                <tr><td colspan="2" class="text-muted text-center py-3">No names yet.</td></tr>
                            <?php else: ?>
                                <?php foreach ($salesperson_list as $sp): ?>
                                    <tr>
                                        <td><span class="badge-co">c/o <?php echo e((string)$sp['name']); ?></span></td>
                                        <td class="text-center">
                                            <button type="button" class="btn btn-sm btn-outline-primary px-2" onclick="openEditSalesModal(<?php echo (int)$sp['id']; ?>, '<?php echo e((string)$sp['name']); ?>')"><i class="fa-solid fa-pen"></i></button>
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
                        <input type="hidden" name="action" value="edit_marking">
                        <input type="hidden" name="marking_id" id="edit_marking_id">
                        <div class="modal-header">
                            <h5 class="modal-title fs-5 fw-bold">Edit Marking Tag</h5>
                            <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                        </div>
                        <div class="modal-body">
                            <label class="form-label">Marking Name</label>
                            <input type="text" name="marking_name" id="edit_marking_name" class="form-control" required>
                        </div>
                        <div class="modal-footer">
                            <button type="button" class="btn btn-secondary px-4" data-bs-dismiss="modal">Cancel</button>
                            <button type="submit" class="btn btn-primary px-4">Save</button>
                        </div>
                    </form>
                </div>
            </div>
        </div>

        <div class="modal fade" id="editSalesModal" tabindex="-1" aria-hidden="true">
            <div class="modal-dialog modal-dialog-centered">
                <div class="modal-content">
                    <form action="?tab=markings" method="POST">
                        <input type="hidden" name="action" value="edit_salesperson">
                        <input type="hidden" name="salesperson_id" id="edit_salesperson_id">
                        <div class="modal-header">
                            <h5 class="modal-title fs-5 fw-bold">Edit Salesperson Name</h5>
                            <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                        </div>
                        <div class="modal-body">
                            <label class="form-label">Name</label>
                            <input type="text" name="salesperson_name" id="edit_salesperson_name" class="form-control" required>
                        </div>
                        <div class="modal-footer">
                            <button type="button" class="btn btn-secondary px-4" data-bs-dismiss="modal">Cancel</button>
                            <button type="submit" class="btn btn-primary px-4">Save</button>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    <?php endif; ?>

</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script>
document.querySelectorAll('.marking-option').forEach(function (el) {
    el.addEventListener('click', function (e) {
        e.preventDefault();
        var val = this.getAttribute('data-value') || '';
        document.getElementById('global_marking_input').value = val;
        document.getElementById('selectedMarkingLabel').textContent = val;
        var err = document.getElementById('markingErrorMsg');
        if (err) err.style.display = 'none';
    });
});

function bindRowEvents(row) {
    var typeSel = row.querySelector('.req-type-select');
    var stdDiv  = row.querySelector('.standard-fields');
    var spcDiv  = row.querySelector('.special-fields');
    if (typeSel && stdDiv && spcDiv) {
        typeSel.addEventListener('change', function () {
            if (this.value === 'SPECIAL') {
                stdDiv.style.display = 'none';
                spcDiv.style.display = '';
            } else {
                stdDiv.style.display = '';
                spcDiv.style.display = 'none';
            }
        });
    }
    var remBtn = row.querySelector('.remove-row');
    if (remBtn) {
        remBtn.addEventListener('click', function () {
            var rows = document.querySelectorAll('#request-items-container .item-row');
            if (rows.length > 1) {
                row.remove();
            }
        });
    }
}

document.querySelectorAll('#request-items-container .item-row').forEach(bindRowEvents);

var addBtn = document.getElementById('add-item-btn');
if (addBtn) {
    addBtn.addEventListener('click', function () {
        var container = document.getElementById('request-items-container');
        var firstRow = container.querySelector('.item-row');
        var clone = firstRow.cloneNode(true);
        clone.querySelectorAll('input:not([readonly])').forEach(function (inp) {
            if (inp.type === 'number') inp.value = '1';
            else inp.value = '';
        });
        clone.querySelectorAll('select').forEach(function (sel) {
            sel.selectedIndex = 0;
        });
        var remBtn = clone.querySelector('.remove-row');
        if (remBtn) remBtn.disabled = false;
        bindRowEvents(clone);
        container.appendChild(clone);
    });
}

function validateForm(e) {
    var compSel = document.getElementById('company_select');
    var newComp = document.getElementById('new_company_input');
    if ((!compSel || !compSel.value) && (!newComp || newComp.value.trim() === '')) {
        alert('Please select a company or enter a new company name.');
        if (e) e.preventDefault();
        return false;
    }
    var mk = document.getElementById('global_marking_input');
    if (!mk || mk.value.trim() === '') {
        var err = document.getElementById('markingErrorMsg');
        if (err) err.style.display = 'block';
        if (e) e.preventDefault();
        return false;
    }
    return true;
}

function openReceiveModal(reqId) {
    document.getElementById('modal_req_id').value = reqId;
    var modalEl = document.getElementById('receiveModal');
    if (modalEl && window.bootstrap) {
        new bootstrap.Modal(modalEl).show();
    }
}

function openRejectModal(reqId) {
    document.getElementById('reject_req_id').value = reqId;
    var input = document.getElementById('rejection_reason_input');
    var err = document.getElementById('rejectReasonError');
    if (input) input.value = '';
    if (err) err.style.display = 'none';
    var modalEl = document.getElementById('rejectQueueModal');
    if (modalEl && window.bootstrap) {
        new bootstrap.Modal(modalEl).show();
    }
}

function validateRejectForm(e) {
    var input = document.getElementById('rejection_reason_input');
    var err = document.getElementById('rejectReasonError');
    if (!input || input.value.trim() === '') {
        if (err) err.style.display = 'block';
        if (e) e.preventDefault();
        return false;
    }
    return true;
}

function openEditMarkingModal(id, name) {
    document.getElementById('edit_marking_id').value = id;
    document.getElementById('edit_marking_name').value = name;
    var modalEl = document.getElementById('editMarkingModal');
    if (modalEl && window.bootstrap) {
        new bootstrap.Modal(modalEl).show();
    }
}

function openEditSalesModal(id, name) {
    document.getElementById('edit_salesperson_id').value = id;
    document.getElementById('edit_salesperson_name').value = name;
    var modalEl = document.getElementById('editSalesModal');
    if (modalEl && window.bootstrap) {
        new bootstrap.Modal(modalEl).show();
    }
}
</script>
</body>
</html>