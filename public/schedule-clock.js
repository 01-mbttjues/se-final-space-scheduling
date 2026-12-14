const clockDialog = document.querySelector('#schedule-clock');
const dial = clockDialog.querySelector('.clock-dial');
const hourDisplay = clockDialog.querySelector('[data-clock-stage="hour"]');
const minuteDisplay = clockDialog.querySelector('[data-clock-stage="minute"]');
const instruction = clockDialog.querySelector('.clock-instruction');
const confirmTime = clockDialog.querySelector('[data-clock-confirm]');
let input;
let opener;
let hour;
let minute;
let stage;

function clockNumber(number) {
    return String(number).padStart(2, '0');
}

function selectedTime() {
    return clockNumber(hour) + ':' + clockNumber(minute);
}

function allowedTime(time) {
    return (!input.min || time >= input.min) && (!input.max || time <= input.max);
}

function showInvalidTime() {
    instruction.textContent = '可選時間為 ' + input.min + '–' + input.max;
    clockDialog.classList.remove('clock-invalid');
    // Restart the feedback when another unavailable time is selected.
    void dial.offsetWidth;
    clockDialog.classList.add('clock-invalid');
}

function selectMinute(value) {
    if (!allowedTime(clockNumber(hour) + ':' + clockNumber(value))) {
        showInvalidTime();
        return;
    }
    minute = value;
    drawClock();
    confirmTime.focus();
}

function drawClock() {
    clockDialog.classList.remove('clock-invalid');
    hourDisplay.textContent = clockNumber(hour);
    minuteDisplay.textContent = clockNumber(minute);
    hourDisplay.setAttribute('aria-pressed', String(stage === 'hour'));
    minuteDisplay.setAttribute('aria-pressed', String(stage === 'minute'));
    instruction.textContent = stage === 'hour' ? '選擇小時 · 24 小時制' : '點選刻度，每格 1 分鐘';
    confirmTime.disabled = !allowedTime(selectedTime());

    const isHour = stage === 'hour';
    const selected = isHour ? hour : minute;
    const handAngle = selected * (isHour ? 30 : 6);
    const handRadius = isHour ? (hour === 0 || hour > 12 ? 27 : 37) : 44;
    const angleRadians = handAngle * Math.PI / 180;
    dial.dataset.stage = stage;
    dial.style.setProperty('--hand-x', 50 + Math.sin(angleRadians) * handRadius + '%');
    dial.style.setProperty('--hand-y', 50 - Math.cos(angleRadians) * handRadius + '%');
    dial.style.setProperty('--hand-angle', handAngle + 'deg');
    dial.style.setProperty('--hand-length', handRadius + '%');
    dial.replaceChildren();

    const values = isHour
        ? [12, 1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11, 0, 13, 14, 15, 16, 17, 18, 19, 20, 21, 22, 23]
        : Array.from({ length: 12 }, (_, index) => index * 5);
    for (const value of values) {
        const angle = value * (isHour ? Math.PI / 6 : Math.PI / 30);
        const radius = isHour && (value === 0 || value > 12) ? 27 : 37;
        const button = document.createElement('button');
        button.type = 'button';
        button.className = isHour && (value === 0 || value > 12) ? 'clock-number inner-hour' : 'clock-number';
        button.style.left = 50 + Math.sin(angle) * radius + '%';
        button.style.top = 50 - Math.cos(angle) * radius + '%';
        button.textContent = clockNumber(value);
        button.setAttribute('aria-label', value + (isHour ? ' 時' : ' 分'));
        button.setAttribute('aria-pressed', String(value === selected));
        const unavailable = isHour
            ? (Boolean(input.min) && clockNumber(value) + ':59' < input.min)
                || (Boolean(input.max) && clockNumber(value) + ':00' > input.max)
            : !allowedTime(clockNumber(hour) + ':' + clockNumber(value));
        button.setAttribute('aria-disabled', String(unavailable));
        button.addEventListener('click', () => {
            if (unavailable) {
                showInvalidTime();
                return;
            }
            if (!isHour) {
                selectMinute(value);
                return;
            }
            hour = value;
            if (!allowedTime(selectedTime())) {
                minute = Number((selectedTime() > input.max && input.max ? input.max : input.min).slice(3));
            }
            stage = 'minute';
            drawClock();
            minuteDisplay.focus();
        });
        dial.append(button);
    }
}

document.documentElement.classList.add('clock-ready');
document.addEventListener('click', (event) => {
    const button = event.target.closest('[data-open-clock]');
    if (!button) return;
    opener = button;
    clockDialog.querySelector('#clock-title').textContent = '選擇' + button.dataset.openClock + '時間';
    input = opener.parentElement.querySelector('input[type="time"]');
    [hour, minute] = (input.value || input.min || '08:00').split(':').map(Number);
    stage = 'hour';
    drawClock();
    clockDialog.showModal();
    hourDisplay.focus();
});

hourDisplay.addEventListener('click', () => { stage = 'hour'; drawClock(); });
minuteDisplay.addEventListener('click', () => { stage = 'minute'; drawClock(); });
dial.addEventListener('click', (event) => {
    if (stage !== 'minute' || event.target !== dial) return;
    const bounds = dial.getBoundingClientRect();
    const x = event.clientX - bounds.left - bounds.width / 2;
    const y = event.clientY - bounds.top - bounds.height / 2;
    if (Math.hypot(x, y) < bounds.width * .18) return;
    const value = (Math.round(Math.atan2(x, -y) * 30 / Math.PI) + 60) % 60;
    selectMinute(value);
});

confirmTime.addEventListener('click', () => {
    if (!allowedTime(selectedTime())) {
        showInvalidTime();
        return;
    }
    if (input.value !== selectedTime()) {
        input.value = selectedTime();
        input.dispatchEvent(new Event('change', { bubbles: true }));
    }
    clockDialog.close();
});
clockDialog.querySelector('[data-clock-cancel]').addEventListener('click', () => clockDialog.close());
clockDialog.addEventListener('close', () => opener.focus({ preventScroll: true }));

document.addEventListener('change', (event) => {
    const start = event.target;
    if (!start.matches('.schedule-form input[name="start_time"]') || !start.value || !start.validity.valid) return;
    const end = start.form.elements.end_time;
    const [hours, minutes] = start.value.split(':').map(Number);
    const [closingHour, closingMinute] = end.max.split(':').map(Number);
    const endMinute = Math.min(hours * 60 + minutes + 60, closingHour * 60 + closingMinute);
    end.value = clockNumber(Math.floor(endMinute / 60)) + ':' + clockNumber(endMinute % 60);
});
