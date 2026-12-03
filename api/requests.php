<?php

declare(strict_types=1);

require_once __DIR__ . '/helpers.php';

$pdo = db();
$method = request_method();

const DB_STATUS_TO_CLIENT = ['waiting' => 'pending', 'accepted' => 'confirmed', 'rejected' => 'rejected'];

// GET: لیست درخواست‌ها (کاربر عادی فقط درخواست‌های خودش را می‌بیند)
if ($method === 'GET') {
    $me = require_auth($pdo);

    $sql = 'SELECT r.id, r.locid, r.userid, r.date, r.description, r.status, r.created_at,
                   u.name AS user_name, u.color AS user_color,
                   l.name AS loc_name
            FROM requests r
            JOIN users u ON u.id = r.userid
            JOIN locations l ON l.id = r.locid';

    $params = [];
    if ($me['role'] !== 'admin') {
        $sql .= ' WHERE r.userid = :uid';
        $params[':uid'] = $me['id'];
    }
    $sql .= ' ORDER BY r.date ASC';

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $requests = array_map(static function (array $r): array {
        return [
            'id'           => (string) $r['id'],
            'userId'       => (string) $r['userid'],
            'userName'     => $r['user_name'],
            'userColor'    => normalize_color((string) $r['user_color']),
            'locationId'   => (string) $r['locid'],
            'locationName' => $r['loc_name'],
            'date'         => $r['date'],
            'note'         => (string) $r['description'],
            'status'       => DB_STATUS_TO_CLIENT[$r['status']] ?? 'pending',
            'createdAt'    => $r['created_at'],
        ];
    }, $rows);

    json_response(['requests' => $requests]);
}

// POST: ثبت / تأیید / رد / حذف درخواست
if ($method === 'POST') {
    $me = require_auth($pdo);

    $data = json_input();
    $action = (string) ($data['action'] ?? 'create');

    if ($action === 'create') {
        $locid = (int) ($data['locationId'] ?? 0);
        $userid = (int) ($data['userId'] ?? 0);
        $note = trim((string) ($data['note'] ?? ''));

        if (!valid_text($note, 2000, false)) {
            json_response(['error' => 'invalid_input'], 400);
        }

        // کاربر عادی فقط برای خودش می‌تواند رزرو ثبت کند
        if ($me['role'] !== 'admin') {
            $userid = (int) $me['id'];
        }

        $date = parse_slot_date($data['date'] ?? '');
        if ($locid <= 0 || $userid <= 0 || $date === null) {
            json_response(['error' => 'invalid_input'], 400);
        }

        $pdo->beginTransaction();
        try {
            $loc = $pdo->prepare('SELECT id FROM locations WHERE id = :id FOR UPDATE');
            $loc->execute([':id' => $locid]);
            if (!$loc->fetch()) {
                $pdo->rollBack();
                json_response(['error' => 'location_not_found'], 404);
            }

            $usr = $pdo->prepare("SELECT id FROM users WHERE id = :id AND status = 'enabled'");
            $usr->execute([':id' => $userid]);
            if (!$usr->fetch()) {
                $pdo->rollBack();
                json_response(['error' => 'user_not_found'], 404);
            }

            // فقط رزرو «تأییدشده» بازه را قفل می‌کند.
            // رزروی که هنوز مدیر ندیده (waiting) مانع ثبت درخواست دیگران نیست
            // و مدیر بین درخواست‌های همان بازه یکی را تأیید می‌کند.
            $locked = $pdo->prepare(
                "SELECT id FROM requests
                 WHERE locid = :locid AND date = :date AND status = 'accepted'
                 FOR UPDATE"
            );
            $locked->execute([':locid' => $locid, ':date' => $date]);
            if ($locked->fetch()) {
                $pdo->rollBack();
                json_response(['error' => 'slot_taken'], 409);
            }

            // کاربر نباید چند درخواست روی یک بازه ثبت کند
            $own = $pdo->prepare(
                "SELECT id FROM requests
                 WHERE locid = :locid AND date = :date AND userid = :userid AND status = 'waiting'"
            );
            $own->execute([':locid' => $locid, ':date' => $date, ':userid' => $userid]);
            if ($own->fetch()) {
                $pdo->rollBack();
                json_response(['error' => 'already_requested'], 409);
            }

            $stmt = $pdo->prepare(
                "INSERT INTO requests (locid, userid, date, description, status)
                 VALUES (:locid, :userid, :d, :note, 'waiting')"
            );
            $stmt->execute([':locid' => $locid, ':userid' => $userid, ':d' => $date, ':note' => $note]);
            $newId = (string) $pdo->lastInsertId();

            $nameStmt = $pdo->prepare('SELECT name FROM users WHERE id = :id');
            $nameStmt->execute([':id' => $userid]);
            $userName = (string) ($nameStmt->fetchColumn() ?: 'کاربر');
            add_notification($pdo, 'admin', 'All', $userName . ' یک رزرو جدید ثبت کرد');

            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        json_response(['ok' => true, 'id' => $newId], 201);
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

        $pdo->beginTransaction();
        try {
            $info = $pdo->prepare(
                'SELECT r.id, r.userid, r.locid, r.date, r.status
                 FROM requests r WHERE r.id = :id FOR UPDATE'
            );
            $info->execute([':id' => $id]);
            $req = $info->fetch(PDO::FETCH_ASSOC);

            if (!$req) {
                $pdo->rollBack();
                json_response(['error' => 'not_found'], 404);
            }

            // تأیید، اگر بازه توسط رزرو تأییدشده دیگری گرفته شده باشد مجاز نیست
            if ($status === 'accepted' && $req['status'] !== 'accepted') {
                $clash = $pdo->prepare(
                    "SELECT id FROM requests
                     WHERE locid = :locid AND date = :date AND status = 'accepted' AND id != :id"
                );
                $clash->execute([':locid' => $req['locid'], ':date' => $req['date'], ':id' => $id]);
                if ($clash->fetch()) {
                    $pdo->rollBack();
                    json_response(['error' => 'slot_taken'], 409);
                }
            }

            $pdo->prepare('UPDATE requests SET status = :s WHERE id = :id')
                ->execute([':s' => $status, ':id' => $id]);

            // با تأیید یک درخواست، سایر درخواست‌های در انتظارِ همان بازه رد می‌شوند
            // (آن‌ها دیگر هیچ‌وقت قابل تأیید نیستند و نباید در لیست بمانند)
            $losers = [];
            if ($status === 'accepted') {
                $others = $pdo->prepare(
                    "SELECT requests.id, requests.userid, users.name
                     FROM requests
                     JOIN users ON users.id = requests.userid
                     WHERE requests.locid = :locid AND requests.date = :date
                       AND requests.status = 'waiting' AND requests.id != :id"
                );
                $others->execute([':locid' => $req['locid'], ':date' => $req['date'], ':id' => $id]);
                $losers = $others->fetchAll(PDO::FETCH_ASSOC);

                if ($losers) {
                    $pdo->prepare(
                        "UPDATE requests SET status = 'rejected'
                         WHERE locid = :locid AND date = :date
                           AND status = 'waiting' AND id != :id"
                    )->execute([':locid' => $req['locid'], ':date' => $req['date'], ':id' => $id]);
                }
            }
            $nameStmt = $pdo->prepare('SELECT name FROM users WHERE id = :id');
            $nameStmt->execute([':id' => $req['userid']]);
            $userName = (string) ($nameStmt->fetchColumn() ?: 'کاربر');
            add_notification(
                $pdo,
                'users',
                (string) $req['userid'],
                'رزرو ' . $userName . ($status === 'accepted' ? ' تأیید شد' : ' رد شد')
            );

            foreach ($losers as $loser) {
                add_notification(
                    $pdo,
                    'users',
                    (string) $loser['userid'],
                    'رزرو ' . $loser['name'] . ' رد شد (بازه توسط رزرو دیگری تأیید شد)'
                );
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

    if ($action === 'delete') {
        $id = (int) ($data['id'] ?? 0);
        if ($id <= 0) {
            json_response(['error' => 'invalid_id'], 400);
        }

        if ($me['role'] === 'admin') {
            $stmt = $pdo->prepare('DELETE FROM requests WHERE id = :id');
            $stmt->execute([':id' => $id]);
        } else {
            // کاربر عادی فقط درخواست خودش
            $stmt = $pdo->prepare('DELETE FROM requests WHERE id = :id AND userid = :uid');
            $stmt->execute([':id' => $id, ':uid' => $me['id']]);
        }

        if ($stmt->rowCount() === 0) {
            json_response(['error' => 'not_found'], 404);
        }

        json_response(['ok' => true]);
    }

    json_response(['error' => 'unknown_action'], 400);
}

json_response(['error' => 'method_not_allowed'], 405);

/**
 * ورودی تاریخ را فقط در قالب‌های مجازِ بازه‌ی رزرو می‌پذیرد
 * و به 'Y-m-d H:i:s' تبدیل می‌کند. در غیر این صورت null برمی‌گرداند.
 */
function parse_slot_date($value): ?string
{
    if (!is_string($value)) {
        return null;
    }
    $value = trim($value);
    $normalized = str_replace('T', ' ', $value);

    $dt = DateTime::createFromFormat('Y-m-d H:i:s', $normalized);
    if (!$dt || $dt->format('Y-m-d H:i:s') !== $normalized) {
        return null;
    }
    // ساعت باید یکی از شروع‌بازه‌های مجاز باشد
    if (!in_array((int) $dt->format('G'), [8, 10, 13, 15, 17, 19], true)) {
        return null;
    }
    return $dt->format('Y-m-d H:i:s');
}
