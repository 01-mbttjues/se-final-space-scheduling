<?php
if (!isset($user, $isAdmin, $view, $isPost) || !function_exists('borrow_create_reservation')) {
    http_response_code(403);
    exit;
}

$classrooms = borrow_all_classrooms();
$items = borrow_all_items();

if (!$isPost && is_string($_GET['format'] ?? null) && $_GET['format'] === 'json') {
    $payload = borrow_slot_availability_payload(
        $items,
        is_string($_GET['booking_date'] ?? null) ? $_GET['booking_date'] : '',
        is_string($_GET['start_time'] ?? null) ? $_GET['start_time'] : '',
        is_string($_GET['end_time'] ?? null) ? $_GET['end_time'] : ''
    );
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    header('Content-Type: application/json; charset=UTF-8');
    header('Cache-Control: no-store, no-cache, must-revalidate');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE);
    exit;
}

$prefillClassroomId = '';
if (isset($_GET['classroom_id']) && is_string($_GET['classroom_id'])) {
    $parsedGetClassroom = borrow_parse_positive_int($_GET['classroom_id']);
    if ($parsedGetClassroom !== null) {
        $prefillClassroomId = (string) $parsedGetClassroom;
    }
}

$prefillBookingDate = date('Y-m-d');
if (isset($_GET['booking_date']) && is_string($_GET['booking_date'])) {
    $candidateDate = trim($_GET['booking_date']);
    if (borrow_valid_date($candidateDate)) {
        $prefillBookingDate = $candidateDate;
    }
}

$prefillStartTime = '09:00';
if (isset($_GET['start_time']) && is_string($_GET['start_time'])) {
    $candidateStart = borrow_normalize_time_input($_GET['start_time']);
    if (borrow_valid_time($candidateStart)) {
        $prefillStartTime = $candidateStart;
    }
}

$prefillEndTime = '10:00';
if (isset($_GET['end_time']) && is_string($_GET['end_time'])) {
    $candidateEnd = borrow_normalize_time_input($_GET['end_time']);
    if (borrow_valid_time($candidateEnd)) {
        $prefillEndTime = $candidateEnd;
    }
}

$form = [
    'classroom_id' => $prefillClassroomId,
    'booking_date' => $prefillBookingDate,
    'start_time' => $prefillStartTime,
    'end_time' => $prefillEndTime,
];
$selectedItemIds = [];
$submittedQuantities = [];
$error = '';

if ($isPost) {
    $sessionCsrf = $_SESSION['csrf'] ?? null;
    $postedCsrf = $_POST['csrf'] ?? null;
    if (!is_string($sessionCsrf) || $sessionCsrf === '' || !is_string($postedCsrf) || !hash_equals($sessionCsrf, $postedCsrf)) {
        abort_request(403, '表單已失效，請重新整理。');
    }

    $rawClassroomId = $_POST['classroom_id'] ?? null;
    $rawBookingDate = $_POST['booking_date'] ?? null;
    $rawStartTime = $_POST['start_time'] ?? null;
    $rawEndTime = $_POST['end_time'] ?? null;
    $rawItemIds = $_POST['item_ids'] ?? [];
    $rawQuantities = $_POST['quantities'] ?? [];

    $classroomIdInput = is_string($rawClassroomId) ? trim($rawClassroomId) : '';
    $bookingDate = is_string($rawBookingDate) ? trim($rawBookingDate) : '';
    $startTime = borrow_normalize_time_input($rawStartTime);
    $endTime = borrow_normalize_time_input($rawEndTime);

    $form = [
        'classroom_id' => $classroomIdInput,
        'booking_date' => $bookingDate,
        'start_time' => $startTime,
        'end_time' => $endTime,
    ];

    if (is_array($rawQuantities)) {
        foreach ($rawQuantities as $key => $qty) {
            if (is_scalar($key) && is_scalar($qty)) {
                $submittedQuantities[(string) $key] = trim((string) $qty);
            }
        }
    }

    $classroomId = borrow_parse_positive_int($form['classroom_id']);
    if ($classroomId === null) {
        $error = '請選擇有效的教室。';
    } elseif (!is_array($rawItemIds) || !is_array($rawQuantities)) {
        $error = '物品選擇格式無效，請重新確認後送出。';
    } else {
        $requestedItems = [];
        foreach ($rawItemIds as $rawItemId) {
            $itemIdString = is_scalar($rawItemId) ? trim((string) $rawItemId) : '';
            $parsedItemId = borrow_parse_positive_int($itemIdString);
            if ($parsedItemId === null) {
                $error = '無效的物品編號。';
                break;
            }
            $selectedItemIds[$parsedItemId] = true;
            $rawQty = $rawQuantities[$parsedItemId] ?? ($rawQuantities[$itemIdString] ?? null);
            if (is_string($rawQty)) {
                $rawQty = trim($rawQty);
            }
            $requestedItems[] = [
                'item_id' => $parsedItemId,
                'quantity' => $rawQty,
            ];
        }

        if ($error === '') {
            // Always use the authenticated user's ID; never trust user-submitted user IDs or roles.
            $result = borrow_create_reservation(
                (int) $user['id'],
                $classroomId,
                $bookingDate,
                $startTime,
                $endTime,
                $requestedItems
            );

            if ($result['ok']) {
                go(borrow_url('reserve', [
                    'submitted' => '1',
                    'reservation_id' => (int) $result['reservation_id'],
                    'classroom_id' => $classroomId,
                    'booking_date' => $bookingDate,
                    'start_time' => $startTime,
                    'end_time' => $endTime,
                ]));
            }
            $error = $result['error'] ?? '預約送出失敗，請稍後再試。';
        }
    }
}

$submittedReservation = null;
if (!$isPost && is_string($_GET['submitted'] ?? null) && $_GET['submitted'] === '1') {
    $submittedId = borrow_parse_positive_int($_GET['reservation_id'] ?? null);
    if ($submittedId !== null) {
        $candidate = borrow_find_reservation($submittedId);
        if ($candidate !== null && ($isAdmin || (int) $candidate['user_id'] === (int) $user['id'])) {
            $submittedReservation = $candidate;
        }
    }
}

$availabilityPayload = borrow_slot_availability_payload(
    $items,
    $form['booking_date'],
    $form['start_time'],
    $form['end_time']
);
$availableByItemId = [];
if ($availabilityPayload['valid_slot']) {
    foreach ($availabilityPayload['items'] as $idKey => $qty) {
        $availableByItemId[(int) $idKey] = $qty;
    }
}

borrow_render_header($view, $isAdmin);
?>

<section class="panel">
    <h2>申請空間與物品預約</h2>
    <p>請選擇教室、日期與起訖時段，並勾選需要的借用物品與數量。送出後將由管理員進行審核。</p>

    <?php if ($submittedReservation !== null): ?>
        <div class="notice" role="status">
            預約申請已送出（編號 #<?= e($submittedReservation['id']) ?>，日期 <?= e($submittedReservation['booking_date']) ?> <?= e($submittedReservation['start_time']) ?>–<?= e($submittedReservation['end_time']) ?>），目前狀態為「<?= e(borrow_status_label($submittedReservation['status'])) ?>」。
            <div class="actions" style="margin-top:.5rem;">
                <a class="button secondary" href="<?= e(borrow_url('availability', ['classroom_id' => (int) $submittedReservation['classroom_id'], 'week' => $submittedReservation['booking_date']])) ?>">查看該教室本週時段</a>
                <a class="button secondary" href="<?= e(borrow_url('history')) ?>">查看我的預約紀錄</a>
            </div>
        </div>
    <?php endif ?>

    <?php if ($error !== ''): ?>
        <p class="notice error" role="alert"><?= e($error) ?></p>
    <?php endif ?>

    <?php if ($classrooms === []): ?>
        <p class="notice">目前資料庫中尚無可預約的教室資料。</p>
    <?php else: ?>
        <form method="post" action="<?= e(borrow_url('reserve')) ?>" class="fields">
            <?= csrf_field() ?>

            <div class="fields schedule-form">
                <label>預約教室
                    <select name="classroom_id" required>
                        <option value="">請選擇教室</option>
                        <?php foreach ($classrooms as $room): ?>
                            <option value="<?= e($room['id']) ?>" <?= $form['classroom_id'] === (string) $room['id'] ? 'selected' : '' ?>>
                                <?= e($room['code'] . ' — ' . $room['name'] . '（容量 ' . $room['capacity'] . ' 人）') ?>
                            </option>
                        <?php endforeach ?>
                    </select>
                </label>

                <label>預約日期
                    <input type="date" name="booking_date" required value="<?= e($form['booking_date']) ?>">
                </label>

                <label>開始時間
                    <input type="time" name="start_time" required value="<?= e($form['start_time']) ?>">
                </label>

                <label>結束時間
                    <input type="time" name="end_time" required value="<?= e($form['end_time']) ?>">
                </label>
            </div>

            <div class="table-wrap">
                <h3 class="section-title">借用物品（選填）</h3>
                <?php if ($items === []): ?>
                    <p class="notice">目前沒有可借用的物品資料。</p>
                <?php else: ?>
                    <table>
                        <thead>
                            <tr>
                                <th style="width:4.5rem;">選取</th>
                                <th>物品名稱</th>
                                <th style="width:8rem;">可借數量</th>
                                <th style="width:10rem;">借用數量</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($items as $item):
                                $itemId = (int) $item['id'];
                                $availableQty = $availableByItemId[$itemId] ?? null;
                                $isUnavailable = ($availableQty !== null && $availableQty <= 0);
                                $isChecked = isset($selectedItemIds[$itemId]) && !$isUnavailable;
                                $qtyValue = $submittedQuantities[(string) $itemId] ?? '1';
                            ?>
                                <tr data-item-row="<?= e($itemId) ?>">
                                    <td>
                                        <input type="checkbox"
                                               id="borrow-item-<?= e($itemId) ?>"
                                               name="item_ids[]"
                                               value="<?= e($itemId) ?>"
                                               <?= $isChecked ? 'checked' : '' ?>
                                               <?= $isUnavailable ? 'disabled' : '' ?>>
                                    </td>
                                    <td>
                                        <label for="borrow-item-<?= e($itemId) ?>" style="display:inline;cursor:pointer;">
                                            <?= e($item['name']) ?>
                                        </label>
                                    </td>
                                    <td data-available-for="<?= e($itemId) ?>" data-available="<?= e($availableQty !== null ? $availableQty : '') ?>">
                                        <?= e($availableQty !== null ? $availableQty : '—') ?>
                                    </td>
                                    <td>
                                        <input type="number"
                                               name="quantities[<?= e($itemId) ?>]"
                                               aria-label="<?= e($item['name']) ?> 借用數量"
                                               min="1"
                                               <?= $availableQty !== null ? 'max="' . e(max(1, $availableQty)) . '"' : '' ?>
                                               step="1"
                                               value="<?= e($qtyValue) ?>"
                                               <?= $isUnavailable ? 'disabled' : '' ?>>
                                    </td>
                                </tr>
                            <?php endforeach ?>
                        </tbody>
                    </table>
                <?php endif ?>
            </div>

            <div class="actions">
                <button type="submit">送出預約申請</button>
                <a class="button secondary" href="<?= e(borrow_url('availability', $form['classroom_id'] !== '' ? ['classroom_id' => $form['classroom_id']] : [])) ?>">返回每週查詢</a>
            </div>
        </form>
        <?php if ($items !== []): ?>
            <script>
            (function () {
                const dateInput = document.querySelector('input[name="booking_date"]');
                const startInput = document.querySelector('input[name="start_time"]');
                const endInput = document.querySelector('input[name="end_time"]');
                if (!dateInput || !startInput || !endInput) {
                    return;
                }

                let requestSeq = 0;

                function normalizeTime(value) {
                    const trimmed = String(value || '').trim();
                    return /^\d{2}:\d{2}:\d{2}$/.test(trimmed) ? trimmed.slice(0, 5) : trimmed;
                }

                function applySlotInvalid() {
                    document.querySelectorAll('[data-available-for]').forEach(function (cell) {
                        cell.textContent = '—';
                        cell.dataset.available = '';
                    });
                }

                function applyAvailabilityItems(itemsMap) {
                    document.querySelectorAll('[data-available-for]').forEach(function (localCell) {
                        const itemId = localCell.getAttribute('data-available-for');
                        const row = document.querySelector('[data-item-row="' + itemId + '"]');
                        if (!row || !Object.prototype.hasOwnProperty.call(itemsMap, itemId)) {
                            return;
                        }
                        const avail = Math.max(0, parseInt(itemsMap[itemId], 10) || 0);
                        localCell.textContent = String(avail);
                        localCell.dataset.available = String(avail);

                        const checkbox = row.querySelector('input[type="checkbox"]');
                        const qtyInput = row.querySelector('input[type="number"]');
                        const unavailable = avail <= 0;
                        if (checkbox) {
                            checkbox.disabled = unavailable;
                            if (unavailable) {
                                checkbox.checked = false;
                            }
                        }
                        if (qtyInput) {
                            qtyInput.disabled = unavailable;
                            qtyInput.max = String(Math.max(1, avail));
                            const currentVal = parseInt(qtyInput.value, 10);
                            if (!unavailable && (!Number.isFinite(currentVal) || currentVal > avail)) {
                                qtyInput.value = String(avail);
                            }
                        }
                    });
                }

                async function refreshAvailability() {
                    const bookingDate = dateInput.value.trim();
                    const startTime = normalizeTime(startInput.value);
                    const endTime = normalizeTime(endInput.value);
                    if (!bookingDate || !startTime || !endTime || endTime <= startTime) {
                        applySlotInvalid();
                        return;
                    }

                    const currentSeq = ++requestSeq;
                    const params = new URLSearchParams({
                        page: 'borrow',
                        view: 'reserve',
                        format: 'json',
                        booking_date: bookingDate,
                        start_time: startTime,
                        end_time: endTime,
                    });

                    try {
                        const response = await fetch('/?' + params.toString(), {
                            method: 'GET',
                            cache: 'no-store',
                            credentials: 'same-origin',
                            headers: {
                                'Accept': 'application/json',
                                'X-Requested-With': 'fetch',
                            },
                        });
                        if (!response.ok || currentSeq !== requestSeq) {
                            return;
                        }
                        const contentType = response.headers.get('content-type') || '';
                        if (!contentType.includes('application/json')) {
                            return;
                        }
                        const data = await response.json();
                        if (currentSeq !== requestSeq || !data || data.ok !== true) {
                            return;
                        }
                        if (!data.valid_slot || !data.items) {
                            applySlotInvalid();
                            return;
                        }
                        applyAvailabilityItems(data.items);
                    } catch (e) {
                        // Fall back cleanly to server-side validation on submit.
                    }
                }

                dateInput.addEventListener('change', refreshAvailability);
                dateInput.addEventListener('input', refreshAvailability);
                startInput.addEventListener('change', refreshAvailability);
                startInput.addEventListener('input', refreshAvailability);
                endInput.addEventListener('change', refreshAvailability);
                endInput.addEventListener('input', refreshAvailability);
                window.addEventListener('pageshow', refreshAvailability);
                document.addEventListener('visibilitychange', function () {
                    if (document.visibilityState === 'visible') {
                        refreshAvailability();
                    }
                });
            })();
            </script>
        <?php endif ?>
    <?php endif ?>
</section>
