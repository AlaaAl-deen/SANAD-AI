const TIME_ZONE = 'Asia/Aden';
const OFFSET_DISCOVERY_RADIUS_HOURS = 12;
const OFFSET_DISCOVERY_STEP_HOURS = 1;

export class MeasurementDateTimeError extends Error {
    constructor(code, message) {
        super(message);
        this.name = 'MeasurementDateTimeError';
        this.code = code;
    }
}

/**
 * Convert a datetime-local value interpreted in Asia/Aden to the existing
 * Laravel timestamp request format. The browser's default timezone is unused.
 *
 * @returns {{ measured_at: string, measured_at_timezone: 'Asia/Aden' }}
 */
export function convertAdenLocalDateTime(value) {
    const parts = parseLocalDateTime(value);
    const formatter = createAdenFormatter();
    const wallTimeMilliseconds = utcMilliseconds(parts);
    const discoveredOffsets = discoverCandidateOffsets(formatter, wallTimeMilliseconds);
    const candidate = resolveUniqueLocalTimeCandidate(
        parts,
        discoveredOffsets,
        (instant) => formatComponents(formatter, instant),
    );

    assertSupportedUtcYear(candidate.instantMilliseconds);
    if (candidate.offsetSeconds % 60 !== 0) {
        throw new MeasurementDateTimeError('UNSUPPORTED_OFFSET_PRECISION', 'The local timezone offset cannot be represented by the timestamp request format.');
    }

    const offset = formatOffset(candidate.offsetSeconds / 60);
    const timestamp = `${pad(parts.year, 4)}-${pad(parts.month)}-${pad(parts.day)}T${pad(parts.hour)}:${pad(parts.minute)}:${pad(parts.second)}${offset}`;

    return {
        measured_at: timestamp,
        measured_at_timezone: TIME_ZONE,
    };
}

/**
 * Match candidate instants against a local wall time using an injected
 * timezone formatter. This is the same path used by the production converter
 * and allows folds/gaps to be tested without depending on a real zone change.
 *
 * @param {{year:number, month:number, day:number, hour:number, minute:number, second:number}} localParts
 * @param {Iterable<number>} candidateOffsetsSeconds
 * @param {(instant: Date) => {year:number, month:number, day:number, hour:number, minute:number, second:number}} formatInZone
 * @returns {{instantMilliseconds:number, offsetSeconds:number}}
 */
export function resolveUniqueLocalTimeCandidate(localParts, candidateOffsetsSeconds, formatInZone) {
    const wallTimeMilliseconds = utcMilliseconds(localParts);
    if (!Number.isFinite(wallTimeMilliseconds)) {
        throw new MeasurementDateTimeError('INVALID_INSTANT', 'The local measurement time is outside the supported date range.');
    }

    const matches = [];
    for (const offsetSeconds of candidateOffsetsSeconds) {
        if (!Number.isInteger(offsetSeconds)) {
            throw new MeasurementDateTimeError('INVALID_OFFSET', 'Timezone offset discovery returned an invalid offset.');
        }

        const instantMilliseconds = wallTimeMilliseconds - offsetSeconds * 1000;
        const instant = new Date(instantMilliseconds);
        if (!Number.isFinite(instant.getTime())) {
            throw new MeasurementDateTimeError('INVALID_INSTANT', 'The local measurement time is outside the supported date range.');
        }

        if (sameComponents(localParts, formatInZone(instant))) {
            matches.push({ instantMilliseconds, offsetSeconds });
        }
    }

    if (matches.length === 0) {
        throw new MeasurementDateTimeError('NONEXISTENT_LOCAL_TIME', 'This local measurement time does not exist in Asia/Aden.');
    }
    if (matches.length > 1) {
        throw new MeasurementDateTimeError('AMBIGUOUS_LOCAL_TIME', 'This local measurement time is ambiguous in Asia/Aden.');
    }

    return matches[0];
}

function parseLocalDateTime(value) {
    if (typeof value !== 'string' || value.trim() === '') {
        throw new MeasurementDateTimeError('EMPTY_INPUT', 'Enter a measurement date and time.');
    }

    const match = /^(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2})(?::(\d{2}))?$/.exec(value);
    if (!match) {
        throw new MeasurementDateTimeError('MALFORMED_INPUT', 'Enter a valid local date and time.');
    }

    const [, yearText, monthText, dayText, hourText, minuteText, secondText] = match;
    const parts = {
        year: Number(yearText),
        month: Number(monthText),
        day: Number(dayText),
        hour: Number(hourText),
        minute: Number(minuteText),
        second: secondText === undefined ? 0 : Number(secondText),
    };

    const daysInMonth = parts.month >= 1 && parts.month <= 12
        ? new Date(Date.UTC(parts.year, parts.month, 0)).getUTCDate()
        : 0;
    if (parts.year < 1000 || parts.year > 9999 || parts.day < 1 || parts.day > daysInMonth) {
        throw new MeasurementDateTimeError('INVALID_CALENDAR_DATE', 'Enter a valid calendar date.');
    }
    if (parts.hour > 23 || parts.minute > 59 || parts.second > 59) {
        throw new MeasurementDateTimeError('INVALID_TIME', 'Enter a valid time.');
    }

    return parts;
}

function createAdenFormatter() {
    try {
        const formatter = new Intl.DateTimeFormat('en-US-u-ca-gregory-nu-latn', {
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
        });
        if (typeof formatter.formatToParts !== 'function') throw new Error('formatToParts unavailable');

        return formatter;
    } catch {
        throw new MeasurementDateTimeError('TIMEZONE_UNAVAILABLE', 'Asia/Aden timezone support is unavailable in this browser.');
    }
}

/**
 * Discover offsets from the active Intl timezone data around the requested
 * wall time. For the resolver-supported years 1000–9999, the inspected
 * Asia/Aden databases contain only the historical LMT/+03 transition near
 * 1949; their observed offsets are within about 3 hours 7 minutes of UTC.
 * A ±12-hour window with hourly samples therefore covers every possible
 * candidate instant and samples both long-lived regimes around that sole
 * transition. Candidate round-trip matching remains authoritative. If the
 * supported timezone data gains another short-lived regime, this bound and
 * its tests must be revisited before deployment.
 */
function discoverCandidateOffsets(formatter, wallTimeMilliseconds) {
    const offsets = new Set();
    const radiusMilliseconds = OFFSET_DISCOVERY_RADIUS_HOURS * 60 * 60 * 1000;
    const stepMilliseconds = OFFSET_DISCOVERY_STEP_HOURS * 60 * 60 * 1000;

    for (let delta = -radiusMilliseconds; delta <= radiusMilliseconds; delta += stepMilliseconds) {
        const sampleMilliseconds = wallTimeMilliseconds + delta;
        const sampleDate = new Date(sampleMilliseconds);
        if (!Number.isFinite(sampleDate.getTime())) continue;

        const localAsUtcMilliseconds = utcMilliseconds(formatComponents(formatter, sampleDate));
        const offsetMilliseconds = localAsUtcMilliseconds - sampleMilliseconds;
        if (offsetMilliseconds % 1000 !== 0) {
            throw new MeasurementDateTimeError('TIMEZONE_UNAVAILABLE', 'Asia/Aden timezone precision is unavailable in this browser.');
        }
        offsets.add(offsetMilliseconds / 1000);
    }

    return offsets;
}

function formatComponents(formatter, date) {
    let formatted;
    try {
        formatted = formatter.formatToParts(date);
    } catch {
        throw new MeasurementDateTimeError('TIMEZONE_UNAVAILABLE', 'Asia/Aden timezone support is unavailable in this browser.');
    }

    const values = Object.fromEntries(formatted.map(({ type, value }) => [type, value]));
    const parts = {
        year: Number(values.year),
        month: Number(values.month),
        day: Number(values.day),
        hour: Number(values.hour),
        minute: Number(values.minute),
        second: Number(values.second),
    };
    if (Object.values(parts).some((part) => !Number.isInteger(part))) {
        throw new MeasurementDateTimeError('TIMEZONE_UNAVAILABLE', 'Asia/Aden timezone support is unavailable in this browser.');
    }

    return parts;
}

function assertSupportedUtcYear(instantMilliseconds) {
    const instant = new Date(instantMilliseconds);
    if (!Number.isFinite(instant.getTime())) {
        throw new MeasurementDateTimeError('INVALID_INSTANT', 'The resulting UTC timestamp is invalid.');
    }

    const year = instant.getUTCFullYear();
    if (year < 1000 || year > 9999) {
        throw new MeasurementDateTimeError('UTC_RANGE', 'The resulting UTC timestamp is outside the supported range.');
    }
}

function utcMilliseconds({ year, month, day, hour, minute, second }) {
    const date = new Date(0);
    date.setUTCFullYear(year, month - 1, day);
    date.setUTCHours(hour, minute, second, 0);

    return date.getTime();
}

function sameComponents(left, right) {
    return left.year === right.year
        && left.month === right.month
        && left.day === right.day
        && left.hour === right.hour
        && left.minute === right.minute
        && left.second === right.second;
}

function formatOffset(offsetMinutes) {
    const sign = offsetMinutes < 0 ? '-' : '+';
    const absoluteMinutes = Math.abs(offsetMinutes);

    return `${sign}${pad(Math.floor(absoluteMinutes / 60))}:${pad(absoluteMinutes % 60)}`;
}

function pad(value, width = 2) {
    return String(value).padStart(width, '0');
}
