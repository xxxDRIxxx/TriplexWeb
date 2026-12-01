<?php
declare(strict_types=1);

$autoload = __DIR__ . '/../vendor/autoload.php';
if (file_exists($autoload)) {
    require_once $autoload;
}

/**
 * Ensures required MS SQL tables and columns exist.
 */
function ensurePortalSchema(PDO $pdo): void
{
    $ddl = [
        "IF OBJECT_ID('dbo.branches', 'U') IS NULL
         CREATE TABLE dbo.branches (
             id INT IDENTITY(1,1) PRIMARY KEY,
             name NVARCHAR(100) NOT NULL UNIQUE,
             location NVARCHAR(150) NULL,
             is_active BIT NOT NULL DEFAULT 1
         )",
        "IF NOT EXISTS (SELECT 1 FROM dbo.branches WHERE LOWER(name) = 'makati')
         INSERT INTO dbo.branches (name, location) VALUES ('Makati', 'Makati Branch')",
        "IF NOT EXISTS (SELECT 1 FROM dbo.branches WHERE LOWER(name) = 'bicutan')
         INSERT INTO dbo.branches (name, location) VALUES ('Bicutan', 'Bicutan Branch')",
        "IF OBJECT_ID('dbo.companies', 'U') IS NULL
         CREATE TABLE dbo.companies (
             id INT IDENTITY(1,1) PRIMARY KEY,
             external_customer_id INT NULL,
             company_name NVARCHAR(255) NOT NULL UNIQUE,
             branch_id INT NULL,
             created_by NVARCHAR(120) NULL,
             created_at DATETIME2 NOT NULL DEFAULT SYSDATETIME()
         )",
        "IF OBJECT_ID('dbo.items', 'U') IS NULL
         CREATE TABLE dbo.items (
             id INT IDENTITY(1,1) PRIMARY KEY,
             external_item_id INT NULL,
             sku NVARCHAR(100) NULL,
             item_name NVARCHAR(255) NOT NULL,
             category_id INT NULL,
             branch_id INT NULL,
             quantity INT NOT NULL DEFAULT 0,
             reserved_qty INT NOT NULL DEFAULT 0,
             safety_stock INT NOT NULL DEFAULT 15,
             updated_at DATETIME2 NOT NULL DEFAULT SYSDATETIME()
         )",
        "IF OBJECT_ID('dbo.security_logs', 'U') IS NULL
         CREATE TABLE dbo.security_logs (
             id BIGINT IDENTITY(1,1) PRIMARY KEY,
             user_id INT NULL,
             username NVARCHAR(100) NULL,
             user_role NVARCHAR(60) NULL,
             branch_name NVARCHAR(80) NULL,
             event_type NVARCHAR(60) NOT NULL,
             description NVARCHAR(500) NOT NULL,
             ip_address NVARCHAR(64) NULL,
             user_agent NVARCHAR(255) NULL,
             created_at DATETIME2 NOT NULL DEFAULT SYSDATETIME()
         )",
    ];

    foreach ($ddl as $sql) {
        $pdo->exec($sql);
    }

    $colChecks = [
        ['dbo.companies', 'external_customer_id', 'INT NULL'],
        ['dbo.companies', 'branch_id', 'INT NULL'],
        ['dbo.companies', 'created_by', 'NVARCHAR(120) NULL'],
        ['dbo.items', 'external_item_id', 'INT NULL'],
        ['dbo.items', 'category_id', 'INT NULL'],
        ['dbo.items', 'branch_id', 'INT NULL'],
        ['dbo.items', 'quantity', 'INT NOT NULL DEFAULT 0'],
        ['dbo.items', 'reserved_qty', 'INT NOT NULL DEFAULT 0'],
        ['dbo.items', 'safety_stock', 'INT NOT NULL DEFAULT 15'],
        ['dbo.items', 'updated_at', 'DATETIME2 NOT NULL DEFAULT SYSDATETIME()'],
        ['dbo.stock_requests', 'branch_id', 'INT NULL'],
        ['dbo.stock_requests', 'rejection_reason', 'NVARCHAR(500) NULL'],
    ];

    $checkCol = $pdo->prepare('SELECT COL_LENGTH(:tbl, :col)');
    foreach ($colChecks as [$table, $col, $def]) {
        if ($pdo->query("SELECT OBJECT_ID('{$table}', 'U')")->fetchColumn() === null) {
            continue;
        }
        $checkCol->execute([':tbl' => $table, ':col' => $col]);
        if ($checkCol->fetchColumn() === null) {
            $pdo->exec("ALTER TABLE {$table} ADD [{$col}] {$def}");
        }
    }
}

/**
 * Records security, login, query, import, and account action logs into dbo.security_logs.
 */
function logSecurityEvent(
    PDO $pdo,
    string $eventType,
    string $description,
    ?int $userId = null,
    ?string $username = null,
    ?string $userRole = null,
    ?string $branchName = null
): void {
    try {
        $uid   = $userId ?? (isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null);
        $uname = $username ?? (string)($_SESSION['username'] ?? $_SESSION['name'] ?? 'guest');
        $role  = $userRole ?? (string)($_SESSION['role'] ?? $_SESSION['role_name'] ?? 'User');
        $br    = $branchName ?? (string)($_SESSION['branch'] ?? 'System');
        $ip    = (string)($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0');
        $ua    = substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 250);

        $stmt = $pdo->prepare(
            "INSERT INTO dbo.security_logs
             (user_id, username, user_role, branch_name, event_type, description, ip_address, user_agent)
             VALUES (:uid, :uname, :role, :br, :etype, :descr, :ip, :ua)"
        );
        $stmt->execute([
            ':uid'   => $uid,
            ':uname' => $uname,
            ':role'  => $role,
            ':br'    => $br,
            ':etype' => $eventType,
            ':descr' => substr($description, 0, 495),
            ':ip'    => $ip,
            ':ua'    => $ua,
        ]);
    } catch (Throwable $e) {
        error_log('Security log insert failed: ' . $e->getMessage());
    }
}

/**
 * Logs non-empty search/filter queries made by accounts so IT/Admin can audit queries.
 */
function logQueryActivity(PDO $pdo, string $moduleName, array $filters): void
{
    $nonEmpty = [];
    foreach ($filters as $key => $val) {
        $str = trim((string)$val);
        if ($str !== '') {
            $nonEmpty[] = "{$key}='{$str}'";
        }
    }
    if (empty($nonEmpty)) {
        return;
    }

    $signature = md5($moduleName . '|' . implode('&', $nonEmpty));
    if (($_SESSION['last_logged_query_sig'] ?? '') === $signature) {
        return;
    }
    $_SESSION['last_logged_query_sig'] = $signature;

    logSecurityEvent(
        $pdo,
        'QUERY_SEARCH',
        "[{$moduleName}] Queried with filters: " . implode(', ', $nonEmpty)
    );
}

function canViewAllBranchesInventory(): bool
{
    if (PHP_SESSION_ACTIVE !== session_status()) {
        return false;
    }

    $rawRole = $_SESSION['role'] ?? $_SESSION['role_name'] ?? '';
    if (is_array($rawRole)) {
        $rawRole = $rawRole['name'] ?? $rawRole['role_name'] ?? '';
    }
    $role = strtolower(trim((string)$rawRole));

    if (in_array($role, ['admin', 'it support', 'it', 'it supp'], true)) {
        return true;
    }

    $rawBranch = $_SESSION['branch'] ?? $_SESSION['branch_name'] ?? '';
    if (is_array($rawBranch)) {
        $rawBranch = $rawBranch['name'] ?? $rawBranch['branch_name'] ?? '';
    }
    $branch = strtolower(trim((string)$rawBranch));

    return in_array($branch, ['bicutan', 'makati bicutan hub'], true);
}

function canViewSecurityLogs(): bool
{
    $role = strtolower(trim((string)($_SESSION['role'] ?? $_SESSION['role_name'] ?? '')));
    return in_array($role, ['admin', 'it support', 'it', 'it supp'], true);
}

/**
 * Only Admin and Operations roles can approve or reject pending requests.
 * IT Support (e.g., it_demo) is restricted from making commercial/queue approvals.
 */
function canApproveOrRejectQueues(): bool
{
    $role = strtolower(trim((string)($_SESSION['role'] ?? $_SESSION['role_name'] ?? '')));
    return in_array($role, ['admin', 'operations'], true);
}

function getBranchIdByName(PDO $pdo, string $branchName): int
{
    $cleanInput = trim($branchName);
    if (stripos($cleanInput, 'bicutan') !== false) {
        $cleanInput = 'Bicutan';
    } elseif (stripos($cleanInput, 'makati') !== false) {
        $cleanInput = 'Makati';
    }

    $stmt = $pdo->prepare('SELECT TOP 1 id FROM dbo.branches WHERE LOWER(name) = LOWER(:name)');
    $stmt->execute([':name' => $cleanInput]);
    $id = $stmt->fetchColumn();
    if ($id !== false) {
        return (int)$id;
    }

    $formatted = ucfirst(strtolower($cleanInput));
    $ins = $pdo->prepare(
        'INSERT INTO dbo.branches (name, location) VALUES (:name, :loc);
         SELECT CAST(SCOPE_IDENTITY() AS INT);'
    );
    $ins->execute([':name' => $formatted, ':loc' => $formatted . ' Branch']);
    return (int)$ins->fetchColumn();
}

function cleanHeaderLabel(string $header): string
{
    $noBom = preg_replace('/^\xEF\xBB\xBF/', '', $header) ?? $header;
    return trim($noBom, " \t\n\r\0\x0B\"'");
}

function normalizeHeaderKey(string $header): string
{
    $clean = cleanHeaderLabel($header);
    return strtolower(preg_replace('/[^a-z0-9]+/i', '', $clean) ?? '');
}

/**
 * @param array<string, mixed> $sampleRow
 * @param array<int, string> $candidates
 */
function hasMatchingHeader(array $sampleRow, array $candidates): bool
{
    $normCandidates = array_map('normalizeHeaderKey', $candidates);
    foreach (array_keys($sampleRow) as $k) {
        if (in_array(normalizeHeaderKey((string)$k), $normCandidates, true)) {
            return true;
        }
    }
    return false;
}

/**
 * @param array<string, mixed> $row
 * @param array<int, string> $candidates
 */
function pickRowValue(array $row, array $candidates): string
{
    foreach ($candidates as $cand) {
        if (array_key_exists($cand, $row) && $row[$cand] !== null) {
            $val = trim((string)$row[$cand]);
            if ($val !== '') {
                return $val;
            }
        }
    }

    $normMap = [];
    foreach ($row as $k => $v) {
        if ($v !== null) {
            $normMap[normalizeHeaderKey((string)$k)] = trim((string)$v);
        }
    }

    foreach ($candidates as $cand) {
        $nk = normalizeHeaderKey($cand);
        if (isset($normMap[$nk]) && $normMap[$nk] !== '') {
            return $normMap[$nk];
        }
    }

    return '';
}

function colRefToIndex(string $cellRef): int
{
    $letters = preg_replace('/[^A-Z]/i', '', strtoupper($cellRef)) ?? 'A';
    $idx = 0;
    for ($i = 0, $len = strlen($letters); $i < $len; $i++) {
        $idx = ($idx * 26) + (ord($letters[$i]) - 64);
    }
    return max(0, $idx - 1);
}

/**
 * @return array<int, array<int, string>>
 */
function readXlsxGrid(string $tmpPath): array
{
    if (!class_exists('ZipArchive')) {
        throw new RuntimeException('ZipArchive extension is not enabled in PHP.');
    }

    $zip = new ZipArchive();
    if ($zip->open($tmpPath) !== true) {
        throw new RuntimeException('Unable to open spreadsheet ZIP archive.');
    }

    $sharedStrings = [];
    $sharedXml = $zip->getFromName('xl/sharedStrings.xml');
    if ($sharedXml !== false) {
        $sxml = @simplexml_load_string($sharedXml);
        if ($sxml) {
            foreach ($sxml->si as $si) {
                if (isset($si->t)) {
                    $sharedStrings[] = (string)$si->t;
                } elseif (isset($si->r)) {
                    $text = '';
                    foreach ($si->r as $run) {
                        $text .= (string)($run->t ?? '');
                    }
                    $sharedStrings[] = $text;
                } else {
                    $sharedStrings[] = '';
                }
            }
        }
    }

    $sheetXml = $zip->getFromName('xl/worksheets/sheet1.xml');
    if ($sheetXml === false) {
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = (string)$zip->getNameIndex($i);
            if (preg_match('#^xl/worksheets/sheet\d+\.xml$#i', $name)) {
                $sheetXml = $zip->getFromIndex($i);
                break;
            }
        }
    }
    $zip->close();

    if ($sheetXml === false) {
        throw new RuntimeException('Worksheet XML not found in spreadsheet archive.');
    }

    $xml = @simplexml_load_string($sheetXml);
    if (!$xml || !isset($xml->sheetData->row)) {
        return [];
    }

    $grid = [];
    foreach ($xml->sheetData->row as $rowNode) {
        $rowArr = [];
        foreach ($rowNode->c as $cellNode) {
            $ref = (string)($cellNode['r'] ?? '');
            $colIdx = $ref !== '' ? colRefToIndex($ref) : count($rowArr);
            $type = (string)($cellNode['t'] ?? '');
            $val = '';

            if ($type === 's') {
                $sIdx = (int)($cellNode->v ?? -1);
                $val = $sharedStrings[$sIdx] ?? '';
            } elseif ($type === 'inlineStr' && isset($cellNode->is->t)) {
                $val = (string)$cellNode->is->t;
            } elseif (isset($cellNode->v)) {
                $val = (string)$cellNode->v;
            }

            $rowArr[$colIdx] = trim($val);
        }
        if (!empty($rowArr)) {
            ksort($rowArr);
            $grid[] = $rowArr;
        }
    }

    return $grid;
}

/**
 * @return array<int, array<string, mixed>>
 */
function parseHtmlTableXls(string $rawHtml): array
{
    if (!class_exists('DOMDocument')) {
        return [];
    }
    $dom = new DOMDocument();
    @$dom->loadHTML($rawHtml);
    $trs = $dom->getElementsByTagName('tr');
    if ($trs->length < 2) {
        return [];
    }

    $headers = [];
    $firstCells = $trs->item(0)?->getElementsByTagName('th');
    if (!$firstCells || $firstCells->length === 0) {
        $firstCells = $trs->item(0)?->getElementsByTagName('td');
    }
    if (!$firstCells) {
        return [];
    }
    foreach ($firstCells as $cell) {
        $headers[] = cleanHeaderLabel($cell->textContent);
    }

    $out = [];
    for ($i = 1; $i < $trs->length; $i++) {
        $tds = $trs->item($i)?->getElementsByTagName('td');
        if (!$tds || $tds->length === 0) {
            continue;
        }
        $item = [];
        foreach ($headers as $idx => $col) {
            if ($col !== '') {
                $item[$col] = $tds->item($idx) ? trim($tds->item($idx)->textContent) : null;
            }
        }
        if (!empty(array_filter($item, static fn($v) => $v !== null && trim((string)$v) !== ''))) {
            $out[] = $item;
        }
    }
    return $out;
}

/**
 * @return array<int, array<string, mixed>>
 */
function parseImportRows(string $tmpPath, string $originalName): array
{
    $headChunk = file_get_contents($tmpPath, false, null, 0, 512) ?: '';
    $isZipArchive = (strncmp($headChunk, "PK\x03\x04", 4) === 0);

    if (class_exists('\PhpOffice\PhpSpreadsheet\IOFactory')) {
        $sheet = \PhpOffice\PhpSpreadsheet\IOFactory::load($tmpPath)->getActiveSheet();
        $rows  = $sheet->toArray(null, true, true, false);
        if (count($rows) < 2) {
            return [];
        }
        $headers = array_map(static fn($h) => cleanHeaderLabel((string)$h), $rows[0]);
        $out = [];
        for ($i = 1, $n = count($rows); $i < $n; $i++) {
            $item = [];
            foreach ($headers as $idx => $col) {
                if ($col !== '') {
                    $item[$col] = $rows[$i][$idx] ?? null;
                }
            }
            if (!empty(array_filter($item, static fn($v) => $v !== null && trim((string)$v) !== ''))) {
                $out[] = $item;
            }
        }
        return $out;
    }

    if ($isZipArchive) {
        $grid = readXlsxGrid($tmpPath);
        if (count($grid) < 2) {
            return [];
        }
        $headers = [];
        foreach ($grid[0] as $colIdx => $hVal) {
            $headers[$colIdx] = cleanHeaderLabel((string)$hVal);
        }
        $out = [];
        for ($i = 1, $n = count($grid); $i < $n; $i++) {
            $item = [];
            foreach ($headers as $colIdx => $colName) {
                if ($colName !== '') {
                    $item[$colName] = $grid[$i][$colIdx] ?? null;
                }
            }
            if (!empty(array_filter($item, static fn($v) => $v !== null && trim((string)$v) !== ''))) {
                $out[] = $item;
            }
        }
        return $out;
    }

    if (stripos($headChunk, '<html') !== false || stripos($headChunk, '<table') !== false || stripos($headChunk, '<?xml') !== false) {
        $raw = file_get_contents($tmpPath) ?: '';
        $htmlRows = parseHtmlTableXls($raw);
        if (!empty($htmlRows)) {
            return $htmlRows;
        }
    }

    $ext = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
    if ($ext === 'csv' || $ext === 'txt' || strncmp($headChunk, "\xD0\xCF\x11\xE0", 4) !== 0) {
        $fp = fopen($tmpPath, 'rb');
        if ($fp === false) {
            return [];
        }

        $firstLine = fgets($fp);
        rewind($fp);
        $delimiter = ',';
        if ($firstLine !== false) {
            $cleanLine = preg_replace('/^\xEF\xBB\xBF/', '', $firstLine) ?? $firstLine;
            if (substr_count($cleanLine, ';') > substr_count($cleanLine, ',')) {
                $delimiter = ';';
            } elseif (substr_count($cleanLine, "\t") > substr_count($cleanLine, ',')) {
                $delimiter = "\t";
            }
        }

        $headers = fgetcsv($fp, 0, $delimiter);
        if (!$headers) {
            fclose($fp);
            return [];
        }
        $headers = array_map(static fn($h) => cleanHeaderLabel((string)$h), $headers);
        $out = [];
        while (($row = fgetcsv($fp, 0, $delimiter)) !== false) {
            $item = [];
            foreach ($headers as $idx => $col) {
                if ($col !== '') {
                    $item[$col] = $row[$idx] ?? null;
                }
            }
            if (!empty(array_filter($item, static fn($v) => $v !== null && trim((string)$v) !== ''))) {
                $out[] = $item;
            }
        }
        fclose($fp);
        return $out;
    }

    throw new RuntimeException('Legacy binary .xls file detected without PhpSpreadsheet. Save as .xlsx or .csv and re-upload.');
}

/**
 * Handles Single Add & File Import for Companies/Customers and Inventory Items.
 */
function handleCatalogImportAndAdd(PDO $pdo, ?int $branchId, string $branchLabel): ?string
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST' || empty($_POST['catalog_action'])) {
        return null;
    }

    @set_time_limit(300);
    $action = (string)$_POST['catalog_action'];
    $actor  = (string)($_SESSION['name'] ?? $_SESSION['username'] ?? 'User');

    if ($action === 'add_company_customer') {
        $name  = trim((string)($_POST['company_name'] ?? ''));
        $extId = (($_POST['external_customer_id'] ?? '') !== '' && ctype_digit((string)$_POST['external_customer_id']))
            ? (int)$_POST['external_customer_id']
            : null;

        if ($name === '' || $name === '.') {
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
            ':name'   => substr($name, 0, 250),
            ':bid'    => $branchId,
            ':by'     => $actor,
        ]);

        logSecurityEvent($pdo, 'ADD_COMPANY_CUSTOMER', "Added company/customer '{$name}' in {$branchLabel}");
        return 'company_added';
    }

    if ($action === 'import_company_customer') {
        if (empty($_FILES['company_customer_file']['tmp_name']) || ($_FILES['company_customer_file']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            $errCode = (int)($_FILES['company_customer_file']['error'] ?? -1);
            $_SESSION['import_error_detail'] = "Upload failed (PHP upload error code: {$errCode}).";
            return 'error_upload';
        }

        try {
            $rows = parseImportRows($_FILES['company_customer_file']['tmp_name'], (string)$_FILES['company_customer_file']['name']);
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
        foreach ($pdo->query('SELECT LOWER(company_name) FROM dbo.companies')->fetchAll(PDO::FETCH_COLUMN) as $en) {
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
                    ':bid'    => $branchId,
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
            "Imported {$inserted} companies/customers (skipped {$skipped}) in {$branchLabel} from " . basename((string)$_FILES['company_customer_file']['name'])
        );
        return 'import_success';
    }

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
            ':sku'    => substr($sku, 0, 95),
            ':name'   => substr($desc, 0, 250),
            ':cat_id' => $catId,
            ':bid'    => $branchId,
            ':qty'    => $qty,
        ]);

        logSecurityEvent($pdo, 'ADD_INVENTORY_ITEM', "Added item '{$desc}' (Qty: {$qty}) in {$branchLabel}");
        return 'item_added';
    }

    if ($action === 'import_inventory_file') {
        if (empty($_FILES['inventory_import_file']['tmp_name']) || ($_FILES['inventory_import_file']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            $errCode = (int)($_FILES['inventory_import_file']['error'] ?? -1);
            $_SESSION['import_error_detail'] = "Upload failed (PHP upload error code: {$errCode}).";
            return 'error_upload';
        }

        try {
            $rows = parseImportRows($_FILES['inventory_import_file']['tmp_name'], (string)$_FILES['inventory_import_file']['name']);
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

        if (!hasMatchingHeader($rows[0], $itemDescHeaders)) {
            $detectedCols = implode(', ', array_keys($rows[0]));
            $_SESSION['import_error_detail'] = "Expected InventoryItemDescription column, but found: [{$detectedCols}].";
            return 'error_wrong_columns';
        }

        $existingItems = [];
        $existingSkus  = [];
        $itemStmt = $pdo->query("SELECT LOWER(item_name) AS nm, LOWER(COALESCE(sku, '')) AS sk, branch_id FROM dbo.items");
        foreach ($itemStmt->fetchAll(PDO::FETCH_ASSOC) as $rowDb) {
            $dbName = (string)$rowDb['nm'];
            $dbSku  = (string)$rowDb['sk'];
            $dbBid  = $rowDb['branch_id'] !== null ? (int)$rowDb['branch_id'] : 0;
            $existingItems[$dbBid . '|' . $dbName] = true;
            if ($dbSku !== '') {
                $existingSkus[$dbSku] = true;
            }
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
                $desc = substr(pickRowValue($r, $itemDescHeaders), 0, 250);
                if ($desc === '' || preg_match('/^\d+$/', $desc)) {
                    $skipped++;
                    continue;
                }

                $lowerDesc = strtolower($desc);
                $branchKey = ((int)($branchId ?? 0)) . '|' . $lowerDesc;
                if (isset($existingItems[$branchKey])) {
                    $skipped++;
                    continue;
                }

                $extRaw = pickRowValue($r, $itemIdHeaders);
                $catRaw = pickRowValue($r, $categoryIdHeaders);

                $extId = ($extRaw !== '' && is_numeric($extRaw)) ? (int)$extRaw : null;
                $catId = ($catRaw !== '' && is_numeric($catRaw)) ? (int)$catRaw : 2;
                $sku   = $extId !== null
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
                    ':bid'    => $branchId,
                    ':qty'    => $defaultQty,
                ]);

                $existingItems[$branchKey] = true;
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

        $_SESSION['import_summary'] = "Inventory import ({$branchLabel}): {$inserted} items added, {$skipped} skipped.";
        logSecurityEvent(
            $pdo,
            'IMPORT_INVENTORY',
            "Imported {$inserted} inventory items (skipped {$skipped}) in {$branchLabel} from " . basename((string)$_FILES['inventory_import_file']['name'])
        );
        return 'import_success';
    }

    return null;
}