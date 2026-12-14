<?php
$member = require_user(['teacher', 'borrower']);
$isTeacher = $member['role'] === 'teacher';
$title = $isTeacher ? '教師主頁' : '借用者主頁';

require_once __DIR__ . '/../modules/borrow/helpers.php';

$now = new DateTimeImmutable();
$today = $now->format('Y-m-d');
$time = $now->format('H:i');
$soon = $now->modify('+1 hour')->format('Y-m-d H:i');
$weekEnd = $now->modify('+7 days')->format('Y-m-d');
$historyUrl = borrow_url('history');

$reservations = query(
    "SELECT r.id, r.booking_date, r.start_time, r.end_time, r.status, c.code AS room,
        (SELECT rc.comment FROM reservation_comments rc WHERE rc.reservation_id = r.id
         ORDER BY rc.created_at DESC, rc.id DESC LIMIT 1) AS review_comment
     FROM reservations r JOIN classrooms c ON c.id = r.classroom_id
     WHERE r.user_id = ?
     ORDER BY COALESCE(r.reviewed_at, r.created_at) DESC, r.id DESC LIMIT 5",
    [$member['id']]
)->fetchAll();

$activeRooms = query(
    "SELECT r.id, r.start_time, r.end_time, c.code AS room
     FROM reservations r JOIN classrooms c ON c.id = r.classroom_id
     WHERE r.user_id = ? AND r.status = 'Approved' AND r.booking_date = ?
        AND substr(r.start_time, 1, 5) <= ? AND substr(r.end_time, 1, 5) > ?
     ORDER BY r.end_time, r.id",
    [$member['id'], $today, $time, $time]
)->fetchAll();

$borrowedItems = query(
    "SELECT r.id, r.booking_date, r.end_time, c.code AS room, i.name AS item_name, ri.quantity
     FROM borrowing_records br JOIN reservation_items ri ON ri.id = br.reservation_item_id
     JOIN reservations r ON r.id = ri.reservation_id JOIN classrooms c ON c.id = r.classroom_id
     JOIN items i ON i.id = ri.item_id
     WHERE r.user_id = ? AND br.checked_out_at IS NOT NULL AND br.returned_at IS NULL
     ORDER BY r.booking_date, r.end_time, ri.id",
    [$member['id']]
)->fetchAll();

$courses = $isTeacher ? query(
    "SELECT cr.title, cr.booking_date, cr.start_time, cr.end_time, c.code AS room, c.name AS room_name
     FROM courses cr JOIN classrooms c ON c.id = cr.classroom_id
     WHERE cr.user_id = ? AND cr.booking_date < ?
       AND (cr.booking_date > ? OR (cr.booking_date = ? AND cr.end_time > ?))
     ORDER BY cr.booking_date, cr.start_time, cr.id LIMIT 5",
    [$member['id'], $weekEnd, $today, $today, $time]
)->fetchAll() : [];
?>
<header class="dashboard-header">
    <h1><?= e($title) ?></h1>
    <p>截至 <time datetime="<?= e($now->format(DATE_ATOM)) ?>"><?= e($today . ' ' . $time) ?></time></p>
</header>

<div class="dashboard-grid member-dashboard">
    <?php if ($isTeacher): ?>
    <section class="panel member-courses">
        <div class="dashboard-section-heading">
            <h2>近一週課程</h2>
            <a href="/?page=schedule#schedule-calendar">查看週曆 →</a>
        </div>
        <?php if (!$courses): ?><p>目前沒有進行中或近一週課程程。</p><?php else: ?>
        <ul class="dashboard-list">
            <?php foreach ($courses as $course):
                $starts = $course['booking_date'] . ' ' . $course['start_time'];
                $state = $starts <= $today . ' ' . $time ? '上課時段中' : ($starts <= $soon ? '即將上課' : '尚未開始');
                $roomLabel = str_starts_with($course['room_name'], $course['room'])
                    ? $course['room_name'] : $course['room'] . ' · ' . $course['room_name']; ?>
                <li>
                    <div>
                        <a href="/?page=schedule&amp;week=<?= e($course['booking_date']) ?>#schedule-calendar"><strong><?= e($course['title']) ?></strong></a>
                        <small><?= e($course['booking_date'] . ' ' . $course['start_time'] . '–' . $course['end_time']) ?> · <?= e($roomLabel) ?></small>
                    </div>
                    <?php if ($state !== '尚未開始'): ?>
                        <span class="dashboard-state<?= $state === '即將上課' ? ' dashboard-soon' : '' ?>"><?= e($state) ?></span>
                    <?php endif ?>
                </li>
            <?php endforeach ?>
        </ul>
        <?php endif ?>
    </section>
    <?php endif ?>

    <section class="panel member-reservations">
        <div class="dashboard-section-heading">
            <h2>最近的預約結果</h2>
            <a href="<?= e($historyUrl) ?>">預約紀錄 →</a>
        </div>
        <?php if (!$reservations): ?><p>目前沒有預約紀錄。</p><?php else: ?>
        <ul class="dashboard-list">
            <?php foreach ($reservations as $reservation): ?>
                <li>
                    <div>
                        <a href="<?= e($historyUrl . '#reservation-' . $reservation['id']) ?>"><strong><?= e($reservation['room']) ?></strong></a>
                        <small><?= e($reservation['booking_date'] . ' ' . $reservation['start_time'] . '–' . $reservation['end_time']) ?></small>
                        <?php if ($reservation['review_comment']): ?><small>審核意見：<?= e($reservation['review_comment']) ?></small><?php endif ?>
                    </div>
                    <span class="dashboard-state<?= $reservation['status'] === 'Rejected' ? ' dashboard-rejected' : '' ?>"><?= e(borrow_status_label($reservation['status'])) ?></span>
                </li>
            <?php endforeach ?>
        </ul>
        <?php endif ?>
    </section>

    <section class="panel">
        <div class="dashboard-section-heading">
            <h2>目前可使用的教室</h2>
            <a href="<?= e(borrow_url()) ?>">可用時段 →</a>
        </div>
        <?php if (!$activeRooms): ?><p>目前沒有在使用時段內的教室預約。</p><?php else: ?>
        <ul class="dashboard-list">
            <?php foreach ($activeRooms as $room): ?>
                <li>
                    <div>
                        <a href="<?= e($historyUrl . '#reservation-' . $room['id']) ?>"><strong><?= e($room['room']) ?></strong></a>
                        <small><?= e($room['start_time'] . '–' . $room['end_time']) ?></small>
                    </div>
                    <span class="dashboard-state">使用時段中</span>
                </li>
            <?php endforeach ?>
        </ul>
        <?php endif ?>
    </section>

    <section class="panel">
        <div class="dashboard-section-heading">
            <h2>已領用、尚未歸還的物品</h2>
            <a href="<?= e($historyUrl) ?>">借用紀錄 →</a>
        </div>
        <?php if (!$borrowedItems): ?><p>目前沒有待歸還物品。</p><?php else: ?>
        <ul class="dashboard-list">
            <?php foreach ($borrowedItems as $item):
                $due = $item['booking_date'] . ' ' . substr($item['end_time'], 0, 5);
                $overdue = $due <= $today . ' ' . $time; ?>
                <li>
                    <div>
                        <a href="<?= e($historyUrl . '#reservation-' . $item['id']) ?>"><strong><?= e($item['item_name']) ?> × <?= e($item['quantity']) ?></strong></a>
                        <small><?= e($item['room']) ?> · 應還 <?= e($due) ?></small>
                    </div>
                    <?php if ($overdue): ?><span class="dashboard-state dashboard-rejected">已逾還</span><?php endif ?>
                </li>
            <?php endforeach ?>
        </ul>
        <?php endif ?>
    </section>
</div>
