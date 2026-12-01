<?php
declare(strict_types=1);

require_once __DIR__ . '/portal_helpers.php';

function handleCatalogImportAndAdd(PDO $pdo, ?int $branchId = null, string $branchLabel = 'General'): ?string
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST' || empty($_POST['catalog_action'])) {
        return null;
    }

    $action = (string)$_POST['catalog_action'];
    $actor  = (string)($_SESSION['name'] ?? $_SESSION['username'] ?? 'User');

    // 1. Single Add Company / Customer
    if ($action === 'add_company_customer') {
        $name  = trim((string)($_POST['company_name'] ?? ''));
        $extId = (($_POST['external_customer_id'] ?? '') !== '' && ctype_digit((string)$_POST['external_customer_id']))
            ? (int)$_POST['external_customer_id']
            : null;

        if ($name === '') {
            return 'error_empty_name';
        }

        $chk = $pdo->prepare('SELECT TOP 1 id FROM dbo.companies WHERE LOWER(company_name) = LOWER(:name)');
        $chk->execute([':name' => $name]);
        if ($chk->fetchColumn() !== false) {
            return 'error_duplicate';
        }

        $stmt = $pdo->prepare(
            'INSERT INTO dbo.companies (external_customer_id, company_name, branch_id, created_by)
             VALUES (:ext_id, :name, :bid, :by)'
        );
        $stmt->execute([
            ':ext_id' => $extId,
            ':name'   => $name,
            ':bid'    => $branchId,
            ':by'     => $actor,
        ]);

        logSecurityEvent($pdo, 'ADD_COMPANY_CUSTOMER', "Added company/customer '{$name}' ({$branchLabel})");
        return 'company_added';
    }

    // 2. Import Company / Customer File
    if ($action === 'import_company_customer') {
        if (empty($_FILES['company_customer_file']['tmp_name']) || ($_FILES['company_customer_file']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            return 'error_upload';
        }

        try {
            $rows = parseImportRows($_FILES['company_customer_file']['tmp_name'], (string)$_FILES['company_customer_file']['name']);
        } catch (Throwable $e) {
            error_log('Company/Customer import parse failed: ' . $e->getMessage());
            return 'error_parser';
        }

        $inserted = 0;
        $skipped  = 0;
        $chkName  = $pdo->prepare('SELECT TOP 1 id FROM dbo.companies WHERE LOWER(company_name) = LOWER(:name)');
        $ins      = $pdo->prepare(
            'INSERT INTO dbo.companies (external_customer_id, company_name, branch_id, created_by)
             VALUES (:ext_id, :name, :bid, :by)'
        );

        $pdo->beginTransaction();
        try {
            foreach ($rows as $r) {
                $name = trim((string)($r['CustomerName'] ?? $r['customer_name'] ?? $r['CompanyName'] ?? $r['company_name'] ?? ''));
                $idRaw = $r['CustomerID'] ?? $r['customer_id'] ?? $r['CompanyID'] ?? null;
                if ($name === '' || $name === '.') {
                    $skipped++;
                    continue;
                }
                $chkName->execute([':name' => $name]);
                if ($chkName->fetchColumn() !== false) {
                    $skipped++;
                    continue;
                }
                $ins->execute([
                    ':ext_id' => ($idRaw !== null && is_numeric($idRaw)) ? (int)$idRaw : null,
                    ':name'   => $name,
                    ':bid'    => $branchId,
                    ':by'     => $actor,
                ]);
                $inserted++;
            }
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('Company/Customer import failed: ' . $e->getMessage());
            return 'error_import';
        }

        $_SESSION['import_summary'] = "Company/Customer import: {$inserted} added, {$skipped} skipped.";
        logSecurityEvent($pdo, 'IMPORT_COMPANY_CUSTOMER', "Imported {$inserted} companies/customers (skipped {$skipped}) in {$branchLabel}");
        return 'import_success';
    }

    // 3. Single Add Inventory Item
    if ($action === 'add_inventory_item') {
        $desc  = trim((string)($_POST['item_description'] ?? ''));
        $sku   = trim((string)($_POST['sku'] ?? ''));
        $catId = (($_POST['category_id'] ?? '') !== '' && is_numeric($_POST['category_id'])) ? (int)$_POST['category_id'] : 2;
        $qty   = max(0, (int)($_POST['quantity'] ?? 0));
        $extId = (($_POST['external_item_id'] ?? '') !== '' && ctype_digit((string)$_POST['external_item_id']))
            ? (int)$_POST['external_item_id']
            : null;

        if ($desc === '') {
            return 'error_empty_item';
        }
        if ($sku === '') {
            $sku = strtoupper(substr($branchLabel, 0, 3)) . '-' . strtoupper(substr(bin2hex(random_bytes(3)), 0, 6));
        }

        $stmt = $pdo->prepare(
            'INSERT INTO dbo.items (external_item_id, sku, item_name, category_id, branch_id, quantity, updated_at)
             VALUES (:ext_id, :sku, :name, :cat_id, :bid, :qty, SYSDATETIME())'
        );
        $stmt->execute([
            ':ext_id' => $extId,
            ':sku'    => $sku,
            ':name'   => $desc,
            ':cat_id' => $catId,
            ':bid'    => $branchId,
            ':qty'    => $qty,
        ]);

        logSecurityEvent($pdo, 'ADD_INVENTORY_ITEM', "Added item '{$desc}' (Qty: {$qty}) in {$branchLabel}");
        return 'item_added';
    }

    // 4. Import Inventory File
    if ($action === 'import_inventory_file') {
        if (empty($_FILES['inventory_import_file']['tmp_name']) || ($_FILES['inventory_import_file']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            return 'error_upload';
        }

        try {
            $rows = parseImportRows($_FILES['inventory_import_file']['tmp_name'], (string)$_FILES['inventory_import_file']['name']);
        } catch (Throwable $e) {
            error_log('Inventory import parse failed: ' . $e->getMessage());
            return 'error_parser';
        }

        $defaultQty = max(0, (int)($_POST['default_qty'] ?? 0));
        $prefix     = strtoupper(substr($branchLabel, 0, 3));
        $inserted   = 0;
        $skipped    = 0;

        $ins = $pdo->prepare(
            'INSERT INTO dbo.items (external_item_id, sku, item_name, category_id, branch_id, quantity, updated_at)
             VALUES (:ext_id, :sku, :name, :cat_id, :bid, :qty, SYSDATETIME())'
        );

        $pdo->beginTransaction();
        try {
            foreach ($rows as $r) {
                $desc = trim((string)($r['InventoryItemDescription'] ?? $r['inventory_item_description'] ?? $r['ItemName'] ?? $r['item_name'] ?? ''));
                if ($desc === '') {
                    $skipped++;
                    continue;
                }
                $extRaw = $r['InventoryItemID'] ?? $r['inventory_item_id'] ?? null;
                $catRaw = $r['InventoryCategoryID'] ?? $r['inventory_category_id'] ?? 2;
                $extId  = ($extRaw !== null && is_numeric($extRaw)) ? (int)$extRaw : null;
                $catId  = ($catRaw !== null && is_numeric($catRaw)) ? (int)$catRaw : 2;
                $sku    = $extId !== null ? ($prefix . '-' . $extId) : ($prefix . '-' . strtoupper(substr(bin2hex(random_bytes(3)), 0, 6)));

                $ins->execute([
                    ':ext_id' => $extId,
                    ':sku'    => $sku,
                    ':name'   => $desc,
                    ':cat_id' => $catId,
                    ':bid'    => $branchId,
                    ':qty'    => $defaultQty,
                ]);
                $inserted++;
            }
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('Inventory import failed: ' . $e->getMessage());
            return 'error_import';
        }

        $_SESSION['import_summary'] = "Inventory import: {$inserted} items added, {$skipped} skipped.";
        logSecurityEvent($pdo, 'IMPORT_INVENTORY', "Imported {$inserted} inventory items (skipped {$skipped}) in {$branchLabel}");
        return 'import_success';
    }

    return null;
}