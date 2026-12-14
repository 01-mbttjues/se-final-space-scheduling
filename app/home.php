<?php
$homeUser = current_user();
if ($isPost || ($homeUser['role'] ?? null) === 'admin') {
    require __DIR__ . '/admin-dashboard.php';
} elseif ($homeUser) {
    require __DIR__ . '/member-dashboard.php';
} else {
?>
<section class="hero">
    <h1>管院空間與排課</h1>
    <p>查詢教室、預約空間與物品，或登記課程及教室志願。</p>
</section>
<?php } ?>
<section class="home-services" aria-labelledby="services-title">
    <h2 id="services-title" class="section-title">系統服務</h2>
    <div class="cards">
        <a class="panel" href="http://127.0.0.1:5500/?page=spaces"><h3>空間查詢</h3><p>查詢教室代號、名稱與容納人數。</p><span>查看教室 →</span></a>
        <a class="panel" href="/?page=borrow"><h3>預約與借用</h3><p>查詢教室時段、申請預約及借用物品。</p><span>開啟借用 →</span></a>
        <a class="panel" href="/?page=schedule"><h3>志願排課</h3><p>登記課程與希望的教室，查看每週排課。</p><span>開啟週曆 →</span></a>
    </div>
</section>
