<?php
$user = require_user();
$isAdmin = $user['role'] === 'admin';

require_once __DIR__ . '/helpers.php';

$views = borrow_views();
$view = $_GET['view'] ?? 'availability';
if (!is_string($view) || !isset($views[$view])) {
    abort_request(404, '找不到預約與借用頁面。');
}

$currentView = $views[$view];
if ($currentView['admin']) {
    $user = require_user(['admin']);
    $isAdmin = true;
}

$title = '預約與借用 · ' . $currentView['title'];
$viewFile = __DIR__ . '/' . $currentView['file'];

if (is_file($viewFile)) {
    require $viewFile;
    return;
}

if ($isPost) {
    abort_request(405, '此分頁尚未開放表單送出。');
}

borrow_render_header($view, $isAdmin);
?>
<section class="panel">
    <h2><?= e($currentView['title']) ?></h2>
    <p>此分頁將於下一階段建立。</p>
</section>
