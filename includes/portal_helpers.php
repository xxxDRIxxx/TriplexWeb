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

/**
 * Visibility rule:
 * - Bicutan branch and Admin/IT Support can view inventory across ALL branches.
 * - Makati and all other branches can ONLY view their own branch's inventory.
 */
if (!function_exists('canViewAllBranchesInventory')) {
    function canViewAllBranchesInventory(): bool
    {
        if (function_exists('isItOrAdminRole') && isItOrAdminRole()) {
            return true;
        }
        $role = strtolower(trim((string)($_SESSION['role'] ?? $_SESSION['role_name'] ?? '')));
        if (in_array($role, ['admin', 'it support', 'it', 'it supp', 'administrator'], true)) {
            return true;
        }
        $branch = strtolower(trim((string)($_SESSION['branch'] ?? '')));
        return strpos($branch, 'bicutan') !== false;
    }
}

if (!function_exists('canApproveOrRejectQueues')) {
    function canApproveOrRejectQueues(): bool
    {
        $role = strtolower(trim((string)($_SESSION['role'] ?? $_SESSION['role_name'] ?? '')));
        return in_array($role, ['admin', 'operations', 'it support', 'it', 'logistics', 'manager', 'supervisor'], true);
    }
}

if (!function_exists('canViewSecurityLogs')) {
    if (function_exists('isItOrAdminRole')) {
        function canViewSecurityLogs(): bool
        {
            return isItOrAdminRole();
        }
    } else {
        function canViewSecurityLogs(): bool
        {
            $role = strtolower(trim((string)($_SESSION['role'] ?? $_SESSION['role_name'] ?? '')));
            return in_array($role, ['admin', 'it support', 'it', 'it supp', 'administrator'], true);
        }
    }
}

/**
 * Sourcing rule by item name:
 * - BOOKPAPER and CARBONLESS can ONLY be retrieved/replenished from Bicutan.
 * - COPYPAPER and other items can be retrieved/replenished from any other branch.
 */
function getItemReplenishmentPolicy(string $itemName): string
{
    $upper = strtoupper($itemName);
    if (strpos($upper, 'BOOKPAPER') !== false || strpos($upper, 'CARBONLESS') !== false) {
        return 'bicutan_only';
    }
    return 'any_other_branch';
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
                updated_at DATETIME2 NOT NULL DEFAULT SYSDATETIME()
            );
        END
    ");

    // Automatically drop any legacy table-wide UNIQUE constraint on dbo.items(item_name)
    // so Makati and Bicutan can maintain separate branch inventory rows for the same item.
    try {
        $uqStmt = $pdo->query("
            SELECT kc.name
            FROM sys.key_constraints kc
            INNER JOIN sys.index_columns ic
                ON kc.parent_object_id = ic.object_id AND kc.unique_index_id = ic.index_id
            INNER JOIN sys.columns c
                ON ic.object_id = c.object_id AND ic.column_id = c.column_id
            WHERE kc.parent_object_id = OBJECT_ID('dbo.items')
              AND kc.type = 'UQ'
            GROUP BY kc.name
            HAVING COUNT(*) = 1 AND MAX(c.name) = 'item_name'
        ");
        if ($uqStmt) {
            foreach ($uqStmt->fetchAll(PDO::FETCH_COLUMN) as $uqName) {
                $safeName = str_replace(']', ']]', (string)$uqName);
                $pdo->exec("ALTER TABLE dbo.items DROP CONSTRAINT [{$safeName}]");
            }
        }
    } catch (Throwable $ex) {
        error_log('Drop global item_name unique constraint notice: ' . $ex->getMessage());
    }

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

    try {
        $pdo->exec("
            IF OBJECT_ID('dbo.items', 'U') IS NOT NULL
               AND NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = 'UX_items_branch_item_name' AND object_id = OBJECT_ID('dbo.items'))
            BEGIN
                CREATE UNIQUE INDEX UX_items_branch_item_name ON dbo.items (branch_id, item_name);
            END
        ");
    } catch (Throwable $ex) {
        error_log('Create UX_items_branch_item_name notice: ' . $ex->getMessage());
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
                target_user_id INT NULL,
                target_branch_id INT NOT NULL,
                source_branch_id INT NULL,
                item_id INT NULL,
                related_request_id INT NULL,
                notif_type NVARCHAR(50) NOT NULL,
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

function createPortalNotification(
    PDO $pdo,
    int $targetBranchId,
    string $notifType,
    string $title,
    string $message,
    ?int $sourceBranchId = null,
    ?int $itemId = null,
    ?int $relatedRequestId = null,
    ?int $targetUserId = null
): void {
    $stmt = $pdo->prepare(
        "INSERT INTO dbo.branch_notifications
         (target_user_id, target_branch_id, source_branch_id, item_id, related_request_id, notif_type, title, message, is_seen, is_read, created_at)
         VALUES (:uid, :tbid, :sbid, :iid, :reqid, :ntype, :title, :msg, 0, 0, SYSDATETIME())"
    );
    $stmt->execute([
        ':uid'    => $targetUserId,
        ':tbid'   => max(1, $targetBranchId),
        ':sbid'   => $sourceBranchId,
        ':iid'    => $itemId,
        ':reqid'  => $relatedRequestId,
        ':ntype'  => $notifType,
        ':title'  => substr($title, 0, 200),
        ':msg'    => substr($message, 0, 700),
    ]);
}

function notifyOrderRequestStakeholders(
    PDO $pdo,
    int $requestingBranchId,
    string $requestingBranchName,
    string $itemName,
    int $qty,
    int $requestId,
    string $batchRef,
    ?int $itemId = null
): void {
    $policy = getItemReplenishmentPolicy($itemName);
    $sourcingRuleText = ($policy === 'bicutan_only')
        ? 'Bookpaper/Carbonless rule: can only be retrieved from Bicutan branch.'
        : 'Copypaper/General rule: needs to get stocks from other branches if local stock is short.';

    $title = "New Order Request ({$batchRef})";
    $msg   = "{$requestingBranchName} requested {$qty} unit(s) of {$itemName}. {$sourcingRuleText}";

    try {
        $stmt = $pdo->prepare(
            "SELECT DISTINCT u.id, COALESCE(u.branch_id, :bid1) AS effective_branch_id
             FROM dbo.users u
             WHERE COALESCE(u.is_active, 1) = 1
               AND (
                   LOWER(LTRIM(RTRIM(COALESCE(u.role_name, u.[role], '')))) IN ('admin', 'operations', 'it support', 'it', 'logistics')
                   OR u.branch_id = :bid2
                   OR LOWER(LTRIM(RTRIM(COALESCE(u.branch, '')))) = LOWER(LTRIM(RTRIM(:bname)))
               )"
        );
        $stmt->execute([
            ':bid1'  => $requestingBranchId,
            ':bid2'  => $requestingBranchId,
            ':bname' => $requestingBranchName,
        ]);
        $recipients = $stmt->fetchAll(PDO::FETCH_ASSOC);

        if (!empty($recipients)) {
            foreach ($recipients as $rec) {
                $uid  = (int)$rec['id'];
                $tbid = (int)$rec['effective_branch_id'] > 0 ? (int)$rec['effective_branch_id'] : $requestingBranchId;
                createPortalNotification(
                    $pdo,
                    $tbid,
                    'ORDER_REQUEST',
                    $title,
                    $msg,
                    $requestingBranchId,
                    $itemId,
                    $requestId,
                    $uid
                );
            }
            return;
        }
    } catch (Throwable $ex) {
        error_log('notifyOrderRequestStakeholders fallback: ' . $ex->getMessage());
    }

    createPortalNotification(
        $pdo,
        $requestingBranchId,
        'ORDER_REQUEST',
        $title,
        $msg,
        $requestingBranchId,
        $itemId,
        $requestId,
        null
    );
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
           AND COALESCE(is_seen, 0) = 0
           AND COALESCE(is_read, 0) = 0"
    );
    $dupStmt->execute([':bid' => $branchId, ':iid' => $itemId]);
    if ((int)$dupStmt->fetchColumn() > 0) {
        return;
    }

    $itemName   = (string)$item['item_name'];
    $branchName = (string)($item['branch_name'] ?? 'Branch');
    $policy     = getItemReplenishmentPolicy($itemName);
    $ruleNote   = ($policy === 'bicutan_only')
        ? 'Bookpaper/Carbonless rule: can only be retrieved from Bicutan branch.'
        : 'Copypaper/General rule: needs to get stocks from other branches.';

    $title   = "Low Stock — To Produce: {$itemName}";
    $message = "{$branchName} stock for {$itemName} ({$item['sku']}) is at {$qty} (below threshold of {$threshold}). Please produce as it is below the threshold. {$ruleNote}";

    $ins = $pdo->prepare(
        "INSERT INTO dbo.branch_notifications (target_branch_id, item_id, notif_type, title, message, is_seen, is_read)
         VALUES (:bid, :iid, 'LOW_STOCK', :title, :msg, 0, 0)"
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
            'policy'             => 'any_other_branch',
        ];
    }

    $localQty  = (int)$localItem['quantity'];
    $threshold = (int)$localItem['safety_stock'];
    $reqBranch = (string)($localItem['branch_name'] ?? 'Requesting Branch');
    $extItemId = $localItem['external_item_id'];
    $itemName  = (string)$localItem['item_name'];
    $policy    = getItemReplenishmentPolicy($itemName);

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
            'policy'             => $policy,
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
    ";
    $donorParams = [
        ':req_bid' => $requestingBranchId,
        ':ext_id'  => $extItemId,
        ':ext_id2' => $extItemId,
        ':iname'   => $itemName,
    ];

    if ($policy === 'bicutan_only') {
        $donorSql .= " AND LOWER(b.name) LIKE '%bicutan%' ";
    }

    $donorSql .= " ORDER BY (i.quantity - COALESCE(i.safety_stock, 15)) DESC";

    $donorStmt = $pdo->prepare($donorSql);
    $donorStmt->execute($donorParams);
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
         (target_branch_id, source_branch_id, item_id, related_request_id, notif_type, title, message, is_seen, is_read)
         VALUES (:target_bid, :source_bid, :iid, :req_id, 'CROSS_BRANCH_REQUEST', :title, :msg, 0, 0)"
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
            ':title'      => "Incoming Replenishment Request from {$reqBranch}",
            ':msg'        => "{$reqBranch} is short on {$itemName} and requested {$allocQty} unit(s) from {$donorName}. Please review in Queues.",
        ]);

        $remainingNeed      -= $allocQty;
        $autoRequestedTotal += $allocQty;
        $donorBranches[]     = "{$donorName} ({$allocQty} units)";
    }

    if (empty($donorBranches)) {
        $guidanceMsg = ($policy === 'bicutan_only')
            ? "{$reqBranch} stock for {$itemName} is at {$localQty} (short by {$shortfall}). Bookpaper/Carbonless can only be retrieved from Bicutan branch, and stock is below threshold so please produce more."
            : "{$reqBranch} stock for {$itemName} is at {$localQty} (short by {$shortfall}). Needs to get stocks from other branches, and please produce more as stock is below threshold.";

        createPortalNotification(
            $pdo,
            $requestingBranchId,
            'SHORTFALL_PENDING',
            "Needs Stock / To Produce: {$itemName}",
            $guidanceMsg,
            null,
            $localItemId,
            $parentRequestId > 0 ? $parentRequestId : null,
            null
        );
    }

    return [
        'is_short'           => true,
        'local_qty'          => $localQty,
        'shortfall'          => $shortfall,
        'auto_requested_qty' => $autoRequestedTotal,
        'donor_branches'     => $donorBranches,
        'policy'             => $policy,
    ];
}

function markNotificationSeen(PDO $pdo, int $notifId): void
{
    if ($notifId <= 0) {
        return;
    }
    $stmt = $pdo->prepare('UPDATE dbo.branch_notifications SET is_seen = 1, is_read = 1 WHERE id = :id');
    $stmt->execute([':id' => $notifId]);
}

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

function getBranchNotifications(PDO $pdo, int $branchId, ?int $userId = null): array
{
    if ($userId !== null && $userId > 0) {
        $stmt = $pdo->prepare(
            "SELECT TOP 40 n.*, sb.name AS source_branch_name
             FROM dbo.branch_notifications n
             LEFT JOIN dbo.branches sb ON n.source_branch_id = sb.id
             WHERE n.target_user_id = :uid OR (n.target_user_id IS NULL AND n.target_branch_id = :bid)
             ORDER BY COALESCE(n.is_seen, 0) ASC, n.created_at DESC, n.id DESC"
        );
        $stmt->execute([':uid' => $userId, ':bid' => $branchId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    if ($branchId <= 0) {
        return [];
    }

    $stmt = $pdo->prepare(
        "SELECT TOP 40 n.*, sb.name AS source_branch_name
         FROM dbo.branch_notifications n
         LEFT JOIN dbo.branches sb ON n.source_branch_id = sb.id
         WHERE n.target_branch_id = :bid
         ORDER BY COALESCE(n.is_seen, 0) ASC, n.created_at DESC, n.id DESC"
    );
    $stmt->execute([':bid' => $branchId]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

function getBranchUnreadNotifications(PDO $pdo, int $branchId, ?int $userId = null): array
{
    $all = getBranchNotifications($pdo, $branchId, $userId);
    return array_values(array_filter($all, static fn(array $n): bool => empty($n['is_seen']) && empty($n['is_read'])));
}

function countUnseenNotifications(array $notifications): int
{
    $count = 0;
    foreach ($notifications as $n) {
        if (empty($n['is_seen']) && empty($n['is_read'])) {
            $count++;
        }
    }
    return $count;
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

    throw new RuntimeException('Legacy binary .xls file detected without PhpSpreadsheet. Save as .xlsx or .csv and re-upload.');
}

function findUploadedCatalogFile(array $preferredKeys): ?array
{
    foreach ($preferredKeys as $key) {
        if (!empty($_FILES[$key]['tmp_name'])) {
            return $_FILES[$key];
        }
    }
    foreach ($_FILES as $finfo) {
        if (is_array($finfo) && !empty($finfo['tmp_name'])) {
            return $finfo;
        }
    }
    return null;
}

function handleCatalogImportAndAdd(PDO $pdo, ?int $branchId, string $branchLabel): ?string
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST' || empty($_POST['catalog_action'])) {
        return null;
    }

    @set_time_limit(300);
    $rawAction = strtolower(trim((string)$_POST['catalog_action']));
    $actor     = (string)($_SESSION['name'] ?? $_SESSION['username'] ?? 'User');
    $resolvedBranchId = ($branchId !== null && $branchId > 0) ? $branchId : getBranchIdByName($pdo, $branchLabel);

    $uploadedItemFile = findUploadedCatalogFile(['inventory_import_file', 'item_excel', 'import_file', 'file']);
    $uploadedCompFile = findUploadedCatalogFile(['company_customer_file', 'customer_excel', 'import_file', 'file']);

    $isSingleItem = in_array($rawAction, [
        'add_inventory_item', 'add_single_item', 'add_item_single', 'add_item',
    ], true);

    $isSingleCompany = !$isSingleItem && in_array($rawAction, [
        'add_company_customer', 'add_single_company', 'add_company_single', 'add_company',
    ], true);

    $isItemImport = !$isSingleItem && !$isSingleCompany && (
        in_array($rawAction, ['import_inventory_file', 'import_items_excel', 'import_inventory', 'import_items'], true)
        || !empty($_FILES['inventory_import_file']['tmp_name'])
        || !empty($_FILES['item_excel']['tmp_name'])
    );

    $isCompanyImport = !$isSingleItem && !$isSingleCompany && !$isItemImport && (
        in_array($rawAction, ['import_company_customer', 'import_companies_excel', 'import_company', 'import_companies'], true)
        || !empty($_FILES['company_customer_file']['tmp_name'])
        || !empty($_FILES['customer_excel']['tmp_name'])
    );

    if ($isSingleCompany) {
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
            ':bid'    => $resolvedBranchId,
            ':by'     => $actor,
        ]);

        logSecurityEvent($pdo, 'ADD_COMPANY_CUSTOMER', "Added company/customer '{$name}' in {$branchLabel}");
        return 'company_added';
    }

    if ($isSingleItem) {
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
        if ($newId > 0) {
            checkAndNotifyLowStock($pdo, $newId);
        }

        logSecurityEvent($pdo, 'ADD_INVENTORY_ITEM', "Added item '{$desc}' (Qty: {$qty}) in {$branchLabel}");
        return 'item_added';
    }

    if ($isItemImport) {
        if ($uploadedItemFile === null || (int)($uploadedItemFile['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            $errCode = (int)($uploadedItemFile['error'] ?? -1);
            $_SESSION['import_error_detail'] = "Upload failed (PHP upload error code: {$errCode}).";
            return 'error_upload';
        }

        try {
            $rows = parseImportRows((string)$uploadedItemFile['tmp_name'], (string)$uploadedItemFile['name']);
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
        $qtyHeaders = [
            'Quantity', 'quantity', 'Qty', 'qty', 'Stock', 'stock',
        ];
        $safetyHeaders = [
            'SafetyStock', 'safety_stock', 'safety stock', 'Threshold', 'threshold',
        ];

        if (!hasMatchingHeader($rows[0], $itemDescHeaders)) {
            $detectedCols = implode(', ', array_keys($rows[0]));
            $_SESSION['import_error_detail'] = "Expected InventoryItemDescription column, but found: [{$detectedCols}].";
            return 'error_wrong_columns';
        }

        // Track existing items per branch so Bicutan and Makati can each maintain separate rows
        $existingBranchItems = [];
        $existingSkus        = [];
        $itemStmt = $pdo->query("SELECT LOWER(item_name) AS nm, LOWER(COALESCE(sku, '')) AS sk, branch_id FROM dbo.items");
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

        foreach ($insertedIds as $iid) {
            checkAndNotifyLowStock($pdo, $iid);
        }

        $_SESSION['import_summary'] = "Inventory import ({$branchLabel}): {$inserted} items added, {$skipped} skipped.";
        logSecurityEvent(
            $pdo,
            'IMPORT_INVENTORY',
            "Imported {$inserted} inventory items (skipped {$skipped}) in {$branchLabel} from " . basename((string)$uploadedItemFile['name'])
        );
        return 'import_success';
    }

    if ($isCompanyImport) {
        if ($uploadedCompFile === null || (int)($uploadedCompFile['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            $errCode = (int)($uploadedCompFile['error'] ?? -1);
            $_SESSION['import_error_detail'] = "Upload failed (PHP upload error code: {$errCode}).";
            return 'error_upload';
        }

        try {
            $rows = parseImportRows((string)$uploadedCompFile['tmp_name'], (string)$uploadedCompFile['name']);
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
            "Imported {$inserted} companies/customers (skipped {$skipped}) in {$branchLabel} from " . basename((string)$uploadedCompFile['name'])
        );
        return 'import_success';
    }

    return null;
}

function handleCatalogPostAction(PDO $pdo, string $activeBranchName): ?string
{
    $branchId = getBranchIdByName($pdo, $activeBranchName);
    return handleCatalogImportAndAdd($pdo, $branchId, $activeBranchName);
}