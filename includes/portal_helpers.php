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

if (!function_exists('normalizeSessionBranchString')) {
    function normalizeSessionBranchString(): string
    {
        $raw = $_SESSION['branch'] ?? '';
        if (is_array($raw)) {
            $raw = $raw['name'] ?? $raw['branch_name'] ?? '';
        }
        return strtolower(trim((string)$raw));
    }
}

if (!function_exists('canViewAllBranchesInventory')) {
    function canViewAllBranchesInventory(): bool
    {
        if (function_exists('isItOrAdminRole') && isItOrAdminRole()) {
            return true;
        }
        $role = strtolower(trim((string)($_SESSION['role'] ?? $_SESSION['role_name'] ?? '')));
        if (in_array($role, ['admin', 'administrator', 'it support', 'it', 'it supp'], true)) {
            return true;
        }
        $branch = normalizeSessionBranchString();
        return strpos($branch, 'bicutan') !== false || $branch === 'makati bicutan hub';
    }
}

if (!function_exists('isAdminOnlyRole')) {
    function isAdminOnlyRole(): bool
    {
        $role = strtolower(trim((string)($_SESSION['role'] ?? $_SESSION['role_name'] ?? '')));
        return in_array($role, ['admin', 'administrator'], true);
    }
}

if (!function_exists('canAcceptOrRejectBranchStock')) {
    function canAcceptOrRejectBranchStock(): bool
    {
        $role = strtolower(trim((string)($_SESSION['role'] ?? $_SESSION['role_name'] ?? '')));
        return in_array($role, ['admin', 'administrator', 'operations', 'logistics'], true);
    }
}

if (!function_exists('canApproveOrRejectQueues')) {
    function canApproveOrRejectQueues(): bool
    {
        $role = strtolower(trim((string)($_SESSION['role'] ?? $_SESSION['role_name'] ?? '')));
        return in_array($role, ['admin', 'administrator', 'operations', 'logistics', 'it support', 'it', 'manager', 'supervisor'], true);
    }
}

if (!function_exists('canViewSecurityLogs')) {
    function canViewSecurityLogs(): bool
    {
        if (function_exists('isItOrAdminRole')) {
            return isItOrAdminRole();
        }
        $role = strtolower(trim((string)($_SESSION['role'] ?? $_SESSION['role_name'] ?? '')));
        return in_array($role, ['admin', 'administrator', 'it support', 'it', 'it supp'], true);
    }
}

if (!function_exists('requireBranchAccess')) {
    function requireBranchAccess(PDO $pdo, string $requiredBranch, string $loginUrl): void
    {
        $reqClean = strtolower(trim($requiredBranch));
        $branch   = normalizeSessionBranchString();
        $role     = strtolower(trim((string)($_SESSION['role'] ?? $_SESSION['role_name'] ?? '')));
        $isGlobal = in_array($role, ['admin', 'administrator', 'it support', 'it', 'it supp'], true);
        $actor    = (string)($_SESSION['full_name'] ?? $_SESSION['name'] ?? $_SESSION['username'] ?? 'Guest');
        $uri      = (string)($_SERVER['REQUEST_URI'] ?? '');

        if (empty($_SESSION['logged_in'])) {
            logSecurityEvent($pdo, 'UNAUTHORIZED_ACCESS', "Unauthenticated access attempt to {$requiredBranch} module ({$uri})");
            header('Location: ' . $loginUrl);
            exit;
        }

        if (!$isGlobal && strpos($branch, $reqClean) === false) {
            logSecurityEvent(
                $pdo,
                'UNAUTHORIZED_ACCESS',
                "Unauthorized access attempt to {$requiredBranch} module ({$uri}) by {$actor} (assigned branch: {$branch}, role: {$role})"
            );
            http_response_code(403);
            die("<div style='font-family: sans-serif; padding: 24px; max-width: 540px; margin: 40px auto; background: #fef2f2; color: #991b1b; border: 1px solid #fecaca; border-radius: 10px;'>
                    <h3>Access Denied</h3>
                    <p>Your account (<strong>" . e($actor) . "</strong>) is not authorized to access the <strong>" . e(ucfirst($requiredBranch)) . "</strong> module. This attempt has been logged.</p>
                 </div>");
        }
    }
}

if (!function_exists('getItemReplenishmentPolicy')) {
    function getItemReplenishmentPolicy(string $itemName): string
    {
        $upper = strtoupper($itemName);
        if (strpos($upper, 'BOOKPAPER') !== false || strpos($upper, 'CARBONLESS') !== false) {
            return 'bicutan_production';
        }
        return 'any_other_branch';
    }
}

if (!function_exists('getBranchIdByName')) {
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
            $stmt = $pdo->query('SELECT id, name FROM dbo.branches ORDER BY id ASC');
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
            error_log('getBranchIdByName lookup error: ' . $ex->getMessage());
        }

        return (strpos($lower, 'bicutan') !== false) ? 2 : 1;
    }
}

if (!function_exists('getBranchNameById')) {
    function getBranchNameById(PDO $pdo, int $branchId): string
    {
        if ($branchId <= 0) {
            return 'Branch';
        }
        $stmt = $pdo->prepare('SELECT TOP (1) name FROM dbo.branches WHERE id = :id');
        $stmt->execute([':id' => $branchId]);
        $name = $stmt->fetchColumn();
        return ($name !== false && trim((string)$name) !== '') ? (string)$name : 'Branch #' . $branchId;
    }
}

if (!function_exists('ensurePortalSchema')) {
    function ensurePortalSchema(PDO $pdo): void
    {
        $ddl = [
            "IF OBJECT_ID('dbo.branches', 'U') IS NULL
             CREATE TABLE dbo.branches (
                 id INT IDENTITY(1,1) PRIMARY KEY,
                 name NVARCHAR(100) NOT NULL UNIQUE,
                 location NVARCHAR(150) NULL,
                 is_active BIT NOT NULL DEFAULT 1,
                 created_at DATETIME2 NOT NULL DEFAULT SYSDATETIME()
             )",
            "IF NOT EXISTS (SELECT 1 FROM dbo.branches WHERE LOWER(name) = 'makati')
             INSERT INTO dbo.branches (name, location) VALUES ('Makati', 'Makati Branch')",
            "IF NOT EXISTS (SELECT 1 FROM dbo.branches WHERE LOWER(name) = 'bicutan')
             INSERT INTO dbo.branches (name, location) VALUES ('Bicutan', 'Bicutan Branch')",
            "IF OBJECT_ID('dbo.companies', 'U') IS NULL
             CREATE TABLE dbo.companies (
                 id INT IDENTITY(1,1) PRIMARY KEY,
                 external_customer_id INT NULL,
                 company_name NVARCHAR(255) NOT NULL,
                 shipping_address NVARCHAR(500) NULL,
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
            ['dbo.companies', 'shipping_address', 'NVARCHAR(500) NULL'],
            ['dbo.companies', 'branch_id', 'INT NULL'],
            ['dbo.companies', 'created_by', 'NVARCHAR(120) NULL'],
            ['dbo.companies', 'created_at', 'DATETIME2 NOT NULL DEFAULT SYSDATETIME()'],
            ['dbo.items', 'external_item_id', 'INT NULL'],
            ['dbo.items', 'sku', 'NVARCHAR(100) NULL'],
            ['dbo.items', 'category_id', 'INT NULL'],
            ['dbo.items', 'branch_id', 'INT NULL'],
            ['dbo.items', 'quantity', 'INT NOT NULL DEFAULT 0'],
            ['dbo.items', 'reserved_qty', 'INT NOT NULL DEFAULT 0'],
            ['dbo.items', 'safety_stock', 'INT NOT NULL DEFAULT 15'],
            ['dbo.items', 'updated_at', 'DATETIME2 NOT NULL DEFAULT SYSDATETIME()'],
            ['dbo.security_logs', 'user_agent', 'NVARCHAR(255) NULL'],
        ];

        $checkCol = $pdo->prepare('SELECT COL_LENGTH(:tbl, :col)');
        foreach ($colChecks as [$table, $col, $def]) {
            $checkCol->execute([':tbl' => $table, ':col' => $col]);
            if ($checkCol->fetchColumn() === null) {
                $pdo->exec("ALTER TABLE {$table} ADD [{$col}] {$def}");
            }
        }
    }
}

if (!function_exists('ensureNotificationSchema')) {
    function ensureNotificationSchema(PDO $pdo): void
    {
        ensurePortalSchema($pdo);

        $pdo->exec("
            IF OBJECT_ID('dbo.branch_notifications', 'U') IS NULL
            BEGIN
                CREATE TABLE dbo.branch_notifications (
                    id INT IDENTITY(1,1) PRIMARY KEY,
                    target_user_id INT NULL,
                    target_branch_id INT NOT NULL,
                    source_branch_id INT NULL,
                    item_id INT NULL,
                    related_request_id INT NULL,
                    notif_type NVARCHAR(50) NOT NULL,
                    notif_category NVARCHAR(40) NOT NULL DEFAULT 'BRANCH',
                    title NVARCHAR(200) NOT NULL,
                    message NVARCHAR(700) NOT NULL,
                    is_seen BIT NOT NULL DEFAULT 0,
                    is_read BIT NOT NULL DEFAULT 0,
                    created_at DATETIME2 NOT NULL DEFAULT SYSDATETIME()
                );
            END
        ");

        $notifCols = [
            ['dbo.branch_notifications', 'target_user_id', 'INT NULL'],
            ['dbo.branch_notifications', 'notif_category', "NVARCHAR(40) NOT NULL DEFAULT 'BRANCH'"],
            ['dbo.branch_notifications', 'is_seen', 'BIT NOT NULL DEFAULT 0'],
            ['dbo.branch_notifications', 'is_read', 'BIT NOT NULL DEFAULT 0'],
        ];
        foreach ($notifCols as [$table, $col, $def]) {
            $pdo->exec("
                IF OBJECT_ID('{$table}', 'U') IS NOT NULL AND COL_LENGTH('{$table}', '{$col}') IS NULL
                    ALTER TABLE {$table} ADD [{$col}] {$def};
            ");
        }
    }
}

if (!function_exists('logSecurityEvent')) {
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
            $urole = $role ?? (string)($_SESSION['role'] ?? $_SESSION['role_name'] ?? 'User');
            $rawBr = $branchName ?? ($_SESSION['branch'] ?? 'System');
            if (is_array($rawBr)) {
                $rawBr = $rawBr['name'] ?? $rawBr['branch_name'] ?? 'System';
            }
            $ubr = (string)$rawBr;
            $ip  = (string)($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0');
            $ua  = substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 250);

            $stmt = $pdo->prepare(
                "INSERT INTO dbo.security_logs
                 (user_id, username, user_role, branch_name, event_type, description, ip_address, user_agent)
                 VALUES (:uid, :uname, :role, :br, :etype, :descr, :ip, :ua)"
            );
            $stmt->execute([
                ':uid'   => $uid,
                ':uname' => substr($uname, 0, 100),
                ':role'  => substr($urole, 0, 60),
                ':br'    => substr($ubr, 0, 80),
                ':etype' => substr($eventType, 0, 60),
                ':descr' => substr($description, 0, 495),
                ':ip'    => substr($ip, 0, 64),
                ':ua'    => $ua,
            ]);
        } catch (Throwable $ex) {
            error_log('Security log insert failed: ' . $ex->getMessage());
        }
    }
}

if (!function_exists('logQueryActivity')) {
    function logQueryActivity(PDO $pdo, string $moduleName, array $filters = []): void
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

        logSecurityEvent($pdo, 'QUERY_SEARCH', "[{$moduleName}] Queried with filters: " . implode(', ', $nonEmpty));
    }
}

if (!function_exists('createPortalNotification')) {
    function createPortalNotification(
        PDO $pdo,
        int $targetBranchId,
        string $notifType,
        string $title,
        string $message,
        ?int $sourceBranchId = null,
        ?int $itemId = null,
        ?int $relatedRequestId = null,
        ?int $targetUserId = null,
        string $notifCategory = 'BRANCH'
    ): void {
        $stmt = $pdo->prepare(
            "INSERT INTO dbo.branch_notifications
             (target_user_id, target_branch_id, source_branch_id, item_id, related_request_id, notif_type, notif_category, title, message, is_seen, is_read, created_at)
             VALUES (:uid, :tbid, :sbid, :iid, :reqid, :ntype, :ncat, :title, :msg, 0, 0, SYSDATETIME())"
        );
        $stmt->execute([
            ':uid'    => $targetUserId,
            ':tbid'   => max(1, $targetBranchId),
            ':sbid'   => $sourceBranchId,
            ':iid'    => $itemId,
            ':reqid'  => $relatedRequestId,
            ':ntype'  => substr($notifType, 0, 50),
            ':ncat'   => substr($notifCategory, 0, 40),
            ':title'  => substr($title, 0, 200),
            ':msg'    => substr($message, 0, 700),
        ]);
    }
}

if (!function_exists('checkAndNotifyLowStock')) {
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
               AND COALESCE(is_seen, 0) = 0
               AND COALESCE(is_read, 0) = 0"
        );
        $dupStmt->execute([':bid' => $branchId, ':iid' => $itemId]);
        if ((int)$dupStmt->fetchColumn() > 0) {
            return;
        }

        $itemName   = (string)$item['item_name'];
        $branchName = (string)($item['branch_name'] ?? 'Branch');
        createPortalNotification(
            $pdo,
            $branchId,
            'LOW_STOCK',
            "Low Stock — Below Min Threshold: {$itemName}",
            "{$branchName} stock for {$itemName} ({$item['sku']}) is at {$qty} (below min threshold of {$threshold}).",
            null,
            $itemId,
            null,
            null,
            'OTHER_BRANCH_STOCK'
        );
    }
}

if (!function_exists('deductItemStockSafely')) {
    function deductItemStockSafely(PDO $pdo, int $itemId, int $deductQty): int
    {
        if ($itemId <= 0 || $deductQty <= 0) {
            return 0;
        }

        $curStmt = $pdo->prepare('SELECT quantity FROM dbo.items WHERE id = :id');
        $curStmt->execute([':id' => $itemId]);
        $currentQty   = max(0, (int)($curStmt->fetchColumn() ?: 0));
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
}

if (!function_exists('markNotificationSeen')) {
    function markNotificationSeen(PDO $pdo, int $notifId): void
    {
        if ($notifId <= 0) {
            return;
        }
        $stmt = $pdo->prepare('UPDATE dbo.branch_notifications SET is_seen = 1, is_read = 1 WHERE id = :id');
        $stmt->execute([':id' => $notifId]);
    }
}

if (!function_exists('markAllNotificationsSeen')) {
    function markAllNotificationsSeen(PDO $pdo, int $branchId, ?int $userId = null): void
    {
        if ($userId !== null && $userId > 0) {
            $stmt = $pdo->prepare(
                'UPDATE dbo.branch_notifications
                 SET is_seen = 1, is_read = 1
                 WHERE target_user_id = :uid OR (target_user_id IS NULL AND target_branch_id = :bid)'
            );
            $stmt->execute([':uid' => $userId, ':bid' => $branchId]);
            return;
        }
        if ($branchId > 0) {
            $stmt = $pdo->prepare('UPDATE dbo.branch_notifications SET is_seen = 1, is_read = 1 WHERE target_branch_id = :bid');
            $stmt->execute([':bid' => $branchId]);
        }
    }
}

if (!function_exists('cleanHeaderLabel')) {
    function cleanHeaderLabel(string $header): string
    {
        $noBom = preg_replace('/^\xEF\xBB\xBF/', '', $header) ?? $header;
        return trim($noBom, " \t\n\r\0\x0B\"'");
    }
}

if (!function_exists('normalizeHeaderKey')) {
    function normalizeHeaderKey(string $header): string
    {
        $clean = cleanHeaderLabel($header);
        return strtolower(preg_replace('/[^a-z0-9]+/i', '', $clean) ?? '');
    }
}

if (!function_exists('hasMatchingHeader')) {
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
}

if (!function_exists('pickRowValue')) {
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
}

if (!function_exists('colRefToIndex')) {
    function colRefToIndex(string $cellRef): int
    {
        $letters = preg_replace('/[^A-Z]/i', '', strtoupper($cellRef)) ?? 'A';
        $idx = 0;
        for ($i = 0, $len = strlen($letters); $i < $len; $i++) {
            $idx = ($idx * 26) + (ord($letters[$i]) - 64);
        }
        return max(0, $idx - 1);
    }
}

if (!function_exists('readXlsxGrid')) {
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
}

if (!function_exists('parseHtmlTableXls')) {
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
}

if (!function_exists('parseImportRows')) {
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
}