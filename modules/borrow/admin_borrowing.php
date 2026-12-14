<?php
if (
    !isset($user, $isAdmin, $view, $isPost)
    || !is_array($user)
    || !function_exists('borrow_checkout_item')
    || !function_exists('borrow_return_item')
) {
    http_response_code(403);
    exit;
}

// Enforce admin-only access directly as defense in depth.
$user = require_user(['admin']);
$isAdmin = true;

$allowedSorts = [
    'items_time' => [
        'label' => '依借用物品＋時間排序',
        'order_by' => 'CASE WHEN EXISTS (SELECT 1 FROM reservation_items ri WHERE ri.reservation_id = r.id) THEN 0 ELSE 1 END ASC, r.booking_date DESC, r.start_time DESC, r.id DESC',
    ],
    'time' => [
        'label' => '依時間排序',
        'order_by' => 'r.booking_date DESC, r.start_time DESC, r.id DESC',
    ],
];
$defaultSort = 'items_time';
$sort = $defaultSort;
$sortNotice = '';

$rawSort = $_GET['sort'] ?? null;
if ($rawSort !== null && $rawSort !== '') {
    if (is_string($rawSort) && isset($allowedSorts[$rawSort])) {
        $sort = $rawSort;
    } else {
        $sortNotice = '無效的排序方式，已套用預設排序。';
    }
}

$error = '';
$errorItemId = null;

if ($isPost) {
    $sessionCsrf = $_SESSION['csrf'] ?? null;
    $postedCsrf = $_POST['csrf'] ?? null;
    if (!is_string($sessionCsrf) || $sessionCsrf === '' || !is_string($postedCsrf) || !hash_equals($sessionCsrf, $postedCsrf)) {
        abort_request(403, '表單已失效，請重新整理。');
    }

    $rawReservationItemId = $_POST['reservation_item_id'] ?? null;
    $rawAction = $_POST['action'] ?? null;
    $rawReturnSort = $_POST['return_sort'] ?? null;
    if (is_string($rawReturnSort) && isset($allowedSorts[$rawReturnSort])) {
        $sort = $rawReturnSort;
    }

    $reservationItemId = borrow_parse_positive_int($rawReservationItemId);
    $action = is_string($rawAction) ? trim($rawAction) : '';

    if ($reservationItemId === null) {
        $error = '無效的借用項目編號。';
    } elseif (!in_array($action, ['checkout', 'return'], true)) {
        $error = '無效的領還操作。';
        $errorItemId = $reservationItemId;
    } else {
        $adminUserId = borrow_parse_positive_int($user['id'] ?? null);
        if ($adminUserId === null) {
            abort_request(403, '無法驗證管理員身分。');
        }

        // Reuse the existing transactional checkout/return helpers; always use authenticated admin ID.
        if ($action === 'checkout') {
            $result = borrow_checkout_item($reservationItemId, $adminUserId);
        } else {
            $result = borrow_return_item($reservationItemId, $adminUserId);
        }

        if ($result['ok']) {
            $redirectParams = [
                'done' => $action,
                'item_id' => $reservationItemId,
            ];
            if ($sort !== $defaultSort) {
                $redirectParams['sort'] = $sort;
            }
            go(borrow_url('admin_borrowing', $redirectParams));
        }

        $error = $result['error'] ?? '物品領還處理失敗，請稍後再試。';
        $errorItemId = $reservationItemId;
    }
}

$successMessage = '';
if (!$isPost && is_string($_GET['done'] ?? null)) {
    $doneAction = $_GET['done'];
    $doneItemId = borrow_parse_positive_int($_GET['item_id'] ?? null);
    if ($doneItemId !== null && in_array($doneAction, ['checkout', 'return'], true)) {
        $verified = query(
            "SELECT ri.id,
                    ri.reservation_id,
                    i.name AS item_name,
                    br.checked_out_at,
                    br.returned_at
             FROM reservation_items ri
             JOIN reservations r ON r.id = ri.reservation_id
             LEFT JOIN items i ON i.id = ri.item_id
             LEFT JOIN borrowing_records br ON br.reservation_item_id = ri.id
             WHERE ri.id = ? AND r.status = 'Approved'",
            [$doneItemId]
        )->fetch();

        if ($verified) {
            $itemNameText = is_string($verified['item_name'] ?? null) ? trim($verified['item_name']) : '';
            $itemLabel = $itemNameText !== '' ? $itemNameText : '借用項目 #' . $doneItemId;
            $verifiedResId = (int) ($verified['reservation_id'] ?? 0);

            if ($doneAction === 'checkout' && is_string($verified['checked_out_at'] ?? null) && trim($verified['checked_out_at']) !== '') {
                $successMessage = '已完成領取登記：預約編號 #' . $verifiedResId . ' 的「' . $itemLabel . '」。';
            } elseif ($doneAction === 'return' && is_string($verified['returned_at'] ?? null) && trim($verified['returned_at']) !== '') {
                $successMessage = '已完成歸還登記：預約編號 #' . $verifiedResId . ' 的「' . $itemLabel . '」。';
            }
        }
    }
}

// Fetch only Approved reservations; never expose password_hash or unnecessary user fields.
// Sort expression comes strictly from the hardcoded $allowedSorts allowlist (never raw user input).
$orderBySql = $allowedSorts[$sort]['order_by'];
$reservations = query(
    "SELECT r.id,
            r.classroom_id,
            r.booking_date,
            r.start_time,
            r.end_time,
            r.status,
            u.name AS student_name,
            c.code AS classroom_code
     FROM reservations r
     LEFT JOIN users u ON u.id = r.user_id
     LEFT JOIN classrooms c ON c.id = r.classroom_id
     WHERE r.status = 'Approved'
     ORDER BY {$orderBySql}"
)->fetchAll();

$itemsByReservationId = [];
if ($reservations !== []) {
    $itemRows = query(
        "SELECT ri.id AS reservation_item_id,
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
         WHERE r.status = 'Approved'
         ORDER BY ri.reservation_id DESC, ri.id ASC"
    )->fetchAll();

    foreach ($itemRows as $itemRow) {
        $resId = (int) ($itemRow['reservation_id'] ?? 0);
        if ($resId > 0) {
            $itemsByReservationId[$resId][] = $itemRow;
        }
    }
}

$weekdays = ['一', '二', '三', '四', '五', '六', '日'];

$badgeBaseStyle = 'display:inline-block;padding:.15rem .55rem;border-radius:999px;font-size:.85rem;font-weight:700;';
$approvedBadgeStyle = $badgeBaseStyle . 'background:#e6f4ea;color:#1e6b3a;border:1px solid #a8dab5;';
$itemStatusStyles = [
    'Returned' => $badgeBaseStyle . 'background:#e6f4ea;color:#1e6b3a;border:1px solid #a8dab5;',
    'Borrowed' => $badgeBaseStyle . 'background:#fff8e1;color:#8a5a00;border:1px solid #f0d080;',
    'Not Checked Out' => $badgeBaseStyle . 'background:#edf3f9;color:#0a406f;border:1px solid #c7d7e8;',
];
$defaultBadgeStyle = $badgeBaseStyle . 'background:#edf3f9;color:#0a406f;border:1px solid #c7d7e8;';

$formActionUrl = $sort === $defaultSort
    ? borrow_url('admin_borrowing')
    : borrow_url('admin_borrowing', ['sort' => $sort]);

borrow_render_header($view, $isAdmin);
?>

<section class="panel">
    <h2>物品領還管理</h2>
    <p>管理已通過審核預約的借用物品領取與歸還紀錄。未通過或已退件的預約不會顯示於此頁面。</p>

    <?php if ($successMessage !== ''): ?>
        <p class="notice" role="status"><?= e($successMessage) ?></p>
    <?php endif ?>

    <?php if ($error !== ''): ?>
        <p class="notice error" role="alert"><?= e($error) ?></p>
    <?php endif ?>

    <?php if ($sortNotice !== ''): ?>
        <p class="notice" role="status"><?= e($sortNotice) ?></p>
    <?php endif ?>

    <form method="get" action="/" id="borrowing-sort-form" class="actions" style="margin-top:.75rem;">
        <input type="hidden" name="page" value="borrow">
        <input type="hidden" name="view" value="admin_borrowing">
        <label for="borrowing-sort-select" style="display:inline-flex;align-items:center;gap:.5rem;">
            <span>排序方式：</span>
            <select id="borrowing-sort-select" name="sort">
                <?php foreach ($allowedSorts as $sortKey => $sortMeta): ?>
                    <option value="<?= e($sortKey) ?>" <?= $sortKey === $sort ? 'selected' : '' ?>>
                        <?= e($sortMeta['label']) ?>
                    </option>
                <?php endforeach ?>
            </select>
        </label>
        <noscript><button type="submit" class="secondary">套用排序</button></noscript>
    </form>
    <script>
    (function () {
        const form = document.getElementById('borrowing-sort-form');
        const select = document.getElementById('borrowing-sort-select');
        if (!form || !select) {
            return;
        }
        select.addEventListener('change', function () {
            if (typeof form.requestSubmit === 'function') {
                form.requestSubmit();
            } else {
                form.submit();
            }
        });
    })();
    </script>
</section>

<?php if ($reservations === []): ?>
    <section class="panel">
        <p class="notice">目前沒有已通過審核的預約需要辦理物品領取或歸還。</p>
        <div class="actions">
            <a class="button secondary" href="<?= e(borrow_url('admin_reservations')) ?>">前往預約審核管理</a>
        </div>
    </section>
<?php else: ?>
    <?php foreach ($reservations as $reservation):
        $reservationId = (int) ($reservation['id'] ?? 0);
        $studentName = is_string($reservation['student_name'] ?? null) ? trim($reservation['student_name']) : '';

        $classroomCode = is_string($reservation['classroom_code'] ?? null) ? trim($reservation['classroom_code']) : '';
        $classroomDisplay = $classroomCode !== '' ? $classroomCode : '未知教室';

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

        $resItems = $itemsByReservationId[$reservationId] ?? [];
    ?>
        <article class="panel">
            <div class="actions" style="justify-content:space-between;margin-bottom:.75rem;">
                <h3 style="margin:0;">預約編號 #<?= e($reservationId) ?> · <?= e($classroomDisplay) ?></h3>
                <span style="<?= e($approvedBadgeStyle) ?>"><?= e(borrow_status_label('Approved')) ?></span>
            </div>

            <div class="table-wrap" style="margin-bottom:1rem;">
                <table>
                    <thead>
                        <tr>
                            <th>預約編號</th>
                            <th>申請人</th>
                            <th>教室代號</th>
                            <th>預約日期</th>
                            <th>開始時間</th>
                            <th>結束時間</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr>
                            <td>#<?= e($reservationId) ?></td>
                            <td><?= e($studentName !== '' ? $studentName : '未知申請人') ?></td>
                            <td><?= e($classroomCode !== '' ? $classroomCode : '—') ?></td>
                            <td><?= e($bookingDateDisplay) ?></td>
                            <td><?= e($startTimeDisplay) ?></td>
                            <td><?= e($endTimeDisplay) ?></td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <div class="table-wrap">
                <h4 class="section-title">借用物品與領還操作</h4>
                <?php if ($resItems === []): ?>
                    <p>此預約未申請借用物品。</p>
                <?php else: ?>
                    <table>
                        <thead>
                            <tr>
                                <th>物品名稱</th>
                                <th style="width:6rem;">申請數量</th>
                                <th style="width:7rem;">領還狀態</th>
                                <th>領取狀態與時間</th>
                                <th>歸還狀態與時間</th>
                                <th style="width:9rem;">操作</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($resItems as $itemRow):
                                $resItemId = (int) ($itemRow['reservation_item_id'] ?? 0);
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
                                    <td>
                                        <?php if ($checkedOutAt !== ''): ?>
                                            <div>已領取</div>
                                            <div style="font-size:.85rem;color:var(--muted);"><?= e($checkedOutAt) ?></div>
                                        <?php else: ?>
                                            尚未領取
                                        <?php endif ?>
                                    </td>
                                    <td>
                                        <?php if ($returnedAt !== ''): ?>
                                            <div>已歸還</div>
                                            <div style="font-size:.85rem;color:var(--muted);"><?= e($returnedAt) ?></div>
                                        <?php else: ?>
                                            尚未歸還
                                        <?php endif ?>
                                    </td>
                                    <td>
                                        <?php if ($itemStatus === 'Not Checked Out' && $resItemId > 0): ?>
                                            <form method="post" action="<?= e($formActionUrl) ?>">
                                                <?= csrf_field() ?>
                                                <input type="hidden" name="reservation_item_id" value="<?= e($resItemId) ?>">
                                                <input type="hidden" name="return_sort" value="<?= e($sort) ?>">
                                                <button type="submit" name="action" value="checkout">確認領取</button>
                                            </form>
                                        <?php elseif ($itemStatus === 'Borrowed' && $resItemId > 0): ?>
                                            <form method="post" action="<?= e($formActionUrl) ?>">
                                                <?= csrf_field() ?>
                                                <input type="hidden" name="reservation_item_id" value="<?= e($resItemId) ?>">
                                                <input type="hidden" name="return_sort" value="<?= e($sort) ?>">
                                                <button type="submit" name="action" value="return" class="secondary">確認歸還</button>
                                            </form>
                                        <?php else: ?>
                                            <span style="color:var(--muted);">已完成</span>
                                        <?php endif ?>
                                    </td>
                                </tr>
                            <?php endforeach ?>
                        </tbody>
                    </table>
                <?php endif ?>
            </div>
        </article>
    <?php endforeach ?>
<?php endif ?>
