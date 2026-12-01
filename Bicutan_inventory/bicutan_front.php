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
        :root { --sidebar-width: 260px; --sidebar-bg: #ffffff; --sidebar-color: #475569; --sidebar-hover-bg: #f8fafc; --sidebar-active-bg: #eff6ff; --sidebar-active-color: #2563eb; --primary-color: #2563eb; }
        body { background: #f1f5f9; font-family: 'Inter', system-ui, sans-serif; color: #334155; overflow-x: hidden; font-size: 0.88rem; }
        .sidebar { width: var(--sidebar-width); height: 100vh; position: fixed; top: 0; left: 0; background: var(--sidebar-bg); color: var(--sidebar-color); border-right: 1px solid #cbd5e1; box-shadow: 4px 0 15px rgba(0, 0, 0, 0.03); display: flex; flex-direction: column; z-index: 1000; }
        .sidebar-brand { padding: 20px; font-size: 1rem; font-weight: 700; color: #0f172a; border-bottom: 1px solid #e2e8f0; display: flex; align-items: center; gap: 12px; }
        .sidebar-menu { list-style: none; padding: 16px 12px; margin: 0; flex-grow: 1; overflow-y: auto; display: flex; flex-direction: column; }
        .sidebar-menu li a { display: flex; align-items: center; gap: 10px; padding: 10px 14px; color: var(--sidebar-color); text-decoration: none; font-weight: 500; font-size: 0.86rem; border-radius: 6px; margin-bottom: 4px; transition: all 0.15s ease; }
        .sidebar-menu li a:hover { background: var(--sidebar-hover-bg); color: #0f172a; }
        .sidebar-menu li.active a { background: var(--sidebar-active-bg); color: var(--sidebar-active-color); font-weight: 600; }
        .main-content { margin-left: var(--sidebar-width); padding: 24px 28px; }
        .card { border: 1px solid #cbd5e1; border-radius: 8px; background: #ffffff; box-shadow: 0 2px 4px -1px rgba(0, 0, 0, 0.03); }
        h2 { letter-spacing: -0.02em; color: #0f172a; font-size: 1.35rem; font-weight: 700; margin-bottom: 16px; }
        .table th { background: #f8fafc; color: #475569; font-weight: 600; font-size: 0.75rem; text-transform: uppercase; letter-spacing: 0.05em; border-bottom: 1px solid #cbd5e1; padding: 10px 12px; }
        .table td { padding: 10px 12px; color: #334155; font-size: 0.84rem; vertical-align: middle; }
        .btn-primary { background-color: #2563eb; border-color: #2563eb; border-radius: 6px; font-weight: 500; }
        .bic-badge { background-color: #eff6ff; color: #1d4ed8; border: 1px solid #dbeafe; font-family: monospace; font-weight: 600; padding: 3px 6px; border-radius: 4px; font-size: 0.75rem; }
        .badge-mark { background-color: #f3e8ff; color: #6b21a8; border: 1px solid #d8b4fe; padding: 3px 6px; border-radius: 4px; font-size: 0.72rem; font-weight: 600; display: inline-block; }
        .badge-co { background-color: #e0f2fe; color: #0369a1; border: 1px solid #bae6fd; padding: 3px 6px; border-radius: 4px; font-size: 0.72rem; font-weight: 600; display: inline-block; }
    </style>
</head>
<body>

<div class="sidebar">
    <div class="sidebar-brand"><i class="fa-solid fa-boxes-stacked text-primary"></i> Bicutan Inventory Hub</div>
    <ul class="sidebar-menu">
        <li><a href="../index.php" class="text-primary fw-semibold"><i class="fa-solid fa-arrow-left"></i> Back to Dashboard</a></li>
        <li class="<?php echo $tab === 'create' ? 'active' : ''; ?>"><a href="?tab=create"><i class="fa-solid fa-cart-plus"></i> Create Request</a></li>
        <li class="<?php echo $tab === 'queues' ? 'active' : ''; ?>"><a href="?tab=queues"><i class="fa-solid fa-hourglass-half"></i> Queues</a></li>
        <li class="<?php echo $tab === 'inventory' ? 'active' : ''; ?>"><a href="?tab=inventory"><i class="fa-solid fa-warehouse"></i> Inventory</a></li>

        <li class="mt-auto px-3 py-2 text-muted small border-top pt-3 d-flex align-items-center gap-2">
            <i class="fa-solid fa-user-circle text-primary fs-5"></i>
            <div style="line-height: 1.2;">
                <span class="d-block text-dark fw-bold"><?php echo htmlspecialchars((string)($_SESSION['name'] ?? $_SESSION['username'] ?? 'Bicutan User')); ?></span>
                <span style="font-size: 0.72rem;">Bicutan Hub</span>
            </div>
        </li>
        <li><a href="logout.php" class="text-danger"><i class="fa-solid fa-right-from-bracket"></i> Logout</a></li>
    </ul>
</div>

<div class="main-content">

    <div class="d-flex justify-content-between align-items-center mb-3 pb-2 border-bottom">
        <a href="../index.php" class="btn btn-outline-secondary btn-sm">
            <i class="fa-solid fa-arrow-left me-1"></i> Back to Dashboard
        </a>

        <div class="dropdown">
            <button class="btn btn-outline-primary btn-sm position-relative" type="button" id="bicNotifBtn" data-bs-toggle="dropdown" aria-expanded="false">
                <i class="fa-solid fa-bell me-1"></i> Notifications
                <?php if (!empty($branchNotifications)): ?>
                    <span class="badge bg-danger ms-1"><?php echo count($branchNotifications); ?></span>
                <?php endif; ?>
            </button>
            <ul class="dropdown-menu dropdown-menu-end shadow p-0" aria-labelledby="bicNotifBtn" style="width:360px;max-height:400px;overflow-y:auto;">
                <li class="px-3 py-2 bg-light border-bottom fw-bold small">Bicutan Notifications</li>
                <?php if (empty($branchNotifications)): ?>
                    <li class="px-3 py-3 text-center text-muted small">No unread notifications.</li>
                <?php else: ?>
                    <?php foreach ($branchNotifications as $bn): ?>
                        <li class="px-3 py-2 border-bottom small">
                            <div class="d-flex justify-content-between align-items-start gap-2">
                                <div>
                                    <span class="badge <?php echo $bn['notif_type'] === 'LOW_STOCK' ? 'bg-danger' : 'bg-warning text-dark'; ?>"><?php echo htmlspecialchars((string)$bn['notif_type']); ?></span>
                                    <strong class="ms-1"><?php echo htmlspecialchars((string)$bn['title']); ?></strong>
                                    <div class="text-muted mt-1"><?php echo htmlspecialchars((string)$bn['message']); ?></div>
                                </div>
                                <form method="POST" class="m-0">
                                    <input type="hidden" name="action" value="dismiss_notification">
                                    <input type="hidden" name="notif_id" value="<?php echo (int)$bn['id']; ?>">
                                    <button type="submit" class="btn btn-sm btn-outline-secondary py-0 px-1" title="Dismiss">&times;</button>
                                </form>
                            </div>
                        </li>
                    <?php endforeach; ?>
                <?php endif; ?>
            </ul>
        </div>
    </div>

    <?php if (!empty($flashWarnings)): ?>
        <div class="alert alert-warning border-warning shadow-sm mb-3">
            <div class="fw-bold mb-1"><i class="fa-solid fa-triangle-exclamation me-1"></i> Order Proceeded Despite Short Inventory — Pending Replenishment Requested</div>
            <ul class="mb-0 small">
                <?php foreach ($flashWarnings as $fw): ?>
                    <li><?php echo htmlspecialchars($fw); ?></li>
                <?php endforeach; ?>
            </ul>
        </div>
    <?php endif; ?>

    <?php if (!empty($pendingReplenishments)): ?>
        <div class="alert alert-info border-info shadow-sm mb-3 py-2 px-3 small">
            <strong><i class="fa-solid fa-clock-rotate-left me-1"></i> Pending Replenishment from Other Branches:</strong>
            <?php
            $replLabels = [];
            foreach ($pendingReplenishments as $pr) {
                $replLabels[] = htmlspecialchars((string)$pr['item_name']) . ' (' . (int)$pr['quantity'] . ' units — pending from ' . htmlspecialchars((string)($pr['fulfilling_branch_name'] ?? 'Other Branch')) . ')';
            }
            echo implode(' • ', $replLabels);
            ?>
        </div>
    <?php endif; ?>

    <?php if ($msg === 'error_request'): ?>
        <div class="alert alert-danger py-2 px-3 small mb-3">
            <strong>Request Error:</strong> <?php echo htmlspecialchars((string)($_SESSION['last_request_error'] ?? 'Could not submit request.')); ?>
            <?php unset($_SESSION['last_request_error']); ?>
        </div>
    <?php elseif ($msg !== ''): ?>
        <div class="alert alert-success py-2 px-3 small mb-3">Status: <strong><?php echo htmlspecialchars($msg); ?></strong></div>
    <?php endif; ?>

    <?php if ($tab === 'create'): ?>
        <h2 class="fw-bold"><i class="fa-solid fa-cart-plus text-primary"></i> Create Consolidated Request</h2>
        <div class="card p-4">
            <form method="POST">
                <input type="hidden" name="action" value="submit_bicutan_request">
                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars((string)$_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8'); ?>">
                <div class="row g-3 mb-3">
                    <div class="col-md-4">
                        <label class="form-label">Company Master File</label>
                        <select name="company_id" class="form-select">
                            <option value="">-- Or enter new below --</option>
                            <?php foreach ($companies_list as $c): ?>
                                <option value="<?php echo (int)$c['id']; ?>"><?php echo htmlspecialchars((string)$c['company_name']); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label">New Company</label>
                        <input type="text" name="new_company" class="form-control" placeholder="Optional">
                    </div>
                    <div class="col-md-4">
                        <label class="form-label">Marking</label>
                        <select name="marking" class="form-select">
                            <?php foreach ($markings_list as $m): ?>
                                <option value="<?php echo htmlspecialchars((string)$m['name']); ?>"><?php echo htmlspecialchars((string)$m['name']); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>
                <div class="row g-3 mb-3">
                    <div class="col-md-5">
                        <label class="form-label">Item Name <span class="text-danger">*</span></label>
                        <select name="item_id" class="form-select" required>
                            <option value="">-- Select Item --</option>
                            <?php foreach ($items as $it): ?>
                                <option value="<?php echo (int)$it['id']; ?>"><?php echo htmlspecialchars((string)$it['item_name'] . ' (Qty: ' . (int)$it['quantity'] . ')'); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-2">
                        <label class="form-label">Quantity <span class="text-danger">*</span></label>
                        <input type="number" name="quantity" class="form-control" min="1" value="1" required>
                    </div>
                    <div class="col-md-2">
                        <label class="form-label">Priority</label>
                        <select name="priority" class="form-select">
                            <option value="Willing to Wait">Willing to Wait</option>
                            <option value="2-3 Days">2-3 Days</option>
                            <option value="Rush">Rush</option>
                        </select>
                    </div>
                    <div class="col-md-3">
                        <label class="form-label">Target Date</label>
                        <input type="date" name="target_date" class="form-control" value="<?php echo date('Y-m-d', strtotime('+7 days')); ?>">
                    </div>
                </div>
                <button type="submit" class="btn btn-primary fw-semibold px-4 py-2">Submit Request Batch</button>
            </form>
        </div>

    <?php elseif ($tab === 'queues'): ?>
        <h2 class="fw-bold"><i class="fa-solid fa-hourglass-half text-primary"></i> Pending Queues</h2>
        <div class="card p-4">
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0">
                    <thead><tr><th>Req ID</th><th>Type</th><th>Company / Source</th><th>Requested Item</th><th>Marking</th><th>c/o Person</th><th>Qty</th><th>Actions</th></tr></thead>
                    <tbody>
                    <?php if (empty($queues_data)): ?>
                        <tr><td colspan="8" class="text-center text-muted py-4">No pending requests in the queue.</td></tr>
                    <?php else: ?>
                        <?php foreach ($queues_data as $q): ?>
                            <tr>
                                <td><code>#<?php echo (int)$q['id']; ?></code></td>
                                <td>
                                    <?php if (($q['request_type'] ?? '') === 'AUTO_TRANSFER'): ?>
                                        <span class="badge bg-warning text-dark">Auto-Transfer</span>
                                    <?php else: ?>
                                        <span class="badge bg-secondary">Standard</span>
                                    <?php endif; ?>
                                </td>
                                <td><strong><?php echo htmlspecialchars((string)($q['source_branch_name'] ?: ($q['company_name'] ?? 'N/A'))); ?></strong></td>
                                <td><strong><?php echo htmlspecialchars((string)$q['item_name']); ?></strong><br><small class="text-muted"><code><?php echo htmlspecialchars((string)($q['sku'] ?? 'N/A')); ?></code></small></td>
                                <td><?php echo !empty($q['marking']) ? "<span class='badge-mark'>" . htmlspecialchars((string)$q['marking']) . '</span>' : '-'; ?></td>
                                <td><?php echo !empty($q['care_of']) ? "<span class='badge-co'>c/o " . htmlspecialchars((string)$q['care_of']) . '</span>' : '-'; ?></td>
                                <td><strong><?php echo number_format((float)($q['quantity'] ?? 0)); ?></strong></td>
                                <td>
                                    <?php if (canApproveOrRejectQueues()): ?>
                                        <form method="POST" class="d-inline">
                                            <input type="hidden" name="action" value="approve_request">
                                            <input type="hidden" name="req_id" value="<?php echo (int)$q['id']; ?>">
                                            <button type="submit" class="btn btn-sm btn-success">Approve</button>
                                        </form>
                                        <form method="POST" class="d-inline-flex gap-1 align-items-center">
                                            <input type="hidden" name="action" value="reject_request">
                                            <input type="hidden" name="req_id" value="<?php echo (int)$q['id']; ?>">
                                            <input type="text" name="rejection_reason" class="form-control form-control-sm" placeholder="Reason..." required style="width:130px;">
                                            <button type="submit" class="btn btn-sm btn-danger">Reject</button>
                                        </form>
                                    <?php else: ?>
                                        <span class="badge bg-warning text-dark">Pending Approval</span>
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
                <h2 class="fw-bold mb-0"><i class="fa-solid fa-warehouse text-primary"></i> Bicutan Inventory</h2>
                <small class="text-muted">
                    <?php if ($canSeeAllBranches): ?>
                        Showing cross-branch inventory (Bicutan / Admin privilege).
                    <?php else: ?>
                        Restricted view: Showing Bicutan inventory.
                    <?php endif; ?>
                </small>
            </div>
        </div>

        <div class="card p-3 mb-3">
            <form method="GET" class="row g-2 align-items-center">
                <input type="hidden" name="tab" value="inventory">
                <div class="col-md-<?php echo $canSeeAllBranches ? '7' : '10'; ?>">
                    <input type="text" name="q" class="form-control" placeholder="Search item description or SKU..." value="<?php echo htmlspecialchars($search_query); ?>">
                </div>
                <?php if ($canSeeAllBranches): ?>
                    <div class="col-md-3">
                        <select name="filter_branch" class="form-select">
                            <option value="">All Branches</option>
                            <?php foreach ($branches_list as $br): ?>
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
                    <thead><tr><th>SKU</th><th>Inventory Item Description</th><th>Branch</th><th class="text-center">On-Hand Qty</th><th class="text-center">Threshold</th><th>Adjust Stock</th></tr></thead>
                    <tbody>
                    <?php if (empty($branch_inventory)): ?>
                        <tr><td colspan="6" class="text-center text-muted py-4">No inventory records found.</td></tr>
                    <?php else: ?>
                        <?php foreach ($branch_inventory as $inv): ?>
                            <?php
                            $qtyVal  = (int)($inv['quantity'] ?? 0);
                            $thresh  = (int)($inv['safety_stock'] ?? 15);
                            $isBelow = $qtyVal < $thresh;
                            ?>
                            <tr>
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
                                        <input type="hidden" name="action" value="adjust_item_qty">
                                        <input type="hidden" name="item_id" value="<?php echo (int)$inv['id']; ?>">
                                        <input type="number" name="quantity" class="form-control form-control-sm" style="width:85px;" min="0" value="<?php echo $qtyVal; ?>">
                                        <button type="submit" class="btn btn-sm btn-outline-primary">Save</button>
                                    </form>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    <?php endif; ?>
</div>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>