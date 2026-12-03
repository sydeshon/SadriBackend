<?php

declare(strict_types=1);

require_once __DIR__ . '/helpers.php';

$pdo = db();
start_session();

$username = trim((string) ($_POST['username'] ?? ''));
$password = (string) ($_POST['password'] ?? '');

if ($username === '' || $password === '') {
    json_response(['isloggined' => false, 'user' => null]);
}

$user = find_user_by_username($pdo, $username);

if (!$user || $user['status'] !== 'enabled' || !verify_password($password, $user)) {
    json_response(['isloggined' => false, 'user' => null]);
}

session_regenerate_id(true);
$_SESSION['user_id'] = $user['id'];

$countStmt = $pdo->prepare('SELECT COUNT(*) FROM requests WHERE userid = :id');
$countStmt->execute([':id' => $user['id']]);

json_response([
    'isloggined' => true,
    'user' => user_to_client($user, (int) $countStmt->fetchColumn()),
]);
