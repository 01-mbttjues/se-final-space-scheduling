<header class="top">
    <div class="top-inner">
        <a class="brand" href="/">
            <span class="department">國立暨南國際大學資訊管理學系</span>
            <span class="system-name">管院空間與排課</span>
        </a>
        <?php if ($user): ?>
            <form method="post" action="/?page=logout" class="identity">
                <?= csrf_field() ?>
                <span><?= e($user['name']) ?> · <?= e(role_name($user['role'])) ?></span>
                <button class="secondary">登出</button>
            </form>
        <?php else: ?><a class="button" href="/?page=login">登入</a><?php endif ?>
    </div>
    <div class="nav-bar">
        <nav aria-label="主選單">
            <a href="/" <?= $page === 'home' ? 'aria-current="page"' : '' ?>>首頁</a>
            <a href="/?page=spaces" <?= str_starts_with($page, 'spaces') ? 'aria-current="page"' : '' ?>>空間查詢</a>
            <a href="/?page=borrow" <?= $page === 'borrow' ? 'aria-current="page"' : '' ?>>預約與借用</a>
            <a href="/?page=schedule" <?= $page === 'schedule' ? 'aria-current="page"' : '' ?>>志願排課</a>
            <?php if (($user['role'] ?? null) === 'admin'): ?>
                <a href="/?page=accounts" <?= $page === 'accounts' ? 'aria-current="page"' : '' ?>>帳號審核</a>
                <a href="/?page=spaces-admin" <?= $page === 'spaces-admin' ? 'aria-current="page"' : '' ?>>空間管理</a>
            <?php endif ?>
        </nav>
    </div>
</header>
