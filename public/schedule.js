const calendar = document.querySelector('.calendar-scroll');
const hourHeight = document.querySelector('.time-axis > div').offsetHeight;
const opens = Number(calendar.dataset.opens);
const closes = Number(calendar.dataset.closes);
const courses = Array.from(calendar.querySelectorAll('.course'));
const firstStart = courses.length
    ? Math.min(...courses.map((course) => Number(course.style.getPropertyValue('--start'))))
    : 0;
calendar.scrollTop = Math.max(0, Math.floor(firstStart / 60) - 1) * hourHeight;

const courseDetails = document.querySelector('#calendar-course-details');
function displayCourseDetails(card) {
    const date = card.parentElement.dataset.date;
    const time = card.querySelector('.course-time').textContent;
    const name = card.querySelector('strong').textContent;
    const room = card.querySelector('.course-room').textContent;
    const teacher = card.querySelector('.course-teacher').textContent;
    courseDetails.textContent = date + ' ' + time + ' ｜ ' + name + ' ｜ ' + room + ' · ' + teacher;
}

for (const eventName of ['click', 'focusin']) {
    calendar.addEventListener(eventName, (event) => {
        const card = event.target.closest('.course');
        if (card) displayCourseDetails(card);
    });
}

let lockedDrag;
let lockedNote;
const blockedDragTimers = new WeakMap();

calendar.addEventListener('pointerdown', (event) => {
    const card = event.target.closest('[data-locked-course]');
    if (!card || event.button !== 0) return;
    lockedDrag = { card, x: event.clientX, y: event.clientY, pointerId: event.pointerId };
});

window.addEventListener('pointermove', (event) => {
    if (!lockedDrag || event.pointerId !== lockedDrag.pointerId) return;
    if (Math.hypot(event.clientX - lockedDrag.x, event.clientY - lockedDrag.y) < 6) return;
    const { card } = lockedDrag;
    lockedDrag = null;
    window.clearTimeout(blockedDragTimers.get(card));
    card.classList.remove('blocked-drag');
    void card.offsetWidth;
    card.classList.add('blocked-drag');
    lockedNote?.remove();
    const note = document.createElement('div');
    note.className = 'course-lock-note';
    note.setAttribute('role', 'status');
    note.textContent = '不可修改其他老師的課';
    document.body.append(note);
    lockedNote = note;
    const cardBounds = card.getBoundingClientRect();
    const noteBounds = note.getBoundingClientRect();
    const right = cardBounds.right + 6;
    const left = right + noteBounds.width <= window.innerWidth - 6
        ? right : cardBounds.left - noteBounds.width - 6;
    note.style.left = Math.max(6, left) + 'px';
    note.style.top = Math.max(6, Math.min(cardBounds.top, window.innerHeight - noteBounds.height - 6)) + 'px';
    blockedDragTimers.set(card, window.setTimeout(() => {
        card.classList.remove('blocked-drag');
        note.remove();
    }, 1500));
});

for (const eventName of ['pointerup', 'pointercancel']) {
    window.addEventListener(eventName, (event) => {
        if (lockedDrag?.pointerId === event.pointerId) lockedDrag = null;
    });
}

const moveForm = document.querySelector('#move-course');
if (moveForm) {
    const preview = document.createElement('div');
    preview.className = 'move-preview';
    preview.setAttribute('aria-hidden', 'true');
    const draggableSelector = '.course[draggable="true"]';
    let draggedCourse = null;
    let grabOffset = 0;
    let pressedCard = null;
    let saving = false;
    const status = document.querySelector('#move-status');
    const days = Array.from(calendar.querySelectorAll('.calendar-day'));

    async function saveMove(course, day, start) {
        if (saving) return;
        saving = true;
        const courseName = course.querySelector('strong').textContent;
        status.textContent = '正在儲存「' + courseName + '」…';
        const data = new FormData(moveForm);
        data.set('id', course.dataset.id);
        data.set('booking_date', day.dataset.date);
        data.set('start_time', formatTime(start));

        try {
            const response = await fetch(moveForm.getAttribute('action'), { method: 'POST', body: data });
            if (response.status === 409) {
                status.textContent = '';
                showConflict(await response.text());
                return;
            }
            if (response.status === 412 || response.status === 422) {
                status.textContent = await response.text();
                return;
            }
            if (!response.ok || !new URL(response.url).searchParams.has('saved')) {
                throw new Error('Move failed');
            }
            const updated = new DOMParser().parseFromString(await response.text(), 'text/html');
            const updatedDays = updated.querySelectorAll('.calendar-day');
            const updatedConflicts = updated.querySelector('#schedule-conflicts');
            const updatedCourses = updated.querySelector('#schedule-courses');
            if (updatedDays.length !== days.length || !updatedCourses) {
                throw new Error('Calendar missing from response');
            }
            const scrollTop = calendar.scrollTop;
            const scrollLeft = calendar.scrollLeft;
            days.forEach((column, index) => {
                const updatedDay = updatedDays[index];
                column.style.setProperty('--day-lanes', updatedDay.style.getPropertyValue('--day-lanes'));
                column.replaceChildren(...updatedDay.children);
            });
            if (updatedConflicts) {
                document.querySelector('#schedule-conflicts')?.replaceWith(updatedConflicts);
            }
            const currentCourses = document.querySelector('#schedule-courses');
            const openSeries = new Set(Array.from(currentCourses.querySelectorAll('details[open]'),
                (section) => section.dataset.series));
            updatedCourses.querySelectorAll('details[data-series]').forEach((section) => {
                section.open = openSeries.has(section.dataset.series);
            });
            currentCourses.replaceWith(updatedCourses);
            calendar.scrollTop = scrollTop;
            calendar.scrollLeft = scrollLeft;
            calendar.querySelectorAll(draggableSelector).forEach(bindCourse);
            const movedCard = calendar.querySelector('.course[data-id="' + course.dataset.id + '"]');
            if (movedCard) displayCourseDetails(movedCard);
            status.textContent = '已調整這一堂課。若要整批調整每週課程，請到下方課程清單選擇「整批修改」。';
        } catch {
            status.textContent = '無法確認移動結果，請重新整理週曆確認。';
        } finally {
            saving = false;
        }
    }

    function targetMinute(event, day) {
        const y = event.clientY - day.getBoundingClientRect().top - grabOffset;
        const slot = Math.round(y / (hourHeight / 4)) * 15;
        const original = Number(draggedCourse.style.getPropertyValue('--start'));
        if (slot === Math.round(original / 15) * 15) return opens + original;
        return opens + Math.max(0, Math.min(closes - opens - 15, slot));
    }

    function formatTime(minute) {
        const hour = String(Math.floor(minute / 60)).padStart(2, '0');
        return hour + ':' + String(minute % 60).padStart(2, '0');
    }

    function bindCourse(course) {
        course.addEventListener('pointerdown', (event) => {
            if (event.button !== 0) return;
            pressedCard = course;
            grabOffset = event.clientY - course.getBoundingClientRect().top;
        });
        course.addEventListener('dragstart', (event) => {
            if (saving || pressedCard !== course) { event.preventDefault(); return; }
            draggedCourse = course;
            event.dataTransfer.setData('application/x-schedule-course', course.dataset.id);
            event.dataTransfer.effectAllowed = 'move';
            course.classList.add('is-dragging');
        });
        course.addEventListener('dragend', () => {
            course.classList.remove('is-dragging');
            preview.remove();
            draggedCourse = null;
            pressedCard = null;
        });
    }
    calendar.querySelectorAll(draggableSelector).forEach(bindCourse);

    days.forEach((day) => {
        day.addEventListener('dragover', (event) => {
            if (!draggedCourse) return;
            event.preventDefault();
            const start = targetMinute(event, day);
            const end = start + Number(draggedCourse.dataset.length);
            event.dataTransfer.dropEffect = end <= closes ? 'move' : 'none';
            preview.style.setProperty('--start', start - opens);
            preview.classList.toggle('invalid', end > closes);
            const courseName = draggedCourse.querySelector('strong').textContent;
            preview.textContent = end <= closes
                ? courseName + ' · ' + formatTime(start) + '–' + formatTime(end)
                : courseName + ' · 課程會超過 22:00';
            if (preview.parentElement !== day) day.append(preview);
        });
        day.addEventListener('dragleave', (event) => {
            if (preview.parentElement === day && !day.contains(event.relatedTarget)) preview.remove();
        });
        day.addEventListener('drop', (event) => {
            if (!draggedCourse || event.dataTransfer.getData('application/x-schedule-course') !== draggedCourse.dataset.id) return;
            event.preventDefault();
            const start = targetMinute(event, day);
            if (start + Number(draggedCourse.dataset.length) > closes) return;
            const original = opens + Number(draggedCourse.style.getPropertyValue('--start'));
            if (start === original && day === draggedCourse.parentElement) return;
            saveMove(draggedCourse, day, start);
        });
    });
}

function showEditDialog(dialog, opener) {
    dialog.querySelectorAll('[data-close-edit]').forEach((button) => {
        button.addEventListener('click', () => dialog.close());
    });
    dialog.addEventListener('close', () => {
        if (opener) {
            dialog.remove();
            opener.focus({ preventScroll: true });
        } else {
            const weekUrl = dialog.querySelector('form').getAttribute('action');
            window.location.replace(weekUrl);
        }
    });
    dialog.showModal();
}

const editDialog = document.querySelector('#edit-course-dialog');
if (editDialog) showEditDialog(editDialog);

let loadingEdit = false;
document.addEventListener('click', async (event) => {
    const link = event.target.closest('.edit-course');
    if (!link || event.defaultPrevented || event.button !== 0 ||
        event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
    event.preventDefault();
    if (loadingEdit || document.querySelector('#edit-course-dialog[open]')) return;
    loadingEdit = true;
    try {
        const response = await fetch(link.href);
        if (!response.ok || response.redirected) throw new Error('Edit unavailable');
        const markup = new DOMParser().parseFromString(await response.text(), 'text/html');
        const dialog = markup.querySelector('#edit-course-dialog');
        if (!dialog) throw new Error('Edit form missing');
        document.querySelector('main').append(dialog);
        showEditDialog(dialog, link);
    } catch {
        window.location.assign(link.href);
    } finally {
        loadingEdit = false;
    }
});

let conflictToast;
let conflictTimer;

function showConflict(message) {
    conflictToast?.remove();
    window.clearTimeout(conflictTimer);
    const toast = document.createElement('div');
    toast.className = 'schedule-conflict-toast';
    toast.setAttribute('role', 'alert');
    toast.textContent = message;
    const container = document.querySelector('#edit-course-dialog[open]') || document.body;
    container.append(toast);
    conflictToast = toast;
    conflictTimer = window.setTimeout(() => toast.remove(), 1500);
}

const formConflict = document.querySelector('[data-conflict-message]');
if (formConflict) {
    showConflict(formConflict.textContent);
    formConflict.hidden = true;
}

const datePreview = document.querySelector('[data-schedule-date-preview]');
if (datePreview) {
    const form = datePreview.closest('form');
    const firstInput = form.elements.booking_date;
    const repeatInput = form.elements.repeat_weekly;
    const cutoffInput = form.elements.repeat_until;

    function showCourseDates() {
        cutoffInput.required = repeatInput.checked;
        cutoffInput.disabled = !repeatInput.checked;
        if (!firstInput.value) {
            datePreview.textContent = '請選擇首次上課日期。';
            return;
        }
        if (!repeatInput.checked) {
            datePreview.textContent = '預計新增 1 堂課：' + firstInput.value;
            return;
        }
        const next = new Date(firstInput.value + 'T00:00:00Z');
        const cutoff = new Date(cutoffInput.value + 'T00:00:00Z');
        const limit = new Date(next);
        limit.setUTCFullYear(limit.getUTCFullYear() + 1);
        next.setUTCDate(next.getUTCDate() + 7);
        cutoffInput.min = next.toISOString().slice(0, 10);
        cutoffInput.max = limit.toISOString().slice(0, 10);
        if (!cutoffInput.value || !cutoffInput.validity.valid) {
            datePreview.textContent = '截止日期須含下一週，且距首次上課不超過一年。';
            return;
        }
        const dates = [firstInput.value];
        while (next <= cutoff) {
            dates.push(next.toISOString().slice(0, 10));
            next.setUTCDate(next.getUTCDate() + 7);
        }
        datePreview.textContent = '預計新增 ' + dates.length + ' 堂課：' + dates.join('、');
    }

    [firstInput, repeatInput, cutoffInput].forEach((input) => input.addEventListener('change', showCourseDates));
    showCourseDates();
}
