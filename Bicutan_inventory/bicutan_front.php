<?php
declare(strict_types=1);

require_once __DIR__ . '/bicutan_backend.php';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Inventory Request Hub - Bicutan Hub</title>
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
    <div class="sidebar-brand"><i class="fa-solid fa-boxes-stacked text-info"></i> Bicutan Inventory Hub</div>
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
                <span class="d-block text-white fw-bold"><?php echo htmlspecialchars((string)($_SESSION['name'] ?? 'Bicutan User')); ?></span>
                <span style="font-size: 0.72rem; color: #94a3b8;">Bicutan Hub (30s Timeout)</span>
            </div>
        </li>
        <li><a href="logout.php" class="text-danger"><i class="fa-solid fa-right-from-bracket"></i> Logout</a></li>
    </ul>
</div>

<div class="main-content">

    <div class="d-flex justify-content-between align-items-center mb-3 pb-2 border-bottom no-print">
        <div class="d-flex align-items-center gap-2">
            <a href="../index.php" class="btn btn-outline-secondary btn-sm">
                <i class="fa-solid fa-arrow-left me-1"></i> Back to Dashboard
            </a>
            <span class="badge bg-dark text-info">Bicutan Session Timeout: <span id="bicutanTimerBadge">30</span>s</span>
        </div>

        <div class="dropdown">
            <button class="btn btn-outline-primary btn-sm position-relative" type="button" id="bicutanNotifBtn" data-bs-toggle="dropdown" aria-expanded="false">
                <i class="fa-solid fa-bell me-1"></i> Notifications
                <?php if ($unseenNotifCount > 0): ?>
                    <span class="badge bg-danger ms-1"><?php echo $unseenNotifCount; ?></span>
                <?php endif; ?>
            </button>
            <ul class="dropdown-menu dropdown-menu-end shadow p-2" aria-labelledby="bicutanNotifBtn" style="width:430px;max-height:500px;overflow-y:auto;">
                <li class="d-flex justify-content-between align-items-center px-2 py-1 bg-light border-bottom fw-bold small mb-2">
                    <span>Bicutan Notifications (<?php echo count($branchNotifications); ?>)</span>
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

    <?php if (!empty($pendingReplenishments)): ?>
        <div class="alert alert-info border-info shadow-sm mb-3 py-2 px-3 small no-print">
            <strong><i class="fa-solid fa-clock-rotate-left me-1"></i> Cross-Branch Stock Requests:</strong>
            <?php
            $replLabels = [];
            foreach ($pendingReplenishments as $pr) {
                $lockTag = !empty($pr['is_locked'])
                    ? ' [Accepted by ' . htmlspecialchars((string)($pr['accepted_by_branch_name'] ?? 'Branch')) . ' — Locked]'
                    : ' [Pending Acceptance]';
                $replLabels[] = htmlspecialchars((string)$pr['item_name']) . ' (' . (int)$pr['quantity'] . ' units)' . $lockTag;
            }
            echo implode(' • ', $replLabels);
            ?>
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
        <div class="alert alert-success alert-dismissible fade show py-2 px-3 small mb-3 no-print">Inventory item added to Bicutan branch!<button type="button" class="btn-close btn-close-sm" data-bs-dismiss="alert"></button></div>
    <?php elseif ($msg === 'import_success'): ?>
        <div class="alert alert-success alert-dismissible fade show py-2 px-3 small mb-3 no-print"><strong>Import Complete:</strong> <?php echo htmlspecialchars((string)($_SESSION['import_summary'] ?? 'Records imported.')); ?><button type="button" class="btn-close btn-close-sm" data-bs-dismiss="alert"></button></div>
    <?php elseif ($msg === 'shipping_accepted'): ?>
        <div class="alert alert-success alert-dismissible fade show py-2 px-3 small mb-3 no-print">Shipment successfully received and stored with Manifesting Code!<button type="button" class="btn-close btn-close-sm" data-bs-dismiss="alert"></button></div>
    <?php elseif ($msg === 'request_approved'): ?>
        <div class="alert alert-success alert-dismissible fade show py-2 px-3 small mb-3 no-print">Request accepted and locked to branch.<button type="button" class="btn-close btn-close-sm" data-bs-dismiss="alert"></button></div>
    <?php elseif ($msg === 'request_rejected'): ?>
        <div class="alert alert-warning alert-dismissible fade show py-2 px-3 small mb-3 no-print">Request rejected with recorded reason.<button type="button" class="btn-close btn-close-sm" data-bs-dismiss="alert"></button></div>
    <?php elseif ($msg !== ''): ?>
        <div class="alert alert-warning alert-dismissible fade show py-2 px-3 small mb-3 no-print">
            Notice: <?php echo htmlspecialchars($msg); ?>
            <?php if (!empty($_SESSION['import_error_detail'])): ?> — <?php echo htmlspecialchars((string)$_SESSION['import_error_detail']); unset($_SESSION['import_error_detail']); ?><?php endif; ?>
            <button type="button" class="btn-close btn-close-sm" data-bs-dismiss="alert"></button>
        </div>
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
                    <label class="form-label mb-0 fw-semibold">Items to Request (Bicutan Inventory)</label>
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
                                    <option value="" disabled selected>-- Select Bicutan Item --</option>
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
                                <input type="text" name="care_ofs_text[]" class="form-control" value="<?php echo htmlspecialchars((string)($_SESSION['name'] ?? 'Bicutan User')); ?>" readonly style="background-color: #f8fafc; font-weight: 600; color: #0369a1;">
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
                                    <td><strong><?php echo htmlspecialchars((string)($pd['source_branch_name'] ?? 'Bicutan')); ?></strong></td>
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
                    <thead><tr><th>Req ID</th><th>Type</th><th>Company / Source</th><th>Requested Item &amp; Details</th><th>Marking</th><th>c/o Person</th><th>Qty</th><th>Status / Lock</th><th>Actions</th></tr></thead>
                    <tbody>
                        <?php if (empty($queues_data)): ?>
                            <tr><td colspan="9" class="text-center text-muted py-4">No requests in the queue.</td></tr>
                        <?php else: ?>
                            <?php foreach ($queues_data as $q): ?>
                                <?php
                                $isLocked = !empty($q['is_locked']);
                                $accBranch = (string)($q['accepted_by_branch_name'] ?? '');
                                $accBid = (int)($q['accepted_by_branch_id'] ?? 0);
                                $canActHere = canAcceptOrRejectBranchStock() && (!$isLocked || $accBid === (int)$bicutanBranchId || isAdminOnlyRole());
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
                                            <span class="badge bg-secondary"><?php echo htmlspecialchars((string)($q['status'] ?? 'Pending')); ?></span>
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
                                        <?php elseif (isAdminOnlyRole()): ?>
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
                <h2 class="fw-bold mb-0"><i class="fa-solid fa-warehouse text-primary"></i> Bicutan Branch Inventory</h2>
                <small class="text-muted">Bicutan hub has cross-branch visibility and supplies Bookpaper &amp; Carbonless requests.</small>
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
                <div class="col-md-7">
                    <input type="text" name="q" class="form-control" placeholder="Search item description, SKU, or InventoryItemID..." value="<?php echo htmlspecialchars($search_query); ?>">
                </div>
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
                            <tr><td colspan="8" class="text-center text-muted py-4">No inventory items found. Use Single Add or Import Excel above.</td></tr>
                        <?php else: ?>
                            <?php foreach ($branch_inventory as $inv): ?>
                                <?php
                                $qtyVal  = (int)($inv['quantity'] ?? 0);
                                $thresh  = (int)($inv['safety_stock'] ?? 15);
                                $isBelow = $qtyVal < $thresh;
                                $isProdItem = (getItemReplenishmentPolicy((string)$inv['item_name']) === 'bicutan_production');
                                ?>
                                <tr>
                                    <td><code><?php echo htmlspecialchars((string)($inv['external_item_id'] ?? $inv['id'])); ?></code></td>
                                    <td><span class="bic-badge"><?php echo htmlspecialchars((string)($inv['sku'] ?? 'N/A')); ?></span></td>
                                    <td>
                                        <strong><?php echo htmlspecialchars((string)$inv['item_name']); ?></strong>
                                        <?php if ($isBelow): ?><span class="badge bg-danger ms-1">Low Stock</span><?php endif; ?>
                                    </td>
                                    <td><span class="badge bg-light text-dark border"><?php echo htmlspecialchars((string)($inv['branch_name'] ?? 'Bicutan')); ?></span></td>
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
                            <h5 class="modal-title fw-bold"><i class="fa-solid fa-box text-primary"></i> Single Add Inventory Item (Bicutan)</h5>
                            <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                        </div>
                        <div class="modal-body">
                            <div class="mb-3">
                                <label class="form-label">Inventory Item Description <span class="text-danger">*</span></label>
                                <input type="text" name="item_description" class="form-control" placeholder="e.g., BOOKPAPER IMPORTED 100# 25 X 38, 135 GSM INDONESIAN RM" required>
                            </div>
                            <div class="row g-2 mb-3">
                                <div class="col-md-6">
                                    <label class="form-label">Legacy InventoryItemID (Optional)</label>
                                    <input type="number" name="external_item_id" class="form-control" placeholder="e.g., 1580">
                                </div>
                                <div class="col-md-6">
                                    <label class="form-label">Category ID</label>
                                    <input type="number" name="category_id" class="form-control" value="2">
                                </div>
                            </div>
                            <div class="row g-2">
                                <div class="col-md-6">
                                    <label class="form-label">SKU (Auto-generated if blank)</label>
                                    <input type="text" name="sku" class="form-control" placeholder="e.g., BIC-1580">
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
                                    <td><span class="badge bg-light text-dark border"><?php echo htmlspecialchars((string)($c['branch_name'] ?? 'Bicutan')); ?></span></td>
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

    // 30-second Bicutan-only countdown that runs out even on Queues and redirects to login
    let bicutanRemaining = 30;
    const timerBadge = document.getElementById('bicutanTimerBadge');
    const bicutanIdleInterval = setInterval(() => {
        bicutanRemaining = Math.max(0, bicutanRemaining - 1);
        if (timerBadge) {
            timerBadge.textContent = String(bicutanRemaining);
        }
        if (bicutanRemaining <= 0) {
            clearInterval(bicutanIdleInterval);
            window.location.replace('bicutan_login.php?timeout=1');
        }
    }, 1000);
</script>
</body>
</html>