<?php
declare(strict_types=1);

$autoload = __DIR__ . '/../vendor/autoload.php';
if (file_exists($autoload)) {
    require_once $autoload;
}

if (!function_exists('e')) {
    function e(?string $value): string
    {
        return htmlspecialchars((string)($value ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}

function isItOrAdminRole(?string $role = null): bool
{
    $r = strtolower(trim((string)($role ?? $_SESSION['role'] ?? $_SESSION['role_name'] ?? '')));
    return in_array($r, ['admin', 'it support', 'it', 'it supp', 'administrator'], true);
}

function canViewAllBranchesInventory(): bool
{
    if (isItOrAdminRole()) {
        return true;
    }
    $branch = strtolower(trim((string)($_SESSION['branch'] ?? '')));
    return ($branch === 'bicutan' || $branch === 'makati bicutan hub');
}

function canApproveOrRejectQueues(): bool
{
    $role = strtolower(trim((string)($_SESSION['role'] ?? $_SESSION['role_name'] ?? '')));
    return in_array($role, ['admin', 'operations', 'manager', 'supervisor'], true);
}

function canViewSecurityLogs(): bool
{
    return isItOrAdminRole();
}

function getBranchIdByName(PDO $pdo, string $branchName): int
{
    $clean = trim($branchName);
    if ($clean === '') {
        return 1;
    }

    $aliases = [
        'makati'  => ['makati', 'makati hub', 'makati branch'],
        'bicutan' => ['bicutan', 'makati bicutan hub', 'bicutan hub', 'bicutan branch'],
    ];

    $lower = strtolower($clean);
    $candidates = [$lower];
    foreach ($aliases as $key => $list) {
        if ($lower === $key || in_array($lower, $list, true)) {
            $candidates = array_unique(array_merge([$key], $list));
            break;
        }
    }

    try {
        $stmt = $pdo->query("SELECT id, name FROM dbo.branches ORDER BY id ASC");
        $rows = $stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
        foreach ($rows as $row) {
            $rowLower = strtolower(trim((string)($row['name'] ?? '')));
            foreach ($candidates as $cand) {
                if ($rowLower === $cand || strpos($rowLower, $cand) !== false) {
                    return (int)$row['id'];
                }
            }
        }
    } catch (Throwable $ex) {
        error_log('getBranchIdByName fallback: ' . $ex->getMessage());
    }

    return (strpos($lower, 'bicutan') !== false) ? 2 : 1;
}

function ensurePortalSchema(PDO $pdo): void
{
    $pdo->exec("
        IF OBJECT_ID('dbo.branches', 'U') IS NULL
        BEGIN
            CREATE TABLE dbo.branches (
                id INT IDENTITY(1,1) PRIMARY KEY,
                name NVARCHAR(100) NOT NULL UNIQUE,
                created_at DATETIME2 NOT NULL DEFAULT SYSDATETIME()
            );
        END
    ");

    foreach (['Makati', 'Bicutan', 'Robinson', 'ACSie', 'BLS', 'Cervantes'] as $bName) {
        $chk = $pdo->prepare("SELECT COUNT(*) FROM dbo.branches WHERE LOWER(name) = LOWER(:n)");
        $chk->execute([':n' => $bName]);
        if ((int)$chk->fetchColumn() === 0) {
            $ins = $pdo->prepare("INSERT INTO dbo.branches (name) VALUES (:n)");
            $ins->execute([':n' => $bName]);
        }
    }

    $pdo->exec("
        IF OBJECT_ID('dbo.companies', 'U') IS NULL
        BEGIN
            CREATE TABLE dbo.companies (
                id INT IDENTITY(1,1) PRIMARY KEY,
                external_customer_id INT NULL,
                company_name NVARCHAR(255) NOT NULL,
                branch_id INT NULL,
                created_by NVARCHAR(255) NULL,
                created_at DATETIME2 NOT NULL DEFAULT SYSDATETIME()
            );
        END
    ");

    $pdo->exec("
        IF OBJECT_ID('dbo.items', 'U') IS NULL
        BEGIN
            CREATE TABLE dbo.items (
                id INT IDENTITY(1,1) PRIMARY KEY,
                external_item_id INT NULL,
                sku NVARCHAR(100) NULL,
                item_name NVARCHAR(255) NOT NULL,
                category_id INT NOT NULL DEFAULT 2,
                branch_id INT NULL,
                quantity INT NOT NULL DEFAULT 0,
                reserved_qty INT NOT NULL DEFAULT 0,
                safety_stock INT NOT NULL DEFAULT 15,
                created_at DATETIME2 NOT NULL DEFAULT SYSDATETIME(),
                updated_at DATETIME2 NOT NULL DEFAULT SYSDATETIME()
            );
        END
    ");

    $pdo->exec("
        IF OBJECT_ID('dbo.security_logs', 'U') IS NULL
        BEGIN
            CREATE TABLE dbo.security_logs (
                id INT IDENTITY(1,1) PRIMARY KEY,
                user_id INT NULL,
                username NVARCHAR(150) NULL,
                user_role NVARCHAR(100) NULL,
                branch_name NVARCHAR(100) NULL,
                event_type NVARCHAR(100) NOT NULL,
                description NVARCHAR(1000) NOT NULL,
                ip_address NVARCHAR(64) NULL,
                user_agent NVARCHAR(255) NULL,
                created_at DATETIME2 NOT NULL DEFAULT SYSDATETIME()
            );
        END
    ");

    $columnChecks = [
        ['dbo.companies', 'external_customer_id', 'INT NULL'],
        ['dbo.companies', 'branch_id', 'INT NULL'],
        ['dbo.companies', 'created_by', 'NVARCHAR(255) NULL'],
        ['dbo.companies', 'created_at', 'DATETIME2 NOT NULL DEFAULT SYSDATETIME()'],
        ['dbo.items', 'external_item_id', 'INT NULL'],
        ['dbo.items', 'sku', 'NVARCHAR(100) NULL'],
        ['dbo.items', 'category_id', 'INT NOT NULL DEFAULT 2'],
        ['dbo.items', 'branch_id', 'INT NULL'],
        ['dbo.items', 'quantity', 'INT NOT NULL DEFAULT 0'],
        ['dbo.items', 'reserved_qty', 'INT NOT NULL DEFAULT 0'],
        ['dbo.items', 'safety_stock', 'INT NOT NULL DEFAULT 15'],
        ['dbo.items', 'updated_at', 'DATETIME2 NOT NULL DEFAULT SYSDATETIME()'],
        ['dbo.security_logs', 'user_agent', 'NVARCHAR(255) NULL'],
        ['dbo.stock_requests', 'branch_id', 'INT NULL'],
        ['dbo.stock_requests', 'source_branch_id', 'INT NULL'],
        ['dbo.stock_requests', 'parent_request_id', 'INT NULL'],
        ['dbo.stock_requests', 'is_auto_transfer', 'BIT NOT NULL DEFAULT 0'],
        ['dbo.stock_requests', 'rejection_reason', 'NVARCHAR(500) NULL'],
    ];

    foreach ($columnChecks as [$table, $col, $def]) {
        $pdo->exec("
            IF OBJECT_ID('{$table}', 'U') IS NOT NULL AND COL_LENGTH('{$table}', '{$col}') IS NULL
                ALTER TABLE {$table} ADD [{$col}] {$def};
        ");
    }
}

function ensureNotificationSchema(PDO $pdo): void
{
    ensurePortalSchema($pdo);

    $pdo->exec("
        IF OBJECT_ID('dbo.branch_notifications', 'U') IS NULL
        BEGIN
            CREATE TABLE dbo.branch_notifications (
                id INT IDENTITY(1,1) PRIMARY KEY,
                target_branch_id INT NOT NULL,
                source_branch_id INT NULL,
                item_id INT NULL,
                related_request_id INT NULL,
                notif_type NVARCHAR(50) NOT NULL,
                title NVARCHAR(200) NOT NULL,
                message NVARCHAR(600) NOT NULL,
                is_read BIT NOT NULL DEFAULT 0,
                created_at DATETIME2 NOT NULL DEFAULT SYSDATETIME()
            );
        END
    ");
}

function logSecurityEvent(
    PDO $pdo,
    string $eventType,
    string $description,
    ?int $userId = null,
    ?string $username = null,
    ?string $role = null,
    ?string $branchName = null
): void {
    try {
        $uid   = $userId ?? (isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null);
        $uname = $username ?? (string)($_SESSION['username'] ?? $_SESSION['name'] ?? 'guest');
        $urole = $role ?? (string)($_SESSION['role'] ?? $_SESSION['role_name'] ?? 'guest');
        $ubr   = $branchName ?? (string)($_SESSION['branch'] ?? '');
        $ip    = (string)($_SERVER['REMOTE_ADDR'] ?? '');
        $ua    = substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 250);

        $stmt = $pdo->prepare(
            "INSERT INTO dbo.security_logs
             (user_id, username, user_role, branch_name, event_type, description, ip_address, user_agent, created_at)
             VALUES (:uid, :uname, :urole, :ubr, :etype, :descr, :ip, :ua, SYSDATETIME())"
        );
        $stmt->execute([
            ':uid'   => $uid,
            ':uname' => substr($uname, 0, 150),
            ':urole' => substr($urole, 0, 100),
            ':ubr'   => substr($ubr, 0, 100),
            ':etype' => substr($eventType, 0, 100),
            ':descr' => substr($description, 0, 1000),
            ':ip'    => substr($ip, 0, 64),
            ':ua'    => $ua,
        ]);
    } catch (Throwable $ex) {
        error_log('logSecurityEvent failed: ' . $ex->getMessage());
    }
}

function logQueryActivity(PDO $pdo, string $context, array $filters = []): void
{
    $active = [];
    foreach ($filters as $k => $v) {
        if ($v !== null && trim((string)$v) !== '') {
            $active[] = $k . '=' . trim((string)$v);
        }
    }
    if (empty($active)) {
        return;
    }
    logSecurityEvent($pdo, 'QUERY_SEARCH', "{$context} filters: " . implode(', ', $active));
}

function checkAndNotifyLowStock(PDO $pdo, int $itemId): void
{
    if ($itemId <= 0) {
        return;
    }

    $stmt = $pdo->prepare(
        "SELECT i.id, i.item_name, i.sku, i.branch_id, i.quantity,
                COALESCE(i.safety_stock, 15) AS safety_stock,
                b.name AS branch_name
         FROM dbo.items i
         LEFT JOIN dbo.branches b ON i.branch_id = b.id
         WHERE i.id = :id"
    );
    $stmt->execute([':id' => $itemId]);
    $item = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$item || empty($item['branch_id'])) {
        return;
    }

    $qty       = (int)$item['quantity'];
    $threshold = (int)$item['safety_stock'];
    $branchId  = (int)$item['branch_id'];

    if ($qty >= $threshold) {
        return;
    }

    $dupStmt = $pdo->prepare(
        "SELECT COUNT(*) FROM dbo.branch_notifications
         WHERE target_branch_id = :bid
           AND item_id = :iid
           AND notif_type = 'LOW_STOCK'
           AND is_read = 0"
    );
    $dupStmt->execute([':bid' => $branchId, ':iid' => $itemId]);
    if ((int)$dupStmt->fetchColumn() > 0) {
        return;
    }

    $branchName = (string)($item['branch_name'] ?? 'Branch');
    $title      = "Low Stock Alert: {$item['item_name']}";
    $message    = "{$branchName} stock for {$item['item_name']} ({$item['sku']}) is at {$qty} (below threshold of {$threshold}). Please request replenishment.";

    $ins = $pdo->prepare(
        "INSERT INTO dbo.branch_notifications (target_branch_id, item_id, notif_type, title, message)
         VALUES (:bid, :iid, 'LOW_STOCK', :title, :msg)"
    );
    $ins->execute([
        ':bid'   => $branchId,
        ':iid'   => $itemId,
        ':title' => $title,
        ':msg'   => $message,
    ]);
}

function deductItemStockSafely(PDO $pdo, int $itemId, int $deductQty): int
{
    if ($itemId <= 0 || $deductQty <= 0) {
        return 0;
    }

    $curStmt = $pdo->prepare('SELECT quantity FROM dbo.items WHERE id = :id');
    $curStmt->execute([':id' => $itemId]);
    $currentQty = max(0, (int)($curStmt->fetchColumn() ?: 0));
    $actualDeduct = min($currentQty, $deductQty);

    $upd = $pdo->prepare(
        'UPDATE dbo.items
         SET quantity = CASE WHEN quantity >= :q1 THEN quantity - :q2 ELSE 0 END,
             updated_at = SYSDATETIME()
         WHERE id = :id'
    );
    $upd->execute([
        ':q1' => $deductQty,
        ':q2' => $deductQty,
        ':id' => $itemId,
    ]);

    checkAndNotifyLowStock($pdo, $itemId);
    return $actualDeduct;
}

function processShortfallAndAutoTransfer(
    PDO $pdo,
    int $requestingBranchId,
    int $localItemId,
    int $requestedQty,
    int $parentRequestId,
    int $companyId,
    string $requestedBy,
    string $priority,
    string $targetDate,
    string $marking,
    string $careOf
): array {
    $stmt = $pdo->prepare(
        "SELECT i.id, i.external_item_id, i.sku, i.item_name, i.quantity,
                COALESCE(i.safety_stock, 15) AS safety_stock,
                b.name AS branch_name
         FROM dbo.items i
         LEFT JOIN dbo.branches b ON i.branch_id = b.id
         WHERE i.id = :id AND i.branch_id = :bid"
    );
    $stmt->execute([':id' => $localItemId, ':bid' => $requestingBranchId]);
    $localItem = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$localItem) {
        return [
            'is_short'           => false,
            'local_qty'          => 0,
            'shortfall'          => 0,
            'auto_requested_qty' => 0,
            'donor_branches'     => [],
        ];
    }

    $localQty  = (int)$localItem['quantity'];
    $threshold = (int)$localItem['safety_stock'];
    $reqBranch = (string)($localItem['branch_name'] ?? 'Requesting Branch');
    $extItemId = $localItem['external_item_id'];
    $itemName  = (string)$localItem['item_name'];

    if (($localQty - $requestedQty) < $threshold) {
        checkAndNotifyLowStock($pdo, $localItemId);
    }

    if ($localQty >= $requestedQty) {
        return [
            'is_short'           => false,
            'local_qty'          => $localQty,
            'shortfall'          => 0,
            'auto_requested_qty' => 0,
            'donor_branches'     => [],
        ];
    }

    $shortfall          = $requestedQty - max(0, $localQty);
    $remainingNeed      = $shortfall;
    $autoRequestedTotal = 0;
    $donorBranches      = [];

    $donorSql = "
        SELECT i.id AS donor_item_id, i.branch_id, b.name AS branch_name, i.quantity,
               COALESCE(i.safety_stock, 15) AS safety_stock,
               (i.quantity - COALESCE(i.safety_stock, 15)) AS extra_qty
        FROM dbo.items i
        JOIN dbo.branches b ON i.branch_id = b.id
        WHERE i.branch_id <> :req_bid
          AND i.quantity > COALESCE(i.safety_stock, 15)
          AND (
              (:ext_id IS NOT NULL AND i.external_item_id = :ext_id2)
              OR LOWER(LTRIM(RTRIM(i.item_name))) = LOWER(LTRIM(RTRIM(:iname)))
          )
        ORDER BY (i.quantity - COALESCE(i.safety_stock, 15)) DESC
    ";
    $donorStmt = $pdo->prepare($donorSql);
    $donorStmt->execute([
        ':req_bid' => $requestingBranchId,
        ':ext_id'  => $extItemId,
        ':ext_id2' => $extItemId,
        ':iname'   => $itemName,
    ]);
    $donors = $donorStmt->fetchAll(PDO::FETCH_ASSOC);

    $insTransfer = $pdo->prepare(
        "INSERT INTO dbo.stock_requests
         (batch_reference, company_id, branch_id, source_branch_id, parent_request_id, is_auto_transfer,
          requested_by, request_type, item_id, paper_item_name, marking, care_of,
          quantity, priority, target_date, status, receiving_status, created_at, updated_at)
         VALUES
         (:batch, :cid, :target_bid, :source_bid, :parent_id, 1,
          :req_by, 'AUTO_TRANSFER', :iid, :pname, :mk, :co,
          :qty, :prio, :tdate, 'Pending', 'For Receiving', SYSDATETIME(), SYSDATETIME())"
    );

    $getTransferId = $pdo->prepare(
        "SELECT TOP (1) id FROM dbo.stock_requests WHERE batch_reference = :bref ORDER BY id DESC"
    );

    $insNotif = $pdo->prepare(
        "INSERT INTO dbo.branch_notifications
         (target_branch_id, source_branch_id, item_id, related_request_id, notif_type, title, message)
         VALUES (:target_bid, :source_bid, :iid, :req_id, 'CROSS_BRANCH_REQUEST', :title, :msg)"
    );

    foreach ($donors as $d) {
        if ($remainingNeed <= 0) {
            break;
        }
        $extraAvailable = (int)$d['extra_qty'];
        if ($extraAvailable <= 0) {
            continue;
        }

        $allocQty      = min($remainingNeed, $extraAvailable);
        $donorBranchId = (int)$d['branch_id'];
        $donorName     = (string)$d['branch_name'];
        $autoBatch     = 'AUTO-TRF-' . date('Ymd-His') . '-' . strtoupper(substr(bin2hex(random_bytes(2)), 0, 4));

        $insTransfer->execute([
            ':batch'      => $autoBatch,
            ':cid'        => $companyId > 0 ? $companyId : null,
            ':target_bid' => $donorBranchId,
            ':source_bid' => $requestingBranchId,
            ':parent_id'  => $parentRequestId > 0 ? $parentRequestId : null,
            ':req_by'     => $requestedBy,
            ':iid'        => (int)$d['donor_item_id'],
            ':pname'      => $itemName,
            ':mk'         => $marking !== '' ? $marking : 'Auto Replenishment',
            ':co'         => $careOf,
            ':qty'        => $allocQty,
            ':prio'       => $priority,
            ':tdate'      => $targetDate,
        ]);

        $transferReqId = (int)($pdo->lastInsertId() ?: 0);
        if ($transferReqId <= 0) {
            $getTransferId->execute([':bref' => $autoBatch]);
            $transferReqId = (int)($getTransferId->fetchColumn() ?: 0);
        }

        $insNotif->execute([
            ':target_bid' => $donorBranchId,
            ':source_bid' => $requestingBranchId,
            ':iid'        => (int)$d['donor_item_id'],
            ':req_id'     => $transferReqId > 0 ? $transferReqId : null,
            ':title'      => "Incoming Auto-Transfer Request from {$reqBranch}",
            ':msg'        => "{$reqBranch} is short on {$itemName} and automatically requested {$allocQty} unit(s) from your surplus stock. Please Approve or Reject in Queues.",
        ]);

        $remainingNeed      -= $allocQty;
        $autoRequestedTotal += $allocQty;
        $donorBranches[]     = "{$donorName} ({$allocQty} units)";
    }

    return [
        'is_short'           => true,
        'local_qty'          => $localQty,
        'shortfall'          => $shortfall,
        'auto_requested_qty' => $autoRequestedTotal,
        'donor_branches'     => $donorBranches,
    ];
}

function getBranchUnreadNotifications(PDO $pdo, int $branchId): array
{
    if ($branchId <= 0) {
        return [];
    }

    $stmt = $pdo->prepare(
        "SELECT TOP 25 n.*, sb.name AS source_branch_name
         FROM dbo.branch_notifications n
         LEFT JOIN dbo.branches sb ON n.source_branch_id = sb.id
         WHERE n.target_branch_id = :bid AND n.is_read = 0
         ORDER BY n.created_at DESC"
    );
    $stmt->execute([':bid' => $branchId]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

function getPendingReplenishmentsForSourceBranch(PDO $pdo, int $sourceBranchId): array
{
    if ($sourceBranchId <= 0) {
        return [];
    }

    $stmt = $pdo->prepare(
        "SELECT r.id, r.batch_reference, r.quantity, r.status, r.created_at,
                COALESCE(i.item_name, r.paper_item_name, 'Item') AS item_name,
                tb.name AS fulfilling_branch_name
         FROM dbo.stock_requests r
         LEFT JOIN dbo.branches tb ON r.branch_id = tb.id
         LEFT JOIN dbo.items i ON r.item_id = i.id
         WHERE r.source_branch_id = :sbid
           AND r.request_type = 'AUTO_TRANSFER'
           AND r.status = 'Pending'
         ORDER BY r.created_at DESC"
    );
    $stmt->execute([':sbid' => $sourceBranchId]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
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

    throw new RuntimeException('Legacy binary .xls file detected without PhpSpreadsheet. Save the file as .xlsx or .csv in Excel and upload again.');
}

function handleCatalogPostAction(PDO $pdo, string $activeBranchName): ?string
{
    $catalogAction = trim((string)($_POST['catalog_action'] ?? ''));
    if ($catalogAction === '') {
        return null;
    }

    $branchId  = getBranchIdByName($pdo, $activeBranchName);
    $createdBy = (string)($_SESSION['name'] ?? $_SESSION['username'] ?? $activeBranchName);
    $prefix    = strtoupper(substr(preg_replace('/[^A-Za-z]/', '', $activeBranchName) ?: 'BR', 0, 3));

    if ($catalogAction === 'add_single_company' || $catalogAction === 'add_company_customer') {
        $companyName = trim((string)($_POST['company_name'] ?? ''));
        $extCustId   = (isset($_POST['external_customer_id']) && $_POST['external_customer_id'] !== '')
            ? (int)$_POST['external_customer_id']
            : null;

        if ($companyName === '' || $companyName === '.') {
            return 'error_company_name_required';
        }

        $chk = $pdo->prepare('SELECT TOP (1) id FROM dbo.companies WHERE LOWER(company_name) = LOWER(:cname)');
        $chk->execute([':cname' => $companyName]);
        if ($chk->fetchColumn() !== false) {
            return 'company_exists';
        }

        $ins = $pdo->prepare(
            'INSERT INTO dbo.companies (external_customer_id, company_name, branch_id, created_by, created_at)
             VALUES (:ext_id, :cname, :bid, :cby, SYSDATETIME())'
        );
        $ins->execute([
            ':ext_id' => $extCustId,
            ':cname'  => substr($companyName, 0, 250),
            ':bid'    => $branchId,
            ':cby'    => $createdBy,
        ]);
        logSecurityEvent($pdo, 'ADD_COMPANY_CUSTOMER', "Added company '{$companyName}' in {$activeBranchName}");
        return 'company_added';
    }

    if ($catalogAction === 'add_single_item' || $catalogAction === 'add_inventory_item') {
        $desc      = trim((string)($_POST['item_description'] ?? ''));
        $extItemId = (isset($_POST['external_item_id']) && $_POST['external_item_id'] !== '')
            ? (int)$_POST['external_item_id']
            : null;
        $catId     = max(1, (int)($_POST['category_id'] ?? 2));
        $qty       = max(0, (int)($_POST['quantity'] ?? 0));
        $sku       = trim((string)($_POST['sku'] ?? ''));
        if ($sku === '') {
            $sku = $extItemId !== null
                ? ($prefix . '-' . $extItemId)
                : ($prefix . '-' . strtoupper(substr(bin2hex(random_bytes(3)), 0, 6)));
        }

        if ($desc === '') {
            return 'error_item_desc_required';
        }

        $ins = $pdo->prepare(
            'INSERT INTO dbo.items
             (external_item_id, sku, item_name, category_id, branch_id, quantity, safety_stock, created_at, updated_at)
             VALUES (:ext_id, :sku, :name, :cat_id, :bid, :qty, 15, SYSDATETIME(), SYSDATETIME())'
        );
        $ins->execute([
            ':ext_id' => $extItemId,
            ':sku'    => substr($sku, 0, 95),
            ':name'   => substr($desc, 0, 250),
            ':cat_id' => $catId,
            ':bid'    => $branchId,
            ':qty'    => $qty,
        ]);
        $newItemId = (int)($pdo->lastInsertId() ?: 0);
        if ($newItemId > 0) {
            checkAndNotifyLowStock($pdo, $newItemId);
        }
        logSecurityEvent($pdo, 'ADD_INVENTORY_ITEM', "Added item '{$desc}' (Qty: {$qty}) in {$activeBranchName}");
        return 'item_added';
    }

    if ($catalogAction === 'import_companies_excel' || $catalogAction === 'import_company_customer') {
        $fileKey = isset($_FILES['customer_excel']) ? 'customer_excel' : 'company_customer_file';
        if (empty($_FILES[$fileKey]['tmp_name']) || ($_FILES[$fileKey]['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            return 'error_upload_error';
        }
        try {
            $rows = parseImportRows($_FILES[$fileKey]['tmp_name'], (string)$_FILES[$fileKey]['name']);
        } catch (Throwable $ex) {
            $_SESSION['import_error_detail'] = $ex->getMessage();
            return 'error_unsupported_spreadsheet';
        }

        $companyNameHeaders = ['CustomerName', 'customer_name', 'CompanyName', 'company_name', 'Name', 'Company', 'Customer'];
        $customerIdHeaders  = ['CustomerID', 'customer_id', 'CompanyID', 'company_id', 'ID'];
        if (!empty($rows) && !hasMatchingHeader($rows[0], $companyNameHeaders)) {
            $_SESSION['import_error_detail'] = 'Missing CustomerName / CompanyName column. Found: ' . implode(', ', array_keys($rows[0]));
            return 'error_wrong_columns';
        }

        $inserted = 0;
        $skipped  = 0;
        $pdo->beginTransaction();
        try {
            $chk = $pdo->prepare('SELECT TOP (1) id FROM dbo.companies WHERE LOWER(company_name) = LOWER(:cname)');
            $ins = $pdo->prepare(
                'INSERT INTO dbo.companies (external_customer_id, company_name, branch_id, created_by, created_at)
                 VALUES (:ext_id, :cname, :bid, :cby, SYSDATETIME())'
            );

            foreach ($rows as $row) {
                $cname = substr(pickRowValue($row, $companyNameHeaders), 0, 250);
                $extIdRaw = pickRowValue($row, $customerIdHeaders);
                if ($cname === '' || $cname === '.' || preg_match('/^\d+$/', $cname)) {
                    $skipped++;
                    continue;
                }
                $chk->execute([':cname' => $cname]);
                if ($chk->fetchColumn() !== false) {
                    $skipped++;
                    continue;
                }
                $ins->execute([
                    ':ext_id' => ($extIdRaw !== '' && is_numeric($extIdRaw)) ? (int)$extIdRaw : null,
                    ':cname'  => $cname,
                    ':bid'    => $branchId,
                    ':cby'    => $createdBy,
                ]);
                $inserted++;
            }
            $pdo->commit();
        } catch (Throwable $ex) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('Company import error: ' . $ex->getMessage());
            return 'error_import_failed';
        }

        $_SESSION['import_summary'] = "Imported {$inserted} companies/customers (skipped {$skipped}) into {$activeBranchName}.";
        logSecurityEvent($pdo, 'IMPORT_COMPANY_CUSTOMER', $_SESSION['import_summary']);
        return 'import_success';
    }

    if ($catalogAction === 'import_items_excel' || $catalogAction === 'import_inventory_file') {
        $fileKey = isset($_FILES['item_excel']) ? 'item_excel' : 'inventory_import_file';
        if (empty($_FILES[$fileKey]['tmp_name']) || ($_FILES[$fileKey]['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            return 'error_upload_error';
        }
        try {
            $rows = parseImportRows($_FILES[$fileKey]['tmp_name'], (string)$_FILES[$fileKey]['name']);
        } catch (Throwable $ex) {
            $_SESSION['import_error_detail'] = $ex->getMessage();
            return 'error_unsupported_spreadsheet';
        }

        $itemDescHeaders   = ['InventoryItemDescription', 'inventory_item_description', 'ItemDescription', 'ItemName', 'Description', 'Name'];
        $itemIdHeaders     = ['InventoryItemID', 'inventory_item_id', 'ItemID', 'SKU', 'ID'];
        $categoryIdHeaders = ['InventoryCategoryID', 'inventory_category_id', 'CategoryID', 'Category'];
        $qtyHeaders        = ['Quantity', 'quantity', 'Qty', 'qty', 'Stock', 'stock'];

        if (!empty($rows) && !hasMatchingHeader($rows[0], $itemDescHeaders)) {
            $_SESSION['import_error_detail'] = 'Missing InventoryItemDescription column. Found: ' . implode(', ', array_keys($rows[0]));
            return 'error_wrong_columns';
        }

        $defaultQty = max(0, (int)($_POST['default_import_qty'] ?? $_POST['default_qty'] ?? 0));
        $inserted   = 0;
        $skipped    = 0;

        $pdo->beginTransaction();
        try {
            $ins = $pdo->prepare(
                'INSERT INTO dbo.items
                 (external_item_id, sku, item_name, category_id, branch_id, quantity, safety_stock, created_at, updated_at)
                 VALUES (:ext_id, :sku, :name, :cat_id, :bid, :qty, 15, SYSDATETIME(), SYSDATETIME())'
            );

            foreach ($rows as $row) {
                $desc = substr(pickRowValue($row, $itemDescHeaders), 0, 250);
                if ($desc === '' || preg_match('/^\d+$/', $desc)) {
                    $skipped++;
                    continue;
                }

                $extRaw = pickRowValue($row, $itemIdHeaders);
                $catRaw = pickRowValue($row, $categoryIdHeaders);
                $qtyRaw = pickRowValue($row, $qtyHeaders);

                $extId  = ($extRaw !== '' && is_numeric($extRaw)) ? (int)$extRaw : null;
                $catId  = ($catRaw !== '' && is_numeric($catRaw)) ? max(1, (int)$catRaw) : 2;
                $rowQty = ($qtyRaw !== '' && is_numeric($qtyRaw)) ? max(0, (int)$qtyRaw) : $defaultQty;
                $sku    = $extId !== null
                    ? ($prefix . '-' . $extId)
                    : ($prefix . '-' . strtoupper(substr(bin2hex(random_bytes(3)), 0, 6)));

                $ins->execute([
                    ':ext_id' => $extId,
                    ':sku'    => substr($sku, 0, 95),
                    ':name'   => $desc,
                    ':cat_id' => $catId,
                    ':bid'    => $branchId,
                    ':qty'    => $rowQty,
                ]);
                $newItemId = (int)($pdo->lastInsertId() ?: 0);
                if ($newItemId > 0) {
                    checkAndNotifyLowStock($pdo, $newItemId);
                }
                $inserted++;
            }
            $pdo->commit();
        } catch (Throwable $ex) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('Item import error: ' . $ex->getMessage());
            return 'error_import_failed';
        }

        $_SESSION['import_summary'] = "Imported {$inserted} inventory items (skipped {$skipped}) into {$activeBranchName}.";
        logSecurityEvent($pdo, 'IMPORT_INVENTORY', $_SESSION['import_summary']);
        return 'import_success';
    }

    return null;
}