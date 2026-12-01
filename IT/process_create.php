<?php
declare(strict_types=1);

date_default_timezone_set('Asia/Manila');

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/auth.php';

requireRole(['Admin', 'IT Support'], '../index.php');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ITtriplex.php');
    exit;
}

$firstname = trim((string)($_POST['firstname'] ?? ''));
$lastname  = trim((string)($_POST['lastname'] ?? ''));
$email     = trim((string)($_POST['email'] ?? ''));
$username  = trim((string)($_POST['username'] ?? ''));
$password  = (string)($_POST['password'] ?? '');
$role      = trim((string)($_POST['role'] ?? 'User'));
$branch    = trim((string)($_POST['branch'] ?? 'makati'));
$fullName  = trim($firstname . ' ' . $lastname);

if ($firstname === '' || $lastname === '' || $username === '' || $password === '') {
    die('Please complete all required account fields.');
}

// Global roles (Admin / IT Support) are not locked to a single branch
$globalAccount = isGlobalRole($role);
$branchId = $globalAccount ? null : ((stripos($branch, 'bicutan') !== false) ? 2 : 1);

$pdo = getDbConnection();
$hashed = password_hash($password, PASSWORD_DEFAULT);

$hasBranchId = $pdo->query("SELECT COL_LENGTH('dbo.users', 'branch_id')")->fetchColumn() !== null;

if ($hasBranchId) {
    $stmt = $pdo->prepare(
        'INSERT INTO dbo.users (firstname, lastname, name, email, username, password_hash, [role], branch, branch_id, is_approved)
         VALUES (:firstname, :lastname, :name, :email, :username, :password_hash, :role, :branch, :branch_id, 1)'
    );
    $stmt->execute([
        ':firstname'     => $firstname,
        ':lastname'      => $lastname,
        ':name'          => $fullName,
        ':email'         => $email,
        ':username'      => $username,
        ':password_hash' => $hashed,
        ':role'          => $role,
        ':branch'        => $globalAccount ? 'ALL' : $branch,
        ':branch_id'     => $branchId,
    ]);
} else {
    $stmt = $pdo->prepare(
        'INSERT INTO dbo.users (firstname, lastname, name, email, username, password_hash, [role], branch, is_approved)
         VALUES (:firstname, :lastname, :name, :email, :username, :password_hash, :role, :branch, 1)'
    );
    $stmt->execute([
        ':firstname'     => $firstname,
        ':lastname'      => $lastname,
        ':name'          => $fullName,
        ':email'         => $email,
        ':username'      => $username,
        ':password_hash' => $hashed,
        ':role'          => $role,
        ':branch'        => $globalAccount ? 'ALL' : $branch,
    ]);
}

header('Location: ITtriplex.php');
exit;