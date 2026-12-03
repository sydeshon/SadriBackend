<?php

declare(strict_types=1);
require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/../db.php';

$method = $_SERVER['REQUEST_METHOD'];

// GET: لیست کاربران (برای انتخاب کاربر در فرم رزرو به همه لاگین‌شده‌ها نیاز است)
if ($method === 'GET') {
    require_auth($pdo);

    $rows = $pdo->query(
        "SELECT u.id, u.name, u.username, u.password, u.color, u.role, u.status, u.created_at,
                (SELECT COUNT(*) FROM requests r WHERE r.userid = u.id) AS reservation_count
         FROM users u
         ORDER BY u.id"
    )->fetchAll(PDO::FETCH_ASSOC);

    $users = array_map(static fn(array $u) => user_to_client($u, (int) $u['reservation_count']), $rows);

    json_response(['users' => $users]);
}

// POST: افزودن / ویرایش / حذف کاربر (فقط مدیر)
if ($method === 'POST') {
    require_admin($pdo);

    $data = json_input();
    $action = $data['action'] ?? '';

    if ($action === 'add') {
        $name = trim((string) ($data['name'] ?? ''));
        $username = trim((string) ($data['username'] ?? ''));
        $password = trim((string) ($data['password'] ?? ''));
        $color = (string) ($data['color'] ?? '#64748b');
        $role = ($data['role'] ?? 'user') === 'admin' ? 'admin' : 'user';
        $status = (($data['active'] ?? true) === true || $data['active'] === 'true') ? 'enabled' : 'disabled';

        if ($name === '' || $username === '' || $password === '') {
            json_response(['error' => 'invalid_input'], 400);
        }

        $check = $pdo->prepare("SELECT id FROM users WHERE username = :u");
        $check->execute([':u' => $username]);
        if ($check->fetch()) {
            json_response(['error' => 'duplicate_username'], 409);
        }

        $stmt = $pdo->prepare(
            "INSERT INTO users (name, username, password, color, role, status)
             VALUES (:n, :u, :p, :c, :r, :s)"
        );
        $stmt->execute([':n' => $name, ':u' => $username, ':p' => $password, ':c' => $color, ':r' => $role, ':s' => $status]);

        add_notification($pdo, 'admin', 'All', 'کاربر جدید «' . $name . '» اضافه شد');
        json_response(['ok' => true, 'id' => (string) $pdo->lastInsertId()]);
    }

    if ($action === 'update') {
        $id = (int) ($data['id'] ?? 0);
        $name = trim((string) ($data['name'] ?? ''));
        $username = trim((string) ($data['username'] ?? ''));
        $password = trim((string) ($data['password'] ?? ''));
        $color = (string) ($data['color'] ?? '#64748b');
        $role = ($data['role'] ?? 'user') === 'admin' ? 'admin' : 'user';
        $status = (($data['active'] ?? true) === true || $data['active'] === 'true') ? 'enabled' : 'disabled';

        if ($id <= 0 || $name === '' || $username === '' || $password === '') {
            json_response(['error' => 'invalid_input'], 400);
        }

        $check = $pdo->prepare("SELECT id FROM users WHERE username = :u AND id != :id");
        $check->execute([':u' => $username, ':id' => $id]);
        if ($check->fetch()) {
            json_response(['error' => 'duplicate_username'], 409);
        }

        $stmt = $pdo->prepare(
            "UPDATE users
             SET name = :n, username = :u, password = :p, color = :c, role = :r, status = :s
             WHERE id = :id"
        );
        $stmt->execute([':n' => $name, ':u' => $username, ':p' => $password, ':c' => $color, ':r' => $role, ':s' => $status, ':id' => $id]);

        if ($stmt->rowCount() === 0) {
            $exists = $pdo->prepare("SELECT id FROM users WHERE id = :id");
            $exists->execute([':id' => $id]);
            if (!$exists->fetch()) {
                json_response(['error' => 'not_found'], 404);
            }
        }

        // اگر کاربر خودش ویرایش شد، اطلاعات سشنی هم درست می‌ماند (چون از دیتابیس خوانده می‌شود)
        json_response(['ok' => true]);
    }

    if ($action === 'delete') {
        $id = (int) ($data['id'] ?? 0);
        if ($id <= 0) {
            json_response(['error' => 'invalid_id'], 400);
        }
        if ($id === (int) $_SESSION['user_id']) {
            json_response(['error' => 'cannot_delete_self'], 400);
        }

        $stmt = $pdo->prepare("DELETE FROM users WHERE id = :id");
        $stmt->execute([':id' => $id]);

        // درخواست‌های کاربر حذف‌شده هم پاک شوند
        $pdo->prepare("DELETE FROM requests WHERE userid = :id")->execute([':id' => $id]);

        json_response(['ok' => true]);
    }

    json_response(['error' => 'unknown_action'], 400);
}

json_response(['error' => 'method_not_allowed'], 405);
