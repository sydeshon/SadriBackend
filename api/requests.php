<?php

declare(strict_types=1);
require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/../db.php';

$method = $_SERVER['REQUEST_METHOD'];

// GET: لیست درخواست‌ها (کاربر عادی فقط درخواست‌های خودش را می‌بیند)
if ($method === 'GET') {
    $me = require_auth($pdo);

    $sql = "SELECT r.id, r.locid, r.userid, r.date, r.description, r.status, r.created_at,
                   u.name AS user_name, u.color AS user_color, u.username AS user_username,
                   l.name AS loc_name
            FROM requests r
            JOIN users u ON u.id = r.userid
            JOIN locations l ON l.id = r.locid";

    $params = [];
    if ($me['role'] !== 'admin') {
        $sql .= " WHERE r.userid = :uid";
        $params[':uid'] = $me['id'];
    }
    $sql .= " ORDER BY r.date ASC";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $requests = array_map(static function (array $r): array {
        $statusMap = ['waiting' => 'pending', 'accepted' => 'confirmed', 'rejected' => 'rejected'];
        return [
            'id' => (string) $r['id'],
            'userId' => (string) $r['userid'],
            'userName' => $r['user_name'],
            'userColor' => $r['user_color'] ?: '#64748b',
            'locationId' => (string) $r['locid'],
            'locationName' => $r['loc_name'],
            'date' => $r['date'],
            'note' => (string) $r['description'],
            'status' => $statusMap[$r['status']] ?? 'pending',
            'createdAt' => $r['created_at'],
        ];
    }, $rows);

    json_response(['requests' => $requests]);
}

// POST: ثبت / تأیید / رد درخواست
if ($method === 'POST') {
    $me = require_auth($pdo);

    $data = json_input();
    $action = $data['action'] ?? 'create';

    if ($action === 'create') {
        $locid = (int) ($data['locationId'] ?? 0);
        $userid = (int) ($data['userId'] ?? 0);
        $date = (string) ($data['date'] ?? '');
        $note = trim((string) ($data['note'] ?? ''));

        if ($locid <= 0 || $userid <= 0 || $date === '') {
            json_response(['error' => 'invalid_input'], 400);
        }

        // کاربر عادی فقط برای خودش می‌تواند رزرو ثبت کند
        if ($me['role'] !== 'admin' && $userid !== (int) $me['id']) {
            json_response(['error' => 'forbidden'], 403);
        }

        $dt = DateTime::createFromFormat('Y-m-d H:i:s', $date);
        if (!$dt) {
            $dt = DateTime::createFromFormat('Y-m-d\TH:i:s', $date);
        }
        if (!$dt) {
            json_response(['error' => 'invalid_date'], 400);
        }
        $date = $dt->format('Y-m-d H:i:s');

        // بررسی تکراری نبودن بازه (رزرو در انتظار یا تأییدشده برای همان فضا و زمان)
        $dup = $pdo->prepare(
            "SELECT id FROM requests
             WHERE locid = :locid AND date = :date AND status IN ('waiting', 'accepted')"
        );
        $dup->execute([':locid' => $locid, ':date' => $date]);
        if ($dup->fetch()) {
            json_response(['error' => 'slot_taken'], 409);
        }

        $stmt = $pdo->prepare(
            "INSERT INTO requests (locid, userid, date, description, status)
             VALUES (:locid, :userid, :d, :note, 'waiting')"
        );
        $stmt->execute([':locid' => $locid, ':userid' => $userid, ':d' => $date, ':note' => $note]);

        // نوتیفیکیشن برای مدیرها
        $userStmt = $pdo->prepare("SELECT name FROM users WHERE id = :id");
        $userStmt->execute([':id' => $userid]);
        $userName = $userStmt->fetchColumn() ?: 'کاربر';
        add_notification($pdo, 'admin', 'All', $userName . ' یک رزرو جدید ثبت کرد');

        json_response(['ok' => true, 'id' => (string) $pdo->lastInsertId()]);
    }

    if ($action === 'accept' || $action === 'reject') {
        if ($me['role'] !== 'admin') {
            json_response(['error' => 'forbidden'], 403);
        }

        $id = (int) ($data['id'] ?? 0);
        if ($id <= 0) {
            json_response(['error' => 'invalid_id'], 400);
        }

        $status = $action === 'accept' ? 'accepted' : 'rejected';

        $stmt = $pdo->prepare("UPDATE requests SET status = :s WHERE id = :id");
        $stmt->execute([':s' => $status, ':id' => $id]);

        if ($stmt->rowCount() === 0) {
            $exists = $pdo->prepare(
                "SELECT id FROM requests WHERE id = :id AND status != :s"
            );
            $exists->execute([':id' => $id, ':s' => $status]);
            if (!$exists->fetch()) {
                json_response(['error' => 'not_found'], 404);
            }
        }

        // نوتیفیکیشن برای کاربرِ صاحب درخواست
        $info = $pdo->prepare(
            "SELECT r.userid, u.name FROM requests r JOIN users u ON u.id = r.userid WHERE r.id = :id"
        );
        $info->execute([':id' => $id]);
        $req = $info->fetch(PDO::FETCH_ASSOC);
        if ($req) {
            $title = ($status === 'accepted' ? 'رزرو ' : 'رزرو ') . $req['name'] .
                     ($status === 'accepted' ? ' تأیید شد' : ' رد شد');
            add_notification($pdo, 'users', (string) $req['userid'], $title);
        }

        json_response(['ok' => true]);
    }

    if ($action === 'delete') {
        $id = (int) ($data['id'] ?? 0);
        if ($id <= 0) {
            json_response(['error' => 'invalid_id'], 400);
        }

        if ($me['role'] === 'admin') {
            $stmt = $pdo->prepare("DELETE FROM requests WHERE id = :id");
            $stmt->execute([':id' => $id]);
            json_response(['ok' => true]);
        }

        // کاربر عادی فقط درخواست خودش
        $stmt = $pdo->prepare("DELETE FROM requests WHERE id = :id AND userid = :uid");
        $stmt->execute([':id' => $id, ':uid' => $me['id']]);
        json_response(['ok' => true]);
    }

    json_response(['error' => 'unknown_action'], 400);
}

json_response(['error' => 'method_not_allowed'], 405);
