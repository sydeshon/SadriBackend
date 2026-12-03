<?php

declare(strict_types=1);
require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/../db.php';

$me = require_auth($pdo);

if ($me['role'] !== 'admin') {
    json_response(['error' => 'forbidden'], 403);
}

$allreserves = (int) $pdo->query("SELECT COUNT(*) FROM requests")->fetchColumn();
$pendingrequests = (int) $pdo->query("SELECT COUNT(*) FROM requests WHERE status = 'waiting'")->fetchColumn();
$accpetedreserves = (int) $pdo->query("SELECT COUNT(*) FROM requests WHERE status = 'accepted'")->fetchColumn();
$activeusers = (int) $pdo->query("SELECT COUNT(*) FROM users WHERE status = 'enabled'")->fetchColumn();
$locations = (int) $pdo->query("SELECT COUNT(*) FROM locations")->fetchColumn();
$usercount = (int) $pdo->query("SELECT COUNT(*) FROM users")->fetchColumn();

json_response([
    'allreserves' => $allreserves,
    'pendingrequests' => $pendingrequests,
    'activeusers' => $activeusers,
    'locations' => $locations,
    'accpetedreserves' => $accpetedreserves,
    'usercount' => $usercount,
]);
