<?php
declare(strict_types=1);

if (PHP_VERSION_ID < 80300 || PHP_VERSION_ID >= 80400 || !extension_loaded('pdo_sqlite')) {
    http_response_code(503);
    exit('Requires PHP 8.3.x and pdo_sqlite.');
}
require_once __DIR__ . '/database.php';
$sessionDir = dirname(auth_db_path()) . DIRECTORY_SEPARATOR . 'sessions';
if (!is_dir($sessionDir) && !mkdir($sessionDir, 0700, true) && !is_dir($sessionDir)) {
    throw new RuntimeException('Unable to create the shared session directory.');
}
ini_set('session.use_strict_mode', '1');
session_save_path($sessionDir);
session_name('PHPSESSID');
session_set_cookie_params([
    'httponly' => true,
    'samesite' => 'Lax',
    'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
    'path' => '/',
]);
session_start();
if (($_SESSION['expires'] ?? PHP_INT_MAX) < time()) $_SESSION = [];
$_SESSION['csrf'] ??= bin2hex(random_bytes(32));

function user(): ?array {
    if (!isset($_SESSION['user_id'])) return null;
    $q = auth_db()->prepare("SELECT * FROM users WHERE id=? AND status='approved'");
    $q->execute([$_SESSION['user_id']]);
    return ($row = $q->fetch(PDO::FETCH_ASSOC)) ? user_profile($row) : null;
}
function admin(): array {
    $u = user();
    if (($u['role'] ?? '') !== 'admin') fail('沒有管理員權限。', 403);
    return $u;
}
function fail(string $message, int $status = 422): never {
    http_response_code($status);
    echo json_encode(['error' => $message], JSON_UNESCAPED_UNICODE);
    exit;
}
function rows(string $table): array {
    if ($table === 'rooms') return room_records();
    return array_map(fn($v) => json_decode($v, true), db()->query("SELECT data FROM $table ORDER BY rowid")->fetchAll(PDO::FETCH_COLUMN));
}
function logs(string $category): array {
    $q = db()->prepare('SELECT data FROM logs WHERE category=? ORDER BY id DESC');
    $q->execute([$category]);
    return array_map(fn($v) => json_decode($v, true), $q->fetchAll(PDO::FETCH_COLUMN));
}
function audit(string $category, string $action, string $id): void {
    $q = db()->prepare('INSERT INTO logs(category,data) VALUES (?,?)');
    $q->execute([$category, json_encode(['action'=>$action, 'roomId'=>$id, 'operator'=>user()['account'], 'time'=>gmdate('Y-m-d\TH:i:s\Z'), 'result'=>'成功'], JSON_UNESCAPED_UNICODE)]);
}
function state(): array {
    return ['rooms'=>rows('rooms'), 'logs'=>(user()['role'] ?? '') === 'admin' ? logs('rooms') : [], 'version'=>(int)db()->query("SELECT value FROM metadata WHERE key='rooms_version'")->fetchColumn()];
}
function identity(string $account): ?string {
    if (preg_match('/^[a-z0-9._-]+@mail\.ncnu\.edu\.tw$/', $account)) return 'staff';
    if (preg_match('/^s\d+@mail1\.ncnu\.edu\.tw$/', $account)) return 'student';
    return null;
}
