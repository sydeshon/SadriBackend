<?php

declare(strict_types=1);

require_once __DIR__ . '/helpers.php';

$pdo = db();
require_admin($pdo);

// یک پرس‌وجو به‌جای شش پرس‌وجوی جداگانه
$stats = $pdo->query(
    "SELECT
        (SELECT COUNT(*) FROM requests)                                AS total_reservations,
        (SELECT COUNT(*) FROM requests WHERE status = 'waiting')       AS pending_requests,
        (SELECT COUNT(*) FROM requests WHERE status = 'accepted')      AS accepted_reserves,
        (SELECT COUNT(*) FROM users WHERE status = 'enabled')          AS active_users,
        (SELECT COUNT(*) FROM users)                                   AS users,
        (SELECT COUNT(*) FROM locations)                               AS locations"
)->fetch(PDO::FETCH_ASSOC);

json_response([
    'totalReservations' => (int) $stats['total_reservations'],
    'pendingRequests'   => (int) $stats['pending_requests'],
    'acceptedReserves'  => (int) $stats['accepted_reserves'],
    'activeUsers'       => (int) $stats['active_users'],
    'users'             => (int) $stats['users'],
    'locations'         => (int) $stats['locations'],
]);
