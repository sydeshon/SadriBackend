<?php

declare(strict_types=1);
require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/../db.php';

$method = $_SERVER['REQUEST_METHOD'];

// GET: لیست فضاها
if ($method === 'GET') {
    require_auth($pdo);

    $rows = $pdo->query(
        "SELECT id, name, capacity, description, facilities
         FROM locations ORDER BY id"
    )->fetchAll(PDO::FETCH_ASSOC);

    $locations = array_map(static function (array $l): array {
        $facilities = array_values(array_filter(
            array_map('trim', explode(',', (string) $l['facilities'])),
            static fn($f) => $f !== ''
        ));
        return [
            'id' => (string) $l['id'],
            'name' => $l['name'],
            'capacity' => (int) $l['capacity'],
            'facilities' => $facilities,
            'description' => (string) $l['description'],
        ];
    }, $rows);

    json_response(['locations' => $locations]);
}

// POST: افزودن یا ویرایش فضا (فقط مدیر)
if ($method === 'POST') {
    require_admin($pdo);

    $data = json_input();
    $action = $data['action'] ?? 'update';

    $name = trim((string) ($data['name'] ?? ''));
    $capacity = (int) ($data['capacity'] ?? 0);
    $description = trim((string) ($data['description'] ?? ''));
    $facilities = $data['facilities'] ?? [];
    if (!is_array($facilities)) {
        $facilities = [];
    }
    $facilitiesStr = implode(',', array_map(
        static fn($f) => trim((string) $f),
        array_filter($facilities, static fn($f) => trim((string) $f) !== '')
    ));

    if ($name === '' || $capacity <= 0) {
        json_response(['error' => 'invalid_input'], 400);
    }

    if ($action === 'add') {
        $stmt = $pdo->prepare(
            "INSERT INTO locations (name, capacity, description, facilities)
             VALUES (:n, :c, :d, :f)"
        );
        $stmt->execute([':n' => $name, ':c' => $capacity, ':d' => $description, ':f' => $facilitiesStr]);
        add_notification($pdo, 'admin', 'All', 'فضای «' . $name . '» اضافه شد');
        json_response(['ok' => true, 'id' => (string) $pdo->lastInsertId()]);
    }

    $id = (int) ($data['id'] ?? 0);
    if ($id <= 0) {
        json_response(['error' => 'invalid_id'], 400);
    }

    $stmt = $pdo->prepare(
        "UPDATE locations
         SET name = :n, capacity = :c, description = :d, facilities = :f
         WHERE id = :id"
    );
    $stmt->execute([':n' => $name, ':c' => $capacity, ':d' => $description, ':f' => $facilitiesStr, ':id' => $id]);

    if ($stmt->rowCount() === 0) {
        // ممکن است داده بدون تغییر باشد؛ وجود فضا را بررسی می‌کنیم
        $check = $pdo->prepare("SELECT id FROM locations WHERE id = :id");
        $check->execute([':id' => $id]);
        if (!$check->fetch()) {
            json_response(['error' => 'not_found'], 404);
        }
    }

    add_notification($pdo, 'admin', 'All', 'فضای «' . $name . '» به‌روزرسانی شد');
    json_response(['ok' => true]);
}

json_response(['error' => 'method_not_allowed'], 405);
