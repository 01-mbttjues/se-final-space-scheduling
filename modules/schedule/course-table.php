<table><thead><tr><th>課程</th><th>日期與時間</th><th>教室</th><th>老師</th><th>操作</th></tr></thead><tbody>
<?php foreach ($courseRows as $course): ?><tr>
    <td><?= e($course['title']) ?><?php if ($course['series_override']): ?> <small class="schedule-series-exception">已個別調整</small><?php endif ?></td><td><?= e($course['booking_date'] . ' ' . $course['start_time'] . '–' . $course['end_time']) ?></td>
    <td><?= e($course['room']) ?></td><td><?= e($course['teacher']) ?></td>
    <td><form class="actions" method="post" action="<?= e($weekUrl) ?>" onsubmit="return confirm('確定刪除這門課程？')">
        <?= csrf_field() ?>
        <input type="hidden" name="id" value="<?= e($course['id']) ?>">
        <a class="edit-course" href="<?= e($weekUrl . '&edit=' . $course['id']) ?>">修改</a>
        <button class="secondary" name="action" value="delete">刪除</button>
    </form></td>
</tr><?php endforeach ?>
<?php if (!$courseRows): ?><tr><td colspan="5">目前沒有課程。</td></tr><?php endif ?>
</tbody></table>
