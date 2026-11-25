import { convertAdenLocalDateTime } from './measurement-timestamp.js';
import { utcDatabaseDateTimeToAdenLocalDateTime } from './timestamp-display.js';

const TIME_ZONE = 'Asia/Aden';

const conversionMessages = {
    EMPTY_INPUT: 'أدخل تاريخ ووقت القياس بتوقيت عدن.',
    MALFORMED_INPUT: 'أدخل تاريخ ووقت القياس بصيغة صحيحة.',
    INVALID_CALENDAR_DATE: 'أدخل تاريخًا تقويميًا صحيحًا.',
    INVALID_TIME: 'أدخل وقتًا صحيحًا.',
    NONEXISTENT_LOCAL_TIME: 'هذا الوقت المحلي غير موجود في توقيت عدن.',
    AMBIGUOUS_LOCAL_TIME: 'هذا الوقت المحلي غير محدد بشكل فريد في توقيت عدن.',
    TIMEZONE_UNAVAILABLE: 'تعذر التحقق من التوقيت في هذا المتصفح. حدّث المتصفح ثم أعد المحاولة.',
    UTC_RANGE: 'تاريخ القياس خارج النطاق المدعوم.',
};

/** Initialize timestamp conversion for blood pressure and glucose creation forms. */
export function initializeHealthReadingTimestampForms(root = document, convert = convertAdenLocalDateTime) {
    const forms = root.querySelectorAll('[data-health-reading-create], [data-health-reading-correction]');
    forms.forEach((form) => initializeForm(form, convert));
}

function initializeForm(form, convert) {
    const localInput = form.querySelector('[data-measured-at-local]');
    const timestampInput = form.querySelector('[data-measured-at-value]');
    const timezoneInput = form.querySelector('[data-measured-at-timezone]');
    const errorElement = form.querySelector('[data-measured-at-error]');
    const submitButton = form.querySelector('button[type="submit"]');
    const editToggle = form.querySelector('[data-timestamp-edit-toggle]');
    if (!localInput || !timestampInput || !timezoneInput || !errorElement) return;

    timezoneInput.value = TIME_ZONE;
    localInput.value = timestampInput.value !== ''
        ? adenInstantToLocalDateTime(timestampInput.value) ?? ''
        : utcDatabaseDateTimeToAdenLocalDateTime(localInput.dataset.currentUtc) ?? '';

    const clearErrorWhenValid = () => {
        try {
            convert(localInput.value);
            clearError(localInput, errorElement);
        } catch {
            // Keep a server or client validation message until the value is valid.
        }
    };
    localInput.addEventListener('input', clearErrorWhenValid);
    localInput.addEventListener('change', clearErrorWhenValid);
    form.addEventListener('submit', (event) => {
        if (editToggle && !editToggle.checked) return;
        if (form.dataset.timestampSubmitting === 'true') {
            event.preventDefault();
            return;
        }

        try {
            const converted = convert(localInput.value);
            timestampInput.value = converted.measured_at;
            timezoneInput.value = converted.measured_at_timezone;
            clearError(localInput, errorElement);
            form.dataset.timestampSubmitting = 'true';
            if (submitButton) submitButton.disabled = true;
        } catch (error) {
            event.preventDefault();
            showError(localInput, errorElement, conversionMessages[error?.code] ?? 'تعذر التحقق من تاريخ ووقت القياس. تحقق من القيمة ثم أعد المحاولة.');
        }
    });
}

function showError(input, errorElement, message) {
    errorElement.textContent = message;
    errorElement.hidden = false;
    input.setAttribute('aria-invalid', 'true');
    input.setAttribute('aria-describedby', errorElement.id);
    input.focus();
}

function clearError(input, errorElement) {
    errorElement.textContent = '';
    errorElement.hidden = true;
    input.removeAttribute('aria-invalid');
    input.removeAttribute('aria-describedby');
}

/** Convert a strict offset-bearing prior value to the visible Aden wall time. */
export function adenInstantToLocalDateTime(value) {
    if (typeof value !== 'string') return null;
    const match = /^(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2}):(\d{2})(Z|[+-]\d{2}:\d{2})$/.exec(value);
    if (!match) return null;

    const [, yearText, monthText, dayText, hourText, minuteText, secondText] = match;
    const year = Number(yearText);
    const month = Number(monthText);
    const day = Number(dayText);
    const hour = Number(hourText);
    const minute = Number(minuteText);
    const second = Number(secondText);
    const daysInMonth = month >= 1 && month <= 12
        ? new Date(Date.UTC(year, month, 0)).getUTCDate()
        : 0;
    if (year < 1000 || year > 9999 || day < 1 || day > daysInMonth || hour > 23 || minute > 59 || second > 59) return null;

    const instantMilliseconds = Date.parse(value);
    const instant = new Date(instantMilliseconds);
    if (!Number.isFinite(instantMilliseconds) || !Number.isFinite(instant.getTime())) return null;

    try {
        const parts = new Intl.DateTimeFormat('en-US-u-ca-gregory-nu-latn', {
            timeZone: TIME_ZONE,
            calendar: 'gregory',
            numberingSystem: 'latn',
            year: 'numeric',
            month: '2-digit',
            day: '2-digit',
            hour: '2-digit',
            minute: '2-digit',
            second: '2-digit',
            hourCycle: 'h23',
        }).formatToParts(instant);
        const values = Object.fromEntries(parts.map(({ type, value: partValue }) => [type, partValue]));
        const local = `${String(values.year).padStart(4, '0')}-${values.month}-${values.day}T${values.hour}:${values.minute}:${values.second}`;
        return /^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}$/.test(local) ? local : null;
    } catch {
        return null;
    }
}
