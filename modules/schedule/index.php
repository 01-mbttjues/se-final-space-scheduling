<?php
$user = require_user();
$isAdmin = $user['role'] === 'admin';
$canEdit = $isAdmin || $user['role'] === 'teacher';
$title = '志願排課';
const SCHEDULE_OPENS = '08:00';
const SCHEDULE_CLOSES = '22:00';
const SLOT_OVERLAP = '(classroom_id = ? OR user_id = ?) AND booking_date = ?
    AND start_time < ? AND end_time > ? AND id <> ?';
const SLOT_AVAILABLE = 'NOT EXISTS (SELECT 1 FROM courses WHERE ' . SLOT_OVERLAP . ')';

function slot_conflict_message(array $slot): ?string
{
    $overlaps = query('SELECT classroom_id FROM courses WHERE ' . SLOT_OVERLAP, $slot)->fetchAll();
    foreach ($overlaps as $course) {
        if ((int) $course['classroom_id'] === (int) $slot[0]) {
            return '這間教室在該時段已有課程，請選其他教室或時段。';
        }
    }
    if ($overlaps) {
        return '這位老師在該時段已有課程，請選其他時段。';
    }
    return null;
}
const STALE_COURSE = '課程資料已變更，請重新整理後再試。';
const SCHEDULE_HOURS_ERROR = '課程須安排在 08:00–22:00，且結束時間須晚於開始時間。';

function valid_date(string $value): bool
{
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
    return $date && $date->format('Y-m-d') === $value;
}

function valid_time(string $value): bool
{
    return preg_match('/\A(?:[01][0-9]|2[0-3]):[0-5][0-9]\z/', $value) === 1;
}

function time_minutes(string $time): int
{
    [$hour, $minute] = array_map('intval', explode(':', $time));
    return $hour * 60 + $minute;
}

function create_course_dates(array $form, array $dates): array
{
    $conflicts = [];
    $database = db();
    $database->beginTransaction();
    try {
        foreach ($dates as $date) {
            $form['booking_date'] = $date;
            $slot = [$form['classroom_id'], $form['user_id'], $date, $form['end_time'], $form['start_time'], 0];
            $saved = query('INSERT INTO courses (title, user_id, classroom_id, booking_date, start_time, end_time)
                SELECT ?, ?, ?, ?, ?, ? WHERE ' . SLOT_AVAILABLE, [...array_values($form), ...$slot]);
            if (!$saved->rowCount()) {
                $conflicts[$date] = slot_conflict_message($slot) ?? STALE_COURSE;
            }
        }
        if ($conflicts) {
            $database->rollBack();
        } else {
            $database->commit();
        }
    } catch (Throwable $error) {
        if ($database->inTransaction()) { $database->rollBack(); }
        throw $error;
    }
    return $conflicts;
}

function editable_series(array $course, bool $isAdmin, int $userId): array
{
    if (!$isAdmin && (int) $course['user_id'] !== $userId) { return []; }
    $members = query('SELECT * FROM courses WHERE user_id = ? AND title = ? ORDER BY booking_date, id',
        [$course['user_id'], $course['title']])->fetchAll();
    if (count($members) < 2) { return []; }
    return array_values(array_filter($members, fn($member) => !$member['series_override']));
}

function update_course_series(array $form, array $original, bool $isAdmin, int $userId): array
{
    $database = db();
    $database->beginTransaction();
    try {
        // Acquire the write lock before reading course ownership and series membership.
        $database->exec('UPDATE courses SET series_override = series_override WHERE 0');
        $current = query('SELECT * FROM courses WHERE id = ?', [$original['id']])->fetch();
        $courses = $current && $current['user_id'] === $original['user_id'] && $current['title'] === $original['title']
            ? editable_series($current, $isAdmin, $userId) : [];
        if (!$courses) {
            $database->rollBack();
            return [STALE_COURSE];
        }
        $errors = [];
        foreach ($courses as $course) {
            $date = $course['booking_date'];
            $id = $course['id'];
            $slot = [$form['classroom_id'], $form['user_id'], $date, $form['end_time'], $form['start_time'], $id];
            $saved = query('UPDATE courses SET title = ?, user_id = ?, classroom_id = ?, start_time = ?, end_time = ?
                WHERE id = ? AND ' . SLOT_AVAILABLE, [$form['title'], $form['user_id'], $form['classroom_id'],
                    $form['start_time'], $form['end_time'], $id, ...$slot]);
            if (!$saved->rowCount()) {
                $errors[] = $date . '：' . (slot_conflict_message($slot) ?? STALE_COURSE);
            }
        }
        if ($errors) { $database->rollBack(); } else { $database->commit(); }
        return $errors;
    } catch (Throwable $error) {
        if ($database->inTransaction()) { $database->rollBack(); }
        throw $error;
    }
}

$requestedWeek = (string) ($_GET['week'] ?? '');
$week = new DateTimeImmutable(valid_date($requestedWeek) ? $requestedWeek : 'today');
$week = $week->modify('monday this week');
$monday = $week->format('Y-m-d');
$weekUrl = '/?page=schedule&week=' . $monday;
$edit = null;
$seriesEdit = false;
$seriesCount = 0;
$hasConflict = false;
$repeatWeekly = false;
$repeatUntil = '';
$error = '';
if ($isPost) {
    require_user(['teacher', 'admin']);
    $action = $_POST['action'] ?? '';
    $id = (int) ($_POST['id'] ?? 0);
    $existing = null;
    if (in_array($action, ['move', 'delete', 'update', 'update_series'], true)) {
        $existing = query('SELECT * FROM courses WHERE id = ?', [$id])->fetch();
        if (!$existing) { abort_request(404, '找不到課程。'); }
        if (!$isAdmin && (int) $existing['user_id'] !== (int) $user['id']) {
            abort_request(403, '只能變更自己的課程。');
        }
    }
    if ($action === 'delete') {
        query('DELETE FROM courses WHERE id = ? AND (CAST(? AS INTEGER) = 1 OR user_id = ?)', [$id, (int) $isAdmin, $user['id']]);
        go($weekUrl);
    }
    if (!in_array($action, ['move', 'update', 'update_series', 'create'], true)) {
        abort_request(422, '無效的操作。');
    }

    $seriesEdit = $action === 'update_series';
    if ($seriesEdit) {
        $seriesCount = count(editable_series($existing, $isAdmin, (int) $user['id']));
        if (!$seriesCount) { abort_request(403, '無法整批修改這組課程。'); }
    }
    $date = $seriesEdit ? $existing['booking_date'] : (string) ($_POST['booking_date'] ?? '');
    $start = (string) ($_POST['start_time'] ?? '');
    $end = (string) ($_POST['end_time'] ?? '');
    if ($action === 'move') {
        if (!valid_date($date) || !valid_time($start)) { abort_request(422, '日期或開始時間無效。'); }
        $duration = time_minutes($existing['end_time']) - time_minutes($existing['start_time']);
        $endMinute = time_minutes($start) + $duration;
        if ($start < SCHEDULE_OPENS || $endMinute > time_minutes(SCHEDULE_CLOSES)) {
            abort_request(422, SCHEDULE_HOURS_ERROR);
        }
        $end = sprintf('%02d:%02d', intdiv($endMinute, 60), $endMinute % 60);
        $slot = [$existing['classroom_id'], $existing['user_id'], $date, $end, $start, $id];
        $updated = query('UPDATE courses SET booking_date = ?, start_time = ?, end_time = ?,
            series_override = 1 WHERE id = ? AND classroom_id = ? AND user_id = ? AND booking_date = ?
            AND start_time = ? AND end_time = ?
            AND (CAST(? AS INTEGER) = 1 OR user_id = ?)
            AND ' . SLOT_AVAILABLE, [$date, $start, $end, $id,
                $existing['classroom_id'], $existing['user_id'], $existing['booking_date'], $existing['start_time'], $existing['end_time'], (int) $isAdmin, $user['id'],
                ...$slot]);
        if (!$updated->rowCount()) {
            $conflict = slot_conflict_message($slot);
            abort_request($conflict ? 409 : 412, $conflict ?? STALE_COURSE);
        }
        go($weekUrl . '&saved=1');
    }

    $repeatWeekly = $action === 'create' && ($_POST['repeat_weekly'] ?? '') === '1';
    $repeatUntil = $repeatWeekly ? (string) ($_POST['repeat_until'] ?? '') : '';
    $teacherId = $isAdmin ? (int) ($_POST['user_id'] ?? 0) : $user['id'];
    $roomId = (int) ($_POST['classroom_id'] ?? 0);
    $courseTitle = trim((string) ($_POST['title'] ?? ''));
    $form = ['title' => $courseTitle, 'user_id' => $teacherId, 'classroom_id' => $roomId,
        'booking_date' => $date, 'start_time' => $start, 'end_time' => $end];
    if (!valid_date($date) || !valid_time($start) || !valid_time($end)
        || $courseTitle === '' || mb_strlen($courseTitle) > 100) {
        $error = '請輸入課程名稱、有效日期，以及當天起訖時間。';
    } elseif ($start < SCHEDULE_OPENS || $end > SCHEDULE_CLOSES || $start >= $end) {
        $error = SCHEDULE_HOURS_ERROR;
    } elseif (!query("SELECT id FROM users WHERE id = ? AND role = 'teacher' AND status = 'approved'", [$teacherId])->fetch()
        || !query(
            'SELECT id FROM classrooms WHERE id = ? AND booking_enabled = 1 AND capacity > 0',
            [$roomId]
        )->fetch()) {
        $error = '請選擇已通過審核的老師和現有教室。';
    } elseif ($seriesEdit) {
        $errors = update_course_series($form, $existing, $isAdmin, (int) $user['id']);
        if (!$errors) { go($weekUrl . '&saved=1'); }
        $error = '未儲存整批修改。' . implode(' ', $errors);
    } elseif ($action === 'update') {
        $slot = [$roomId, $teacherId, $date, $end, $start, $id];
        $sameCourse = (int) $existing['user_id'] === (int) $teacherId && $existing['title'] === $courseTitle;
        $adjusted = $existing['series_override'] || $date !== $existing['booking_date'] ||
            $start !== $existing['start_time'] || $end !== $existing['end_time'] ||
            $roomId !== (int) $existing['classroom_id'];
        $saved = query('UPDATE courses SET title = ?, user_id = ?, classroom_id = ?, booking_date = ?,
            start_time = ?, end_time = ?, series_override = ?
            WHERE id = ? AND (CAST(? AS INTEGER) = 1 OR user_id = ?) AND ' . SLOT_AVAILABLE,
            [...array_values($form), (int) ($sameCourse && $adjusted), $id, (int) $isAdmin, $user['id'], ...$slot]);
        if ($saved->rowCount()) { go('/?page=schedule&week=' . $date . '&saved=1'); }
        $conflict = slot_conflict_message($slot);
        $hasConflict = $conflict !== null;
        $error = $conflict ?? STALE_COURSE;
    } else {
        $first = new DateTimeImmutable($date);
        if ($repeatWeekly && (!valid_date($repeatUntil) || $repeatUntil < $first->modify('+1 week')->format('Y-m-d')
            || $repeatUntil > $first->modify('+1 year')->format('Y-m-d'))) {
            $error = '請選擇有效的重複截止日期，至少涵蓋下一週，且距首次上課不超過一年。';
        } else {
            $last = $repeatWeekly ? new DateTimeImmutable($repeatUntil) : $first;
            $dates = [];
            for ($day = $first; $day <= $last; $day = $day->modify('+1 week')) {
                $dates[] = $day->format('Y-m-d');
            }
            $conflicts = create_course_dates($form, $dates);
            if (!$conflicts) {
                $_SESSION['created_course_dates'] = $dates;
                go('/?page=schedule&week=' . $dates[0] . '&saved=created#schedule-calendar');
            }
            if ($repeatWeekly) {
                $messages = [];
                foreach ($conflicts as $conflictDate => $reason) {
                    $messages[] = $conflictDate . '：' . $reason;
                }
                $error = '這批課程未儲存。' . implode(' ', $messages);
            } else {
                $hasConflict = true;
                $error = $conflicts[$date];
            }
        }
    }
    if ($action === 'update' || $seriesEdit) { $edit = ['id' => $id] + $form; }
} elseif ($canEdit && isset($_GET['edit'])) {
    $edit = query('SELECT * FROM courses WHERE id = ? AND (CAST(? AS INTEGER) = 1 OR user_id = ?)',
        [(int) $_GET['edit'], (int) $isAdmin, $user['id']])->fetch();
    if (!$edit) { abort_request(404, '找不到可編輯的課程。'); }
    $seriesEdit = ($_GET['series'] ?? '') === '1';
    if ($seriesEdit) {
        $seriesCourses = editable_series($edit, $isAdmin, (int) $user['id']);
        $seriesCount = count($seriesCourses);
        if (!$seriesCount) { abort_request(403, '無法整批修改這組課程。'); }
        $edit = $seriesCourses[0];
    }
}

$createdDates = [];
if (($_GET['saved'] ?? '') === 'created' && isset($_SESSION['created_course_dates'])) {
    $createdDates = $_SESSION['created_course_dates'];
    unset($_SESSION['created_course_dates']);
}
$form ??= $edit ?: ['title' => '', 'user_id' => '', 'classroom_id' => '', 'booking_date' => date('Y-m-d'),
    'start_time' => '09:00', 'end_time' => '10:00'];
$rooms = $canEdit ? query(
    'SELECT id, code, name, capacity FROM classrooms
     WHERE booking_enabled = 1 AND capacity > 0 ORDER BY code'
)->fetchAll() : [];
$teachers = $isAdmin ? query("SELECT id, name, email FROM users WHERE role = 'teacher' AND status = 'approved' ORDER BY id")->fetchAll() : [];
$courseQuery = 'SELECT c.*, u.name AS teacher, r.code AS room
    FROM courses c JOIN users u ON c.user_id = u.id JOIN classrooms r ON c.classroom_id = r.id';
$order = ' ORDER BY c.booking_date, c.start_time, c.id';
$weekly = query($courseQuery . ' WHERE c.booking_date >= ? AND c.booking_date < ?' . $order,
    [$monday, $week->modify('+7 days')->format('Y-m-d')])->fetchAll();
$byDay = [];
foreach ($weekly as $course) { $byDay[$course['booking_date']][] = $course; }
$ownCourses = $isAdmin ? query($courseQuery . $order)->fetchAll()
    : ($canEdit ? query($courseQuery . ' WHERE c.user_id = ?' . $order, [$user['id']])->fetchAll() : []);
$conflicts = $isAdmin ? query('SELECT a.title AS first_course, b.title AS second_course, a.booking_date,
    MAX(a.start_time, b.start_time) AS overlap_start, MIN(a.end_time, b.end_time) AS overlap_end,
    r.code AS room, u.name AS teacher, a.classroom_id = b.classroom_id AS same_room,
    a.user_id = b.user_id AS same_teacher
    FROM courses a JOIN courses b ON a.id < b.id AND a.booking_date = b.booking_date
      AND a.start_time < b.end_time AND b.start_time < a.end_time
      AND (a.classroom_id = b.classroom_id OR a.user_id = b.user_id)
    JOIN classrooms r ON r.id = a.classroom_id JOIN users u ON u.id = a.user_id
    ORDER BY a.booking_date, overlap_start, a.id, b.id')->fetchAll() : [];
?>
<h1>志願排課</h1>
<?php if (isset($_GET['saved']) && !$createdDates): ?><p class="notice" role="status">課程已儲存。</p><?php endif ?>
<?php if ($canEdit): ?>
    <?php if ($edit): ?>
        <dialog id="edit-course-dialog" aria-labelledby="edit-course-title">
            <div class="dialog-heading">
                <h2 id="edit-course-title"><?= $seriesEdit ? '整批修改每週課程' : '修改課程' ?></h2>
                <button type="button" class="secondary" data-close-edit aria-label="關閉編輯">×</button>
            </div>
            <?php require __DIR__ . '/form.php'; ?>
        </dialog>
    <?php else: ?>
        <section class="panel">
            <h2>登記課程</h2>
            <?php require __DIR__ . '/form.php'; ?>
        </section>
    <?php endif ?>
<?php endif ?>
<section class="panel" id="schedule-calendar">
    <h2>每週排課</h2>
    <?php if ($createdDates): ?>
        <div class="notice">
            <p role="status">已儲存 <?= e(count($createdDates)) ?> 堂課。點日期可切換到該週。</p>
            <div class="actions">
                <?php foreach ($createdDates as $createdDate): ?>
                    <a href="/?page=schedule&amp;week=<?= e($createdDate) ?>#schedule-calendar"><?= e($createdDate) ?></a>
                <?php endforeach ?>
            </div>
        </div>
    <?php endif ?>
    <p class="actions">
        <a href="/?page=schedule&amp;week=<?= e($week->modify('-7 days')->format('Y-m-d')) ?>">← 上週</a>
        <strong><?= e($week->format('Y/m/d')) ?> – <?= e($week->modify('+6 days')->format('m/d')) ?></strong>
        <a href="/?page=schedule&amp;week=<?= e($week->modify('+7 days')->format('Y-m-d')) ?>">下週 →</a>
        <a href="/?page=schedule">本週</a>
    </p>
    <?php if (!$weekly): ?>
        <p class="notice">這一週沒有課程。<?= $canEdit ? '登記一堂課後，課程會出現在對應的日期及時間。' : '可切換其他週查看排課。' ?></p>
    <?php endif ?>
    <?php if (array_filter($weekly, fn($course) => $course['start_time'] < SCHEDULE_OPENS || $course['end_time'] > SCHEDULE_CLOSES)): ?>
        <p class="notice">本週有既有課程超出 08:00–22:00。完整時段可在課程清單查看。</p>
    <?php endif ?>
    <p class="calendar-hint">
        <?php if ($isAdmin): ?>抓住課程卡，直接拖到想安排的日期與開始時間。每 15 分鐘一格，課程長度會保留。排課時段為 08:00–22:00。
        <?php elseif ($canEdit): ?>你可以在週曆拖曳自己的課程，或在下方「我的課程」點選修改。每 15 分鐘一格，排課時段為 08:00–22:00。
        <?php else: ?>目前以借用者身分瀏覽週曆。老師可調整自己的課程，管理員可調整全體課程。<?php endif ?>
    </p>
    <?php if ($canEdit && $weekly): ?>
        <form id="move-course" method="post" action="<?= e($weekUrl) ?>">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="move">
            <input type="hidden" name="id">
            <input type="hidden" name="booking_date">
            <input type="hidden" name="start_time">
        </form>
    <?php endif ?>
    <p id="move-status" class="move-status" role="status"></p>
    <p id="calendar-course-details" class="calendar-course-details" aria-live="polite">點選課程卡可查看完整時間、教室與老師姓名。</p>
    <div class="calendar-scroll" tabindex="0" aria-label="排課週曆" data-opens="<?= e(time_minutes(SCHEDULE_OPENS)) ?>" data-closes="<?= e(time_minutes(SCHEDULE_CLOSES)) ?>">
        <div class="week">
            <div class="week-head">時間</div>
            <?php foreach (['一', '二', '三', '四', '五', '六', '日'] as $offset => $weekday):
                $day = $week->modify("+$offset days")->format('Y-m-d'); ?>
                <div class="week-head<?= $day === date('Y-m-d') ? ' today' : '' ?>">
                    <?= e(substr($day, 5)) ?>（<?= e($weekday) ?>）
                </div>
            <?php endforeach ?>
            <div class="time-axis">
                <span class="closing-time"><?= e(SCHEDULE_CLOSES) ?></span>
                <?php for ($hour = time_minutes(SCHEDULE_OPENS) / 60; $hour < time_minutes(SCHEDULE_CLOSES) / 60; $hour++): ?>
                    <div><?= e(sprintf('%02d:00', $hour)) ?></div>
                <?php endfor ?>
            </div>
            <?php for ($offset = 0; $offset < 7; $offset++):
                $day = $week->modify("+$offset days")->format('Y-m-d');
                $lanes = [];
                $positioned = [];
                $dayCourses = $byDay[$day] ?? [];
                // Keep overlapping cards in a stable left-to-right order when their start times cross.
                usort($dayCourses, fn($first, $second) => $first['id'] <=> $second['id']);
                foreach ($dayCourses as $course) {
                    $start = max(time_minutes(SCHEDULE_OPENS), time_minutes($course['start_time']));
                    $end = min(time_minutes(SCHEDULE_CLOSES), time_minutes($course['end_time']));
                    if ($start >= $end) { continue; }
                    $lane = 0;
                    while (array_filter($lanes[$lane] ?? [], fn($slot) => $slot[0] < $end && $slot[1] > $start)) {
                        $lane++;
                    }
                    $lanes[$lane][] = [$start, $end];
                    $positioned[] = [$course, $start, $end - $start, $lane];
                }
                $laneCount = max(1, count($lanes)); ?>
                <div class="calendar-day" data-date="<?= e($day) ?>" style="--day-lanes: <?= e($laneCount) ?>">
                    <?php foreach ($positioned as [$course, $start, $length, $lane]): ?>
                        <article class="course" tabindex="0" style="--start: <?= e($start - time_minutes(SCHEDULE_OPENS)) ?>; --length: <?= e($length) ?>; --lane: <?= e($lane) ?>; --lanes: <?= e($laneCount) ?>"
                            title="<?= e($course['title'] . ' · ' . $course['start_time'] . '–' . $course['end_time'] . ' · ' . $course['room'] . ' · ' . $course['teacher']) ?>"
                            <?= ($isAdmin || ($canEdit && (int) $course['user_id'] === (int) $user['id'])) ? 'draggable="true" data-id="' . e($course['id']) . '" data-length="' . e(time_minutes($course['end_time']) - time_minutes($course['start_time'])) . '"' : ($canEdit ? 'data-locked-course' : '') ?>>
                            <small class="course-time"><?= e($course['start_time'] . '–' . $course['end_time']) ?></small>
                            <strong><?= e($course['title']) ?></strong>
                            <small class="course-room"><?= e($course['room']) ?></small>
                            <small class="course-teacher"><?= e($course['teacher']) ?></small>
                        </article>
                    <?php endforeach ?>
                </div>
            <?php endfor ?>
        </div>
    </div>
</section>
<?php if ($canEdit): ?>
    <dialog id="schedule-clock" aria-labelledby="clock-title">
        <h2 id="clock-title">選擇時間</h2>
        <div class="clock-readout">
            <button type="button" class="secondary" data-clock-stage="hour" aria-label="切換選擇小時"></button>
            <span aria-hidden="true">:</span>
            <button type="button" class="secondary" data-clock-stage="minute" aria-label="切換選擇分鐘"></button>
        </div>
        <p class="clock-instruction" role="status"></p>
        <div class="clock-dial" role="group" aria-label="鐘面"></div>
        <div class="actions clock-actions">
            <button type="button" class="secondary" data-clock-cancel>取消</button>
            <button type="button" data-clock-confirm>確定</button>
        </div>
    </dialog>
    <script src="/schedule-clock.js?v=<?= e(filemtime(__DIR__ . '/../../public/schedule-clock.js')) ?>" defer></script>
<?php endif ?>
<script src="/schedule.js?v=<?= e(filemtime(__DIR__ . '/../../public/schedule.js')) ?>" defer></script>
<?php if ($isAdmin): ?>
<section class="panel table-wrap" id="schedule-conflicts">
    <h2>全體課程時間衝突</h2>
    <?php if (!$conflicts): ?><p>目前沒有教室或老師的時段重疊。</p><?php else: ?>
    <table><thead><tr><th>重疊時段</th><th>課程</th><th>原因</th></tr></thead><tbody>
    <?php foreach ($conflicts as $conflict): ?><tr>
        <td><?= e($conflict['booking_date'] . ' ' . $conflict['overlap_start'] . '–' . $conflict['overlap_end']) ?></td>
        <td><?= e($conflict['first_course'] . '、' . $conflict['second_course']) ?></td>
        <td class="conflict">
            <?= $conflict['same_room'] ? e('同教室 ' . $conflict['room']) : '' ?>
            <?= $conflict['same_teacher'] ? e('同老師 ' . $conflict['teacher']) : '' ?>
        </td>
    </tr><?php endforeach ?>
    </tbody></table><?php endif ?>
</section>
<?php endif ?>
<?php if ($canEdit): ?>
<section class="panel table-wrap" id="schedule-courses">
<h2><?= $isAdmin ? '全體課程' : '我的課程' ?></h2>
<?php
$groups = [];
$singleCourses = [];
foreach ($ownCourses as $course) {
    $key = hash('sha256', $course['user_id'] . ':' . $course['title']);
    $groups[$key][] = $course;
}
foreach ($groups as $key => $courseRows) {
    if (count($courseRows) === 1) {
        $singleCourses[] = $courseRows[0];
        unset($groups[$key]);
    }
}
?>
<?php foreach ($groups as $key => $courseRows):
    $batch = array_values(array_filter($courseRows, fn($course) => !$course['series_override']));
    $first = $courseRows[0];
    $last = $courseRows[count($courseRows) - 1];
    $representative = $batch[0] ?? $first; ?>
    <details class="schedule-series" data-series="<?= e($key) ?>">
        <summary>
            <strong><?= e($representative['title']) ?></strong>
            <span><?= e($first['booking_date'] . ' 至 ' . $last['booking_date']) ?> · <?= e(count($courseRows)) ?> 堂</span>
        </summary>
        <div class="schedule-series-body">
            <?php if ($batch): ?>
                <a class="button edit-course" href="<?= e($weekUrl . '&edit=' . $representative['id'] . '&series=1') ?>">整批修改</a>
            <?php endif ?>
            <?php require __DIR__ . '/course-table.php'; ?>
        </div>
    </details>
<?php endforeach ?>
<?php if ($singleCourses || !$groups): ?>
    <?php if ($groups): ?><h3>單堂課程</h3><?php endif ?>
    <?php $courseRows = $singleCourses; require __DIR__ . '/course-table.php'; ?>
<?php endif ?>
</section>
<?php endif ?>
