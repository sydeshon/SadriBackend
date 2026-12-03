<?php

declare(strict_types=1);

require_once __DIR__ . '/helpers.php';

$pdo = db();
$method = request_method();

// GET: لیست کامل کاربران فقط برای مدیر (اینجا دیگر رمز عبور ارسال نمی‌شود)
if ($method === 'GET') {
    require_admin($pdo);

    $rows = $pdo->query(
        'SELECT id, name, username, color, role, status, created_at FROM users ORDER BY id'
    )->fetchAll(PDO::FETCH_ASSOC);

    $counts = reservation_counts($pdo);
    $users = array_map(
        static fn(array $u) => user_to_client($u, $counts[(string) $u['id']] ?? 0),
        $rows
    );

    json_response(['users' => $users]);
}

// POST: افزودن / ویرایش / حذف کاربر (فقط مدیر)
if ($method === 'POST') {
    $me = require_admin($pdo);

    $data = json_input();
    $action = (string) ($data['action'] ?? '');

    if ($action === 'add') {
        $name = trim((string) ($data['name'] ?? ''));
        $username = trim((string) ($data['username'] ?? ''));
        $password = (string) ($data['password'] ?? '');
        $color = normalize_color((string) ($data['color'] ?? ''));
        $role = normalize_role($data['role'] ?? 'user');
        $active = normalize_active($data['active'] ?? true);

        if (!valid_text($name, 240) || !valid_text($username, 60) || strlen($password) < 4) {
            json_response(['error' => 'invalid_input'], 400);
        }

        if (find_user_by_username($pdo, $username)) {
            json_response(['error' => 'duplicate_username'], 409);
        }

        $stmt = $pdo->prepare(
            'INSERT INTO users (name, username, password, color, role, status)
             VALUES (:n, :u, :p, :c, :r, :s)'
        );
        $stmt->execute([
            ':n' => $name,
            ':u' => $username,
            ':p' => hash_password($password),
            ':c' => $color,
            ':r' => $role,
            ':s' => $active ? 'enabled' : 'disabled',
        ]);
        // باید بلافاصله بعد از INSERT خوانده شود؛ هر پرس‌وجوی بعدی
        // (مثل درج نوتیفیکیشن) LAST_INSERT_ID را عوض می‌کند
        $newId = (string) $pdo->lastInsertId();

        add_notification($pdo, 'admin', 'All', 'کاربر جدید «' . $name . '» اضافه شد');
        json_response(['ok' => true, 'id' => $newId], 201);
    }

    if ($action === 'update') {
        $id = (int) ($data['id'] ?? 0);
        $name = trim((string) ($data['name'] ?? ''));
        $username = trim((string) ($data['username'] ?? ''));
        $password = (string) ($data['password'] ?? '');
        $color = normalize_color((string) ($data['color'] ?? ''));
        $role = normalize_role($data['role'] ?? 'user');
        $active = normalize_active($data['active'] ?? true);

        if ($id <= 0 || !valid_text($name, 240) || !valid_text($username, 60)) {
            json_response(['error' => 'invalid_input'], 400);
        }

        $stmtTarget = $pdo->prepare('SELECT id FROM users WHERE id = :id');
        $stmtTarget->execute([':id' => $id]);
        if (!$stmtTarget->fetch()) {
            json_response(['error' => 'not_found'], 404);
        }

        $check = $pdo->prepare('SELECT id FROM users WHERE username = :u AND id != :id');
        $check->execute([':u' => $username, ':id' => $id]);
        if ($check->fetch()) {
            json_response(['error' => 'duplicate_username'], 409);
        }

        // مدیر نباید خودش را از دسترسی مدیر خارج یا حسابش را غیرفعال کند
        $isSelf = $id === (int) $me['id'];
        if ($isSelf && ($role !== 'admin' || !$active)) {
            json_response(['error' => 'cannot_modify_own_role'], 400);
        }

        // رمز خالی یعنی «تغییر نده»
        if ($password === '') {
            $sql = 'UPDATE users
                    SET name = :n, username = :u, color = :c, role = :r, status = :s
                    WHERE id = :id';
            $params = [
                ':n' => $name, ':u' => $username, ':c' => $color,
                ':r' => $role, ':s' => $active ? 'enabled' : 'disabled', ':id' => $id,
            ];
        } else {
            if (strlen($password) < 4) {
                json_response(['error' => 'invalid_input'], 400);
            }
            $sql = 'UPDATE users
                    SET name = :n, username = :u, password = :p, color = :c, role = :r, status = :s
                    WHERE id = :id';
            $params = [
                ':n' => $name, ':u' => $username, ':p' => hash_password($password), ':c' => $color,
                ':r' => $role, ':s' => $active ? 'enabled' : 'disabled', ':id' => $id,
            ];
        }

        $pdo->prepare($sql)->execute($params);

        json_response(['ok' => true]);
    }

    if ($action === 'delete') {
        $id = (int) ($data['id'] ?? 0);
        if ($id <= 0) {
            json_response(['error' => 'invalid_id'], 400);
        }
        if ($id === (int) $me['id']) {
            json_response(['error' => 'cannot_delete_self'], 400);
        }

        $pdo->beginTransaction();
        try {
            $pdo->prepare('DELETE FROM requests WHERE userid = :id')->execute([':id' => $id]);
            $pdo->prepare("DELETE FROM notifications WHERE department = 'users' AND uid = :uid")
                ->execute([':uid' => (string) $id]);
            $stmt = $pdo->prepare('DELETE FROM users WHERE id = :id');
            $stmt->execute([':id' => $id]);

            if ($stmt->rowCount() === 0) {
                $pdo->rollBack();
                json_response(['error' => 'not_found'], 404);
            }
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        json_response(['ok' => true]);
    }

    json_response(['error' => 'unknown_action'], 400);
}

json_response(['error' => 'method_not_allowed'], 405);
