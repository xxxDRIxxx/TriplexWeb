<?php
declare(strict_types=1);

// =========================================================
// FILE: makati_front.php (Makati UI + MS SQL Workflow)
// =========================================================
require_once __DIR__ . '/makati_backend.php';

if (!function_exists('getMakatiOrderTimeframe')) {
    function getMakatiOrderTimeframe(array $req): array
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
}

if (!function_exists('getMakatiCountdownBadge')) {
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
}

if (!function_exists('formatMakatiOrderStatusBadge')) {
    function formatMakatiOrderStatusBadge(string $status, int $availStock = 0, int $orderedQty = 0): string
    {
        $resolved = function_exists('resolveMakatiOrderStatus')
            ? resolveMakatiOrderStatus($availStock, $orderedQty, $status)
            : (($orderedQty > 0 && $availStock < $orderedQty && strpos($status, 'Pending') === 0)
                ? 'Pending & Need More Stocks'
                : $status);

        if ($resolved === 'Pending & Need More Stocks') {
            return '<span class="badge badge-danger">Pending &amp; Need More Stocks</span>';
        }
        if (strpos($resolved, 'Pending') === 0) {
            return '<span class="badge badge-warning">Pending</span>';
        }
        if (in_array($resolved, ['Completed', 'Delivered', 'Done & For Delivery', 'Ready for Delivery'], true)) {
            return '<span class="badge badge-success">' . htmlspecialchars($resolved, ENT_QUOTES, 'UTF-8') . '</span>';
        }
        return '<span class="badge badge-normal">' . htmlspecialchars($resolved, ENT_QUOTES, 'UTF-8') . '</span>';
    }
}

$items                = (isset($items) && is_array($items)) ? $items : [];
$regular_items        = (isset($regular_items) && is_array($regular_items)) ? $regular_items : [];
$roll_items           = (isset($roll_items) && is_array($roll_items)) ? $roll_items : [];
$queues_data          = (isset($queues_data) && is_array($queues_data)) ? $queues_data : [];
$ongoing_production   = (isset($ongoing_production) && is_array($ongoing_production)) ? $ongoing_production : [];
$completed_production = (isset($completed_production) && is_array($completed_production)) ? $completed_production : [];
$production_data      = (isset($production_data) && is_array($production_data)) ? $production_data : $ongoing_production;
$special_cut_orders   = (isset($special_cut_orders) && is_array($special_cut_orders)) ? $special_cut_orders : [];
$stock_level_items    = (isset($stock_level_items) && is_array($stock_level_items)) ? $stock_level_items : [];
$item_orders_map      = (isset($item_orders_map) && is_array($item_orders_map)) ? $item_orders_map : [];
$completed_orders     = (isset($completed_orders) && is_array($completed_orders)) ? $completed_orders : [];
$approved_orders      = (isset($approved_orders) && is_array($approved_orders)) ? $approved_orders : [];
$scheduled_orders     = (isset($scheduled_orders) && is_array($scheduled_orders)) ? $scheduled_orders : [];
$shipped_orders       = (isset($shipped_orders) && is_array($shipped_orders)) ? $shipped_orders : [];
$git_logs             = (isset($git_logs) && is_array($git_logs)) ? $git_logs : [];
$categories           = (isset($categories) && is_array($categories)) ? $categories : [];
$sizes_list           = (isset($sizes_list) && is_array($sizes_list)) ? $sizes_list : [];
$markings_list        = (isset($markings_list) && is_array($markings_list)) ? $markings_list : [];
$companies_list       = (isset($companies_list) && is_array($companies_list)) ? $companies_list : [];
$allBranchesList      = (isset($allBranchesList) && is_array($allBranchesList)) ? $allBranchesList : [];
$query_results        = (isset($query_results) && is_array($query_results)) ? $query_results : [];
$branchNotifications  = (isset($branchNotifications) && is_array($branchNotifications)) ? $branchNotifications : [];
$flashWarnings        = (isset($flashWarnings) && is_array($flashWarnings)) ? $flashWarnings : [];
$production_items     = (isset($production_items) && is_array($production_items)) ? $production_items : [];

$filterBranchId          = isset($filterBranchId) ? (int)$filterBranchId : 0;
$total_queries_pages     = isset($total_queries_pages) ? (int)$total_queries_pages : 1;
$q_page                  = isset($q_page) ? (int)$q_page : 1;
$q_company               = isset($q_company) ? (string)$q_company : '';
$q_status                = isset($q_status) ? (string)$q_status : '';
$q_search                = isset($q_search) ? (string)$q_search : '';
$search_query            = isset($search_query) ? (string)$search_query : '';
$msg                     = isset($msg) ? (string)$msg : '';
$tab                     = isset($tab) ? (string)$tab : 'inventory';
$self                    = isset($self) ? (string)$self : 'makati_front.php';
$canSeeAllBranches       = !empty($canSeeAllBranches);
$canAcceptStock          = !empty($canAcceptStock);
$isAdminUser             = !empty($isAdminUser);
$unseenNotifCount        = isset($unseenNotifCount) ? (int)$unseenNotifCount : 0;
$activePersonnel         = isset($activePersonnel) ? (string)$activePersonnel : 'Makati Hub User';
$page_completed          = isset($_GET['page_completed']) ? max(1, (int)$_GET['page_completed']) : 1;
$total_pages_completed   = isset($total_pages_completed) ? (int)$total_pages_completed : 1;
$completed_count         = isset($completed_count) ? (int)$completed_count : count($completed_orders);
$sort_stage1             = isset($sort_stage1) ? (string)$sort_stage1 : 'priority';
$pending_req_count       = isset($pending_req_count) ? (int)$pending_req_count : count($queues_data);
$total_deducted_today    = isset($total_deducted_today) ? (int)$total_deducted_today : 0;
$total_stock             = isset($total_stock) ? (int)$total_stock : 0;
$next_preview_sku        = isset($next_preview_sku) ? (string)$next_preview_sku : 'TRX-000001';
$active_prod_badge_count = count($ongoing_production);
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
        .btn-disabled, .btn:disabled {
            background-color: #cbd5e1 !important;
            color: #475569 !important;
            cursor: not-allowed !important;
            opacity: 0.65;
            box-shadow: none;
        }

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
        .notif-seen { background: #ffffff; border-left: 3px solid #cbd5e1; color: var(--text-muted); font-weight: 400; }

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
                <?php if ($active_prod_badge_count > 0): ?>
                    <span class="nav-badge"><?php echo $active_prod_badge_count; ?></span>
                <?php endif; ?>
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
                            <button type="submit" class="btn btn-warning" style="padding:3px 7px; font-size:0.7rem;">Mark all as seen</button>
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
                                    <?php if ($relReqId > 0 && strpos($relStat, 'Pending') === 0 && $canAcceptStock): ?>
                                        <form method="POST" style="display:inline;">
                                            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars((string)$_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8'); ?>">
                                            <input type="hidden" name="action" value="approve_request">
                                            <input type="hidden" name="req_id" value="<?php echo $relReqId; ?>">
                                            <button type="submit" class="btn btn-success" style="padding:2px 7px; font-size:0.68rem;">✓ Accept &amp; Lock</button>
                                        </form>
                                    <?php elseif ($relReqId > 0 && $relStat !== '' && strpos($relStat, 'Pending') !== 0): ?>
                                        <span class="badge badge-success"><?php echo htmlspecialchars($relStat); ?></span>
                                    <?php endif; ?>

                                    <?php if (!$seen): ?>
                                        <form method="POST" style="display:inline;">
                                            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars((string)$_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8'); ?>">
                                            <input type="hidden" name="action" value="mark_seen">
                                            <input type="hidden" name="notif_id" value="<?php echo (int)$bn['id']; ?>">
                                            <button type="submit" class="btn" style="padding:2px 6px; font-size:0.68rem;">Read</button>
                                        </form>
                                    <?php else: ?>
                                        <span class="badge badge-success">Read</span>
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
            <strong>Shortage / Replenishment Notice:</strong>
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
        <div class="stat-card"><span>For Production</span><h3 style="color: #c2410c;"><?php echo $active_prod_badge_count; ?></h3></div>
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
            <p>Orders stay grouped by Order/Batch Ref and can only be approved once replenishment is confirmed on For Production and inventory covers all items in the order. Approving moves the order to Shipping &amp; Tracking.</p>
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
                                <button type="submit" class="btn btn-success" style="padding:5px 8px; font-size:0.75rem;" onclick="return confirm('Approve all selected eligible orders?')">✓ Approve Selected</button>
                            <?php endif; ?>
                            <button type="button" class="btn" style="padding:5px 8px; font-size:0.75rem;" onclick="openModal('addRequestModal')">+ New</button>
                        </div>
                    </div>

                    <div class="excel-table-card">
                        <table class="excel-grid">
                            <thead>
                                <tr>
                                    <th style="width:24px; text-align:center;"><input type="checkbox" id="selectAll" onclick="toggleSelectAll(this)"></th>
                                    <th>Order Ref</th>
                                    <th>Order Items &amp; Details</th>
                                    <th>Size &amp; Quality</th>
                                    <th style="text-align:center;">Qty</th>
                                    <th>Order Status</th>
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
                                        $orderLines  = !empty($req['items_in_order']) && is_array($req['items_in_order'])
                                            ? $req['items_in_order']
                                            : [[
                                                'id'              => (int)$req['id'],
                                                'sku'             => (string)($req['sku'] ?? 'N/A'),
                                                'item_name'       => (string)($req['item_name'] ?? 'Item'),
                                                'quantity'        => (int)($req['quantity'] ?? 0),
                                                'available_stock' => (int)($req['available_stock'] ?? 0),
                                                'shortfall'       => max(0, (int)($req['quantity'] ?? 0) - (int)($req['available_stock'] ?? 0)),
                                            ]];
                                        $totalOrderQty = !empty($req['total_qty']) ? (int)$req['total_qty'] : (int)($req['quantity'] ?? 0);

                                        $hasPendingProd  = !empty($req['has_pending_prod']);
                                        $needsMoreFlag   = !empty($req['needs_more_stocks']);
                                        $shortfallTotal  = (int)($req['max_shortfall'] ?? 0);
                                        $canApproveOrder = (!$hasPendingProd && !$needsMoreFlag);
                                        $displayStatus   = $needsMoreFlag ? 'Pending & Need More Stocks' : 'Pending';
                                        ?>
                                        <tr>
                                            <td style="text-align:center;">
                                                <input type="checkbox"
                                                       name="request_ids[]"
                                                       value="<?php echo (int)$req['id']; ?>"
                                                       class="rowCheckbox"
                                                       <?php echo $canApproveOrder ? '' : 'disabled title="Cannot approve until replenishment is confirmed on For Production and inventory covers the order"'; ?>>
                                            </td>
                                            <td><code><?php echo htmlspecialchars((string)($req['batch_ref_display'] ?? $req['batch_reference'] ?? ('#REQ-' . (int)$req['id']))); ?></code></td>
                                            <td>
                                                <?php foreach ($orderLines as $line): ?>
                                                    <div style="margin-bottom:4px;">
                                                        <code><?php echo htmlspecialchars((string)$line['sku']); ?></code>
                                                        <strong><?php echo htmlspecialchars((string)$line['item_name']); ?></strong>
                                                        <small style="color:<?php echo ((int)$line['available_stock'] < (int)$line['quantity']) ? '#dc2626' : 'var(--text-muted)'; ?>;">
                                                            (Ordered: <?php echo (int)$line['quantity']; ?> | Avail: <?php echo (int)$line['available_stock']; ?>)
                                                        </small>
                                                        <?php if (!empty($line['prod_done'])): ?>
                                                            <span class="badge badge-success" style="margin-left:3px;">Replenished</span>
                                                        <?php endif; ?>
                                                    </div>
                                                <?php endforeach; ?>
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
                                            <td style="text-align:center;"><strong><?php echo number_format($totalOrderQty); ?></strong></td>
                                            <td>
                                                <?php if ($needsMoreFlag): ?>
                                                    <span class="badge badge-danger">Pending &amp; Need More Stocks</span>
                                                <?php elseif ($canApproveOrder): ?>
                                                    <span class="badge badge-success">Ready for Approval</span>
                                                <?php else: ?>
                                                    <span class="badge badge-warning"><?php echo htmlspecialchars($displayStatus); ?></span>
                                                <?php endif; ?>
                                            </td>
                                            <td>
                                                <?php if ($canAcceptStock): ?>
                                                    <div style="display:flex; flex-direction:column; gap:4px;">
                                                        <?php if ($canApproveOrder): ?>
                                                            <button type="submit" form="acceptForm_<?php echo (int)$req['id']; ?>" class="btn btn-success" style="padding:3px 8px; font-size:0.7rem;">
                                                                <?php echo $isReplenish ? '✓ Accept & Lock' : '✓ Approve'; ?>
                                                            </button>
                                                        <?php else: ?>
                                                            <button type="button"
                                                                    class="btn btn-disabled"
                                                                    disabled
                                                                    aria-disabled="true"
                                                                    style="padding:3px 8px; font-size:0.68rem;"
                                                                    title="Cannot approve: confirm replenishment on For Production first (Shortfall: <?php echo $shortfallTotal; ?>).">
                                                                <?php echo $needsMoreFlag ? "Shortfall: {$shortfallTotal}" : 'Await For Production Done'; ?>
                                                            </button>
                                                        <?php endif; ?>

                                                        <div style="display:inline-flex; gap:3px; align-items:center;">
                                                            <input type="text" form="rejectForm_<?php echo (int)$req['id']; ?>" name="rejection_reason" placeholder="Reason" required style="width:76px; padding:2px 5px; font-size:0.68rem; border:1px solid var(--border-color); border-radius:4px;">
                                                            <button type="submit" form="rejectForm_<?php echo (int)$req['id']; ?>" class="btn btn-danger" style="padding:2px 6px; font-size:0.7rem;">✕</button>
                                                        </div>
                                                    </div>
                                                <?php else: ?>
                                                    <span class="badge badge-normal"><?php echo htmlspecialchars($displayStatus); ?></span>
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
                <div class="toolbar" style="margin-bottom:6px;"><h2 style="color:#c2410c;">3rd: Needed Qty</h2></div>
                <div class="excel-table-card" style="max-height:520px; overflow-y:auto;">
                    <table class="excel-grid">
                        <thead><tr><th>Item Details</th><th style="text-align:right; width:80px;">Needed Qty</th></tr></thead>
                        <tbody>
                            <?php if (empty($production_items)): ?>
                                <tr><td colspan="2" style="text-align:center; padding:16px; color:var(--success);">No needed quantity.</td></tr>
                            <?php else: ?>
                                <?php foreach ($production_items as $p_item): ?>
                                    <?php $onlyNeeded = max(0, (int)($p_item['needed_qty'] ?? $p_item['shortage_qty'] ?? 0)); ?>
                                    <tr>
                                        <td><strong><?php echo htmlspecialchars((string)$p_item['name']); ?></strong></td>
                                        <td style="text-align:right;"><strong style="color:#c2410c;">+<?php echo number_format($onlyNeeded); ?></strong></td>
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
            <p>Confirming <strong>Done &amp; For Delivery</strong> credits replenished stock into inventory and returns the order to <strong>Queue &amp; Production</strong> so the Approve button can be unlocked without moving straight to Shipping &amp; Tracking.</p>
        </header>

        <div class="toolbar">
            <h2>Ongoing / Pending for Production (<?php echo count($ongoing_production); ?>)</h2>
        </div>
        <div class="excel-table-card">
            <table class="excel-grid">
                <thead>
                    <tr><th>Prod ID</th><th>Batch Ref</th><th>Item</th><th>Needed Qty</th><th>Production Status</th><th>Order Status</th><th>Action</th></tr>
                </thead>
                <tbody>
                    <?php if (empty($ongoing_production)): ?>
                        <tr><td colspan="7" style="text-align:center; color:var(--text-muted); padding:28px;">No ongoing or pending items for production.</td></tr>
                    <?php else: ?>
                        <?php foreach ($ongoing_production as $pd): ?>
                            <?php
                            $pStat      = (string)($pd['prod_status_label'] ?? $pd['production_status'] ?? 'For Production');
                            $oStat      = (string)($pd['order_status_label'] ?? $pd['status'] ?? 'Pending');
                            $availStock = (int)($pd['available_stock'] ?? 0);
                            $ordQty     = (int)($pd['quantity'] ?? 0);
                            $rType      = strtoupper((string)($pd['request_type'] ?? 'STANDARD'));
                            $neededVal  = ($rType === 'SPECIAL') ? $ordQty : max(0, $ordQty - $availStock);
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
                                <td><strong><?php echo number_format($neededVal); ?></strong></td>
                                <td><span class="badge badge-warning"><?php echo htmlspecialchars($pStat); ?></span></td>
                                <td><?php echo formatMakatiOrderStatusBadge($oStat, $availStock, $ordQty); ?></td>
                                <td>
                                    <form method="POST" style="display:inline;">
                                        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars((string)$_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8'); ?>">
                                        <input type="hidden" name="action" value="mark_ready_for_delivery">
                                        <input type="hidden" name="prod_req_id" value="<?php echo (int)$pd['id']; ?>">
                                        <button type="submit" class="btn btn-success" style="padding:3px 8px; font-size:0.72rem;">Done &amp; For Delivery (+<?php echo $neededVal; ?> Stock)</button>
                                    </form>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>

        <div class="toolbar">
            <h2 style="color:#059669;">Completed / Delivered Production (<?php echo count($completed_production); ?>)</h2>
        </div>
        <div class="excel-table-card">
            <table class="excel-grid">
                <thead>
                    <tr><th>Prod ID</th><th>Batch Ref</th><th>Item</th><th>Needed Qty</th><th>Production Status</th><th>Order Status</th></tr>
                </thead>
                <tbody>
                    <?php if (empty($completed_production)): ?>
                        <tr><td colspan="6" style="text-align:center; color:var(--text-muted); padding:28px;">No completed or delivered production items yet.</td></tr>
                    <?php else: ?>
                        <?php foreach ($completed_production as $cp): ?>
                            <?php
                            $cPStat = (string)($cp['prod_status_label'] ?? $cp['production_status'] ?? 'Done & For Delivery');
                            $cOStat = (string)($cp['order_status_label'] ?? $cp['status'] ?? 'Pending');
                            ?>
                            <tr>
                                <td><code>#PRD-<?php echo (int)$cp['id']; ?></code></td>
                                <td><code><?php echo htmlspecialchars((string)($cp['batch_reference'] ?? 'N/A')); ?></code></td>
                                <td>
                                    <strong><?php echo htmlspecialchars((string)$cp['item_name']); ?></strong>
                                    <?php echo getReplenishmentBadgeHtml($cp); ?>
                                    <?php if (!empty($cp['effective_shipping_address'])): ?>
                                        <br><span class="ship-addr-text">📍 Ship To: <?php echo htmlspecialchars((string)$cp['effective_shipping_address']); ?></span>
                                    <?php endif; ?>
                                </td>
                                <td><strong>0</strong></td>
                                <td><span class="badge badge-success"><?php echo htmlspecialchars($cPStat); ?></span></td>
                                <td><span class="badge badge-normal"><?php echo htmlspecialchars($cOStat); ?></span></td>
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
                        <thead><tr><th>Tracking &amp; Window</th><th>Items &amp; Address</th><th>Schedule Date</th></tr></thead>
                        <tbody>
                            <?php if (empty($approved_orders)): ?>
                                <tr><td colspan="3" style="text-align:center; color:var(--text-muted); padding:20px;">No pending items to schedule.</td></tr>
                            <?php else: ?>
                                <?php foreach ($approved_orders as $req): ?>
                                    <?php
                                    $tf = getMakatiOrderTimeframe($req);
                                    $orderLines = !empty($req['items_in_order']) && is_array($req['items_in_order'])
                                        ? $req['items_in_order']
                                        : [['sku' => (string)($req['sku'] ?? 'N/A'), 'item_name' => (string)($req['item_name'] ?? 'Item'), 'quantity' => (int)($req['quantity'] ?? 0)]];
                                    ?>
                                    <tr>
                                        <td>
                                            <code><?php echo htmlspecialchars((string)($req['batch_ref_display'] ?? ('#TRK-' . (int)$req['id']))); ?></code><br>
                                            <small style="color:var(--text-muted);">Allowed: <strong><?php echo htmlspecialchars($tf['min']); ?></strong> to <strong><?php echo htmlspecialchars($tf['max']); ?></strong></small>
                                        </td>
                                        <td>
                                            <?php foreach ($orderLines as $ln): ?>
                                                <div style="margin-bottom:3px;">
                                                    <code><?php echo htmlspecialchars((string)$ln['sku']); ?></code>
                                                    <strong><?php echo htmlspecialchars((string)$ln['item_name']); ?></strong> (x<?php echo (int)$ln['quantity']; ?>)
                                                </div>
                                            <?php endforeach; ?>
                                            <?php echo getReplenishmentBadgeHtml($req); ?>
                                            <?php if (!empty($req['effective_shipping_address'])): ?>
                                                <span class="ship-addr-text">📍 <?php echo htmlspecialchars((string)$req['effective_shipping_address']); ?></span>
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
                        <thead><tr><th>Tracking &amp; Date</th><th>Items &amp; Address</th><th style="text-align:center;">Action</th></tr></thead>
                        <tbody>
                            <?php if (empty($scheduled_orders)): ?>
                                <tr><td colspan="3" style="text-align:center; color:var(--text-muted); padding:20px;">No scheduled items ready.</td></tr>
                            <?php else: ?>
                                <?php foreach ($scheduled_orders as $req): ?>
                                    <?php
                                    $orderLines = !empty($req['items_in_order']) && is_array($req['items_in_order'])
                                        ? $req['items_in_order']
                                        : [['sku' => (string)($req['sku'] ?? 'N/A'), 'item_name' => (string)($req['item_name'] ?? 'Item'), 'quantity' => (int)($req['quantity'] ?? 0)]];
                                    ?>
                                    <tr>
                                        <td>
                                            <code><?php echo htmlspecialchars((string)($req['batch_ref_display'] ?? ('#TRK-' . (int)$req['id']))); ?></code><br>
                                            <small>Sched: <strong><?php echo htmlspecialchars((string)($req['scheduled_date'] ?? $req['target_date'] ?? '')); ?></strong></small>
                                        </td>
                                        <td>
                                            <?php foreach ($orderLines as $ln): ?>
                                                <div style="margin-bottom:3px;">
                                                    <code><?php echo htmlspecialchars((string)$ln['sku']); ?></code>
                                                    <strong><?php echo htmlspecialchars((string)$ln['item_name']); ?></strong> (x<?php echo (int)$ln['quantity']; ?>)
                                                </div>
                                            <?php endforeach; ?>
                                            <?php echo getReplenishmentBadgeHtml($req); ?>
                                            <?php if (!empty($req['effective_shipping_address'])): ?>
                                                <span class="ship-addr-text">📍 <?php echo htmlspecialchars((string)$req['effective_shipping_address']); ?></span>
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
                        <thead><tr><th>Tracking &amp; Status</th><th>Items &amp; Address</th><th>Delivery Confirmation</th></tr></thead>
                        <tbody>
                            <?php if (empty($shipped_orders)): ?>
                                <tr><td colspan="3" style="text-align:center; color:var(--text-muted); padding:20px;">No shipping records found.</td></tr>
                            <?php else: ?>
                                <?php foreach ($shipped_orders as $req): ?>
                                    <?php
                                    $isDelayed = ((string)($req['status'] ?? '') === 'Delayed');
                                    $orderLines = !empty($req['items_in_order']) && is_array($req['items_in_order'])
                                        ? $req['items_in_order']
                                        : [['sku' => (string)($req['sku'] ?? 'N/A'), 'item_name' => (string)($req['item_name'] ?? 'Item'), 'quantity' => (int)($req['quantity'] ?? 0)]];
                                    $modalLabel = !empty($req['batch_reference'])
                                        ? ('Batch ' . $req['batch_reference'] . ' (' . count($orderLines) . ' item(s))')
                                        : (string)($req['item_name'] ?? 'Item');
                                    ?>
                                    <tr>
                                        <td>
                                            <code><?php echo htmlspecialchars((string)($req['batch_ref_display'] ?? ('#TRK-' . (int)$req['id']))); ?></code><br>
                                            <span class="badge <?php echo $isDelayed ? 'badge-danger' : 'badge-normal'; ?>"><?php echo htmlspecialchars((string)($req['status'] ?? 'Shipped')); ?></span>
                                            <?php if ($isDelayed && !empty($req['delay_reason'])): ?>
                                                <br><small style="color:#dc2626;">Reason: <?php echo htmlspecialchars((string)$req['delay_reason']); ?></small>
                                            <?php endif; ?>
                                            <?php if (!empty($req['redelivery_date'])): ?>
                                                <br><small style="color:#0369a1;">Redelivery: <strong><?php echo htmlspecialchars((string)$req['redelivery_date']); ?></strong></small>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <?php foreach ($orderLines as $ln): ?>
                                                <div style="margin-bottom:3px;">
                                                    <code><?php echo htmlspecialchars((string)$ln['sku']); ?></code>
                                                    <strong><?php echo htmlspecialchars((string)$ln['item_name']); ?></strong> (x<?php echo (int)$ln['quantity']; ?>)
                                                </div>
                                            <?php endforeach; ?>
                                            <?php echo getReplenishmentBadgeHtml($req); ?>
                                            <?php if (!empty($req['effective_shipping_address'])): ?>
                                                <span class="ship-addr-text">📍 <?php echo htmlspecialchars((string)$req['effective_shipping_address']); ?></span>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <button type="button" class="btn btn-info" style="padding:4px 8px; font-size:0.72rem;"
                                                    onclick="openTransitModal(<?php echo (int)$req['id']; ?>, '<?php echo htmlspecialchars($modalLabel, ENT_QUOTES); ?>', '<?php echo htmlspecialchars((string)($req['delay_reason'] ?? ''), ENT_QUOTES); ?>', '<?php echo htmlspecialchars(str_replace(' ', 'T', substr((string)($req['redelivery_date'] ?? ''), 0, 16)), ENT_QUOTES); ?>')">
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
            <p>Showing only orders that have been confirmed as Completed or Delivered, grouped by Order/Batch Ref.</p>
        </header>
        <div class="excel-table-card">
            <table class="excel-grid">
                <thead>
                    <tr><th>Batch / Tracking Ref</th><th>Company &amp; Items</th><th>Marking &amp; Info</th><th>Qty</th><th>Audit Trail</th><th>Status</th></tr>
                </thead>
                <tbody>
                    <?php if (empty($completed_orders)): ?>
                        <tr><td colspan="6" style="text-align:center; color:var(--text-muted); padding:28px;">No completed or delivered records yet.</td></tr>
                    <?php else: ?>
                        <?php foreach ($completed_orders as $comp_item): ?>
                            <?php
                            $compLines = !empty($comp_item['items_in_order']) && is_array($comp_item['items_in_order'])
                                ? $comp_item['items_in_order']
                                : [['sku' => (string)($comp_item['sku'] ?? 'N/A'), 'item_name' => (string)($comp_item['item_name'] ?? 'Item'), 'quantity' => (int)($comp_item['quantity'] ?? 0)]];
                            $compTotalQty = !empty($comp_item['total_qty']) ? (int)$comp_item['total_qty'] : (int)($comp_item['quantity'] ?? 0);
                            ?>
                            <tr>
                                <td><code><?php echo htmlspecialchars((string)($comp_item['batch_ref_display'] ?? ('#TRK-' . (int)$comp_item['id']))); ?></code></td>
                                <td>
                                    <?php foreach ($compLines as $ln): ?>
                                        <div style="margin-bottom:3px;">
                                            <code><?php echo htmlspecialchars((string)$ln['sku']); ?></code>
                                            <strong><?php echo htmlspecialchars((string)$ln['item_name']); ?></strong> (x<?php echo (int)$ln['quantity']; ?>)
                                        </div>
                                    <?php endforeach; ?>
                                    <?php echo getReplenishmentBadgeHtml($comp_item); ?>
                                    <span class="branch-badge"><?php echo htmlspecialchars((string)($comp_item['branch'] ?? 'Makati')); ?></span>
                                    <?php if (!empty($comp_item['company_name'])): ?> • <small>🏢 <?php echo htmlspecialchars((string)$comp_item['company_name']); ?></small><?php endif; ?>
                                    <?php if (!empty($comp_item['effective_shipping_address'])): ?><br><span class="ship-addr-text">📍 <?php echo htmlspecialchars((string)$comp_item['effective_shipping_address']); ?></span><?php endif; ?>
                                </td>
                                <td>
                                    <?php echo !empty($comp_item['marking']) ? '<span class="badge-mark">' . htmlspecialchars((string)$comp_item['marking']) . '</span>' : '<small style="color:var(--text-muted);">No Marking</small>'; ?>
                                    <?php if (!empty($comp_item['care_of'])): ?><br><span class="badge-co">c/o <?php echo htmlspecialchars((string)$comp_item['care_of']); ?></span><?php endif; ?>
                                </td>
                                <td><strong><?php echo number_format($compTotalQty); ?></strong></td>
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
            <p>Manage companies/customers (including optional shipping address) and filter request history grouped by Batch Ref.</p>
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
                    <option value="Pending & Need More Stocks" <?php echo $q_status === 'Pending & Need More Stocks' ? 'selected' : ''; ?>>Pending &amp; Need More Stocks</option>
                    <option value="Approved" <?php echo $q_status === 'Approved' ? 'selected' : ''; ?>>Approved</option>
                    <option value="Scheduled" <?php echo $q_status === 'Scheduled' ? 'selected' : ''; ?>>Scheduled</option>
                    <option value="Shipped" <?php echo $q_status === 'Shipped' ? 'selected' : ''; ?>>Shipped</option>
                    <option value="Delayed" <?php echo $q_status === 'Delayed' ? 'selected' : ''; ?>>Delayed</option>
                    <option value="Done & For Delivery" <?php echo $q_status === 'Done & For Delivery' ? 'selected' : ''; ?>>Done &amp; For Delivery</option>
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
                <thead><tr><th>Batch Ref</th><th>Company &amp; Shipping Address</th><th>Item Descriptions</th><th>Requested By</th><th>Qty</th><th>Status</th><th>Timer</th></tr></thead>
                <tbody>
                    <?php if (empty($query_results)): ?>
                        <tr><td colspan="7" style="text-align:center; color:var(--text-muted); padding:28px;">No matching request history records found.</td></tr>
                    <?php else: ?>
                        <?php foreach ($query_results as $qr): ?>
                            <?php
                            $qLines = !empty($qr['items_in_order']) && is_array($qr['items_in_order'])
                                ? $qr['items_in_order']
                                : [['sku' => (string)($qr['sku'] ?? 'N/A'), 'item_name' => (string)($qr['item_name'] ?? 'Item'), 'quantity' => (int)($qr['quantity'] ?? 0)]];
                            $qTotalQty = !empty($qr['total_qty']) ? (int)$qr['total_qty'] : (int)($qr['quantity'] ?? 0);
                            ?>
                            <tr>
                                <td><code><?php echo htmlspecialchars((string)($qr['batch_ref_display'] ?? $qr['batch_reference'] ?? ('#REQ-' . (int)$qr['id']))); ?></code></td>
                                <td>
                                    <strong><?php echo htmlspecialchars((string)($qr['company_name'] ?? 'N/A')); ?></strong>
                                    <?php if (!empty($qr['effective_shipping_address'])): ?>
                                        <br><span class="ship-addr-text">📍 <?php echo htmlspecialchars((string)$qr['effective_shipping_address']); ?></span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php foreach ($qLines as $ln): ?>
                                        <div style="margin-bottom:3px;">
                                            <code><?php echo htmlspecialchars((string)$ln['sku']); ?></code>
                                            <strong><?php echo htmlspecialchars((string)$ln['item_name']); ?></strong> (x<?php echo (int)$ln['quantity']; ?>)
                                        </div>
                                    <?php endforeach; ?>
                                    <?php echo getReplenishmentBadgeHtml($qr); ?>
                                </td>
                                <td><?php echo htmlspecialchars((string)($qr['requested_by'] ?? '')); ?></td>
                                <td><strong><?php echo number_format($qTotalQty); ?></strong></td>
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
            <h1>General Information &amp; Security Audit Log</h1>
            <p>Spreadsheet ledger tracking stock adjustments, requests, approvals, replenishment confirmations, and unauthorized access attempts.</p>
        </header>
        <div class="excel-table-card">
            <table class="excel-grid">
                <thead><tr><th style="width:80px;">Log ID</th><th style="width:220px;">Event / Transaction Type</th><th>Description / Details</th><th style="width:120px; text-align:right;">Qty Impact</th><th style="width:165px;">Timestamp</th></tr></thead>
                <tbody>
                    <?php if (empty($git_logs)): ?>
                        <tr><td colspan="5" style="text-align:center; color:var(--text-muted); padding:28px;">No transaction logs recorded yet.</td></tr>
                    <?php else: ?>
                        <?php foreach ($git_logs as $log): ?>
                            <?php $isSecAlert = stripos((string)($log['transaction_type'] ?? ''), 'UNAUTHORIZED') !== false; ?>
                            <tr>
                                <td><code>#<?php echo (int)$log['id']; ?></code></td>
                                <td><span class="badge <?php echo $isSecAlert ? 'badge-danger' : 'badge-normal'; ?>"><?php echo htmlspecialchars((string)$log['transaction_type']); ?></span></td>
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

<!-- EDIT COMPANY / CUSTOMER MODAL -->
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
        if (!checkboxes[i].disabled) {
            checkboxes[i].checked = source.checked;
        }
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
        const stLower = String(o.status || '').toLowerCase();
        const isStillInQueue = stLower.indexOf('pending') === 0;

        if (isStillInQueue) {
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
                <td style="text-align:center;"><span class="badge badge-warning">${o.status || 'Pending'}</span></td>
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