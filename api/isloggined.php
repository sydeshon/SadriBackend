<?php

declare(strict_types=1);
require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/../db.php';

header('Content-Type: application/json; charset=utf-8');

$user = current_user($pdo);

if (!$user) {
    json_response(['isloggined' => false, 'user' => null]);
}

$countStmt = $pdo->prepare("SELECT COUNT(*) FROM requests WHERE userid = :id");
$countStmt->execute([':id' => $user['id']]);

json_response([
    'isloggined' => true,
    'user' => user_to_client($user, (int) $countStmt->fetchColumn()),
]);
