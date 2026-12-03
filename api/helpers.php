<?php

// توابع مشترک بک‌اند

declare(strict_types=1);

function json_response($data, int $code = 200): void
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

function json_input(): array
{
    $raw = file_get_contents('php://input');
    if ($raw === false || $raw === '') {
        return [];
    }
    // حذف BOM در صورت وجود
    if (substr($raw, 0, 3) === "\xEF\xBB\xBF") {
        $raw = substr($raw, 3);
    }
    $data = json_decode($raw, true);
    return is_array($data) ? $data : [];
}

function current_user(PDO $pdo): ?array
{
    if (session_status() === PHP_SESSION_NONE) {
        session_start();
    }
    if (!isset($_SESSION['user_id'])) {
        return null;
    }
    $stmt = $pdo->prepare(
        "SELECT id, name, username, password, color, role, status, created_at
         FROM users WHERE id = :id"
    );
    $stmt->execute([':id' => $_SESSION['user_id']]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$user || $user['status'] !== 'enabled') {
        session_unset();
        session_destroy();
        return null;
    }
    return $user;
}

function require_auth(PDO $pdo): array
{
    $user = current_user($pdo);
    if (!$user) {
        json_response(['error' => 'unauthorized'], 401);
    }
    return $user;
}

function require_admin(PDO $pdo): array
{
    $user = require_auth($pdo);
    if ($user['role'] !== 'admin') {
        json_response(['error' => 'forbidden'], 403);
    }
    return $user;
}

function user_to_client(array $u, int $reservationCount): array
{
    return [
        'id' => (string) $u['id'],
        'name' => $u['name'],
        'username' => $u['username'],
        'password' => $u['password'],
        'color' => $u['color'] ?: '#64748b',
        'role' => $u['role'],
        'active' => $u['status'] === 'enabled',
        'createdAt' => $u['created_at'],
        'reservationCount' => $reservationCount,
    ];
}

function add_notification(PDO $pdo, string $department, string $uid, string $title): void
{
    $stmt = $pdo->prepare(
        "INSERT INTO notifications (department, uid, title) VALUES (:d, :u, :t)"
    );
    $stmt->execute([':d' => $department, ':u' => $uid, ':t' => $title]);
}
