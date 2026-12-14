<?php
declare(strict_types=1);
$path = rawurldecode(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) ?: '/');
if ($path === '/api') { require __DIR__ . '/server/api.php'; return; }
if ($path === '/') {
    $page = $_GET['page'] ?? null;
    if ($page === null) { header('Location: /?page=spaces', true, 302); exit; }
    if ($page !== 'spaces') { http_response_code(404); exit('Not found'); }
    $path = '/modules/spaces/index.html';
}
$file = realpath(__DIR__ . $path);
$root = realpath(__DIR__) . DIRECTORY_SEPARATOR;
if (!$file || !str_starts_with($file, $root) || !preg_match('~^/(?:[a-z-]+\.html|admin/index\.html|modules/spaces/index\.html|(?:js|css|images)/[^\\\\]+\.(?:js|css|svg|png|jpg|jpeg|webp|gif))$~i', $path)) {
    http_response_code(404); exit('Not found');
}
if (str_ends_with($file, '.html')) {
    require __DIR__ . '/server/bootstrap.php';
    if ($path === '/admin/index.html' && (user()['role'] ?? '') !== 'admin') { header('Location: /login.html'); exit; }
    header('Cache-Control: no-store');
    $boot = json_encode(['user'=>user(), 'csrf'=>$_SESSION['csrf'], 'state'=>state()], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR);
    echo str_replace('<head>', '<head><script>window.NCNUBoot=' . $boot . ';</script><script src="/js/api.js"></script>', file_get_contents($file));
    return;
}
return false;
