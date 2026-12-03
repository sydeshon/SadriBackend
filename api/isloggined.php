<?php

declare(strict_types=1);

require_once __DIR__ . '/helpers.php';

$pdo = db();
$user = current_user($pdo);

if (!$user) {
    json_response(['isloggined' => false, 'user' => null]);
}

$countStmt = $pdo->prepare('SELECT COUNT(*) FROM requests WHERE userid = :id');
$countStmt->execute([':id' => $user['id']]);

json_response([
    'isloggined' => true,
    'user' => user_to_client($user, (int) $countStmt->fetchColumn()),
]);
