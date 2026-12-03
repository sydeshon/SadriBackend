<?php

declare(strict_types=1);

require_once __DIR__ . '/../db.php';

/* ------------------------------------------------------------------
 * توابع مشترک بک‌اند
 * ----------------------------------------------------------------*/

/** تنظیمات عمومی هر request: لاگ خطا به‌جای نمایش، و JSON برای خطاها. */
function bootstrap(): void
{
    error_reporting(E_ALL);
    ini_set('display_errors', '0');
    ini_set('log_errors', '1');

    set_exception_handler(static function (Throwable $e): void {
        error_log(get_class($e) . ': ' . $e->getMessage());
        if (!headers_sent()) {
            http_response_code(500);
            header('Content-Type: application/json; charset=utf-8');
        }
        echo json_encode(['error' => 'server_error'], JSON_UNESCAPED_UNICODE);
    });

    set_error_handler(static function (int $severity, string $message): bool {
        if ((error_reporting() & $severity) === 0) {
            return false;
        }
        throw new ErrorException($message, 0, $severity);
    });
}

bootstrap();

function start_session(): void
{
    if (session_status() === PHP_SESSION_NONE) {
        session_set_cookie_params([
            'httponly' => true,
            'samesite' => 'Lax',
            'secure'   => env('SESSION_SECURE_COOKIE', '0') === '1',
        ]);
        session_start();
    }
}

function json_response($data, int $code = 200): void
{
    if (!headers_sent()) {
        http_response_code($code);
        header('Content-Type: application/json; charset=utf-8');
    }
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

function json_input(): array
{
    $raw = file_get_contents('php://input');
    if ($raw === false || $raw === '') {
        return [];
    }
    // حذف BOM در صورت وجود
    if (str_starts_with($raw, "\xEF\xBB\xBF")) {
        $raw = substr($raw, 3);
    }
    $data = json_decode($raw, true);
    if (json_last_error() !== JSON_ERROR_NONE) {
        json_response(['error' => 'invalid_json'], 400);
    }
    return is_array($data) ? $data : [];
}

/** متد درخواست با حروف بزرگ. */
function request_method(): string
{
    return strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
}

/* ------------------------- رمز عبور ------------------------- */

function hash_password(string $plain): string
{
    return password_hash($plain, PASSWORD_DEFAULT);
}

/**
 * رمز واردشده را با مقدار ذخیره‌شده مقایسه می‌کند.
 * رکوردهای قدیمی که رمزشان بدون هش ذخیره شده همچنان وارد می‌شوند و
 * در همان ورود، به‌صورت خودکار هش می‌شوند.
 */
function verify_password(string $plain, array $user): bool
{
    $stored = (string) ($user['password'] ?? '');
    if ($stored === '') {
        return false;
    }

    if (password_get_info($stored)['algo'] !== null) {
        return password_verify($plain, $stored);
    }

    if (!hash_equals($stored, $plain)) {
        return false;
    }

    upgrade_password((int) $user['id'], $plain);
    return true;
}

function upgrade_password(int $userId, string $plain): void
{
    $stmt = db()->prepare('UPDATE users SET password = :p WHERE id = :id');
    $stmt->execute([':p' => hash_password($plain), ':id' => $userId]);
}

/* ------------------------- ورود و دسترسی ------------------------- */

const USER_COLUMNS = 'id, name, username, password, color, role, status, created_at';

function find_user_by_username(PDO $pdo, string $username): ?array
{
    $stmt = $pdo->prepare('SELECT ' . USER_COLUMNS . ' FROM users WHERE username = :username');
    $stmt->execute([':username' => $username]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);
    return $user ?: null;
}

function current_user(PDO $pdo): ?array
{
    start_session();
    if (!isset($_SESSION['user_id'])) {
        return null;
    }

    $stmt = $pdo->prepare('SELECT ' . USER_COLUMNS . ' FROM users WHERE id = :id');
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

/* ------------------------- نگاشت به خروجی کلاینت ------------------------- */

/**
 * هیچ‌وقت رمز عبور (هش‌شده یا خام) به کلاینت ارسال نمی‌شود.
 */
function user_to_client(array $u, int $reservationCount = 0): array
{
    return [
        'id'               => (string) $u['id'],
        'name'             => $u['name'],
        'username'         => $u['username'],
        'color'            => normalize_color($u['color'] ?? ''),
        'role'             => $u['role'],
        'active'           => $u['status'] === 'enabled',
        'createdAt'        => $u['created_at'] ?? null,
        'reservationCount' => $reservationCount,
    ];
}

function normalize_color(string $color): string
{
    return preg_match('/^#[0-9a-fA-F]{6}$/', $color) ? strtolower($color) : '#64748b';
}

function normalize_role($role): string
{
    return $role === 'admin' ? 'admin' : 'user';
}

/** مقدار «فعال» را از ورودی JSON (boolean یا رشته) می‌خواند. */
function normalize_active($value, bool $default = true): bool
{
    if ($value === null) {
        return $default;
    }
    if (is_string($value)) {
        return !in_array(strtolower($value), ['false', '0', ''], true);
    }
    return (bool) $value;
}

/**
 * متن ورودی باید UTF-8 معتبر باشد، وگرنه json_encode با JSON_UNESCAPED_UNICODE
 * خروجی را می‌شکند. محدودیت طول بر پایه‌ی بایت است تا به mbstring وابسته نباشیم.
 */
function valid_text(string $value, int $maxBytes, bool $required = true): bool
{
    if ($value === '') {
        return !$required;
    }
    return strlen($value) <= $maxBytes && preg_match('//u', $value) === 1;
}

/* ------------------------- نوتیفیکیشن ------------------------- */

function add_notification(PDO $pdo, string $department, string $uid, string $title): void
{
    $stmt = $pdo->prepare(
        'INSERT INTO notifications (department, uid, title) VALUES (:d, :u, :t)'
    );
    $stmt->execute([':d' => $department, ':u' => $uid, ':t' => $title]);
}

/** تعداد درخواست‌های هر کاربر، به‌صورت یک پرس‌وجوی گروهی. */
function reservation_counts(PDO $pdo): array
{
    $rows = $pdo->query(
        'SELECT userid, COUNT(*) AS total FROM requests GROUP BY userid'
    )->fetchAll(PDO::FETCH_ASSOC);

    $counts = [];
    foreach ($rows as $row) {
        $counts[(string) $row['userid']] = (int) $row['total'];
    }
    return $counts;
}
