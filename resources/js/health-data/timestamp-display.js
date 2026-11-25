const TIME_ZONE = 'Asia/Aden';

/** Format a stored UTC DATETIME clock value in the fixed user-facing timezone. */
export function formatUtcDatabaseDateTime(value) {
    const instant = parseUtcDatabaseDateTime(value);
    if (!instant) return null;

    try {
        return new Intl.DateTimeFormat('ar-u-ca-gregory', {
            timeZone: TIME_ZONE,
            calendar: 'gregory',
            year: 'numeric',
            month: 'long',
            day: 'numeric',
            hour: '2-digit',
            minute: '2-digit',
            second: '2-digit',
            hourCycle: 'h23',
        }).format(instant);
    } catch {
        return null;
    }
}

/** Convert stored UTC DATETIME clock fields to a datetime-local wall-time value. */
export function utcDatabaseDateTimeToAdenLocalDateTime(value) {
    const instant = parseUtcDatabaseDateTime(value);
    if (!instant) return null;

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

function parseUtcDatabaseDateTime(value) {
    if (typeof value !== 'string') return null;
    const match = /^(\d{4})-(\d{2})-(\d{2})[ T](\d{2}):(\d{2}):(\d{2})$/.exec(value);
    if (!match) return null;

    const [, yearText, monthText, dayText, hourText, minuteText, secondText] = match;
    const year = Number(yearText);
    const month = Number(monthText);
    const day = Number(dayText);
    const hour = Number(hourText);
    const minute = Number(minuteText);
    const second = Number(secondText);
    if (year < 1000 || year > 9999 || month < 1 || month > 12 || hour > 23 || minute > 59 || second > 59) return null;

    const date = new Date(0);
    date.setUTCFullYear(year, month - 1, day);
    date.setUTCHours(hour, minute, second, 0);
    if (!Number.isFinite(date.getTime())
        || date.getUTCFullYear() !== year
        || date.getUTCMonth() + 1 !== month
        || date.getUTCDate() !== day
        || date.getUTCHours() !== hour
        || date.getUTCMinutes() !== minute
        || date.getUTCSeconds() !== second) return null;

    return date;
}
