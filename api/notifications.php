<?php

session_start();

header('Content-Type: application/json; charset=utf-8');

require_once '../db.php';

// بررسی ورود کاربر
if (!isset($_SESSION['user_id'])) {
    http_response_code(401);

    echo json_encode([
        "notifications" => []
    ], JSON_UNESCAPED_UNICODE);

    exit;
}

$id = $_SESSION['user_id'];

// دریافت نقش کاربر و بررسی فعال بودن حساب
$stmt = $pdo->prepare(
    "SELECT role, status
     FROM users
     WHERE id = :id"
);

$stmt->execute([
    ":id" => $id
]);

$user = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$user || $user['status'] !== 'enabled') {
    http_response_code(401);

    echo json_encode([
        "notifications" => []
    ], JSON_UNESCAPED_UNICODE);

    exit;
}

// تبدیل role به department جدول notifications
$department = $user['role'] === 'admin' ? 'admin' : 'users';

// دریافت نوتیفیکیشن‌های مربوط به کاربر
$stmt = $pdo->prepare(
    "SELECT id, title, date
     FROM notifications
     WHERE department = :department
       AND (uid = 'All' OR uid = :uid)
     ORDER BY date DESC
     LIMIT 20"
);

$stmt->execute([
    ":department" => $department,
    ":uid" => (string) $id
]);

$notifications = $stmt->fetchAll(PDO::FETCH_ASSOC);

echo json_encode([
    "notifications" => $notifications
], JSON_UNESCAPED_UNICODE);