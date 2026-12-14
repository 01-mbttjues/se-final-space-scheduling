<?php
$admin = require_user(['admin']);
$title = '管理員主頁';
require_once __DIR__ . '/../modules/borrow/helpers.php';

$now = new DateTimeImmutable();
$today = $now->format('Y-m-d');
$time = $now->format('H:i');

if ($isPost) {
    $itemId = borrow_parse_positive_int($_POST['reservation_item_id'] ?? null);
    $action = $_POST['action'] ?? null;
    if ($itemId === null || !in_array($action, ['checkout', 'return'], true)) {
        abort_request(422, '無效的物品領還操作。');
    }

    if ($action === 'checkout') {
        $ready = query(
            "SELECT 1 FROM reservation_items ri JOIN reservations r ON r.id = ri.reservation_id
             WHERE ri.id = ? AND r.status = 'Approved' AND r.booking_date = ?
               AND substr(r.start_time, 1, 5) <= ? AND substr(r.end_time, 1, 5) > ?",
            [$itemId, $today, $time, $time]
        )->fetchColumn();
        $result = $ready
            ? borrow_checkout_item($itemId, (int) $admin['id'])
            : ['ok' => false, 'error' => '這筆預約目前未到領用時段，請確認預約紀錄。'];
    } else {
        $result = borrow_return_item($itemId, (int) $admin['id']);
    }

    $_SESSION['dashboard_feedback'] = [
        'section' => 'items',
        'ok' => $result['ok'],
        'message' => $result['ok']
            ? ($action === 'checkout' ? '已完成領用登記。' : '已完成歸還登記。')
            : ($result['error'] ?? '領還登記失敗，請再試一次。'),
    ];
    go('/#dashboard-items');
}

$feedback = $_SESSION['dashboard_feedback'] ?? null;
unset($_SESSION['dashboard_feedback']);

$reservationFields = "SELECT r.id, r.booking_date, r.start_time, r.end_time,
    c.code AS room, u.name AS applicant, COUNT(*) OVER () AS total
    FROM reservations r JOIN classrooms c ON c.id = r.classroom_id JOIN users u ON u.id = r.user_id";
$pendingReservations = query(
    $reservationFields . " WHERE r.status = 'Pending' ORDER BY r.created_at, r.id LIMIT 5"
)->fetchAll();
$todayRooms = query(
    $reservationFields . " WHERE r.status = 'Approved' AND r.booking_date = ? AND substr(r.end_time, 1, 5) > ?
        ORDER BY r.start_time, r.id LIMIT 5",
    [$today, $time]
)->fetchAll();

$itemFields = "SELECT ri.id, ri.quantity, i.name AS item_name,
    r.booking_date, r.start_time, r.end_time, u.name AS applicant, c.code AS room,
    COUNT(*) OVER () AS total
    FROM reservation_items ri JOIN reservations r ON r.id = ri.reservation_id
    JOIN classrooms c ON c.id = r.classroom_id JOIN users u ON u.id = r.user_id
    JOIN items i ON i.id = ri.item_id LEFT JOIN borrowing_records br ON br.reservation_item_id = ri.id
    WHERE r.status = 'Approved'";
$pickups = query(
    $itemFields . " AND br.checked_out_at IS NULL AND br.returned_at IS NULL AND r.booking_date = ?
        AND substr(r.start_time, 1, 5) <= ? AND substr(r.end_time, 1, 5) > ?
        ORDER BY r.end_time, ri.id LIMIT 5",
    [$today, $time, $time]
)->fetchAll();
$returns = query(
    $itemFields . " AND br.checked_out_at IS NOT NULL AND br.returned_at IS NULL
        ORDER BY r.booking_date, r.end_time, ri.id LIMIT 5"
)->fetchAll();
$accounts = query(
    "SELECT id, name, email, role, COUNT(*) OVER () AS total FROM users
     WHERE status = 'pending' AND role <> 'admin' ORDER BY id LIMIT 5"
)->fetchAll();

$reviewUrl = borrow_url('admin_reservations', ['status' => 'Pending']);
$roomUrl = borrow_url('admin_reservations', ['status' => 'Approved']);
?>
<header class="dashboard-header">
        <h1>管理員主頁</h1>
        <p>截至 <time datetime="<?= e($now->format(DATE_ATOM)) ?>"><?= e($today . ' ' . $time) ?></time></p>
</header>

<div class="dashboard-grid admin-dashboard">
    <section class="panel" id="dashboard-reservations">
        <div class="dashboard-section-heading">
            <h2>預約待審 <span class="dashboard-count"><?= e($pendingReservations[0]['total'] ?? 0) ?></span></h2>
            <a href="<?= e($reviewUrl) ?>">預約審核 →</a>
        </div>
        <?php if (($feedback['section'] ?? '') === 'reservations'): ?>
            <p class="notice<?= $feedback['ok'] ? '' : ' error' ?>" role="<?= $feedback['ok'] ? 'status' : 'alert' ?>"><?= e($feedback['message']) ?></p>
        <?php endif ?>
        <?php if (!$pendingReservations): ?><p>目前沒有待審預約。</p><?php else: ?>
        <ul class="dashboard-list">
            <?php foreach ($pendingReservations as $reservation): ?>
                <li>
                    <div>
                        <a href="<?= e($reviewUrl . '#reservation-' . $reservation['id']) ?>"><strong><?= e($reservation['room'] . ' · ' . $reservation['applicant']) ?></strong></a>
                        <small><?= e($reservation['booking_date'] . ' ' . $reservation['start_time'] . '–' . $reservation['end_time']) ?></small>
                    </div>
                    <div class="actions">
                        <button type="button" data-reservation-review="Approved" data-reservation-id="<?= e($reservation['id']) ?>"
                                data-reservation-label="<?= e($reservation['room'] . ' · ' . $reservation['applicant']) ?>">通過</button>
                        <button type="button" class="secondary" data-reservation-review="Rejected" data-reservation-id="<?= e($reservation['id']) ?>"
                                data-reservation-label="<?= e($reservation['room'] . ' · ' . $reservation['applicant']) ?>">退件</button>
                    </div>
                </li>
            <?php endforeach ?>
        </ul>
        <?php endif ?>
    </section>

    <section class="panel">
        <div class="dashboard-section-heading">
            <h2>今日教室使用 <span class="dashboard-count"><?= e($todayRooms[0]['total'] ?? 0) ?></span></h2>
            <a href="<?= e($roomUrl) ?>">已核准預約 →</a>
        </div>
        <?php if (!$todayRooms): ?><p>今天沒有即將開始或進行中的教室預約。</p><?php else: ?>
        <ul class="dashboard-list">
            <?php foreach ($todayRooms as $reservation): ?>
                <li>
                    <div>
                        <a href="<?= e($roomUrl . '#reservation-' . $reservation['id']) ?>"><strong><?= e($reservation['room']) ?></strong></a>
                        <small><?= e($reservation['start_time'] . '–' . $reservation['end_time'] . ' · ' . $reservation['applicant']) ?></small>
                    </div>
                    <span class="dashboard-state"><?= substr($reservation['start_time'], 0, 5) <= $time ? '使用時段中' : '尚未開始' ?></span>
                </li>
            <?php endforeach ?>
        </ul>
        <?php endif ?>
    </section>

    <section class="panel dashboard-items" id="dashboard-items">
        <div class="dashboard-section-heading">
            <h2>物品領還</h2>
            <a href="<?= e(borrow_url('admin_borrowing')) ?>">領還管理 →</a>
        </div>
        <?php if (($feedback['section'] ?? '') === 'items'): ?>
            <p class="notice<?= $feedback['ok'] ? '' : ' error' ?>" role="<?= $feedback['ok'] ? 'status' : 'alert' ?>"><?= e($feedback['message']) ?></p>
        <?php endif ?>
        <div class="dashboard-item-grid">
            <?php foreach ([
                ['已到領用時間', '目前沒有待領用物品。', $pickups, 'checkout', '確認領用'],
                ['借出未還', '目前沒有借出未還的物品。', $returns, 'return', '確認歸還'],
            ] as [$heading, $empty, $itemRows, $action, $buttonLabel]): ?>
                <div>
                    <h3><?= e($heading) ?> <span class="dashboard-count"><?= e($itemRows[0]['total'] ?? 0) ?></span></h3>
                    <?php if (!$itemRows): ?><p><?= e($empty) ?></p><?php else: ?>
                    <ul class="dashboard-list">
                        <?php foreach ($itemRows as $item): ?>
                            <li>
                                <div>
                                    <strong><?= e($item['item_name']) ?> × <?= e($item['quantity']) ?></strong>
                                    <small><?= e($item['room'] . ' · ' . $item['applicant']) ?></small>
                                    <?php if ($action === 'return'):
                                        $due = $item['booking_date'] . ' ' . substr($item['end_time'], 0, 5);
                                        $overdue = $due <= $today . ' ' . $time; ?>
                                        <small<?= $overdue ? ' class="dashboard-overdue"' : '' ?>><?= $overdue ? '已逾還 · ' : '應還 · ' ?><?= e($due) ?></small>
                                    <?php else: ?>
                                        <small><?= e($item['start_time'] . '–' . $item['end_time']) ?></small>
                                    <?php endif ?>
                                </div>
                                <form method="post" action="/">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="reservation_item_id" value="<?= e($item['id']) ?>">
                                    <button type="submit" name="action" value="<?= e($action) ?>"><?= e($buttonLabel) ?></button>
                                </form>
                            </li>
                        <?php endforeach ?>
                    </ul>
                    <?php endif ?>
                </div>
            <?php endforeach ?>
        </div>
    </section>

    <section class="panel" id="dashboard-accounts">
        <div class="dashboard-section-heading">
            <h2>帳號待審 <span class="dashboard-count"><?= e($accounts[0]['total'] ?? 0) ?></span></h2>
            <a href="/?page=accounts">帳號審核 →</a>
        </div>
        <?php if (($feedback['section'] ?? '') === 'accounts'): ?>
            <p class="notice<?= $feedback['ok'] ? '' : ' error' ?>" role="<?= $feedback['ok'] ? 'status' : 'alert' ?>"><?= e($feedback['message']) ?></p>
        <?php endif ?>
        <?php if (!$accounts): ?><p>目前沒有待審帳號。</p><?php else: ?>
        <ul class="dashboard-list">
            <?php foreach ($accounts as $account): ?>
                <li>
                    <div>
                        <strong><?= e($account['name']) ?></strong>
                        <small><?= e($account['email'] . ' · ' . role_name($account['role'])) ?></small>
                    </div>
                    <form class="actions" method="post" action="/?page=accounts">
                        <?= csrf_field() ?>
                        <input type="hidden" name="source" value="dashboard">
                        <input type="hidden" name="id" value="<?= e($account['id']) ?>">
                        <button type="submit" name="decision" value="approved">通過</button>
                        <button type="submit" class="secondary" name="decision" value="rejected">退件</button>
                    </form>
                </li>
            <?php endforeach ?>
        </ul>
        <?php endif ?>
    </section>
</div>

<dialog id="dashboard-review-dialog" aria-labelledby="dashboard-review-title">
    <h2 id="dashboard-review-title"></h2>
    <p id="dashboard-review-reservation"></p>
    <form method="post" action="<?= e($reviewUrl) ?>" class="fields">
        <?= csrf_field() ?>
        <input type="hidden" name="source" value="dashboard">
        <input type="hidden" name="reservation_id">
        <input type="hidden" name="action">
        <label><span id="dashboard-review-comment-label">審核意見</span><textarea name="comment" rows="4"></textarea></label>
        <div class="actions">
            <button type="button" class="secondary" data-close-review>取消</button>
            <button type="submit" id="dashboard-review-submit"></button>
        </div>
    </form>
</dialog>
<script src="/admin-dashboard.js?v=<?= e(filemtime(__DIR__ . '/../public/admin-dashboard.js')) ?>" defer></script>
