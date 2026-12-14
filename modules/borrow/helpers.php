<?php

const BORROW_ACTIVE_STATUSES = ['Pending', 'Approved'];
const BORROW_ALLOWED_STATUSES = ['Pending', 'Approved', 'Rejected'];

/**
 * Return the registry of supported Module 2 sub-views.
 *
 * @return array<string, array{title: string, file: string, admin: bool}>
 */
function borrow_views(): array
{
    return [
        'availability' => [
            'title' => '每週教室查詢',
            'file' => 'availability.php',
            'admin' => false,
        ],
        'reserve' => [
            'title' => '申請空間與物品',
            'file' => 'create.php',
            'admin' => false,
        ],
        'history' => [
            'title' => '我的預約紀錄',
            'file' => 'history.php',
            'admin' => false,
        ],
        'admin_reservations' => [
            'title' => '預約審核管理',
            'file' => 'admin_reservations.php',
            'admin' => true,
        ],
        'admin_borrowing' => [
            'title' => '物品領還管理',
            'file' => 'admin_borrowing.php',
            'admin' => true,
        ],
        'admin_items' => [
            'title' => '物品庫存管理',
            'file' => 'admin_items.php',
            'admin' => true,
        ],
    ];
}

function borrow_url(string $view = 'availability', array $params = []): string
{
    $query = array_merge(['page' => 'borrow', 'view' => $view], $params);
    return '/?' . http_build_query($query);
}

function borrow_render_header(string $activeView, bool $isAdmin): void
{
    $views = borrow_views();
    ?>
    <h1>預約與借用</h1>
    <nav class="panel actions" aria-label="預約與借用選單">
        <?php foreach ($views as $key => $meta): ?>
            <?php if ($meta['admin'] !== $isAdmin) { continue; } ?>
            <a class="button<?= $key === $activeView ? '' : ' secondary' ?>"
               href="<?= e(borrow_url($key)) ?>"
               <?= $key === $activeView ? 'aria-current="page"' : '' ?>><?= e($meta['title']) ?></a>
        <?php endforeach ?>
    </nav>
    <?php
}

function borrow_now(): string
{
    return date('Y-m-d H:i:s');
}

function borrow_valid_date(string $value): bool
{
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
    return $date !== false && $date->format('Y-m-d') === $value;
}

function borrow_valid_time(string $value): bool
{
    return preg_match('/\A(?:[01][0-9]|2[0-3]):[0-5][0-9]\z/', $value) === 1;
}

function borrow_normalize_time_input(mixed $value): string
{
    if (!is_string($value)) {
        return '';
    }
    $trimmed = trim($value);
    if (preg_match('/\A([01][0-9]|2[0-3]):[0-5][0-9]:[0-5][0-9]\z/', $trimmed) === 1) {
        return substr($trimmed, 0, 5);
    }
    return $trimmed;
}

function borrow_validate_slot(string $bookingDate, string $startTime, string $endTime): ?string
{
    if (!borrow_valid_date($bookingDate)) {
        return '請選擇有效的預約日期（YYYY-MM-DD）。';
    }
    if (!borrow_valid_time($startTime) || !borrow_valid_time($endTime)) {
        return '請輸入有效的開始與結束時間（HH:MM）。';
    }
    if ($endTime <= $startTime) {
        return '結束時間必須晚於開始時間。';
    }
    return null;
}

function borrow_week_start(?string $requestedDate): DateTimeImmutable
{
    $base = ($requestedDate !== null && borrow_valid_date($requestedDate)) ? $requestedDate : 'today';
    return (new DateTimeImmutable($base))->modify('monday this week');
}

/**
 * Strictly parse a non-negative integer, rejecting non-digit strings and integer overflow.
 */
function borrow_parse_non_negative_int(mixed $value): ?int
{
    if (is_int($value)) {
        return $value >= 0 ? $value : null;
    }
    if (!is_string($value) || !ctype_digit($value)) {
        return null;
    }
    $normalized = ltrim($value, '0');
    if ($normalized === '') {
        return 0;
    }
    $maxStr = (string) PHP_INT_MAX;
    if (strlen($normalized) > strlen($maxStr)
        || (strlen($normalized) === strlen($maxStr) && strcmp($normalized, $maxStr) > 0)) {
        return null;
    }
    return (int) $normalized;
}

/**
 * Strictly parse a positive integer (> 0), rejecting non-digit strings and integer overflow.
 */
function borrow_parse_positive_int(mixed $value): ?int
{
    $parsed = borrow_parse_non_negative_int($value);
    return ($parsed !== null && $parsed > 0) ? $parsed : null;
}

function borrow_status_label(string $status): string
{
    return [
        'Pending' => '待審核',
        'Approved' => '已通過',
        'Rejected' => '已退件',
    ][$status] ?? $status;
}

function borrow_item_status(?array $borrowingRecord): string
{
    if (!$borrowingRecord) {
        return 'Not Checked Out';
    }
    if ($borrowingRecord['returned_at'] !== null) {
        return 'Returned';
    }
    if ($borrowingRecord['checked_out_at'] !== null) {
        return 'Borrowed';
    }
    return 'Not Checked Out';
}

function borrow_item_status_label(string $status): string
{
    return [
        'Not Checked Out' => '未領用',
        'Borrowed' => '借用中',
        'Returned' => '已歸還',
    ][$status] ?? $status;
}

function borrow_all_classrooms(): array
{
    return query(
        'SELECT id, code, name, capacity FROM classrooms
         WHERE booking_enabled = 1 AND capacity > 0 ORDER BY code'
    )->fetchAll();
}

function borrow_find_classroom(int $classroomId): ?array
{
    if ($classroomId <= 0) {
        return null;
    }
    $row = query(
        'SELECT id, code, name, capacity FROM classrooms
         WHERE id = ? AND booking_enabled = 1 AND capacity > 0',
        [$classroomId]
    )->fetch();
    return $row ?: null;
}

function borrow_all_items(): array
{
    return query('SELECT id, name, total_quantity FROM items ORDER BY id')->fetchAll();
}

function borrow_find_item(int $itemId): ?array
{
    if ($itemId <= 0) {
        return null;
    }
    $row = query('SELECT id, name, total_quantity FROM items WHERE id = ?', [$itemId])->fetch();
    return $row ?: null;
}

/**
 * Fetch all configured classroom-specific item borrowing limits.
 *
 * @return array<int, array<int, int>> Map of classroom_id => (item_id => max_borrow_quantity)
 */
function borrow_all_classroom_item_limits(): array
{
    $rows = query(
        'SELECT classroom_id, item_id, max_borrow_quantity
         FROM classroom_item_limits
         ORDER BY classroom_id ASC, item_id ASC'
    )->fetchAll();

    $limits = [];
    foreach ($rows as $row) {
        $classroomId = (int) ($row['classroom_id'] ?? 0);
        $itemId = (int) ($row['item_id'] ?? 0);
        if ($classroomId > 0 && $itemId > 0) {
            $limits[$classroomId][$itemId] = max(0, (int) ($row['max_borrow_quantity'] ?? 0));
        }
    }

    return $limits;
}

/**
 * Fetch configured item borrowing limits for a single classroom.
 *
 * @return array<int, int> Map of item_id => max_borrow_quantity
 */
function borrow_classroom_item_limits(int $classroomId): array
{
    if ($classroomId <= 0) {
        return [];
    }

    $rows = query(
        'SELECT item_id, max_borrow_quantity
         FROM classroom_item_limits
         WHERE classroom_id = ?
         ORDER BY item_id ASC',
        [$classroomId]
    )->fetchAll();

    $limits = [];
    foreach ($rows as $row) {
        $itemId = (int) ($row['item_id'] ?? 0);
        if ($itemId > 0) {
            $limits[$itemId] = max(0, (int) ($row['max_borrow_quantity'] ?? 0));
        }
    }

    return $limits;
}

/**
 * Return the effective borrowing limit for a specific classroom and item.
 * An explicit configured limit of 0 remains 0; a missing mapping falls back
 * to the item's global total_quantity.
 */
function borrow_effective_classroom_item_limit(
    int $classroomId,
    int $itemId,
    ?int $fallbackTotalQuantity = null
): int {
    if ($classroomId <= 0 || $itemId <= 0) {
        return 0;
    }

    $row = query(
        'SELECT max_borrow_quantity
         FROM classroom_item_limits
         WHERE classroom_id = ? AND item_id = ?',
        [$classroomId, $itemId]
    )->fetch();

    if ($row !== false && $row !== null && array_key_exists('max_borrow_quantity', $row)) {
        return max(0, (int) $row['max_borrow_quantity']);
    }

    if ($fallbackTotalQuantity !== null) {
        return max(0, $fallbackTotalQuantity);
    }

    $item = borrow_find_item($itemId);
    return $item ? max(0, (int) ($item['total_quantity'] ?? 0)) : 0;
}

/**
 * Compute effective borrowing limits for all given items in a specific classroom.
 * Missing mappings fall back to each item's global total_quantity; explicit 0 remains 0.
 *
 * @param array<int, array<string, mixed>> $items
 * @return array<int, int> Map of item_id => effective_limit
 */
function borrow_effective_limits_for_classroom(int $classroomId, array $items): array
{
    if ($classroomId <= 0 || !borrow_find_classroom($classroomId)) {
        return [];
    }

    $configured = borrow_classroom_item_limits($classroomId);
    $effective = [];

    foreach ($items as $item) {
        $itemId = (int) ($item['id'] ?? 0);
        if ($itemId <= 0) {
            continue;
        }
        if (array_key_exists($itemId, $configured)) {
            $effective[$itemId] = $configured[$itemId];
        } else {
            $effective[$itemId] = max(0, (int) ($item['total_quantity'] ?? 0));
        }
    }

    return $effective;
}

function borrow_find_reservation(int $reservationId): ?array
{
    if ($reservationId <= 0) {
        return null;
    }
    $row = query('SELECT * FROM reservations WHERE id = ?', [$reservationId])->fetch();
    return $row ?: null;
}

/**
 * Enforce ownership on a reservation record using the authenticated user array.
 */
function borrow_require_owner_or_admin(array $reservation, array $user): void
{
    if (($user['role'] ?? null) !== 'admin' && (int) $reservation['user_id'] !== (int) $user['id']) {
        abort_request(403, '你無權存取這筆預約資料。');
    }
}

function borrow_require_reservation_owner(int $reservationId, array $user): array
{
    $reservation = borrow_find_reservation($reservationId);
    if (!$reservation) {
        abort_request(404, '找不到這筆預約資料。');
    }
    borrow_require_owner_or_admin($reservation, $user);
    return $reservation;
}

/**
 * Check whether the classroom already has an overlapping Pending/Approved reservation.
 * Uses half-open intervals [start_time, end_time).
 */
function borrow_has_classroom_conflict(
    int $classroomId,
    string $bookingDate,
    string $startTime,
    string $endTime,
    ?int $excludeReservationId = null
): bool {
    $sql = "SELECT 1 FROM reservations
        WHERE classroom_id = ?
          AND booking_date = ?
          AND status IN ('Pending', 'Approved')
          AND start_time < ?
          AND end_time > ?";
    $params = [$classroomId, $bookingDate, $endTime, $startTime];

    if ($excludeReservationId !== null) {
        $sql .= ' AND id <> ?';
        $params[] = $excludeReservationId;
    }

    $sql .= ' LIMIT 1';
    return query($sql, $params)->fetch() !== false;
}

/**
 * Check whether the classroom has an overlapping scheduled course in the shared courses table.
 */
function borrow_has_course_conflict(
    int $classroomId,
    string $bookingDate,
    string $startTime,
    string $endTime
): bool {
    $row = query(
        'SELECT 1 FROM courses
         WHERE classroom_id = ?
           AND booking_date = ?
           AND start_time < ?
           AND end_time > ?
         LIMIT 1',
        [$classroomId, $bookingDate, $endTime, $startTime]
    )->fetch();

    return $row !== false;
}

/**
 * Total quantity of an item unavailable for a specific date/time slot:
 * counts unreturned reservation items that either overlap [start_time, end_time)
 * on booking_date (Pending or Approved) or are currently checked out and not yet returned.
 * Each reservation item row is counted at most once (no double-counting).
 */
function borrow_reserved_item_quantity(
    int $itemId,
    string $bookingDate,
    string $startTime,
    string $endTime,
    ?int $excludeReservationId = null
): int {
    if ($itemId <= 0) {
        return 0;
    }

    $sql = "SELECT COALESCE(SUM(ri.quantity), 0)
        FROM reservation_items ri
        JOIN reservations r ON r.id = ri.reservation_id
        LEFT JOIN borrowing_records br ON br.reservation_item_id = ri.id
        WHERE ri.item_id = ?
          AND (br.returned_at IS NULL OR TRIM(br.returned_at) = '')
          AND (
              (
                  r.status IN ('Pending', 'Approved')
                  AND r.booking_date = ?
                  AND r.start_time < ?
                  AND r.end_time > ?
              )
              OR (
                  r.status = 'Approved'
                  AND br.checked_out_at IS NOT NULL
                  AND TRIM(br.checked_out_at) <> ''
              )
          )";
    $params = [$itemId, $bookingDate, $endTime, $startTime];

    if ($excludeReservationId !== null) {
        $sql .= ' AND r.id <> ?';
        $params[] = $excludeReservationId;
    }

    return (int) query($sql, $params)->fetchColumn();
}

function borrow_available_item_quantity(
    int $itemId,
    string $bookingDate,
    string $startTime,
    string $endTime,
    ?int $excludeReservationId = null
): int {
    $item = borrow_find_item($itemId);
    if (!$item) {
        return 0;
    }
    $reserved = borrow_reserved_item_quantity($itemId, $bookingDate, $startTime, $endTime, $excludeReservationId);
    return max(0, (int) $item['total_quantity'] - $reserved);
}

/**
 * Compute per-item available quantities for a reservation slot using the shared availability logic.
 *
 * @param array<int, array<string, mixed>> $items
 * @return array{ok: bool, valid_slot: bool, booking_date: string, start_time: string, end_time: string, items: array<string, int>}
 */
function borrow_slot_availability_payload(
    array $items,
    string $bookingDate,
    string $startTime,
    string $endTime
): array {
    $date = trim($bookingDate);
    $start = borrow_normalize_time_input($startTime);
    $end = borrow_normalize_time_input($endTime);
    $validSlot = borrow_validate_slot($date, $start, $end) === null;

    $availability = [];
    if ($validSlot) {
        foreach ($items as $item) {
            $itemId = (int) ($item['id'] ?? 0);
            if ($itemId > 0) {
                $availability[(string) $itemId] = borrow_available_item_quantity($itemId, $date, $start, $end);
            }
        }
    }

    return [
        'ok' => true,
        'valid_slot' => $validSlot,
        'booking_date' => $date,
        'start_time' => $start,
        'end_time' => $end,
        'items' => $availability,
    ];
}

/**
 * Validate requested equipment selections and quantities for a specific date/time slot.
 *
 * @param array<int, array{item_id: mixed, quantity: mixed}> $requestedItems
 * @return array{ok: bool, error: ?string, items: array<int, array{item: array, quantity: int}>}
 */
function borrow_validate_selected_items(
    array $requestedItems,
    string $bookingDate,
    string $startTime,
    string $endTime,
    ?int $excludeReservationId = null,
    ?int $classroomId = null
): array {
    $classroom = null;
    if ($classroomId !== null) {
        $classroom = borrow_find_classroom($classroomId);
        if (!$classroom) {
            return ['ok' => false, 'error' => '找不到選擇的教室。', 'items' => []];
        }
    }

    $seenIds = [];
    $validated = [];

    foreach ($requestedItems as $entry) {
        $rawItemId = $entry['item_id'] ?? null;
        $rawQty = $entry['quantity'] ?? null;

        $itemId = borrow_parse_positive_int($rawItemId);
        if ($itemId === null) {
            return ['ok' => false, 'error' => '無效的物品編號。', 'items' => []];
        }
        if (isset($seenIds[$itemId])) {
            return ['ok' => false, 'error' => '不可重複選擇相同物品。', 'items' => []];
        }
        $seenIds[$itemId] = true;

        $item = borrow_find_item($itemId);
        if (!$item) {
            return ['ok' => false, 'error' => '選擇的物品不存在。', 'items' => []];
        }

        $quantity = borrow_parse_positive_int($rawQty);
        if ($quantity === null) {
            return ['ok' => false, 'error' => $item['name'] . ' 的借用數量必須為有效的正整數。', 'items' => []];
        }

        if ($classroom !== null) {
            $limit = borrow_effective_classroom_item_limit(
                (int) $classroom['id'],
                $itemId,
                (int) $item['total_quantity']
            );
            if ($limit === 0) {
                return [
                    'ok' => false,
                    'error' => '「' . $classroom['code'] . '」目前不開放借用「' . $item['name'] . '」（借用上限為 0）。',
                    'items' => [],
                ];
            }
            if ($quantity > $limit) {
                return [
                    'ok' => false,
                    'error' => '「' . $classroom['code'] . '」借用「' . $item['name'] . '」的數量不可超過上限 ' . $limit . '（您申請了 ' . $quantity . '）。',
                    'items' => [],
                ];
            }
        }

        $reserved = borrow_reserved_item_quantity($itemId, $bookingDate, $startTime, $endTime, $excludeReservationId);
        $available = max(0, (int) $item['total_quantity'] - $reserved);
        if ($quantity > $available) {
            return [
                'ok' => false,
                'error' => $item['name'] . ' 庫存不足（該時段剩餘可用數量：' . $available . '）。',
                'items' => [],
            ];
        }

        $validated[] = ['item' => $item, 'quantity' => $quantity];
    }

    return ['ok' => true, 'error' => null, 'items' => $validated];
}

/**
 * Total quantity of an item currently checked out and not yet returned.
 */
function borrow_borrowed_item_quantity(int $itemId): int
{
    if ($itemId <= 0) {
        return 0;
    }

    return (int) query(
        "SELECT COALESCE(SUM(ri.quantity), 0)
         FROM reservation_items ri
         JOIN reservations r ON r.id = ri.reservation_id
         JOIN borrowing_records br ON br.reservation_item_id = ri.id
         WHERE ri.item_id = ?
           AND r.status = 'Approved'
           AND br.checked_out_at IS NOT NULL
           AND TRIM(br.checked_out_at) <> ''
           AND (br.returned_at IS NULL OR TRIM(br.returned_at) = '')",
        [$itemId]
    )->fetchColumn();
}

/**
 * Total quantity of an item currently held by unreturned Pending or Approved reservations
 * (including items checked out and not yet returned, counted once per reservation item).
 */
function borrow_unreturned_active_item_quantity(int $itemId): int
{
    if ($itemId <= 0) {
        return 0;
    }

    return (int) query(
        "SELECT COALESCE(SUM(ri.quantity), 0)
         FROM reservation_items ri
         JOIN reservations r ON r.id = ri.reservation_id
         LEFT JOIN borrowing_records br ON br.reservation_item_id = ri.id
         WHERE ri.item_id = ?
           AND r.status IN ('Pending', 'Approved')
           AND (br.returned_at IS NULL OR TRIM(br.returned_at) = '')",
        [$itemId]
    )->fetchColumn();
}

/**
 * Minimum total stock required for an item: currently checked-out unreturned quantity
 * plus the peak concurrent demand of active (Pending/Approved) reservations not yet checked out.
 *
 * Uses half-open intervals [start_time, end_time) grouped by booking_date so adjacent
 * slots (e.g. 09:00-10:00 and 10:00-11:00) and separate dates do not overlap.
 */
function borrow_active_item_demand(int $itemId): int
{
    if ($itemId <= 0) {
        return 0;
    }

    $borrowedQuantity = borrow_borrowed_item_quantity($itemId);

    $rows = query(
        "SELECT r.booking_date, r.start_time, r.end_time, ri.quantity
         FROM reservation_items ri
         JOIN reservations r ON r.id = ri.reservation_id
         LEFT JOIN borrowing_records br ON br.reservation_item_id = ri.id
         WHERE ri.item_id = ?
           AND r.status IN ('Pending', 'Approved')
           AND (br.returned_at IS NULL OR TRIM(br.returned_at) = '')
           AND (br.checked_out_at IS NULL OR TRIM(br.checked_out_at) = '')",
        [$itemId]
    )->fetchAll();

    $eventsByDate = [];
    foreach ($rows as $row) {
        $quantity = (int) ($row['quantity'] ?? 0);
        $bookingDate = is_string($row['booking_date'] ?? null) ? trim($row['booking_date']) : '';
        $startTime = is_string($row['start_time'] ?? null) ? trim($row['start_time']) : '';
        $endTime = is_string($row['end_time'] ?? null) ? trim($row['end_time']) : '';
        if ($quantity <= 0 || $bookingDate === '' || $startTime === '' || $endTime === '' || $endTime <= $startTime) {
            continue;
        }
        // End events (-1) sort before start events (+1) at the same time to match [start_time, end_time).
        $eventsByDate[$bookingDate][] = [$startTime, 1, $quantity];
        $eventsByDate[$bookingDate][] = [$endTime, -1, -$quantity];
    }

    $peakConcurrent = 0;
    foreach ($eventsByDate as $events) {
        usort($events, static function (array $a, array $b): int {
            $timeCmp = strcmp($a[0], $b[0]);
            if ($timeCmp !== 0) {
                return $timeCmp;
            }
            return $a[1] <=> $b[1];
        });

        $running = 0;
        foreach ($events as $event) {
            $running += $event[2];
            if ($running > $peakConcurrent) {
                $peakConcurrent = $running;
            }
        }
    }

    return $borrowedQuantity + $peakConcurrent;
}

/**
 * Validate a new total inventory quantity for an item.
 */
function borrow_validate_item_total_quantity(int $itemId, mixed $rawQuantity): array
{
    $item = borrow_find_item($itemId);
    if (!$item) {
        return ['ok' => false, 'error' => '找不到指定的物品。', 'quantity' => null];
    }
    $quantity = borrow_parse_non_negative_int($rawQuantity);
    if ($quantity === null) {
        return ['ok' => false, 'error' => $item['name'] . ' 的數量必須為有效的非負整數。', 'quantity' => null];
    }
    $demand = borrow_active_item_demand($itemId);
    if ($quantity < $demand) {
        return [
            'ok' => false,
            'error' => $item['name'] . ' 不可低於目前進行中預約所需數量（至少需要 ' . $demand . '）。',
            'quantity' => null,
        ];
    }
    return ['ok' => true, 'error' => null, 'quantity' => $quantity];
}

/**
 * Match only the verified SQLite error thrown by ROLLBACK when SQLite already rolled back.
 */
function borrow_is_no_active_transaction_error(Throwable $error): bool
{
    return $error instanceof PDOException
        && ($error->errorInfo[0] ?? null) === 'HY000'
        && (int) ($error->errorInfo[1] ?? 0) === 1
        && ($error->errorInfo[2] ?? null) === 'cannot rollback - no transaction is active';
}

/**
 * Run a multi-step database write inside a SQLite BEGIN IMMEDIATE transaction.
 * Acquires the write lock upfront so concurrent writers serialize cleanly via busy_timeout.
 * Tracks active IMMEDIATE transactions per PDO instance because PHP 8.2 pdo_sqlite
 * does not reflect manual exec('BEGIN IMMEDIATE') in PDO::inTransaction().
 */
function borrow_run_transaction(callable $callback): mixed
{
    static $activeImmediate = null;
    if ($activeImmediate === null) {
        $activeImmediate = new WeakMap();
    }

    $pdo = db();
    $alreadyInTx = isset($activeImmediate[$pdo]) || $pdo->inTransaction();
    $started = false;
    if (!$alreadyInTx) {
        $pdo->exec('BEGIN IMMEDIATE');
        $activeImmediate[$pdo] = true;
        $started = true;
    }

    try {
        $result = $callback();
        if ($started) {
            if (is_array($result) && array_key_exists('ok', $result) && $result['ok'] === false) {
                $pdo->exec('ROLLBACK');
            } else {
                $pdo->exec('COMMIT');
            }
        }
        return $result;
    } catch (Throwable $error) {
        if ($started) {
            try {
                $pdo->exec('ROLLBACK');
            } catch (Throwable $rollbackError) {
                if (!borrow_is_no_active_transaction_error($rollbackError)) {
                    throw new RuntimeException(
                        'Transaction rollback failed: ' . $rollbackError->getMessage(),
                        0,
                        $error
                    );
                }
            }
        }
        throw $error;
    } finally {
        if ($started) {
            unset($activeImmediate[$pdo]);
        }
    }
}

/**
 * Atomically validate and create a reservation along with its requested items.
 * Always uses the authenticated $userId rather than any user-submitted ID.
 *
 * @param array<int, array{item_id: mixed, quantity: mixed}> $requestedItems
 * @return array{ok: bool, error: ?string, reservation_id: ?int}
 */
function borrow_create_reservation(
    int $userId,
    int $classroomId,
    string $bookingDate,
    string $startTime,
    string $endTime,
    array $requestedItems = []
): array {
    $slotError = borrow_validate_slot($bookingDate, $startTime, $endTime);
    if ($slotError !== null) {
        return ['ok' => false, 'error' => $slotError, 'reservation_id' => null];
    }

    return borrow_run_transaction(function () use (
        $userId,
        $classroomId,
        $bookingDate,
        $startTime,
        $endTime,
        $requestedItems
    ): array {
        if (!borrow_find_classroom($classroomId)) {
            return ['ok' => false, 'error' => '找不到選擇的教室。', 'reservation_id' => null];
        }

        if (borrow_has_classroom_conflict($classroomId, $bookingDate, $startTime, $endTime)) {
            return ['ok' => false, 'error' => '這間教室在該時段已有預約，請選擇其他教室或時段。', 'reservation_id' => null];
        }

        if (borrow_has_course_conflict($classroomId, $bookingDate, $startTime, $endTime)) {
            return ['ok' => false, 'error' => '這間教室在該時段已有排定課程，請選擇其他教室或時段。', 'reservation_id' => null];
        }

        $itemCheck = borrow_validate_selected_items(
            $requestedItems,
            $bookingDate,
            $startTime,
            $endTime,
            null,
            $classroomId
        );
        if (!$itemCheck['ok']) {
            return ['ok' => false, 'error' => $itemCheck['error'], 'reservation_id' => null];
        }

        query(
            "INSERT INTO reservations (user_id, classroom_id, booking_date, start_time, end_time, status, created_at)
             VALUES (?, ?, ?, ?, ?, 'Pending', ?)",
            [$userId, $classroomId, $bookingDate, $startTime, $endTime, borrow_now()]
        );
        $reservationId = (int) db()->lastInsertId();

        foreach ($itemCheck['items'] as $entry) {
            query(
                'INSERT INTO reservation_items (reservation_id, item_id, quantity) VALUES (?, ?, ?)',
                [$reservationId, (int) $entry['item']['id'], $entry['quantity']]
            );
        }

        return ['ok' => true, 'error' => null, 'reservation_id' => $reservationId];
    });
}

/**
 * Atomically approve or reject a pending reservation and optionally store an admin comment.
 *
 * @return array{ok: bool, error: ?string}
 */
function borrow_review_reservation(
    int $reservationId,
    int $adminUserId,
    string $decision,
    string $comment = ''
): array {
    if (!in_array($decision, ['Approved', 'Rejected'], true)) {
        return ['ok' => false, 'error' => '無效的審核動作。'];
    }

    $trimmedComment = trim($comment);

    return borrow_run_transaction(function () use ($reservationId, $adminUserId, $decision, $trimmedComment): array {
        $reservation = borrow_find_reservation($reservationId);
        if (!$reservation) {
            return ['ok' => false, 'error' => '找不到這筆預約。'];
        }
        if ($reservation['status'] !== 'Pending') {
            return ['ok' => false, 'error' => '這筆預約已經完成審核。'];
        }

        if ($decision === 'Approved') {
            $classroomId = (int) ($reservation['classroom_id'] ?? 0);
            $bookingDate = is_string($reservation['booking_date'] ?? null) ? trim($reservation['booking_date']) : '';
            $startTime = is_string($reservation['start_time'] ?? null) ? trim($reservation['start_time']) : '';
            $endTime = is_string($reservation['end_time'] ?? null) ? trim($reservation['end_time']) : '';

            if (borrow_has_course_conflict($classroomId, $bookingDate, $startTime, $endTime)) {
                return [
                    'ok' => false,
                    'error' => '無法通過審核：此教室在該時段已有排定課程，與預約時段衝突。',
                ];
            }

            if (borrow_has_classroom_conflict($classroomId, $bookingDate, $startTime, $endTime, $reservationId)) {
                return [
                    'ok' => false,
                    'error' => '無法通過審核：此教室在該時段已有其他進行中的預約衝突。',
                ];
            }
        }

        $now = borrow_now();
        $updated = query(
            "UPDATE reservations
             SET status = ?, reviewed_by = ?, reviewed_at = ?
             WHERE id = ? AND status = 'Pending'",
            [$decision, $adminUserId, $now, $reservationId]
        );
        if ($updated->rowCount() === 0) {
            return ['ok' => false, 'error' => '預約狀態已變更，請重新整理後再試。'];
        }

        if ($trimmedComment !== '') {
            query(
                'INSERT INTO reservation_comments (reservation_id, admin_id, comment, created_at)
                 VALUES (?, ?, ?, ?)',
                [$reservationId, $adminUserId, $trimmedComment, $now]
            );
        }

        return ['ok' => true, 'error' => null];
    });
}

/**
 * Atomically record equipment checkout for an Approved reservation item.
 *
 * @return array{ok: bool, error: ?string}
 */
function borrow_checkout_item(int $reservationItemId, int $adminUserId): array
{
    if ($reservationItemId <= 0) {
        return ['ok' => false, 'error' => '無效的借用項目。'];
    }

    return borrow_run_transaction(function () use ($reservationItemId, $adminUserId): array {
        $item = query(
            "SELECT ri.id
             FROM reservation_items ri
             JOIN reservations r ON r.id = ri.reservation_id
             WHERE ri.id = ? AND r.status = 'Approved'",
            [$reservationItemId]
        )->fetch();
        if (!$item) {
            return ['ok' => false, 'error' => '找不到已通過審核的借用項目。'];
        }

        $record = query(
            'SELECT id, checked_out_at, returned_at FROM borrowing_records WHERE reservation_item_id = ?',
            [$reservationItemId]
        )->fetch();

        if ($record && $record['returned_at'] !== null) {
            return ['ok' => false, 'error' => '此物品已經歸還。'];
        }
        if ($record && $record['checked_out_at'] !== null) {
            return ['ok' => false, 'error' => '此物品已經領用。'];
        }

        $now = borrow_now();
        if ($record) {
            $saved = query(
                'UPDATE borrowing_records
                 SET checked_out_by = ?, checked_out_at = ?
                 WHERE id = ? AND checked_out_at IS NULL AND returned_at IS NULL',
                [$adminUserId, $now, (int) $record['id']]
            );
        } else {
            $saved = query(
                'INSERT INTO borrowing_records (reservation_item_id, checked_out_by, checked_out_at)
                 VALUES (?, ?, ?)
                 ON CONFLICT(reservation_item_id) DO NOTHING',
                [$reservationItemId, $adminUserId, $now]
            );
        }
        if ($saved->rowCount() !== 1) {
            return ['ok' => false, 'error' => '領用狀態已變更，請重新整理後再試。'];
        }

        return ['ok' => true, 'error' => null];
    });
}

/**
 * Atomically record equipment return for a checked-out reservation item.
 *
 * @return array{ok: bool, error: ?string}
 */
function borrow_return_item(int $reservationItemId, int $adminUserId): array
{
    if ($reservationItemId <= 0) {
        return ['ok' => false, 'error' => '無效的借用項目。'];
    }

    return borrow_run_transaction(function () use ($reservationItemId, $adminUserId): array {
        $record = query(
            'SELECT br.id, br.checked_out_at, br.returned_at, r.status AS reservation_status
             FROM borrowing_records br
             JOIN reservation_items ri ON ri.id = br.reservation_item_id
             JOIN reservations r ON r.id = ri.reservation_id
             WHERE br.reservation_item_id = ?',
            [$reservationItemId]
        )->fetch();

        if (!$record) {
            return ['ok' => false, 'error' => '找不到借用紀錄。'];
        }
        if ($record['reservation_status'] !== 'Approved') {
            return ['ok' => false, 'error' => '此預約非已通過狀態，無法辦理歸還。'];
        }
        if ($record['checked_out_at'] === null) {
            return ['ok' => false, 'error' => '此物品尚未領用。'];
        }
        if ($record['returned_at'] !== null) {
            return ['ok' => false, 'error' => '此物品已經歸還。'];
        }

        $updated = query(
            'UPDATE borrowing_records
             SET returned_by = ?, returned_at = ?
             WHERE id = ? AND checked_out_at IS NOT NULL AND returned_at IS NULL',
            [$adminUserId, borrow_now(), (int) $record['id']]
        );
        if ($updated->rowCount() !== 1) {
            return ['ok' => false, 'error' => '歸還狀態已變更，請重新整理後再試。'];
        }

        return ['ok' => true, 'error' => null];
    });
}

/**
 * Atomically update total_quantity for multiple items after validating every item ID and quantity.
 *
 * @param array<int|string, mixed> $quantitiesByItemId
 * @return array{ok: bool, error: ?string}
 */
function borrow_update_item_quantities(array $quantitiesByItemId): array
{
    if ($quantitiesByItemId === []) {
        return ['ok' => false, 'error' => '沒有可更新的物品資料。'];
    }

    return borrow_run_transaction(function () use ($quantitiesByItemId): array {
        $validated = [];
        foreach ($quantitiesByItemId as $rawItemId => $rawQty) {
            $itemId = borrow_parse_positive_int($rawItemId);
            if ($itemId === null) {
                return ['ok' => false, 'error' => '無效的物品編號。'];
            }
            if (isset($validated[$itemId])) {
                return ['ok' => false, 'error' => '不可重複更新相同物品。'];
            }
            $check = borrow_validate_item_total_quantity($itemId, $rawQty);
            if (!$check['ok']) {
                return ['ok' => false, 'error' => $check['error']];
            }
            $validated[$itemId] = $check['quantity'];
        }

        foreach ($validated as $itemId => $quantity) {
            $updated = query('UPDATE items SET total_quantity = ? WHERE id = ?', [$quantity, $itemId]);
            if ($updated->rowCount() !== 1) {
                return ['ok' => false, 'error' => '物品資料已變更，請重新整理後再試。'];
            }
        }

        return ['ok' => true, 'error' => null];
    });
}

/**
 * Atomically validate and upsert classroom-specific item borrowing limits.
 * Expects a nested map: [classroom_id => [item_id => max_borrow_quantity]].
 * All entries are validated before any write so invalid input causes zero partial updates.
 *
 * @param array<int|string, mixed> $limitsByClassroom
 * @return array{ok: bool, error: ?string}
 */
function borrow_update_classroom_item_limits(array $limitsByClassroom): array
{
    if ($limitsByClassroom === []) {
        return ['ok' => false, 'error' => '沒有可更新的教室借用上限資料。'];
    }

    return borrow_run_transaction(function () use ($limitsByClassroom): array {
        $seenClassrooms = [];
        $validated = [];

        foreach ($limitsByClassroom as $rawClassroomId => $rawItemLimits) {
            $classroomId = borrow_parse_positive_int($rawClassroomId);
            if ($classroomId === null) {
                return ['ok' => false, 'error' => '無效的教室編號。'];
            }
            if (isset($seenClassrooms[$classroomId])) {
                return ['ok' => false, 'error' => '不可重複更新相同教室的借用上限。'];
            }
            $seenClassrooms[$classroomId] = true;

            $classroom = borrow_find_classroom($classroomId);
            if (!$classroom) {
                return ['ok' => false, 'error' => '找不到指定的教室。'];
            }

            if (!is_array($rawItemLimits) || $rawItemLimits === []) {
                return ['ok' => false, 'error' => '教室借用上限資料格式無效。'];
            }

            foreach ($rawItemLimits as $rawItemId => $rawQuantity) {
                $itemId = borrow_parse_positive_int($rawItemId);
                if ($itemId === null) {
                    return ['ok' => false, 'error' => '無效的物品編號。'];
                }
                if (isset($validated[$classroomId][$itemId])) {
                    return ['ok' => false, 'error' => '不可重複更新相同教室與物品的借用上限。'];
                }

                $item = borrow_find_item($itemId);
                if (!$item) {
                    return ['ok' => false, 'error' => '找不到指定的物品。'];
                }

                $normalizedQty = is_string($rawQuantity) ? trim($rawQuantity) : $rawQuantity;
                $quantity = borrow_parse_non_negative_int($normalizedQty);
                if ($quantity === null) {
                    return [
                        'ok' => false,
                        'error' => '「' . $classroom['code'] . '」的「' . $item['name'] . '」借用上限必須為有效的非負整數。',
                    ];
                }

                $validated[$classroomId][$itemId] = $quantity;
            }
        }

        foreach ($validated as $classroomId => $itemLimits) {
            foreach ($itemLimits as $itemId => $maxBorrowQuantity) {
                query(
                    'INSERT INTO classroom_item_limits (classroom_id, item_id, max_borrow_quantity)
                     VALUES (?, ?, ?)
                     ON CONFLICT(classroom_id, item_id)
                     DO UPDATE SET max_borrow_quantity = excluded.max_borrow_quantity',
                    [$classroomId, $itemId, $maxBorrowQuantity]
                );
            }
        }

        return ['ok' => true, 'error' => null];
    });
}

/**
 * Atomically validate and synchronize classroom-specific item borrowing limits from the Admin matrix.
 * Null or trimmed empty strings represent unconfigured cells (deleting any existing mapping and
 * skipping inserts when no mapping exists). Explicit 0 and positive integers are upserted only when
 * newly added or changed. All entries are validated before any DB write.
 *
 * @param array<int|string, mixed> $limitsByClassroom
 * @return array{ok: bool, error: ?string}
 */
function borrow_save_classroom_item_limits(array $limitsByClassroom): array
{
    if ($limitsByClassroom === []) {
        return ['ok' => false, 'error' => '沒有可更新的教室借用上限資料。'];
    }

    return borrow_run_transaction(function () use ($limitsByClassroom): array {
        $seenClassrooms = [];
        $validated = [];

        foreach ($limitsByClassroom as $rawClassroomId => $rawItemLimits) {
            $classroomId = borrow_parse_positive_int($rawClassroomId);
            if ($classroomId === null) {
                return ['ok' => false, 'error' => '無效的教室編號。'];
            }
            if (isset($seenClassrooms[$classroomId])) {
                return ['ok' => false, 'error' => '不可重複更新相同教室的借用上限。'];
            }
            $seenClassrooms[$classroomId] = true;

            $classroom = borrow_find_classroom($classroomId);
            if (!$classroom) {
                return ['ok' => false, 'error' => '找不到指定的教室。'];
            }

            if (!is_array($rawItemLimits) || $rawItemLimits === []) {
                return ['ok' => false, 'error' => '教室借用上限資料格式無效。'];
            }

            $validated[$classroomId] = [];
            foreach ($rawItemLimits as $rawItemId => $rawQuantity) {
                $itemId = borrow_parse_positive_int($rawItemId);
                if ($itemId === null) {
                    return ['ok' => false, 'error' => '無效的物品編號。'];
                }
                if (array_key_exists($itemId, $validated[$classroomId])) {
                    return ['ok' => false, 'error' => '不可重複更新相同教室與物品的借用上限。'];
                }

                $item = borrow_find_item($itemId);
                if (!$item) {
                    return ['ok' => false, 'error' => '找不到指定的物品。'];
                }

                if ($rawQuantity === null || (is_string($rawQuantity) && trim($rawQuantity) === '')) {
                    $validated[$classroomId][$itemId] = null;
                    continue;
                }

                $normalizedQty = is_string($rawQuantity) ? trim($rawQuantity) : $rawQuantity;
                $quantity = borrow_parse_non_negative_int($normalizedQty);
                if ($quantity === null) {
                    return [
                        'ok' => false,
                        'error' => '「' . $classroom['code'] . '」的「' . $item['name'] . '」借用上限必須為有效的非負整數。',
                    ];
                }

                $validated[$classroomId][$itemId] = $quantity;
            }
        }

        $existing = borrow_all_classroom_item_limits();

        foreach ($validated as $classroomId => $itemLimits) {
            foreach ($itemLimits as $itemId => $targetQuantity) {
                $hasExisting = isset($existing[$classroomId])
                    && array_key_exists($itemId, $existing[$classroomId]);

                if ($targetQuantity === null) {
                    if ($hasExisting) {
                        query(
                            'DELETE FROM classroom_item_limits WHERE classroom_id = ? AND item_id = ?',
                            [$classroomId, $itemId]
                        );
                    }
                    continue;
                }

                if ($hasExisting && $existing[$classroomId][$itemId] === $targetQuantity) {
                    continue;
                }

                query(
                    'INSERT INTO classroom_item_limits (classroom_id, item_id, max_borrow_quantity)
                     VALUES (?, ?, ?)
                     ON CONFLICT(classroom_id, item_id)
                     DO UPDATE SET max_borrow_quantity = excluded.max_borrow_quantity',
                    [$classroomId, $itemId, $targetQuantity]
                );
            }
        }

        return ['ok' => true, 'error' => null];
    });
}
