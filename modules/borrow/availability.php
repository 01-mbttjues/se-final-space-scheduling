<?php
if (!isset($user, $isAdmin, $view, $isPost) || !function_exists('borrow_all_classrooms')) {
    http_response_code(403);
    exit;
}

if ($isPost) {
    abort_request(405, '此頁面僅供查詢，不接受表單送出。');
}

$classrooms = borrow_all_classrooms();
$classroomsById = [];
foreach ($classrooms as $room) {
    $classroomsById[(int) $room['id']] = $room;
}

$error = '';
$selectedClassroom = null;
$rawClassroomId = $_GET['classroom_id'] ?? null;

if ($rawClassroomId !== null && $rawClassroomId !== '') {
    $parsedId = borrow_parse_positive_int($rawClassroomId);
    if ($parsedId !== null && isset($classroomsById[$parsedId])) {
        $selectedClassroom = $classroomsById[$parsedId];
    } else {
        $error = '找不到指定的教室，請重新選擇。';
    }
} elseif ($classrooms !== []) {
    $selectedClassroom = $classrooms[0];
}

$requestedWeek = is_string($_GET['week'] ?? null) ? $_GET['week'] : null;
$weekStart = borrow_week_start($requestedWeek);
$weekEnd = $weekStart->modify('+6 days');
$weekStartStr = $weekStart->format('Y-m-d');
$weekEndStr = $weekEnd->format('Y-m-d');
$todayStr = date('Y-m-d');
$weekdays = ['一', '二', '三', '四', '五', '六', '日'];

$reservations = [];
$reservationsByDate = [];
$courses = [];
$coursesByDate = [];
if ($selectedClassroom !== null) {
    $selectedClassroomId = (int) $selectedClassroom['id'];

    // Only select non-private reservation fields; never expose other users' identities or notes.
    $reservations = query(
        'SELECT id, booking_date, start_time, end_time, status
         FROM reservations
         WHERE classroom_id = ?
           AND booking_date >= ?
           AND booking_date <= ?
         ORDER BY booking_date ASC, start_time ASC, end_time ASC, id ASC',
        [$selectedClassroomId, $weekStartStr, $weekEndStr]
    )->fetchAll();

    foreach ($reservations as $reservation) {
        $resDate = is_string($reservation['booking_date'] ?? null) ? trim($reservation['booking_date']) : '';
        if ($resDate !== '' && borrow_valid_date($resDate)) {
            $reservationsByDate[$resDate][] = $reservation;
        }
    }

    // Query Module 3 scheduled courses for the selected classroom and week without exposing user identities.
    $courses = query(
        'SELECT id, title, booking_date, start_time, end_time
         FROM courses
         WHERE classroom_id = ?
           AND booking_date >= ?
           AND booking_date <= ?
         ORDER BY booking_date ASC, start_time ASC, end_time ASC, id ASC',
        [$selectedClassroomId, $weekStartStr, $weekEndStr]
    )->fetchAll();

    foreach ($courses as $course) {
        $courseDate = is_string($course['booking_date'] ?? null) ? trim($course['booking_date']) : '';
        if ($courseDate !== '' && borrow_valid_date($courseDate)) {
            $coursesByDate[$courseDate][] = $course;
        }
    }
}

$courseStatusLabel = '已排課（不開放預約）';
$courseBadgeStyle = 'display:inline-block;padding:.15rem .5rem;border-radius:999px;font-size:.85rem;font-weight:700;background:#e6f1fd;color:#0a406f;border:1px solid #9abadd;';

$statusMeta = [
    'Approved' => [
        'note' => '已占用',
        'style' => 'display:inline-block;padding:.15rem .5rem;border-radius:999px;font-size:.85rem;font-weight:700;background:#e6f4ea;color:#1e6b3a;border:1px solid #a8dab5;',
    ],
    'Pending' => [
        'note' => '審核中保留',
        'style' => 'display:inline-block;padding:.15rem .5rem;border-radius:999px;font-size:.85rem;font-weight:700;background:#fff8e1;color:#8a5a00;border:1px solid #f0d080;',
    ],
    'Rejected' => [
        'note' => '不占用',
        'style' => 'display:inline-block;padding:.15rem .5rem;border-radius:999px;font-size:.85rem;font-weight:700;background:#fff0e9;color:#8b300d;border:1px solid #e7b7a5;',
    ],
];

$weekQueryBase = $selectedClassroom !== null ? ['classroom_id' => (int) $selectedClassroom['id']] : [];

borrow_render_header($view, $isAdmin);
?>

<section class="panel">
    <h2>每週教室預約狀況查詢</h2>
    <p>選擇教室以查看本週（星期一至星期日）的排定課程、預約時段與審核狀態。已排課時段不開放預約；為保護個人隱私，此處不顯示申請人或教師個人資訊。</p>

    <?php if ($error !== ''): ?>
        <p class="notice error" role="alert"><?= e($error) ?></p>
    <?php endif ?>

    <?php if ($classrooms === []): ?>
        <p class="notice">目前資料庫中尚無教室資料。</p>
    <?php else: ?>
        <form method="get" action="/" id="availability-filter-form" class="fields schedule-form">
            <input type="hidden" name="page" value="borrow">
            <input type="hidden" name="view" value="availability">
            <input type="hidden" name="week" value="<?= e($weekStartStr) ?>">
            <label for="availability-classroom-select">選擇教室
                <select id="availability-classroom-select" name="classroom_id" required>
                    <?php if ($selectedClassroom === null): ?>
                        <option value="" selected disabled>請選擇教室</option>
                    <?php endif ?>
                    <?php foreach ($classrooms as $room): ?>
                        <option value="<?= e($room['id']) ?>" <?= ($selectedClassroom !== null && (int) $selectedClassroom['id'] === (int) $room['id']) ? 'selected' : '' ?>>
                            <?= e($room['code'] . ' ' . $room['name'] . '（容量 ' . $room['capacity'] . ' 人）') ?>
                        </option>
                    <?php endforeach ?>
                </select>
            </label>
            <div class="actions">
                <noscript><button type="submit">查詢教室</button></noscript>
                <?php if ($selectedClassroom !== null): ?>
                    <a class="button secondary" href="<?= e(borrow_url('reserve', ['classroom_id' => (int) $selectedClassroom['id']])) ?>">預約此教室</a>
                <?php endif ?>
            </div>
        </form>
        <script>
        (function () {
            const form = document.getElementById('availability-filter-form');
            const select = document.getElementById('availability-classroom-select');
            if (!form || !select) {
                return;
            }
            select.addEventListener('change', function () {
                if (!select.value) {
                    return;
                }
                if (typeof form.requestSubmit === 'function') {
                    form.requestSubmit();
                } else {
                    form.submit();
                }
            });
        })();
        </script>

        <p class="actions" style="margin-top:1rem;">
            <a href="<?= e(borrow_url('availability', $weekQueryBase + ['week' => $weekStart->modify('-7 days')->format('Y-m-d')])) ?>">← 上週</a>
            <strong><?= e($weekStart->format('Y/m/d')) ?>（一）– <?= e($weekEnd->format('m/d')) ?>（日）</strong>
            <a href="<?= e(borrow_url('availability', $weekQueryBase + ['week' => $weekStart->modify('+7 days')->format('Y-m-d')])) ?>">下週 →</a>
            <a href="<?= e(borrow_url('availability', $weekQueryBase)) ?>">本週</a>
        </p>
    <?php endif ?>
</section>

<?php if ($selectedClassroom !== null): ?>
    <section class="panel table-wrap">
        <h2><?= e($selectedClassroom['code'] . ' ' . $selectedClassroom['name']) ?>（容量 <?= e($selectedClassroom['capacity']) ?> 人）</h2>
        <p class="actions" aria-label="狀態圖例">
            <span>狀態說明：</span>
            <span style="<?= e($courseBadgeStyle) ?>"><?= e($courseStatusLabel) ?></span>
            <span style="<?= e($statusMeta['Approved']['style']) ?>"><?= e(borrow_status_label('Approved') . '（' . $statusMeta['Approved']['note'] . '）') ?></span>
            <span style="<?= e($statusMeta['Pending']['style']) ?>"><?= e(borrow_status_label('Pending') . '（' . $statusMeta['Pending']['note'] . '）') ?></span>
            <span style="<?= e($statusMeta['Rejected']['style']) ?>"><?= e(borrow_status_label('Rejected') . '（' . $statusMeta['Rejected']['note'] . '）') ?></span>
        </p>

        <table>
            <thead>
                <tr>
                    <th style="width:12rem;">星期與日期</th>
                    <th>排課與預約時段</th>
                </tr>
            </thead>
            <tbody>
                <?php for ($offset = 0; $offset < 7; $offset++):
                    $day = $weekStart->modify("+$offset days");
                    $dayStr = $day->format('Y-m-d');
                    $dayLabel = $dayStr . '（' . $weekdays[$offset] . '）';
                    $daySlots = [];

                    foreach ($coursesByDate[$dayStr] ?? [] as $courseRow) {
                        $courseStart = is_string($courseRow['start_time'] ?? null) ? trim($courseRow['start_time']) : '';
                        $courseEnd = is_string($courseRow['end_time'] ?? null) ? trim($courseRow['end_time']) : '';
                        $courseTitle = is_string($courseRow['title'] ?? null) ? trim($courseRow['title']) : '';
                        $daySlots[] = [
                            'kind' => 'course',
                            'start_time' => $courseStart,
                            'end_time' => $courseEnd,
                            'id' => (int) ($courseRow['id'] ?? 0),
                            'style' => $courseBadgeStyle,
                            'text' => $courseStart . '–' . $courseEnd . ' ' . $courseStatusLabel . ($courseTitle !== '' ? ' · ' . $courseTitle : ''),
                        ];
                    }

                    foreach ($reservationsByDate[$dayStr] ?? [] as $resRow) {
                        $resStatus = is_string($resRow['status'] ?? null) ? trim($resRow['status']) : '';
                        $meta = $statusMeta[$resStatus] ?? ['note' => '', 'style' => ''];
                        $label = $resStatus !== '' ? borrow_status_label($resStatus) : '未知狀態';
                        $badgeText = $meta['note'] !== '' ? ($label . ' · ' . $meta['note']) : $label;
                        $resStart = is_string($resRow['start_time'] ?? null) ? trim($resRow['start_time']) : '';
                        $resEnd = is_string($resRow['end_time'] ?? null) ? trim($resRow['end_time']) : '';
                        $daySlots[] = [
                            'kind' => 'reservation',
                            'start_time' => $resStart,
                            'end_time' => $resEnd,
                            'id' => (int) ($resRow['id'] ?? 0),
                            'style' => $meta['style'],
                            'text' => $resStart . '–' . $resEnd . ' ' . $badgeText,
                        ];
                    }

                    usort($daySlots, static function (array $a, array $b): int {
                        $startCmp = strcmp($a['start_time'], $b['start_time']);
                        if ($startCmp !== 0) {
                            return $startCmp;
                        }
                        $endCmp = strcmp($a['end_time'], $b['end_time']);
                        if ($endCmp !== 0) {
                            return $endCmp;
                        }
                        if ($a['kind'] !== $b['kind']) {
                            return $a['kind'] === 'course' ? -1 : 1;
                        }
                        return $a['id'] <=> $b['id'];
                    });
                ?>
                    <tr>
                        <th scope="row">
                            <?= e($dayLabel) ?>
                            <?php if ($dayStr === $todayStr): ?><strong>（今日）</strong><?php endif ?>
                        </th>
                        <td>
                            <?php if ($daySlots === []): ?>
                                <span>目前無排課或預約</span>
                            <?php else: ?>
                                <div class="actions">
                                    <?php foreach ($daySlots as $slot): ?>
                                        <span style="<?= e($slot['style']) ?>">
                                            <?= e($slot['text']) ?>
                                        </span>
                                    <?php endforeach ?>
                                </div>
                            <?php endif ?>
                        </td>
                    </tr>
                <?php endfor ?>
            </tbody>
        </table>
    </section>

    <section class="panel table-wrap">
        <h2>本週排定課程（<?= e($weekStartStr . ' 至 ' . $weekEndStr) ?>）</h2>
        <?php if ($courses === []): ?>
            <p class="notice">這間教室本週（<?= e($weekStartStr . ' 至 ' . $weekEndStr) ?>）尚無排定課程。</p>
        <?php else: ?>
            <table>
                <thead>
                    <tr>
                        <th>排課日期</th>
                        <th>開始時間</th>
                        <th>結束時間</th>
                        <th>課程名稱</th>
                        <th>狀態</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($courses as $courseRow):
                        $courseDate = is_string($courseRow['booking_date'] ?? null) ? trim($courseRow['booking_date']) : '';
                        $courseWeekday = '';
                        if ($courseDate !== '' && borrow_valid_date($courseDate)) {
                            $parsedCourseDate = DateTimeImmutable::createFromFormat('!Y-m-d', $courseDate);
                            if ($parsedCourseDate !== false) {
                                $courseDayIndex = (int) $parsedCourseDate->format('N') - 1;
                                $courseWeekday = $weekdays[$courseDayIndex] ?? '';
                            }
                        }
                        $courseTitle = is_string($courseRow['title'] ?? null) ? trim($courseRow['title']) : '';
                        $courseStart = is_string($courseRow['start_time'] ?? null) ? trim($courseRow['start_time']) : '';
                        $courseEnd = is_string($courseRow['end_time'] ?? null) ? trim($courseRow['end_time']) : '';
                    ?>
                        <tr>
                            <td><?= e($courseDate !== '' ? ($courseDate . ($courseWeekday !== '' ? '（' . $courseWeekday . '）' : '')) : '—') ?></td>
                            <td><?= e($courseStart !== '' ? $courseStart : '—') ?></td>
                            <td><?= e($courseEnd !== '' ? $courseEnd : '—') ?></td>
                            <td><?= e($courseTitle !== '' ? $courseTitle : '已排定課程') ?></td>
                            <td>
                                <span style="<?= e($courseBadgeStyle) ?>"><?= e($courseStatusLabel) ?></span>
                            </td>
                        </tr>
                    <?php endforeach ?>
                </tbody>
            </table>
        <?php endif ?>
    </section>

    <section class="panel table-wrap">
        <h2>本週預約明細（<?= e($weekStartStr . ' 至 ' . $weekEndStr) ?>）</h2>
        <?php if ($reservations === []): ?>
            <p class="notice">這間教室本週（<?= e($weekStartStr . ' 至 ' . $weekEndStr) ?>）尚無預約紀錄。</p>
        <?php else: ?>
            <table>
                <thead>
                    <tr>
                        <th>預約日期</th>
                        <th>開始時間</th>
                        <th>結束時間</th>
                        <th>狀態</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($reservations as $row):
                        $resDate = is_string($row['booking_date'] ?? null) ? trim($row['booking_date']) : '';
                        $weekday = '';
                        if ($resDate !== '' && borrow_valid_date($resDate)) {
                            $parsedResDate = DateTimeImmutable::createFromFormat('!Y-m-d', $resDate);
                            if ($parsedResDate !== false) {
                                $dayIndex = (int) $parsedResDate->format('N') - 1;
                                $weekday = $weekdays[$dayIndex] ?? '';
                            }
                        }
                        $resStatus = is_string($row['status'] ?? null) ? trim($row['status']) : '';
                        $meta = $statusMeta[$resStatus] ?? ['note' => '', 'style' => ''];
                        $label = $resStatus !== '' ? borrow_status_label($resStatus) : '未知狀態';
                        $resStart = is_string($row['start_time'] ?? null) ? trim($row['start_time']) : '';
                        $resEnd = is_string($row['end_time'] ?? null) ? trim($row['end_time']) : '';
                    ?>
                        <tr>
                            <td><?= e($resDate !== '' ? ($resDate . ($weekday !== '' ? '（' . $weekday . '）' : '')) : '—') ?></td>
                            <td><?= e($resStart !== '' ? $resStart : '—') ?></td>
                            <td><?= e($resEnd !== '' ? $resEnd : '—') ?></td>
                            <td>
                                <span style="<?= e($meta['style']) ?>">
                                    <?= e($label . ($meta['note'] !== '' ? '（' . $meta['note'] . '）' : '')) ?>
                                </span>
                            </td>
                        </tr>
                    <?php endforeach ?>
                </tbody>
            </table>
        <?php endif ?>
    </section>
<?php endif ?>
