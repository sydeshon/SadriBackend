<?php

declare(strict_types=1);

require_once __DIR__ . '/helpers.php';

$pdo = db();
$me = require_auth($pdo);

// نقش کاربر به ستون department جدول notifications نگاشت می‌شود
$department = $me['role'] === 'admin' ? 'admin' : 'users';

$stmt = $pdo->prepare(
    "SELECT id, title, date
     FROM notifications
     WHERE department = :department
       AND (uid = 'All' OR uid = :uid)
     ORDER BY date DESC
     LIMIT 20"
);
$stmt->execute([
    ':department' => $department,
    ':uid'        => (string) $me['id'],
]);

json_response(['notifications' => $stmt->fetchAll(PDO::FETCH_ASSOC)]);
