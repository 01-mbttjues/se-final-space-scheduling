    <?php if ($error): ?><p class="notice error" <?= $hasConflict ? 'data-conflict-message' : 'role="alert"' ?>><?= e($error) ?></p><?php endif ?>
    <form method="post" action="<?= e($weekUrl) ?>" class="fields schedule-form">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="<?= $seriesEdit ? 'update_series' : ($edit ? 'update' : 'create') ?>">
        <?php if ($edit): ?><input type="hidden" name="id" value="<?= e($edit['id']) ?>"><?php endif ?>
        <label>課程<input name="title" maxlength="100" required value="<?= e($form['title']) ?>"></label>
        <?php if ($isAdmin): ?><label>老師<select name="user_id" required><option value="">選擇老師</option>
            <?php foreach ($teachers as $teacher): ?>
            <option value="<?= e($teacher['id']) ?>" <?= $form['user_id'] == $teacher['id'] ? 'selected' : '' ?>>
                <?= e($teacher['name']) ?>（<?= e($teacher['email']) ?>）</option>
            <?php endforeach ?>
        </select></label><?php endif ?>
        <label>希望的教室<select name="classroom_id" required><option value="">選擇教室</option>
            <?php foreach ($rooms as $room): ?>
            <option value="<?= e($room['id']) ?>" <?= $form['classroom_id'] == $room['id'] ? 'selected' : '' ?>><?= e($room['code'] . ' ' . $room['name'] . '（容量 ' . $room['capacity'] . ' 人）') ?></option>
            <?php endforeach ?>
        </select></label>
        <?php if ($seriesEdit): ?>
            <p class="schedule-series-explanation">將修改 <?= e($seriesCount) ?> 堂課的共同資料。上課日期與已個別調整的課程會保留。</p>
        <?php else: ?>
            <label><?= $edit ? '上課日期' : '首次上課日期' ?><input name="booking_date" type="date" required value="<?= e($form['booking_date']) ?>"></label>
        <?php endif ?>
        <div class="clock-field">
            <label>開始<input name="start_time" type="time" min="<?= e(SCHEDULE_OPENS) ?>" max="21:59" required value="<?= e($form['start_time']) ?>"></label>
            <button type="button" class="clock-trigger" data-open-clock="開始" aria-haspopup="dialog" aria-label="用鐘面選擇開始時間"><span aria-hidden="true"></span></button>
        </div>
        <div class="clock-field">
            <label>結束<input name="end_time" type="time" min="<?= e(SCHEDULE_OPENS) ?>" max="<?= e(SCHEDULE_CLOSES) ?>" required value="<?= e($form['end_time']) ?>"></label>
            <button type="button" class="clock-trigger" data-open-clock="結束" aria-haspopup="dialog" aria-label="用鐘面選擇結束時間"><span aria-hidden="true"></span></button>
        </div>
        <?php if (!$edit): ?>
        <div class="schedule-repeat">
            <label class="schedule-repeat-check">
                <input type="checkbox" name="repeat_weekly" value="1" <?= $repeatWeekly ? 'checked' : '' ?>>
                每週固定時段
            </label>
            <label class="schedule-repeat-end">
                重複截止日期
                <input type="date" name="repeat_until" value="<?= e($repeatUntil) ?>">
                <small>從首次上課日期起，每隔 7 天排一堂，直到截止日期。</small>
            </label>
        </div>
        <p class="schedule-date-preview" data-schedule-date-preview aria-live="polite"></p>
        <?php endif ?>
        <div class="actions"><button>儲存課程</button><?php if ($edit): ?><button type="button" class="secondary" data-close-edit>取消</button><?php endif ?></div>
    </form>
