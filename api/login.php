<?php

declare(strict_types=1);
require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/../db.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

header('Content-Type: application/json; charset=utf-8');

$username = trim((string) ($_POST['username'] ?? ''));
$password = (string) ($_POST['password'] ?? '');

if ($username === '' || $password === '') {
    json_response(['isloggined' => false, 'user' => null]);
}

$stmt = $pdo->prepare(
    "SELECT id, name, username, password, color, role, status, created_at
     FROM users WHERE username = :username"
);
$stmt->execute([':username' => $username]);
$user = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$user || $user['password'] !== $password || $user['status'] !== 'enabled') {
    json_response(['isloggined' => false, 'user' => null]);
}

session_regenerate_id(true);
$_SESSION['user_id'] = $user['id'];

$countStmt = $pdo->prepare("SELECT COUNT(*) FROM requests WHERE userid = :id");
$countStmt->execute([':id' => $user['id']]);

json_response([
    'isloggined' => true,
    'user' => user_to_client($user, (int) $countStmt->fetchColumn()),
]);
