<?php
require __DIR__ . '/../app/bootstrap.php';

if (session_status() !== PHP_SESSION_ACTIVE) {
    $sessionDir = dirname(database_path()) . DIRECTORY_SEPARATOR . 'sessions';
    if (!is_dir($sessionDir) && !mkdir($sessionDir, 0700, true) && !is_dir($sessionDir)) {
        abort_request(500, '無法建立共用登入 session 目錄。');
    }
    session_save_path($sessionDir);
    session_name('PHPSESSID');
    session_set_cookie_params([
        'httponly' => true,
        'samesite' => 'Lax',
        'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
        'path' => '/',
    ]);
}
session_start();
$_SESSION['csrf'] ??= bin2hex(random_bytes(32));
if (isset($_SESSION['expires']) && $_SESSION['expires'] < time()) {
    $_SESSION = ['csrf' => bin2hex(random_bytes(32))];
}
$isPost = $_SERVER['REQUEST_METHOD'] === 'POST';
$page = $_GET['page'] ?? 'home';
$csrf = $page === 'spaces-api'
    ? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '')
    : ($_POST['csrf'] ?? '');
if ($isPost && (!is_string($csrf) || !hash_equals($_SESSION['csrf'], $csrf))) {
    abort_request(403, '表單已失效，請重新整理。');
}

if (in_array($page, ['spaces-api', 'spaces', 'spaces-floorplan', 'spaces-classroom', 'spaces-admin'], true)) {
    require __DIR__ . '/../modules/spaces/controller.php';
    return;
}

$routes = [
    'home' => 'app/home.php',
    'login' => 'app/accounts.php',
    'register' => 'app/accounts.php',
    'logout' => 'app/accounts.php',
    'accounts' => 'app/accounts.php',
    'borrow' => 'modules/borrow/index.php',
    'schedule' => 'modules/schedule/index.php',
];
if (!is_string($page) || !isset($routes[$page])) {
    abort_request(404, '找不到頁面。');
}

$title = '管院空間與排課';
ob_start();
require __DIR__ . '/../' . $routes[$page];
$content = ob_get_clean();
$user = current_user();
require __DIR__ . '/../app/layout.php';
