<?php
date_default_timezone_set('Asia/Taipei');

function database_path(): string
{
    $path = getenv('APP_DB_FILE');
    if (is_string($path) && $path !== '') {
        return $path;
    }

    $local = __DIR__ . '/../config/local.php';
    $config = require is_file($local) ? $local : __DIR__ . '/../config/example.php';
    return $config['database'];
}

function db(): PDO
{
    static $db;
    if ($db === null) {
        $path = database_path();
        if (PHP_SAPI !== 'cli' && !is_file($path)) {
            abort_request(503, '請先執行資料庫初始化。');
        }
        $db = new PDO('sqlite:' . $path);
        $db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $db->exec('PRAGMA foreign_keys = ON');
        $db->exec('PRAGMA busy_timeout = 5000');
    }
    return $db;
}

function query(string $sql, array $params = []): PDOStatement
{
    $statement = db()->prepare($sql);
    $statement->execute($params);
    return $statement;
}

function e(string|int|null $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function abort_request(int $status, string $message): never
{
    http_response_code($status);
    header('Content-Type: text/plain; charset=UTF-8');
    exit($message);
}

function go(string $url): never
{
    header('Location: ' . $url, true, 303);
    exit;
}

function current_user(): ?array
{
    if (!isset($_SESSION['user_id'])) {
        return null;
    }
    return query("SELECT id, name, email, role FROM users WHERE id = ? AND status = 'approved'",
        [$_SESSION['user_id']])->fetch() ?: null;
}

function require_user(array $roles = []): array
{
    $user = current_user();
    if (!$user) {
        go('/?page=login');
    }
    if ($roles && !in_array($user['role'], $roles, true)) {
        abort_request(403, '你的身分無法使用此功能。');
    }
    return $user;
}

function csrf_field(): string
{
    return '<input type="hidden" name="csrf" value="' . e($_SESSION['csrf']) . '">';
}

function role_name(string $role): string
{
    return ['teacher' => '老師', 'admin' => '管理員', 'borrower' => '借用者'][$role];
}
