<?php
declare(strict_types=1);

// =========================================================
// FILE: bicutan_front.php (MS SQL / PDO sqlsrv Version)
// =========================================================
require_once __DIR__ . '/bicutan_backend.php';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Bicutan Inventory Hub — Central System</title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    <style>
        :root {
            --sidebar-bg: #ffffff;
            --sidebar-hover: #f1f5f9;
            --sidebar-text: #475569;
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
        body { background-color: var(--bg); color: var(--text-main); display: flex; min-height: 100vh; overflow-x: hidden; }
        .mobile-header { display: none; position: fixed; top: 0; left: 0; right: 0; height: 60px; background: #ffffff; border-bottom: 1px solid var(--border-color); padding: 0 16px; align-items: center; justify-content: space-between; z-index: 1100; }
        .sidebar { width: 260px; background-color: var(--sidebar-bg); color: var(--text-main); display: flex; flex-direction: column; flex-shrink: 0; border-right: 1px solid var(--border-color); z-index: 1200; }
        .sidebar-brand { padding: 22px 20px; font-size: 0.95rem; font-weight: 700; color: #ffffff; background-color: var(--primary); }
        .sidebar-menu { list-style: none; padding: 16px 12px; flex-grow: 1; display: flex; flex-direction: column; gap: 6px; }
        .sidebar-menu li a { display: flex; align-items: center; justify-content: space-between; padding: 10px 14px; color: var(--sidebar-text); text-decoration: none; font-weight: 500; font-size: 0.86rem; border-radius: 6px; }
        .sidebar-menu li a:hover { background-color: var(--sidebar-hover); color: var(--text-main); }
        .sidebar-menu li.active a { background-color: #eff6ff; color: var(--primary); font-weight: 600; }
        .nav-badge, .nav-badge-rush { font-size: 0.7rem; font-weight: 700; padding: 2px 8px; border-radius: 20px; }
        .nav-badge { background: #e2e8f0; color: #334155; }
        .nav-badge-rush { background: #fee2e2; color: #dc2626; }
        .main-content { flex-grow: 1; padding: 24px; width: 100%; overflow-x: hidden; }
        header { margin-bottom: 18px; }
        header h1 { font-size: 1.4rem; font-weight: 700; color: var(--text-main); }
        header p { color: var(--text-muted); font-size: 0.85rem; margin-top: 4px; }
        .alert { padding: 12px 16px; border-radius: var(--radius); margin-bottom: 16px; font-weight: 500; font-size: 0.85rem; }
        .alert-success { background-color: var(--success-bg); color: var(--success); border: 1px solid #a7f3d0; }
        .alert-danger { background-color: var(--danger-bg); color: var(--danger); border: 1px solid #fca5a5; }
        .stats-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(160px, 1fr)); gap: 14px; margin-bottom: 18px; }
        .stat-card { background: var(--card-bg); padding: 16px; border-radius: var(--radius); border: 1px solid var(--border-color); box-shadow: var(--shadow-sm); }
        .stat-card span { font-size: 0.72rem; color: var(--text-muted); font-weight: 600; text-transform: uppercase; }
        .stat-card h3 { margin-top: 6px; font-size: 1.35rem; font-weight: 700; color: var(--text-main); }
        .toolbar { display: flex; flex-wrap: wrap; justify-content: space-between; align-items: center; gap: 10px; margin-bottom: 12px; }
        .toolbar h2 { font-size: 1.05rem; font-weight: 600; }
        .btn { background-color: var(--primary); color: white; border: none; padding: 7px 12px; border-radius: 6px; cursor: pointer; font-weight: 500; font-size: 0.8rem; text-decoration: none; display: inline-flex; align-items: center; gap: 5px; }
        .btn:hover { background-color: var(--primary-hover); }
        .btn-success { background-color: var(--success); }
        .btn-danger { background-color: var(--danger); }
        .btn-warning { background-color: #ffffff; color: #334155; border: 1px solid var(--border-color); }
        .btn-info { background-color: #0284c7; color: #ffffff; }
        .catalog-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 16px; margin-bottom: 18px; }
        .catalog-card { background: var(--card-bg); border: 1px solid var(--border-color); border-radius: var(--radius); padding: 14px; }
        .catalog-card h4 { font-size: 0.88rem; margin-bottom: 10px; color: var(--text-main); }
        .inline-form-row { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; }
        .inline-form-row input[type="text"], .inline-form-row input[type="number"], .inline-form-row input[type="file"], .inline-form-row select { padding: 7px 9px; border: 1px solid var(--border-color); border-radius: 6px; font-size: 0.8rem; background: #fff; }
        .split-inventory-container { display: grid; grid-template-columns: 1fr 1fr; gap: 20px; align-items: start; }
        .three-col-container { display: grid; grid-template-columns: repeat(3, 1fr); gap: 16px; align-items: start; }
        .three-screen-container { display: grid; grid-template-columns: 1.2fr 240px 240px; gap: 12px; align-items: start; }
        .excel-table-card { background: var(--card-bg); border-radius: var(--radius); border: 1px solid var(--border-color); box-shadow: var(--shadow-sm); width: 100%; overflow-x: auto; margin-bottom: 20px; }
        .excel-grid { width: 100%; border-collapse: collapse; text-align: left; font-size: 0.8rem; }
        .excel-grid th, .excel-grid td { padding: 7px 9px; border: 1px solid var(--border-color); vertical-align: middle; }
        .excel-grid th { background-color: #f1f5f9; color: #334155; font-weight: 600; text-transform: uppercase; font-size: 0.7rem; }
        code { font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace; font-size: 0.75rem; background: #f1f5f9; padding: 2px 4px; border-radius: 4px; }
        .badge { padding: 2px 6px; border-radius: 8px; font-size: 0.68rem; font-weight: 600; display: inline-flex; align-items: center; gap: 4px; white-space: nowrap; }
        .badge-success { background-color: var(--success-bg); color: var(--success); }
        .badge-warning { background-color: var(--warning-bg); color: var(--warning); }
        .badge-danger { background-color: var(--danger-bg); color: var(--danger); }
        .badge-special { background-color: #fef08a; color: #854d0e; font-weight: 700; padding: 2px 5px; border-radius: 4px; font-size: 0.65rem; }
        .badge-mark { background-color: #f3e8ff; color: #6b21a8; border: 1px solid #d8b4fe; padding: 2px 5px; border-radius: 4px; font-size: 0.65rem; font-weight: 600; }
        .badge-co { color: #0369a1; font-size: 0.75rem; font-weight: 600; }
        .priority-rush { background-color: #fef2f2; color: #dc2626; border: 1px solid #fca5a5; font-weight: 700; }
        .priority-normal { background-color: #eff6ff; color: #2563eb; border: 1px solid #bfdbfe; }
        .priority-wait { background-color: #f1f5f9; color: #64748b; border: 1px solid #cbd5e1; }
        .branch-badge { color: #7e22ce; font-weight: 700; }
        .pagination { display: flex; flex-wrap: wrap; justify-content: center; gap: 6px; padding: 10px; background: #f8fafc; border-top: 1px solid var(--border-color); }
        .pagination a, .pagination span { padding: 4px 8px; font-size: 0.78rem; border-radius: 4px; text-decoration: none; border: 1px solid var(--border-color); color: var(--text-main); background: #fff; }
        .pagination .active { background: var(--primary); color: #fff; border-color: var(--primary); }
        .modal { display: none; position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(15, 23, 42, 0.5); justify-content: center; align-items: center; z-index: 2000; padding: 16px; }
        .modal-content { background: var(--card-bg); padding: 24px; border-radius: var(--radius); width: 100%; max-width: 700px; max-height: 90vh; overflow-y: auto; border: 1px solid var(--border-color); }
        .form-group { margin-bottom: 12px; }
        .form-group label { display: block; margin-bottom: 4px; font-size: 0.8rem; font-weight: 600; color: #475569; }
        .form-group input, .form-group select, .form-group textarea { width: 100%; padding: 8px 10px; border: 1px solid var(--border-color); border-radius: 6px; font-size: 0.85rem; }
        .modal-actions { margin-top: 16px; display: flex; justify-content: flex-end; gap: 8px; }
        @media (max-width: 1100px) { .catalog-grid, .three-screen-container, .split-inventory-container, .three-col-container { grid-template-columns: 1fr !important; } }
        @media (max-width: 768px) { .mobile-header { display: flex; } body { flex-direction: column; padding-top: 60px; } .sidebar { position: fixed; top: 60px; left: -260px; height: calc(100vh - 60px); transition: transform 0.3s ease; } .sidebar.mobile-open { transform: translateX(260px); } .main-content { margin-left: 0 !important; } }
    </style>
</head>
<body>

<div class="mobile-header">
    <h3>Bicutan Hub</h3>
    <button class="btn" onclick="toggleMobileMenu()">☰</button>
</div>

<div class="sidebar" id="sidebarNav">
    <div class="sidebar-brand">Bicutan Inventory Hub</div>
    <ul class="sidebar-menu">
        <li class="<?php echo $active_tab === 'items' ? 'active' : ''; ?>"><a href="<?php echo $self; ?>?tab=items">Items & Stocks</a></li>
        <li class="<?php echo $active_tab === 'queue' ? 'active' : ''; ?>">
            <a href="<?php echo $self; ?>?tab=queue">
                <span>Queue & Production</span>
                <?php if ($rush_count > 0): ?><span class="nav-badge-rush"><?php echo $rush_count; ?> RUSH</span>
                <?php elseif ($pending_req_count > 0): ?><span class="nav-badge"><?php echo $pending_req_count; ?></span><?php endif; ?>
            </a>
        </li>
        <li class="<?php echo $active_tab === 'special_cut' ? 'active' : ''; ?>">
            <a href="<?php echo $self; ?>?tab=special_cut">
                <span>Special Cut Orders</span>
                <?php if (count($special_cut_orders) > 0): ?><span class="nav-badge"><?php echo count($special_cut_orders); ?></span><?php endif; ?>
            </a>
        </li>
        <li class="<?php echo $active_tab === 'shipping' ? 'active' : ''; ?>"><a href="<?php echo $self; ?>?tab=shipping">Shipping & Tracking</a></li>
        <li class="<?php echo $active_tab === 'completed' ? 'active' : ''; ?>">
            <a href="<?php echo $self; ?>?tab=completed">
                <span>Complete Items</span>
                <?php if ($completed_count > 0): ?><span class="nav-badge"><?php echo $completed_count; ?></span><?php endif; ?>
            </a>
        </li>
        <li class="<?php echo $active_tab === 'all_requests' ? 'active' : ''; ?>"><a href="<?php echo $self; ?>?tab=all_requests">Request History & Queries</a></li>
        <li class="<?php echo $active_tab === 'general_info' ? 'active' : ''; ?>"><a href="<?php echo $self; ?>?tab=general_info">General Information</a></li>
        <li class="<?php echo $active_tab === 'categories_markings' ? 'active' : ''; ?>"><a href="<?php echo $self; ?>?tab=categories_markings">Categories, Sizes & Markings</a></li>
        <li style="margin-top: 10px; border-top: 1px solid var(--border-color); padding-top: 10px;">
            <a href="<?php echo $self; ?>?action=export_backup_csv" style="color: #059669; font-weight: 600;">Generate Backup CSV</a>
        </li>
        <li style="margin-top: auto; padding: 14px 12px; border-top: 1px solid var(--border-color);">
            <strong style="display:block; font-size:0.85rem;"><?php echo htmlspecialchars((string)($_SESSION['name'] ?? 'Bicutan User')); ?></strong>
            <small style="color:var(--text-muted);"><?php echo htmlspecialchars((string)($_SESSION['username'] ?? 'User Account')); ?></small>
        </li>
        <li><a href="logout.php" style="color: var(--danger); font-weight: 600;">Logout</a></li>
    </ul>
</div>

<div class="main-content">
    <?php if (isset($_GET['msg'])): ?>
        <?php if ($_GET['msg'] === 'import_done'): ?>
            <div class="alert alert-success"><?php echo htmlspecialchars((string)($_SESSION['import_summary'] ?? 'Import completed.')); ?></div>
        <?php elseif ($_GET['msg'] === 'excel_parser_missing'): ?>
            <div class="alert alert-danger">Install PhpSpreadsheet (<code>composer require phpoffice/phpspreadsheet</code>) to import <code>.xls</code>/<code>.xlsx</code> files, or upload a <code>.csv</code> file.</div>
        <?php elseif ($_GET['msg'] === 'insufficient_stock'): ?>
            <div class="alert alert-danger">Cannot Approve: Insufficient stock available! Request needs production.</div>
        <?php else: ?>
            <div class="alert alert-success">Action completed successfully (<?php echo htmlspecialchars((string)$_GET['msg']); ?>).</div>
        <?php endif; ?>
    <?php endif; ?>

    <div class="stats-grid">
        <div class="stat-card"><span>Total Visible Items</span><h3><?php echo number_format(count($items)); ?></h3></div>
        <div class="stat-card"><span>Pending Queue</span><h3 style="color: var(--warning);"><?php echo $pending_req_count; ?></h3></div>
        <div class="stat-card"><span>For Production</span><h3 style="color: #c2410c;"><?php echo count($production_items); ?></h3></div>
        <div class="stat-card"><span>Deducted Today</span><h3 style="color: var(--danger);">-<?php echo number_format($total_deducted_today); ?></h3></div>
        <div class="stat-card"><span>Available Stocks</span><h3 style="color: var(--primary);"><?php echo number_format($total_stock); ?></h3></div>
    </div>

    <?php if ($active_tab === 'items'): ?>
        <header>
            <h1>Inventory Management (Bicutan Hub)</h1>
            <p>Bicutan branch can view all branches' inventory or filter by branch. Includes single add and Excel import.</p>
        </header>

        <!-- Single Add & Excel Import for Inventory Items (tblInventoryItem.xls format) -->
        <div class="catalog-grid">
            <div class="catalog-card">
                <h4>Single Add Inventory Item (Bicutan)</h4>
                <form method="POST" class="inline-form-row">
                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars((string)$_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8'); ?>">
                    <input type="hidden" name="catalog_action" value="add_single_item">
                    <input type="text" name="item_description" placeholder="Item description" required style="flex:2; min-width:160px;">
                    <input type="number" name="external_item_id" placeholder="Item ID" style="width:90px;">
                    <input type="number" name="category_id" value="2" style="width:70px;" title="Category ID">
                    <input type="number" name="quantity" value="0" min="0" style="width:80px;" title="Initial Qty">
                    <button type="submit" class="btn">+ Add</button>
                </form>
            </div>
            <div class="catalog-card">
                <h4>Import Inventory Excel (<code>InventoryItemID, InventoryItemDescription, InventoryCategoryID</code>)</h4>
                <form method="POST" enctype="multipart/form-data" class="inline-form-row">
                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars((string)$_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8'); ?>">
                    <input type="hidden" name="catalog_action" value="import_items_excel">
                    <input type="file" name="item_excel" accept=".xls,.xlsx,.csv" required style="flex:1; min-width:160px;">
                    <input type="number" name="default_import_qty" value="0" min="0" style="width:75px;" title="Default Qty">
                    <button type="submit" class="btn btn-success">Import</button>
                </form>
            </div>
        </div>

        <?php if ($canSeeAllBranches): ?>
            <form method="GET" class="inline-form-row" style="margin-bottom: 14px;">
                <input type="hidden" name="tab" value="items">
                <label style="font-size:0.82rem; font-weight:600;">Branch Inventory Scope (Bicutan Access):</label>
                <select name="filter_branch_id">
                    <option value="">All Branches</option>
                    <?php foreach ($branches_list as $br): ?>
                        <option value="<?php echo (int)$br['id']; ?>" <?php echo ($filterBranchId === (int)$br['id']) ? 'selected' : ''; ?>>
                            <?php echo htmlspecialchars((string)$br['name']); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
                <button type="submit" class="btn">Filter Branch</button>
            </form>
        <?php endif; ?>

        <div class="split-inventory-container">
            <div>
                <div class="toolbar">
                    <h2>Regular Items</h2>
                    <button class="btn" onclick="openModal('addItemModal')">+ Detailed Add</button>
                </div>
                <div class="excel-table-card">
                    <table class="excel-grid">
                        <thead><tr><th>SKU ID</th><th>Item Description</th><th>Branch</th><th>Qty</th><th>Actions</th></tr></thead>
                        <tbody>
                            <?php if (empty($regular_items)): ?>
                                <tr><td colspan="5" style="text-align:center; padding:20px; color:var(--text-muted);">No regular items.</td></tr>
                            <?php else: ?>
                                <?php foreach ($regular_items as $item): ?>
                                    <tr>
                                        <td><code><?php echo htmlspecialchars((string)$item['sku']); ?></code></td>
                                        <td><strong><?php echo htmlspecialchars((string)$item['item_name']); ?></strong></td>
                                        <td><span class="branch-badge"><?php echo htmlspecialchars((string)($item['branch_name'] ?? 'Bicutan')); ?></span></td>
                                        <td><strong><?php echo number_format((int)$item['quantity']); ?></strong></td>
                                        <td>
                                            <button class="btn btn-warning" style="padding:3px 6px; font-size:0.7rem;" onclick="openEditModal(<?php echo (int)$item['id']; ?>, '<?php echo htmlspecialchars((string)$item['item_name'], ENT_QUOTES); ?>', '<?php echo htmlspecialchars((string)$item['sku'], ENT_QUOTES); ?>', '<?php echo htmlspecialchars((string)($item['category'] ?? ''), ENT_QUOTES); ?>', '<?php echo htmlspecialchars((string)($item['size'] ?? 'Standard'), ENT_QUOTES); ?>', <?php echo (int)$item['quantity']; ?>, 0, '')">Edit</button>
                                            <a href="<?php echo $self; ?>?action=delete_item&id=<?php echo (int)$item['id']; ?>" class="btn btn-danger" style="padding:3px 6px; font-size:0.7rem;" onclick="return confirm('Delete this item?')">Del</a>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>

            <div>
                <div class="toolbar">
                    <h2 style="color: #0369a1;">Roll Items</h2>
                    <button class="btn btn-success" onclick="openModal('addRollItemModal')">+ Add Roll</button>
                </div>
                <div class="excel-table-card">
                    <table class="excel-grid">
                        <thead><tr><th>SKU ID</th><th>Roll Description</th><th>Branch</th><th>Qty</th><th>Actions</th></tr></thead>
                        <tbody>
                            <?php if (empty($roll_items)): ?>
                                <tr><td colspan="5" style="text-align:center; padding:20px; color:var(--text-muted);">No roll items.</td></tr>
                            <?php else: ?>
                                <?php foreach ($roll_items as $roll): ?>
                                    <tr>
                                        <td><code><?php echo htmlspecialchars((string)$roll['sku']); ?></code></td>
                                        <td><strong><?php echo htmlspecialchars((string)$roll['item_name']); ?></strong></td>
                                        <td><span class="branch-badge"><?php echo htmlspecialchars((string)($roll['branch_name'] ?? 'Bicutan')); ?></span></td>
                                        <td><strong><?php echo number_format((int)$roll['quantity']); ?></strong></td>
                                        <td>
                                            <button class="btn btn-warning" style="padding:3px 6px; font-size:0.7rem;" onclick="openEditModal(<?php echo (int)$roll['id']; ?>, '<?php echo htmlspecialchars((string)$roll['item_name'], ENT_QUOTES); ?>', '<?php echo htmlspecialchars((string)$roll['sku'], ENT_QUOTES); ?>', '<?php echo htmlspecialchars((string)($roll['category'] ?? ''), ENT_QUOTES); ?>', 'Standard', <?php echo (int)$roll['quantity']; ?>, 1, '<?php echo htmlspecialchars((string)($roll['roll_length'] ?? ''), ENT_QUOTES); ?>')">Edit</button>
                                            <a href="<?php echo $self; ?>?action=delete_item&id=<?php echo (int)$roll['id']; ?>" class="btn btn-danger" style="padding:3px 6px; font-size:0.7rem;" onclick="return confirm('Delete this roll item?')">Del</a>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>

    <?php elseif ($active_tab === 'queue'): ?>
        <header>
            <h1>3-Screen Live Operations Dashboard</h1>
            <p>1st Screen: Queue List | 2nd Screen: Live Stock Viewer | 3rd Screen: Items Needed for Production.</p>
        </header>
        <div class="three-screen-container">
            <div>
                <form action="<?php echo $self; ?>" method="POST">
                    <input type="hidden" name="action" value="bulk_approve">
                    <input type="hidden" name="tab" value="queue">
                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars((string)$_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8'); ?>">
                    <div class="toolbar">
                        <h2>1st: Pending Queue (<?php echo count($queue_requests); ?>)</h2>
                        <div style="display:flex; gap:4px;">
                            <?php if (!empty($queue_requests)): ?><button type="submit" class="btn btn-success" onclick="return confirm('Approve all selected?')">✓ Approve</button><?php endif; ?>
                            <button type="button" class="btn" onclick="openModal('addRequestModal')">+ New</button>
                        </div>
                    </div>
                    <div class="excel-table-card">
                        <table class="excel-grid">
                            <thead><tr><th><input type="checkbox" onclick="toggleSelectAll(this)"></th><th>Item ID</th><th>Description</th><th style="text-align:center;">Qty</th><th>Status</th><th>Action</th></tr></thead>
                            <tbody>
                                <?php if (empty($queue_requests)): ?>
                                    <tr><td colspan="6" style="text-align:center; padding:20px; color:var(--text-muted);">Queue is empty!</td></tr>
                                <?php else: ?>
                                    <?php foreach ($queue_requests as $req): ?>
                                        <tr>
                                            <td><input type="checkbox" name="request_ids[]" value="<?php echo (int)$req['id']; ?>" class="rowCheckbox"></td>
                                            <td><code><?php echo htmlspecialchars((string)$req['sku']); ?></code></td>
                                            <td>
                                                <strong><?php echo htmlspecialchars((string)$req['item_name']); ?></strong><br>
                                                <small style="color:var(--text-muted);"><?php echo htmlspecialchars((string)($req['company_name'] ?? $req['branch'])); ?> • <?php echo htmlspecialchars((string)$req['requested_by']); ?></small>
                                            </td>
                                            <td style="text-align:center;"><strong><?php echo number_format((int)$req['quantity']); ?></strong></td>
                                            <td>
                                                <?php if ((int)$req['available_stock'] < (int)$req['quantity']): ?><span class="badge badge-warning">Short</span>
                                                <?php else: ?><span class="badge badge-success">OK (<?php echo (int)$req['available_stock']; ?>)</span><?php endif; ?>
                                            </td>
                                            <td>
                                                <a href="<?php echo $self; ?>?action=approve_request&id=<?php echo (int)$req['id']; ?>&tab=queue" class="btn btn-success" style="padding:2px 6px; font-size:0.7rem;">✓</a>
                                                <a href="<?php echo $self; ?>?action=reject_request&id=<?php echo (int)$req['id']; ?>&tab=queue" class="btn btn-danger" style="padding:2px 6px; font-size:0.7rem;">✕</a>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </form>
            </div>
            <div>
                <div class="toolbar"><h2>2nd: Stock Levels</h2></div>
                <input type="text" id="stockSearchInput" onkeyup="filterStockList()" placeholder="Search SKU or name..." style="width:100%; padding:6px 8px; margin-bottom:8px; border:1px solid var(--border-color); border-radius:6px; font-size:0.8rem;">
                <div class="excel-table-card" style="max-height:500px; overflow-y:auto;">
                    <table class="excel-grid" id="stockSearchTable">
                        <thead><tr><th>Item</th><th style="text-align:right;">Avail</th></tr></thead>
                        <tbody>
                            <?php foreach ($items as $it): ?>
                                <tr>
                                    <td><strong><?php echo htmlspecialchars((string)$it['item_name']); ?></strong><br><code><?php echo htmlspecialchars((string)$it['sku']); ?></code></td>
                                    <td style="text-align:right;"><span class="badge badge-success"><?php echo (int)$it['quantity']; ?></span></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
            <div>
                <div class="toolbar"><h2 style="color:#c2410c;">3rd: For Production</h2></div>
                <div class="excel-table-card" style="max-height:500px; overflow-y:auto;">
                    <table class="excel-grid">
                        <thead><tr><th>Item</th><th style="text-align:right;">Needed</th></tr></thead>
                        <tbody>
                            <?php if (empty($production_items)): ?>
                                <tr><td colspan="2" style="text-align:center; padding:16px; color:var(--success);">No production shortage.</td></tr>
                            <?php else: ?>
                                <?php foreach ($production_items as $p): ?>
                                    <tr>
                                        <td><strong><?php echo htmlspecialchars((string)$p['name']); ?></strong></td>
                                        <td style="text-align:right;"><strong style="color:#c2410c;">+<?php echo number_format((int)$p['shortage_qty']); ?></strong></td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>

    <?php elseif ($active_tab === 'all_requests'): ?>
        <header>
            <h1>Request History & Company Queries</h1>
            <p>Combined view of companies/customers (single add + <code>tblCustomer.xls</code> import) and request history queries.</p>
        </header>

        <!-- Single Add & Excel Import for Companies / Customers (tblCustomer.xls format) -->
        <div class="catalog-grid">
            <div class="catalog-card">
                <h4>Single Add Company / Customer</h4>
                <form method="POST" class="inline-form-row">
                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars((string)$_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8'); ?>">
                    <input type="hidden" name="catalog_action" value="add_single_company">
                    <input type="number" name="external_customer_id" placeholder="Cust ID" style="width:95px;">
                    <input type="text" name="company_name" placeholder="Company / Customer Name" required style="flex:1; min-width:160px;">
                    <button type="submit" class="btn">+ Add</button>
                </form>
            </div>
            <div class="catalog-card">
                <h4>Import Customers Excel (<code>CustomerID, CustomerName</code>)</h4>
                <form method="POST" enctype="multipart/form-data" class="inline-form-row">
                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars((string)$_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8'); ?>">
                    <input type="hidden" name="catalog_action" value="import_companies_excel">
                    <input type="file" name="customer_excel" accept=".xls,.xlsx,.csv" required style="flex:1; min-width:160px;">
                    <button type="submit" class="btn btn-success">Import</button>
                </form>
            </div>
        </div>

        <!-- Combined Query Filter -->
        <div class="excel-table-card" style="padding:14px;">
            <form method="GET" class="inline-form-row">
                <input type="hidden" name="tab" value="all_requests">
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
                    <option value="Completed" <?php echo $q_status === 'Completed' ? 'selected' : ''; ?>>Completed</option>
                    <option value="Rejected" <?php echo $q_status === 'Rejected' ? 'selected' : ''; ?>>Rejected</option>
                </select>
                <input type="text" name="q_search" value="<?php echo htmlspecialchars($q_search); ?>" placeholder="Search company, requester, item..." style="flex:1; min-width:180px;">
                <button type="submit" class="btn">Search & Filter</button>
                <a href="?tab=all_requests" class="btn btn-warning">Reset</a>
            </form>
        </div>

        <!-- Request History Line Items -->
        <div class="excel-table-card">
            <table class="excel-grid">
                <thead><tr><th>Req ID</th><th>Company / Branch</th><th>Item Description</th><th>Requested By</th><th>Qty</th><th>Status</th><th>Timer</th></tr></thead>
                <tbody>
                    <?php if (empty($all_requests)): ?>
                        <tr><td colspan="7" style="text-align:center; padding:24px; color:var(--text-muted);">No matching request history records.</td></tr>
                    <?php else: ?>
                        <?php foreach ($all_requests as $req): ?>
                            <tr>
                                <td><code>#REQ-<?php echo (int)$req['id']; ?></code></td>
                                <td><strong><?php echo htmlspecialchars((string)($req['company_name'] ?? $req['branch'] ?? 'Bicutan')); ?></strong></td>
                                <td><strong><?php echo htmlspecialchars((string)$req['item_name']); ?></strong></td>
                                <td><?php echo htmlspecialchars((string)$req['requested_by']); ?></td>
                                <td><strong><?php echo number_format((int)$req['quantity']); ?></strong></td>
                                <td><span class="badge badge-success"><?php echo htmlspecialchars((string)$req['status']); ?></span></td>
                                <td><?php echo getCountdownBadge($req); ?></td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
            <?php if ($history_total_pages > 1): ?>
                <div class="pagination">
                    <?php for ($i = 1; $i <= $history_total_pages; $i++): ?>
                        <?php if ($i === $history_page): ?><span class="active"><?php echo $i; ?></span>
                        <?php else: ?><a href="?tab=all_requests&q_company=<?php echo urlencode($q_company); ?>&q_status=<?php echo urlencode($q_status); ?>&q_search=<?php echo urlencode($q_search); ?>&h_page=<?php echo $i; ?>"><?php echo $i; ?></a><?php endif; ?>
                    <?php endfor; ?>
                </div>
            <?php endif; ?>
        </div>

    <?php elseif ($active_tab === 'shipping'): ?>
        <header><h1>Shipping & Tracking (3-Stage Workflow)</h1></header>
        <div class="three-col-container">
            <div>
                <div class="toolbar"><h2>Stage 1: Schedule</h2></div>
                <div class="excel-table-card">
                    <table class="excel-grid">
                        <thead><tr><th>Tracking</th><th>Item</th><th>Action</th></tr></thead>
                        <tbody>
                            <?php foreach ($approved_orders as $req): ?>
                                <tr>
                                    <td><code>#TRK-<?php echo (int)$req['id']; ?></code></td>
                                    <td><strong><?php echo htmlspecialchars((string)$req['item_name']); ?></strong> (x<?php echo (int)$req['quantity']; ?>)</td>
                                    <td><a href="<?php echo $self; ?>?action=schedule_request&id=<?php echo (int)$req['id']; ?>" class="btn btn-warning">Confirm</a></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
            <div>
                <div class="toolbar"><h2>Stage 2: Ship Item</h2></div>
                <div class="excel-table-card">
                    <table class="excel-grid">
                        <thead><tr><th>Tracking</th><th>Item</th><th>Action</th></tr></thead>
                        <tbody>
                            <?php foreach ($scheduled_orders as $req): ?>
                                <tr>
                                    <td><code>#TRK-<?php echo (int)$req['id']; ?></code></td>
                                    <td><strong><?php echo htmlspecialchars((string)$req['item_name']); ?></strong> (x<?php echo (int)$req['quantity']; ?>)</td>
                                    <td><a href="<?php echo $self; ?>?action=ship_request&id=<?php echo (int)$req['id']; ?>" class="btn btn-success">Ship Out</a></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
            <div>
                <div class="toolbar"><h2>Stage 3: In Transit</h2></div>
                <div class="excel-table-card">
                    <table class="excel-grid">
                        <thead><tr><th>Tracking</th><th>Item</th></tr></thead>
                        <tbody>
                            <?php foreach ($shipped_orders as $req): ?>
                                <tr>
                                    <td><code>#TRK-<?php echo (int)$req['id']; ?></code><br><span class="badge badge-success"><?php echo htmlspecialchars((string)$req['status']); ?></span></td>
                                    <td><strong><?php echo htmlspecialchars((string)$req['item_name']); ?></strong> (x<?php echo (int)$req['quantity']; ?>)</td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>

    <?php elseif ($active_tab === 'completed'): ?>
        <header><h1>Completed & Accepted Items</h1></header>
        <div class="excel-table-card">
            <table class="excel-grid">
                <thead><tr><th>Tracking ID</th><th>Item</th><th>Qty</th><th>Status</th></tr></thead>
                <tbody>
                    <?php foreach ($completed_orders as $c): ?>
                        <tr>
                            <td><code>#TRK-<?php echo (int)$c['id']; ?></code></td>
                            <td><strong><?php echo htmlspecialchars((string)$c['item_name']); ?></strong></td>
                            <td><strong><?php echo number_format((int)$c['quantity']); ?></strong></td>
                            <td><span class="badge badge-success"><?php echo htmlspecialchars((string)$c['status']); ?></span></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>

    <?php elseif ($active_tab === 'general_info'): ?>
        <header><h1>General Information Transaction Ledger</h1></header>
        <div class="excel-table-card">
            <table class="excel-grid">
                <thead><tr><th>Log ID</th><th>Type</th><th>Description</th><th style="text-align:right;">Qty Impact</th><th>Timestamp</th></tr></thead>
                <tbody>
                    <?php foreach ($git_logs as $lg): ?>
                        <tr>
                            <td><code>#<?php echo (int)$lg['id']; ?></code></td>
                            <td><?php echo htmlspecialchars((string)$lg['transaction_type']); ?></td>
                            <td><?php echo htmlspecialchars((string)$lg['description']); ?></td>
                            <td style="text-align:right;"><strong><?php echo (int)$lg['quantity_change']; ?></strong></td>
                            <td><?php echo htmlspecialchars((string)$lg['created_at']); ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>

    <?php elseif ($active_tab === 'categories_markings'): ?>
        <header><h1>Categories, Sizes & Markings Configuration</h1></header>
        <div class="catalog-grid">
            <div class="catalog-card">
                <h4>Categories</h4>
                <form method="POST" action="?tab=categories_markings" class="inline-form-row" style="margin-bottom:10px;">
                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars((string)$_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8'); ?>">
                    <input type="hidden" name="action" value="add_category">
                    <input type="text" name="category_name" placeholder="New category" required>
                    <button type="submit" class="btn">Add</button>
                </form>
                <?php foreach ($categories as $c): ?><span class="badge badge-warning" style="margin:2px;"><?php echo htmlspecialchars((string)$c['name']); ?></span><?php endforeach; ?>
            </div>
            <div class="catalog-card">
                <h4>Markings</h4>
                <form method="POST" action="?tab=categories_markings" class="inline-form-row" style="margin-bottom:10px;">
                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars((string)$_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8'); ?>">
                    <input type="hidden" name="action" value="add_marking">
                    <input type="text" name="marking_name" placeholder="New marking" required>
                    <button type="submit" class="btn">Add</button>
                </form>
                <?php foreach ($markings_list as $m): ?><span class="badge badge-mark" style="margin:2px;"><?php echo htmlspecialchars((string)$m['name']); ?></span><?php endforeach; ?>
            </div>
        </div>
    <?php endif; ?>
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
                <button type="submit" class="btn btn-success">Save Roll</button>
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
            <div class="form-group"><label>Roll Length (m)</label><input type="number" step="0.01" name="roll_length" id="edit_roll_length"></div>
            <div class="form-group"><label>Size</label><input type="text" name="size" id="edit_size"></div>
            <div class="form-group"><label>Quantity</label><input type="number" name="quantity" id="edit_quantity" min="0" required></div>
            <div class="modal-actions">
                <button type="button" class="btn btn-warning" onclick="closeModal('editItemModal')">Cancel</button>
                <button type="submit" class="btn">Update Item</button>
            </div>
        </form>
    </div>
</div>

<!-- ADD REQUEST MODAL -->
<div id="addRequestModal" class="modal">
    <div class="modal-content">
        <h3>File a Stock Request</h3>
        <form action="<?php echo $self; ?>" method="POST">
            <input type="hidden" name="action" value="create_request">
            <input type="hidden" name="redirect_tab" value="<?php echo htmlspecialchars($active_tab); ?>">
            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars((string)$_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8'); ?>">
            <div class="form-group"><label>Branch</label><input type="text" name="branch" value="Bicutan" required></div>
            <div class="form-group">
                <label>Item</label>
                <select name="item_id" required>
                    <?php foreach ($items as $it): ?>
                        <option value="<?php echo (int)$it['id']; ?>">[<?php echo htmlspecialchars((string)$it['sku']); ?>] <?php echo htmlspecialchars((string)$it['item_name']); ?> (Stock: <?php echo (int)$it['quantity']; ?>)</option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="form-group"><label>Quantity</label><input type="number" name="quantity" min="1" value="1" required></div>
            <div class="form-group"><label>Priority</label><select name="priority"><option value="Rush">Rush</option><option value="2-3 Days" selected>2-3 Days</option><option value="Willing to Wait">Willing to Wait</option></select></div>
            <div class="form-group"><label>Target Date</label><input type="date" name="target_date" value="<?php echo date('Y-m-d'); ?>"></div>
            <div class="form-group"><label>Purpose</label><textarea name="purpose" rows="2" required></textarea></div>
            <div class="modal-actions">
                <button type="button" class="btn btn-warning" onclick="closeModal('addRequestModal')">Cancel</button>
                <button type="submit" class="btn btn-success">Submit Request</button>
            </div>
        </form>
    </div>
</div>

<script>
function openModal(id) { document.getElementById(id).style.display = 'flex'; }
function closeModal(id) { document.getElementById(id).style.display = 'none'; }
function toggleMobileMenu() { document.getElementById('sidebarNav').classList.toggle('mobile-open'); }
function toggleSelectAll(src) { document.querySelectorAll('.rowCheckbox').forEach(cb => cb.checked = src.checked); }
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