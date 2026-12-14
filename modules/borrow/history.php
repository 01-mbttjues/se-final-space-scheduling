<?php
if (!isset($user, $isAdmin, $view, $isPost) || !is_array($user) || !function_exists('borrow_status_label')) {
    http_response_code(403);
    exit;
}

if ($isPost) {
    abort_request(405, '此頁面僅供查詢，不接受表單送出。');
}

// Always scope queries strictly to the authenticated user; ignore any URL parameters.
$currentUserId = borrow_parse_positive_int($user['id'] ?? null);

$reservations = [];
$itemsByReservationId = [];
$commentsByReservationId = [];

if ($currentUserId !== null) {
    $reservations = query(
        'SELECT r.id,
                r.classroom_id,
                r.booking_date,
                r.start_time,
                r.end_time,
                r.status,
                r.reviewed_at,
                r.created_at,
                c.code AS classroom_code,
                c.name AS classroom_name
         FROM reservations r
         LEFT JOIN classrooms c ON c.id = r.classroom_id
         WHERE r.user_id = ?
         ORDER BY r.booking_date DESC, r.start_time DESC, r.id DESC',
        [$currentUserId]
    )->fetchAll();

    if ($reservations !== []) {
        $itemRows = query(
            'SELECT ri.id AS reservation_item_id,
                    ri.reservation_id,
                    ri.item_id,
                    ri.quantity,
                    i.name AS item_name,
                    br.checked_out_at,
                    br.returned_at
             FROM reservation_items ri
             JOIN reservations r ON r.id = ri.reservation_id
             LEFT JOIN items i ON i.id = ri.item_id
             LEFT JOIN borrowing_records br ON br.reservation_item_id = ri.id
             WHERE r.user_id = ?
             ORDER BY ri.reservation_id DESC, ri.id ASC',
            [$currentUserId]
        )->fetchAll();

        foreach ($itemRows as $itemRow) {
            $resId = (int) ($itemRow['reservation_id'] ?? 0);
            if ($resId > 0) {
                $itemsByReservationId[$resId][] = $itemRow;
            }
        }

        $commentRows = query(
            'SELECT rc.id,
                    rc.reservation_id,
                    rc.comment,
                    rc.created_at
             FROM reservation_comments rc
             JOIN reservations r ON r.id = rc.reservation_id
             WHERE r.user_id = ?
             ORDER BY rc.created_at DESC, rc.id DESC',
            [$currentUserId]
        )->fetchAll();

        foreach ($commentRows as $commentRow) {
            $resId = (int) ($commentRow['reservation_id'] ?? 0);
            $commentText = is_string($commentRow['comment'] ?? null) ? trim($commentRow['comment']) : '';
            if ($resId > 0 && $commentText !== '') {
                $commentsByReservationId[$resId][] = [
                    'comment' => $commentText,
                    'created_at' => is_string($commentRow['created_at'] ?? null) ? trim($commentRow['created_at']) : '',
                ];
            }
        }
    }
}

$weekdays = ['一', '二', '三', '四', '五', '六', '日'];

$badgeBaseStyle = 'display:inline-block;padding:.15rem .55rem;border-radius:999px;font-size:.85rem;font-weight:700;';
$statusStyles = [
    'Approved' => $badgeBaseStyle . 'background:#e6f4ea;color:#1e6b3a;border:1px solid #a8dab5;',
    'Pending' => $badgeBaseStyle . 'background:#fff8e1;color:#8a5a00;border:1px solid #f0d080;',
    'Rejected' => $badgeBaseStyle . 'background:#fff0e9;color:#8b300d;border:1px solid #e7b7a5;',
];
$defaultBadgeStyle = $badgeBaseStyle . 'background:#edf3f9;color:#0a406f;border:1px solid #c7d7e8;';

$itemStatusStyles = [
    'Returned' => $badgeBaseStyle . 'background:#e6f4ea;color:#1e6b3a;border:1px solid #a8dab5;',
    'Borrowed' => $badgeBaseStyle . 'background:#fff8e1;color:#8a5a00;border:1px solid #f0d080;',
    'Not Checked Out' => $defaultBadgeStyle,
];

borrow_render_header($view, (bool) $isAdmin);
?>

<section class="panel">
    <h2>我的預約紀錄</h2>
    <p>以下僅顯示您本人提交的教室與物品預約紀錄、審核狀態、管理員審核意見及物品領取／歸還時間。</p>
    <div class="actions">
        <a class="button" href="<?= e(borrow_url('reserve')) ?>">前往申請空間與物品</a>
        <a class="button secondary" href="<?= e(borrow_url('availability')) ?>">返回每週教室查詢</a>
    </div>
</section>

<?php if ($reservations === []): ?>
    <section class="panel">
        <p class="notice">目前尚無預約紀錄。您可以先查看每週教室使用狀況，或直接提出新的空間與物品預約申請。</p>
        <div class="actions">
            <a class="button" href="<?= e(borrow_url('reserve')) ?>">建立第一筆預約</a>
            <a class="button secondary" href="<?= e(borrow_url('availability')) ?>">查看每週教室查詢</a>
        </div>
    </section>
<?php else: ?>
    <?php foreach ($reservations as $reservation):
        $reservationId = (int) ($reservation['id'] ?? 0);
        $classroomCode = is_string($reservation['classroom_code'] ?? null) ? trim($reservation['classroom_code']) : '';
        $classroomName = is_string($reservation['classroom_name'] ?? null) ? trim($reservation['classroom_name']) : '';
        if ($classroomCode !== '' && $classroomName !== '') {
            $classroomDisplay = $classroomCode . ' — ' . $classroomName;
        } elseif ($classroomCode !== '') {
            $classroomDisplay = $classroomCode;
        } elseif ($classroomName !== '') {
            $classroomDisplay = $classroomName;
        } else {
            $classroomDisplay = '未知教室';
        }

        $bookingDate = is_string($reservation['booking_date'] ?? null) ? trim($reservation['booking_date']) : '';
        $weekdaySuffix = '';
        if ($bookingDate !== '' && borrow_valid_date($bookingDate)) {
            $parsedDate = DateTimeImmutable::createFromFormat('!Y-m-d', $bookingDate);
            if ($parsedDate !== false) {
                $dayIndex = (int) $parsedDate->format('N') - 1;
                if (isset($weekdays[$dayIndex])) {
                    $weekdaySuffix = '（' . $weekdays[$dayIndex] . '）';
                }
            }
        }
        $bookingDateDisplay = $bookingDate !== '' ? ($bookingDate . $weekdaySuffix) : '—';

        $startTime = is_string($reservation['start_time'] ?? null) ? trim($reservation['start_time']) : '';
        $endTime = is_string($reservation['end_time'] ?? null) ? trim($reservation['end_time']) : '';
        $startTimeDisplay = $startTime !== '' ? $startTime : '—';
        $endTimeDisplay = $endTime !== '' ? $endTime : '—';

        $status = is_string($reservation['status'] ?? null) ? trim($reservation['status']) : '';
        $statusLabel = $status !== '' ? borrow_status_label($status) : '未知狀態';
        $statusStyle = $statusStyles[$status] ?? $defaultBadgeStyle;

        $resItems = $itemsByReservationId[$reservationId] ?? [];
        $resComments = $commentsByReservationId[$reservationId] ?? [];
    ?>
        <article class="panel" id="reservation-<?= e($reservationId) ?>">
            <div class="actions" style="justify-content:space-between;margin-bottom:.75rem;">
                <h3 style="margin:0;">預約編號 #<?= e($reservationId) ?> · <?= e($classroomDisplay) ?></h3>
                <span style="<?= e($statusStyle) ?>"><?= e($statusLabel) ?></span>
            </div>

            <div class="table-wrap" style="margin-bottom:1rem;">
                <table>
                    <thead>
                        <tr>
                            <th>預約編號</th>
                            <th>教室編號</th>
                            <th>教室名稱</th>
                            <th>預約日期</th>
                            <th>開始時間</th>
                            <th>結束時間</th>
                            <th>審核狀態</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr>
                            <td>#<?= e($reservationId) ?></td>
                            <td><?= e($classroomCode !== '' ? $classroomCode : '—') ?></td>
                            <td><?= e($classroomName !== '' ? $classroomName : '—') ?></td>
                            <td><?= e($bookingDateDisplay) ?></td>
                            <td><?= e($startTimeDisplay) ?></td>
                            <td><?= e($endTimeDisplay) ?></td>
                            <td><span style="<?= e($statusStyle) ?>"><?= e($statusLabel) ?></span></td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <?php if ($resComments !== []): ?>
                <div style="margin-bottom:1rem;">
                    <h4 class="section-title">管理員審核意見</h4>
                    <?php foreach ($resComments as $commentItem): ?>
                        <div class="notice" style="margin-bottom:.5rem;">
                            <div style="white-space:pre-line;"><?= e($commentItem['comment']) ?></div>
                            <?php if ($commentItem['created_at'] !== ''): ?>
                                <div style="font-size:.85rem;color:var(--muted);margin-top:.25rem;">
                                    紀錄時間：<?= e($commentItem['created_at']) ?>
                                </div>
                            <?php endif ?>
                        </div>
                    <?php endforeach ?>
                </div>
            <?php endif ?>

            <div class="table-wrap">
                <h4 class="section-title">借用物品與領還紀錄</h4>
                <?php if ($resItems === []): ?>
                    <p>此預約未申請借用物品。</p>
                <?php else: ?>
                    <table>
                        <thead>
                            <tr>
                                <th>物品名稱</th>
                                <th style="width:7rem;">借用數量</th>
                                <th style="width:8rem;">領還狀態</th>
                                <th>領取時間</th>
                                <th>歸還時間</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($resItems as $itemRow):
                                $itemName = is_string($itemRow['item_name'] ?? null) ? trim($itemRow['item_name']) : '';
                                $itemNameDisplay = $itemName !== '' ? $itemName : '未知物品';

                                $rawQuantity = $itemRow['quantity'] ?? null;
                                $parsedQuantity = borrow_parse_positive_int($rawQuantity);
                                if ($parsedQuantity !== null) {
                                    $quantityDisplay = (string) $parsedQuantity;
                                } elseif (is_int($rawQuantity) || (is_string($rawQuantity) && trim($rawQuantity) !== '')) {
                                    $quantityDisplay = trim((string) $rawQuantity);
                                } else {
                                    $quantityDisplay = '—';
                                }

                                $checkedOutAt = is_string($itemRow['checked_out_at'] ?? null) ? trim($itemRow['checked_out_at']) : '';
                                $returnedAt = is_string($itemRow['returned_at'] ?? null) ? trim($itemRow['returned_at']) : '';
                                $borrowingRecord = ($checkedOutAt !== '' || $returnedAt !== '')
                                    ? [
                                        'checked_out_at' => $checkedOutAt !== '' ? $checkedOutAt : null,
                                        'returned_at' => $returnedAt !== '' ? $returnedAt : null,
                                    ]
                                    : null;
                                $itemStatus = borrow_item_status($borrowingRecord);
                                $itemStatusLabel = borrow_item_status_label($itemStatus);
                                $itemStatusStyle = $itemStatusStyles[$itemStatus] ?? $defaultBadgeStyle;
                            ?>
                                <tr>
                                    <td><?= e($itemNameDisplay) ?></td>
                                    <td><?= e($quantityDisplay) ?></td>
                                    <td><span style="<?= e($itemStatusStyle) ?>"><?= e($itemStatusLabel) ?></span></td>
                                    <td><?= e($checkedOutAt !== '' ? $checkedOutAt : '尚未領取') ?></td>
                                    <td><?= e($returnedAt !== '' ? $returnedAt : '尚未歸還') ?></td>
                                </tr>
                            <?php endforeach ?>
                        </tbody>
                    </table>
                <?php endif ?>
            </div>
        </article>
    <?php endforeach ?>
<?php endif ?>
