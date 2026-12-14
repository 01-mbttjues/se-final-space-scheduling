<?php
if (!isset($user, $isAdmin, $view, $isPost) || !is_array($user) || !function_exists('borrow_review_reservation')) {
    http_response_code(403);
    exit;
}

// Enforce admin-only access directly as defense in depth.
$user = require_user(['admin']);
$isAdmin = true;

$allowedFilters = [
    'all' => '全部',
    'Pending' => borrow_status_label('Pending'),
    'Approved' => borrow_status_label('Approved'),
    'Rejected' => borrow_status_label('Rejected'),
];

$rawStatusFilter = $_GET['status'] ?? null;
$statusFilter = 'all';
$filterNotice = '';
if ($rawStatusFilter !== null && $rawStatusFilter !== '') {
    if (is_string($rawStatusFilter) && isset($allowedFilters[$rawStatusFilter])) {
        $statusFilter = $rawStatusFilter;
    } else {
        $filterNotice = '無效的狀態篩選條件，已顯示全部預約。';
    }
}

$error = '';
$errorReservationId = null;
$submittedComments = [];

if ($isPost) {
    $sessionCsrf = $_SESSION['csrf'] ?? null;
    $postedCsrf = $_POST['csrf'] ?? null;
    if (!is_string($sessionCsrf) || $sessionCsrf === '' || !is_string($postedCsrf) || !hash_equals($sessionCsrf, $postedCsrf)) {
        abort_request(403, '表單已失效，請重新整理。');
    }

    $rawReservationId = $_POST['reservation_id'] ?? null;
    $rawAction = $_POST['action'] ?? null;
    $rawComment = $_POST['comment'] ?? '';
    $rawReturnStatus = $_POST['return_status'] ?? null;
    $fromDashboard = ($_POST['source'] ?? null) === 'dashboard';

    if (is_string($rawReturnStatus) && isset($allowedFilters[$rawReturnStatus])) {
        $statusFilter = $rawReturnStatus;
    }

    $reservationId = borrow_parse_positive_int($rawReservationId);
    $action = is_string($rawAction) ? trim($rawAction) : '';
    $comment = is_string($rawComment) ? trim($rawComment) : null;

    if ($reservationId !== null && is_string($rawComment)) {
        $submittedComments[$reservationId] = $rawComment;
    }

    if ($reservationId === null) {
        $error = '無效的預約編號。';
    } elseif (!in_array($action, ['Approved', 'Rejected'], true)) {
        $error = '無效的審核動作。';
        $errorReservationId = $reservationId;
    } elseif ($comment === null) {
        $error = '審核意見格式無效，請重新輸入。';
        $errorReservationId = $reservationId;
    } elseif ($action === 'Rejected' && $comment === '') {
        $error = '退件時必須填寫審核意見（退件原因）。';
        $errorReservationId = $reservationId;
    } else {
        $adminUserId = borrow_parse_positive_int($user['id'] ?? null);
        if ($adminUserId === null) {
            abort_request(403, '無法驗證管理員身分。');
        }

        // Reuse the shared transactional review helper; always use the authenticated admin ID.
        $result = borrow_review_reservation($reservationId, $adminUserId, $action, $comment);
        if ($result['ok']) {
            if ($fromDashboard) {
                $_SESSION['dashboard_feedback'] = [
                    'section' => 'reservations',
                    'ok' => true,
                    'message' => $action === 'Approved' ? '預約已通過審核。' : '預約已退件。',
                ];
                go('/#dashboard-reservations');
            }
            $redirectParams = [
                'reviewed' => $action,
                'reservation_id' => $reservationId,
            ];
            if ($statusFilter !== 'all') {
                $redirectParams['status'] = $statusFilter;
            }
            go(borrow_url('admin_reservations', $redirectParams));
        }

        $error = $result['error'] ?? '審核處理失敗，請稍後再試。';
        $errorReservationId = $reservationId;
    }
    if ($fromDashboard) {
        $_SESSION['dashboard_feedback'] = ['section' => 'reservations', 'ok' => false, 'message' => $error];
        go('/#dashboard-reservations');
    }
}

$successMessage = '';
if (!$isPost && is_string($_GET['reviewed'] ?? null)) {
    $reviewedAction = $_GET['reviewed'];
    $reviewedId = borrow_parse_positive_int($_GET['reservation_id'] ?? null);
    if ($reviewedId !== null && in_array($reviewedAction, ['Approved', 'Rejected'], true)) {
        $reviewedRecord = borrow_find_reservation($reviewedId);
        if ($reviewedRecord !== null && ($reviewedRecord['status'] ?? null) === $reviewedAction) {
            if ($reviewedAction === 'Approved') {
                $successMessage = '預約編號 #' . $reviewedId . ' 已通過審核。';
            } else {
                $successMessage = '預約編號 #' . $reviewedId . ' 已退件，並已儲存審核意見。';
            }
        }
    }
}

$statusCounts = [
    'all' => 0,
    'Pending' => 0,
    'Approved' => 0,
    'Rejected' => 0,
];
$countRows = query('SELECT status, COUNT(*) AS total FROM reservations GROUP BY status')->fetchAll();
foreach ($countRows as $countRow) {
    $rowStatus = is_string($countRow['status'] ?? null) ? $countRow['status'] : '';
    $rowTotal = (int) ($countRow['total'] ?? 0);
    $statusCounts['all'] += $rowTotal;
    if (isset($statusCounts[$rowStatus])) {
        $statusCounts[$rowStatus] = $rowTotal;
    }
}
$pendingCount = (int) $statusCounts['Pending'];

$whereSql = '';
$queryParams = [];
if ($statusFilter !== 'all') {
    $whereSql = 'WHERE r.status = ?';
    $queryParams[] = $statusFilter;
}

// Select only needed applicant fields (name, email); never select password_hash or unnecessary user columns.
$reservations = query(
    "SELECT r.id,
            r.classroom_id,
            r.booking_date,
            r.start_time,
            r.end_time,
            r.status,
            r.reviewed_at,
            r.created_at,
            u.name AS student_name,
            u.email AS student_email,
            c.code AS classroom_code
     FROM reservations r
     LEFT JOIN users u ON u.id = r.user_id
     LEFT JOIN classrooms c ON c.id = r.classroom_id
     {$whereSql}
     ORDER BY CASE r.status WHEN 'Pending' THEN 0 ELSE 1 END ASC,
              r.booking_date DESC,
              r.start_time DESC,
              r.id DESC",
    $queryParams
)->fetchAll();

$itemsByReservationId = [];
$commentsByReservationId = [];

if ($reservations !== []) {
    $itemRows = query(
        "SELECT ri.id AS reservation_item_id,
                ri.reservation_id,
                ri.quantity,
                i.name AS item_name
         FROM reservation_items ri
         JOIN reservations r ON r.id = ri.reservation_id
         LEFT JOIN items i ON i.id = ri.item_id
         {$whereSql}
         ORDER BY ri.reservation_id DESC, ri.id ASC",
        $queryParams
    )->fetchAll();

    foreach ($itemRows as $itemRow) {
        $resId = (int) ($itemRow['reservation_id'] ?? 0);
        if ($resId > 0) {
            $itemsByReservationId[$resId][] = $itemRow;
        }
    }

    $commentRows = query(
        "SELECT rc.id,
                rc.reservation_id,
                rc.comment,
                rc.created_at
         FROM reservation_comments rc
         JOIN reservations r ON r.id = rc.reservation_id
         {$whereSql}
         ORDER BY rc.created_at DESC, rc.id DESC",
        $queryParams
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

$weekdays = ['一', '二', '三', '四', '五', '六', '日'];

$badgeBaseStyle = 'display:inline-block;padding:.15rem .55rem;border-radius:999px;font-size:.85rem;font-weight:700;';
$statusStyles = [
    'Approved' => $badgeBaseStyle . 'background:#e6f4ea;color:#1e6b3a;border:1px solid #a8dab5;',
    'Pending' => $badgeBaseStyle . 'background:#fff8e1;color:#8a5a00;border:1px solid #f0d080;',
    'Rejected' => $badgeBaseStyle . 'background:#fff0e9;color:#8b300d;border:1px solid #e7b7a5;',
];
$defaultBadgeStyle = $badgeBaseStyle . 'background:#edf3f9;color:#0a406f;border:1px solid #c7d7e8;';

borrow_render_header($view, $isAdmin);
?>

<?php if ($pendingCount > 0): ?>
    <section class="panel"
             role="status"
             aria-live="polite"
             data-pending-alert="has-pending"
             style="background:#fff3cd;border:1px solid #f0b429;border-left:5px solid #b45309;color:#7c2d12;">
        <div class="actions" style="justify-content:space-between;">
            <strong style="font-size:1.05rem;">待審核提醒：目前有 <?= e($pendingCount) ?> 筆待審核預約等待處理，請優先審核。</strong>
            <?php if ($statusFilter !== 'Pending'): ?>
                <a class="button" href="<?= e(borrow_url('admin_reservations', ['status' => 'Pending'])) ?>">檢視待審核（<?= e($pendingCount) ?>）</a>
            <?php endif ?>
        </div>
    </section>
<?php else: ?>
    <section class="panel"
             role="status"
             aria-live="polite"
             data-pending-alert="none"
             style="background:#e6f4ea;border:1px solid #a8dab5;border-left:5px solid #1e6b3a;color:#1e6b3a;">
        <strong>審核狀態：目前沒有等待審核的預約申請（待審核：0 筆）。</strong>
    </section>
<?php endif ?>

<section class="panel">
    <h2>預約審核管理</h2>
    <p>檢視所有使用者的教室與物品預約申請，並針對「待審核」的申請進行通過或退件處理。退件時必須填寫審核意見。</p>

    <?php if ($successMessage !== ''): ?>
        <p class="notice" role="status"><?= e($successMessage) ?></p>
    <?php endif ?>

    <?php if ($error !== ''): ?>
        <p class="notice error" role="alert"><?= e($error) ?></p>
    <?php endif ?>

    <?php if ($filterNotice !== ''): ?>
        <p class="notice" role="status"><?= e($filterNotice) ?></p>
    <?php endif ?>

    <nav class="actions" aria-label="預約狀態篩選">
        <span>狀態篩選：</span>
        <?php foreach ($allowedFilters as $filterKey => $filterLabel):
            $filterUrl = $filterKey === 'all'
                ? borrow_url('admin_reservations')
                : borrow_url('admin_reservations', ['status' => $filterKey]);
            $isActiveFilter = ($filterKey === $statusFilter);
            $count = $statusCounts[$filterKey] ?? 0;
        ?>
            <a class="button<?= $isActiveFilter ? '' : ' secondary' ?>"
               href="<?= e($filterUrl) ?>"
               <?= $isActiveFilter ? 'aria-current="page"' : '' ?>><?= e($filterLabel . '（' . $count . '）') ?></a>
        <?php endforeach ?>
    </nav>
</section>

<?php if ($reservations === []): ?>
    <section class="panel">
        <p class="notice">
            <?php if ($statusFilter === 'all'): ?>
                目前尚無任何預約申請紀錄。
            <?php else: ?>
                目前沒有狀態為「<?= e($allowedFilters[$statusFilter]) ?>」的預約申請紀錄。
            <?php endif ?>
        </p>
        <?php if ($statusFilter !== 'all'): ?>
            <div class="actions">
                <a class="button secondary" href="<?= e(borrow_url('admin_reservations')) ?>">檢視全部預約</a>
            </div>
        <?php endif ?>
    </section>
<?php else: ?>
    <?php foreach ($reservations as $reservation):
        $reservationId = (int) ($reservation['id'] ?? 0);

        $studentName = is_string($reservation['student_name'] ?? null) ? trim($reservation['student_name']) : '';
        $studentEmail = is_string($reservation['student_email'] ?? null) ? trim($reservation['student_email']) : '';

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

        $status = is_string($reservation['status'] ?? null) ? trim($reservation['status']) : '';
        $statusLabel = $status !== '' ? borrow_status_label($status) : '未知狀態';
        $statusStyle = $statusStyles[$status] ?? $defaultBadgeStyle;

        $resItems = $itemsByReservationId[$reservationId] ?? [];
        $resComments = $commentsByReservationId[$reservationId] ?? [];
        $commentDraft = $submittedComments[$reservationId] ?? '';
        $formActionUrl = $statusFilter === 'all'
            ? borrow_url('admin_reservations')
            : borrow_url('admin_reservations', ['status' => $statusFilter]);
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
                            <th>申請人</th>
                            <th>電子郵件</th>
                            <th>教室代號</th>
                            <th>預約日期</th>
                            <th>開始時間</th>
                            <th>結束時間</th>
                            <th>狀態</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr>
                            <td>#<?= e($reservationId) ?></td>
                            <td><?= e($studentName !== '' ? $studentName : '未知申請人') ?></td>
                            <td><?= e($studentEmail !== '' ? $studentEmail : '—') ?></td>
                            <td><?= e($classroomCode !== '' ? $classroomCode : '—') ?></td>
                            <td><?= e($bookingDateDisplay) ?></td>
                            <td><?= e($startTimeDisplay) ?></td>
                            <td><?= e($endTimeDisplay) ?></td>
                            <td><span style="<?= e($statusStyle) ?>"><?= e($statusLabel) ?></span></td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <div class="table-wrap" style="margin-bottom:1rem;">
                <h4 class="section-title">申請借用物品</h4>
                <?php if ($resItems === []): ?>
                    <p>此預約未申請借用物品。</p>
                <?php else: ?>
                    <table>
                        <thead>
                            <tr>
                                <th>物品名稱</th>
                                <th style="width:8rem;">申請數量</th>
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
                            ?>
                                <tr>
                                    <td><?= e($itemNameDisplay) ?></td>
                                    <td><?= e($quantityDisplay) ?></td>
                                </tr>
                            <?php endforeach ?>
                        </tbody>
                    </table>
                <?php endif ?>
            </div>

            <?php if ($resComments !== []): ?>
                <div style="margin-bottom:1rem;">
                    <h4 class="section-title">審核意見紀錄</h4>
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

            <?php if ($status === 'Pending'): ?>
                <div>
                    <h4 class="section-title">審核處理</h4>
                    <?php if ($error !== '' && $errorReservationId === $reservationId): ?>
                        <p class="notice error" role="alert"><?= e($error) ?></p>
                    <?php endif ?>
                    <form method="post" action="<?= e($formActionUrl) ?>" class="fields">
                        <?= csrf_field() ?>
                        <input type="hidden" name="reservation_id" value="<?= e($reservationId) ?>">
                        <input type="hidden" name="return_status" value="<?= e($statusFilter) ?>">
                        <label for="review-comment-<?= e($reservationId) ?>">審核意見（通過選填，退件必填）
                            <textarea id="review-comment-<?= e($reservationId) ?>"
                                      name="comment"
                                      rows="3"
                                      placeholder="請輸入審核意見或退件原因…"
                                      style="font:inherit;width:100%;padding:.45rem;border:1px solid #a2b3c5;border-radius:5px;background:#fff;color:inherit;resize:vertical;"><?= e($commentDraft) ?></textarea>
                        </label>
                        <div class="actions">
                            <button type="submit" name="action" value="Approved">通過審核</button>
                            <button type="submit" name="action" value="Rejected" class="secondary" style="border-color:#8b300d;color:#8b300d;">退件</button>
                        </div>
                    </form>
                </div>
            <?php endif ?>
        </article>
    <?php endforeach ?>
<?php endif ?>
