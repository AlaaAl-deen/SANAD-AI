import assert from 'node:assert/strict';
import { spawnSync } from 'node:child_process';
import test from 'node:test';
import {
    convertAdenLocalDateTime,
    MeasurementDateTimeError,
    resolveUniqueLocalTimeCandidate,
} from '../../resources/js/health-data/measurement-timestamp.js';

const moduleUrl = new URL('../../resources/js/health-data/measurement-timestamp.js', import.meta.url).href;
const localParts = { year: 2026, month: 1, day: 15, hour: 9, minute: 30, second: 12 };
const wallTimeMilliseconds = Date.UTC(2026, 0, 15, 9, 30, 12);

function assertConversionError(callback, code) {
    assert.throws(callback, (error) => error instanceof MeasurementDateTimeError && error.code === code);
}

test('converts a representative Asia/Aden local time into the existing request fields', () => {
    assert.deepEqual(convertAdenLocalDateTime('2026-01-15T09:30:12'), {
        measured_at: '2026-01-15T09:30:12+03:00',
        measured_at_timezone: 'Asia/Aden',
    });
});

test('preserves supplied seconds in the serialized timestamp', () => {
    assert.equal(convertAdenLocalDateTime('2026-06-03T18:07:49').measured_at, '2026-06-03T18:07:49+03:00');
});

test('defaults missing seconds to 00', () => {
    assert.equal(convertAdenLocalDateTime('2026-01-15T09:30').measured_at, '2026-01-15T09:30:00+03:00');
});

test('rejects invalid calendar dates and local years below the resolver minimum', () => {
    assertConversionError(() => convertAdenLocalDateTime('2026-02-30T09:30'), 'INVALID_CALENDAR_DATE');
    assertConversionError(() => convertAdenLocalDateTime('2026-13-01T09:30'), 'INVALID_CALENDAR_DATE');
    assertConversionError(() => convertAdenLocalDateTime('0999-12-31T23:59:59'), 'INVALID_CALENDAR_DATE');
});

test('rejects invalid time components', () => {
    assertConversionError(() => convertAdenLocalDateTime('2026-01-15T24:00'), 'INVALID_TIME');
    assertConversionError(() => convertAdenLocalDateTime('2026-01-15T09:60'), 'INVALID_TIME');
    assertConversionError(() => convertAdenLocalDateTime('2026-01-15T09:30:60'), 'INVALID_TIME');
});

test('distinguishes empty and malformed input', () => {
    assertConversionError(() => convertAdenLocalDateTime(''), 'EMPTY_INPUT');
    assertConversionError(() => convertAdenLocalDateTime('   '), 'EMPTY_INPUT');
    assertConversionError(() => convertAdenLocalDateTime('2026-01-15 09:30:00'), 'MALFORMED_INPUT');
    assertConversionError(() => convertAdenLocalDateTime('2026-01-15T09:30:00.123'), 'MALFORMED_INPUT');
});

test('conversion is independent of the process default timezone', () => {
    const script = `import { convertAdenLocalDateTime } from ${JSON.stringify(moduleUrl)}; console.log(JSON.stringify(convertAdenLocalDateTime('2026-01-15T09:30:12')));`;
    const results = ['UTC', 'Pacific/Honolulu'].map((timezone) => {
        const result = spawnSync(process.execPath, ['--input-type=module', '-e', script], {
            cwd: process.cwd(),
            encoding: 'utf8',
            env: { ...process.env, TZ: timezone },
        });
        assert.equal(result.status, 0, result.stderr);

        return result.stdout.trim();
    });

    assert.equal(results[0], results[1]);
    assert.deepEqual(JSON.parse(results[0]), {
        measured_at: '2026-01-15T09:30:12+03:00',
        measured_at_timezone: 'Asia/Aden',
    });
});

test('candidate matching rejects zero exact round-trip matches', () => {
    assertConversionError(() => resolveUniqueLocalTimeCandidate(
        localParts,
        [10_800],
        () => ({ ...localParts, second: localParts.second + 1 }),
    ), 'NONEXISTENT_LOCAL_TIME');
});

test('candidate matching accepts exactly one exact round-trip match', () => {
    const match = resolveUniqueLocalTimeCandidate(localParts, [10_800, 7_200], (instant) => (
        instant.getTime() === wallTimeMilliseconds - 10_800_000
            ? { ...localParts }
            : { ...localParts, minute: localParts.minute + 1 }
    ));

    assert.deepEqual(match, {
        instantMilliseconds: wallTimeMilliseconds - 10_800_000,
        offsetSeconds: 10_800,
    });
});

test('candidate matching rejects multiple exact round-trip matches', () => {
    assertConversionError(() => resolveUniqueLocalTimeCandidate(
        localParts,
        [10_800, 7_200],
        () => ({ ...localParts }),
    ), 'AMBIGUOUS_LOCAL_TIME');
});

test('candidate matching requires every local date and time component to round-trip exactly', () => {
    for (const component of ['year', 'month', 'day', 'hour', 'minute', 'second']) {
        assertConversionError(() => resolveUniqueLocalTimeCandidate(
            localParts,
            [10_800],
            () => ({ ...localParts, [component]: localParts[component] + 1 }),
        ), 'NONEXISTENT_LOCAL_TIME');
    }
});

test('rejects invalid Date candidates and invalid offset fixtures', () => {
    assertConversionError(() => resolveUniqueLocalTimeCandidate(
        localParts,
        [Number.MAX_SAFE_INTEGER],
        () => ({ ...localParts }),
    ), 'INVALID_INSTANT');
    assertConversionError(() => resolveUniqueLocalTimeCandidate(localParts, [1.5], () => ({ ...localParts })), 'INVALID_OFFSET');
});

test('rejects local minimum that converts before the supported UTC year range', () => {
    assertConversionError(() => convertAdenLocalDateTime('1000-01-01T00:00:00'), 'UTC_RANGE');
});

test('accepts the maximum local year when the resulting UTC instant is in range', () => {
    assert.deepEqual(convertAdenLocalDateTime('9999-12-31T23:59:59'), {
        measured_at: '9999-12-31T23:59:59+03:00',
        measured_at_timezone: 'Asia/Aden',
    });
});

test('uses bounded Intl offset discovery rather than exhaustive minute-offset scanning', () => {
    const originalDateTimeFormat = Intl.DateTimeFormat;
    let formatCalls = 0;
    Intl.DateTimeFormat = class {
        constructor(...args) {
            const formatter = new originalDateTimeFormat(...args);
            return {
                formatToParts(date) {
                    formatCalls++;
                    return formatter.formatToParts(date);
                },
            };
        }
    };

    try {
        convertAdenLocalDateTime('2026-01-15T09:30:12');
    } finally {
        Intl.DateTimeFormat = originalDateTimeFormat;
    }

    assert.ok(formatCalls < 100, `Expected fewer than 100 Intl calls, got ${formatCalls}`);
});

test('reports unavailable Intl timezone support without falling back', () => {
    const originalDateTimeFormat = Intl.DateTimeFormat;
    Intl.DateTimeFormat = class {
        constructor() {
            throw new RangeError('unsupported timezone');
        }
    };

    try {
        assertConversionError(() => convertAdenLocalDateTime('2026-01-15T09:30'), 'TIMEZONE_UNAVAILABLE');
    } finally {
        Intl.DateTimeFormat = originalDateTimeFormat;
    }
});
