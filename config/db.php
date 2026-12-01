<?php
declare(strict_types=1);

function getDbConnection(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }

    $serverName = 'localhost\\SQLEXPRESS';
    $database   = 'TriplexDemoDB';

    // For Windows Authentication with PDO sqlsrv, pass null username/password
    // and keep only valid PDO sqlsrv DSN keywords like Server, Database, TrustServerCertificate.
    $dsn = "sqlsrv:Server={$serverName};Database={$database};TrustServerCertificate=Yes";

    $pdo = new PDO($dsn, null, null, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);

    return $pdo;
}