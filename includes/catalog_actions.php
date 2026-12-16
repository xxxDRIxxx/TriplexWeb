<?php
declare(strict_types=1);

require_once __DIR__ . '/portal_helpers.php';

if (!function_exists('handleCatalogImportAndAdd')) {
    function handleCatalogImportAndAdd(PDO $pdo, ?int $branchId = null, string $branchLabel = 'General'): ?string
    {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST' || empty($_POST['catalog_action'])) {
            return null;
        }

        @set_time_limit(300);
        $action = strtolower(trim((string)$_POST['catalog_action']));
        $actor  = (string)($_SESSION['name'] ?? $_SESSION['username'] ?? 'User');
        $resolvedBranchId = ($branchId !== null && $branchId > 0) ? $branchId : getBranchIdByName($pdo, $branchLabel);

        // 1. Single Add Company / Customer
        if (in_array($action, ['add_company_customer', 'add_single_company', 'add_company'], true)) {
            $name  = trim((string)($_POST['company_name'] ?? ''));
            $extId = (($_POST['external_customer_id'] ?? '') !== '' && ctype_digit((string)$_POST['external_customer_id']))
                ? (int)$_POST['external_customer_id']
                : null;

            if ($name === '' || $name === '.') {
                return 'error_empty_name';
            }

            $chk = $pdo->prepare('SELECT TOP (1) id FROM dbo.companies WHERE LOWER(company_name) = LOWER(:name)');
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
                ':name'   => substr($name, 0, 250),
                ':bid'    => $resolvedBranchId,
                ':by'     => $actor,
            ]);

            logSecurityEvent($pdo, 'ADD_COMPANY_CUSTOMER', "Added company/customer '{$name}' ({$branchLabel})");
            return 'company_added';
        }

        // 2. Import Company / Customer File
        if (in_array($action, ['import_company_customer', 'import_companies_excel', 'import_companies'], true)) {
            $fileInfo = null;
            foreach (['company_customer_file', 'customer_excel', 'import_file', 'file'] as $key) {
                if (!empty($_FILES[$key]['tmp_name'])) {
                    $fileInfo = $_FILES[$key];
                    break;
                }
            }

            if ($fileInfo === null || (int)($fileInfo['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
                $errCode = (int)($fileInfo['error'] ?? -1);
                $_SESSION['import_error_detail'] = "Upload failed (PHP upload error code: {$errCode}).";
                return 'error_upload';
            }

            try {
                $rows = parseImportRows((string)$fileInfo['tmp_name'], (string)$fileInfo['name']);
            } catch (Throwable $e) {
                $_SESSION['import_error_detail'] = $e->getMessage();
                error_log('Company/Customer import parse failed: ' . $e->getMessage());
                return 'error_parser';
            }

            if (empty($rows)) {
                $_SESSION['import_error_detail'] = 'The uploaded file had no readable data rows.';
                return 'error_empty_file';
            }

            $companyNameHeaders = [
                'CustomerName', 'customer_name', 'customer name',
                'CompanyName', 'company_name', 'company name',
                'Company', 'Customer', 'Name', 'ClientName', 'client_name',
            ];
            $customerIdHeaders = [
                'CustomerID', 'customer_id', 'customer id',
                'CompanyID', 'company_id', 'company id', 'ID', 'Id',
            ];

            if (!hasMatchingHeader($rows[0], $companyNameHeaders)) {
                $detectedCols = implode(', ', array_keys($rows[0]));
                $_SESSION['import_error_detail'] = "Expected CustomerName / CompanyName column, but found: [{$detectedCols}].";
                return 'error_wrong_columns';
            }

            $existingNames = [];
            foreach ($pdo->query('SELECT LOWER(LTRIM(RTRIM(company_name))) FROM dbo.companies')->fetchAll(PDO::FETCH_COLUMN) as $en) {
                $existingNames[(string)$en] = true;
            }

            $inserted = 0;
            $skipped  = 0;
            $ins      = $pdo->prepare(
                'INSERT INTO dbo.companies (external_customer_id, company_name, branch_id, created_by)
                 VALUES (:ext_id, :name, :bid, :by)'
            );

            $pdo->beginTransaction();
            try {
                foreach ($rows as $r) {
                    $name  = substr(pickRowValue($r, $companyNameHeaders), 0, 250);
                    $idRaw = pickRowValue($r, $customerIdHeaders);

                    if ($name === '' || $name === '.' || preg_match('/^\d+$/', $name)) {
                        $skipped++;
                        continue;
                    }

                    $lowerKey = strtolower($name);
                    if (isset($existingNames[$lowerKey])) {
                        $skipped++;
                        continue;
                    }

                    $ins->execute([
                        ':ext_id' => ($idRaw !== '' && is_numeric($idRaw)) ? (int)$idRaw : null,
                        ':name'   => $name,
                        ':bid'    => $resolvedBranchId,
                        ':by'     => $actor,
                    ]);
                    $existingNames[$lowerKey] = true;
                    $inserted++;
                }
                $pdo->commit();
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                $_SESSION['import_error_detail'] = 'Database error during Customer import: ' . $e->getMessage();
                error_log('Company/Customer import failed: ' . $e->getMessage());
                return 'error_import';
            }

            $_SESSION['import_summary'] = "Company/Customer import ({$branchLabel}): {$inserted} added, {$skipped} skipped.";
            logSecurityEvent(
                $pdo,
                'IMPORT_COMPANY_CUSTOMER',
                "Imported {$inserted} companies/customers (skipped {$skipped}) in {$branchLabel} from " . basename((string)$fileInfo['name'])
            );
            return 'import_success';
        }

        // 3. Single Add Inventory Item
        if (in_array($action, ['add_inventory_item', 'add_single_item', 'add_item'], true)) {
            $desc   = trim((string)($_POST['item_description'] ?? $_POST['item_name'] ?? ''));
            $sku    = trim((string)($_POST['sku'] ?? ''));
            $catId  = (($_POST['category_id'] ?? '') !== '' && is_numeric($_POST['category_id'])) ? (int)$_POST['category_id'] : 2;
            $qty    = max(0, (int)($_POST['quantity'] ?? 0));
            $safety = max(0, (int)($_POST['safety_stock'] ?? 15));
            $extId  = (($_POST['external_item_id'] ?? '') !== '' && ctype_digit((string)$_POST['external_item_id']))
                ? (int)$_POST['external_item_id']
                : null;

            if ($desc === '') {
                return 'error_empty_item';
            }
            if ($sku === '') {
                $sku = strtoupper(substr($branchLabel, 0, 3)) . '-' . strtoupper(substr(bin2hex(random_bytes(3)), 0, 6));
            }

            $stmt = $pdo->prepare(
                'INSERT INTO dbo.items (external_item_id, sku, item_name, category_id, branch_id, quantity, reserved_qty, safety_stock, updated_at)
                 VALUES (:ext_id, :sku, :name, :cat_id, :bid, :qty, 0, :safety, SYSDATETIME())'
            );
            $stmt->execute([
                ':ext_id' => $extId,
                ':sku'    => substr($sku, 0, 95),
                ':name'   => substr($desc, 0, 250),
                ':cat_id' => $catId,
                ':bid'    => $resolvedBranchId,
                ':qty'    => $qty,
                ':safety' => $safety,
            ]);

            $newId = (int)($pdo->lastInsertId() ?: 0);
            if ($newId > 0 && function_exists('checkAndNotifyLowStock')) {
                checkAndNotifyLowStock($pdo, $newId);
            }

            logSecurityEvent($pdo, 'ADD_INVENTORY_ITEM', "Added item '{$desc}' (Qty: {$qty}) in {$branchLabel}");
            return 'item_added';
        }

        // 4. Import Inventory File
        if (in_array($action, ['import_inventory_file', 'import_items_excel', 'import_inventory'], true)) {
            $fileInfo = null;
            foreach (['inventory_import_file', 'item_excel', 'import_file', 'file'] as $key) {
                if (!empty($_FILES[$key]['tmp_name'])) {
                    $fileInfo = $_FILES[$key];
                    break;
                }
            }

            if ($fileInfo === null || (int)($fileInfo['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
                $errCode = (int)($fileInfo['error'] ?? -1);
                $_SESSION['import_error_detail'] = "Upload failed (PHP upload error code: {$errCode}).";
                return 'error_upload';
            }

            try {
                $rows = parseImportRows((string)$fileInfo['tmp_name'], (string)$fileInfo['name']);
            } catch (Throwable $e) {
                $_SESSION['import_error_detail'] = $e->getMessage();
                error_log('Inventory import parse failed: ' . $e->getMessage());
                return 'error_parser';
            }

            if (empty($rows)) {
                $_SESSION['import_error_detail'] = 'The uploaded inventory file had no readable data rows.';
                return 'error_empty_file';
            }

            $itemDescHeaders = [
                'InventoryItemDescription', 'inventory_item_description', 'inventory item description',
                'ItemDescription', 'item_description', 'item description',
                'ItemName', 'item_name', 'item name',
                'Description', 'description', 'ProductName', 'product_name', 'Name',
            ];
            $itemIdHeaders = [
                'InventoryItemID', 'inventory_item_id', 'inventory item id',
                'ItemID', 'item_id', 'item id', 'SKU', 'sku', 'ID', 'Id',
            ];
            $categoryIdHeaders = [
                'InventoryCategoryID', 'inventory_category_id', 'inventory category id',
                'CategoryID', 'category_id', 'category id', 'Category', 'category',
            ];
            $qtyHeaders = ['Quantity', 'quantity', 'Qty', 'qty', 'Stock', 'stock'];
            $safetyHeaders = ['SafetyStock', 'safety_stock', 'safety stock', 'Threshold', 'threshold'];

            if (!hasMatchingHeader($rows[0], $itemDescHeaders)) {
                $detectedCols = implode(', ', array_keys($rows[0]));
                $_SESSION['import_error_detail'] = "Expected InventoryItemDescription column, but found: [{$detectedCols}].";
                return 'error_wrong_columns';
            }

            $existingBranchItems = [];
            $existingSkus        = [];
            $itemStmt = $pdo->query("SELECT LOWER(LTRIM(RTRIM(item_name))) AS nm, LOWER(COALESCE(sku, '')) AS sk, branch_id FROM dbo.items");
            foreach ($itemStmt->fetchAll(PDO::FETCH_ASSOC) as $rowDb) {
                $dbName = (string)$rowDb['nm'];
                $dbSku  = (string)$rowDb['sk'];
                $dbBid  = $rowDb['branch_id'] !== null ? (int)$rowDb['branch_id'] : 0;
                $existingBranchItems[$dbBid . '|' . $dbName] = true;
                if ($dbSku !== '') {
                    $existingSkus[$dbSku] = true;
                }
            }

            $defaultQty    = max(0, (int)($_POST['default_qty'] ?? $_POST['default_import_qty'] ?? 0));
            $defaultSafety = max(0, (int)($_POST['default_safety_stock'] ?? 15));
            $prefix        = strtoupper(substr($branchLabel, 0, 3));
            $inserted      = 0;
            $skipped       = 0;
            $insertedIds   = [];

            $ins = $pdo->prepare(
                'INSERT INTO dbo.items (external_item_id, sku, item_name, category_id, branch_id, quantity, reserved_qty, safety_stock, updated_at)
                 VALUES (:ext_id, :sku, :name, :cat_id, :bid, :qty, 0, :safety, SYSDATETIME())'
            );

            $pdo->beginTransaction();
            try {
                foreach ($rows as $r) {
                    $desc = substr(pickRowValue($r, $itemDescHeaders), 0, 250);
                    if ($desc === '' || preg_match('/^\d+$/', $desc)) {
                        $skipped++;
                        continue;
                    }

                    $lowerDesc = strtolower($desc);
                    $branchKey = $resolvedBranchId . '|' . $lowerDesc;
                    if (isset($existingBranchItems[$branchKey])) {
                        $skipped++;
                        continue;
                    }

                    $extRaw    = pickRowValue($r, $itemIdHeaders);
                    $catRaw    = pickRowValue($r, $categoryIdHeaders);
                    $qtyRaw    = pickRowValue($r, $qtyHeaders);
                    $safetyRaw = pickRowValue($r, $safetyHeaders);

                    $extId  = ($extRaw !== '' && is_numeric($extRaw)) ? (int)$extRaw : null;
                    $catId  = ($catRaw !== '' && is_numeric($catRaw)) ? (int)$catRaw : 2;
                    $rowQty = ($qtyRaw !== '' && is_numeric($qtyRaw)) ? max(0, (int)$qtyRaw) : $defaultQty;
                    $rowSaf = ($safetyRaw !== '' && is_numeric($safetyRaw)) ? max(0, (int)$safetyRaw) : $defaultSafety;
                    $sku    = $extId !== null
                        ? ($prefix . '-' . $extId)
                        : ($prefix . '-' . strtoupper(substr(bin2hex(random_bytes(3)), 0, 6)));

                    if (isset($existingSkus[strtolower($sku)])) {
                        $sku = $sku . '-' . strtoupper(substr(bin2hex(random_bytes(2)), 0, 4));
                    }

                    $ins->execute([
                        ':ext_id' => $extId,
                        ':sku'    => substr($sku, 0, 95),
                        ':name'   => $desc,
                        ':cat_id' => $catId,
                        ':bid'    => $resolvedBranchId,
                        ':qty'    => $rowQty,
                        ':safety' => $rowSaf,
                    ]);

                    $newId = (int)($pdo->lastInsertId() ?: 0);
                    if ($newId > 0) {
                        $insertedIds[] = $newId;
                    }

                    $existingBranchItems[$branchKey] = true;
                    $existingSkus[strtolower($sku)] = true;
                    $inserted++;
                }
                $pdo->commit();
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                $_SESSION['import_error_detail'] = 'Database error during Inventory import: ' . $e->getMessage();
                error_log('Inventory import failed: ' . $e->getMessage());
                return 'error_import';
            }

            if (function_exists('checkAndNotifyLowStock')) {
                foreach ($insertedIds as $iid) {
                    checkAndNotifyLowStock($pdo, $iid);
                }
            }

            $_SESSION['import_summary'] = "Inventory import ({$branchLabel}): {$inserted} items added, {$skipped} skipped.";
            logSecurityEvent(
                $pdo,
                'IMPORT_INVENTORY',
                "Imported {$inserted} inventory items (skipped {$skipped}) in {$branchLabel} from " . basename((string)$fileInfo['name'])
            );
            return 'import_success';
        }

        return null;
    }
}