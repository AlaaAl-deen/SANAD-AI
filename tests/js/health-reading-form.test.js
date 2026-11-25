import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import {
    adenInstantToLocalDateTime,
    initializeHealthReadingTimestampForms,
} from '../../resources/js/health-data/reading-form.js';
import {
    formatUtcDatabaseDateTime,
    utcDatabaseDateTimeToAdenLocalDateTime,
} from '../../resources/js/health-data/timestamp-display.js';

class FakeElement {
    constructor(value = '') {
        this.value = value;
        this.textContent = '';
        this.hidden = false;
        this.disabled = false;
        this.dataset = {};
        this.attributes = new Map();
        this.listeners = new Map();
        this.focused = false;
        this.name = '';
        this.type = 'text';
        this.elements = [];
    }

    addEventListener(type, listener) {
        this.listeners.set(type, listener);
    }

    setAttribute(name, value) {
        this.attributes.set(name, value);
    }

    removeAttribute(name) {
        this.attributes.delete(name);
    }

    focus() {
        this.focused = true;
    }

    dispatch(type, event = {}) {
        this.listeners.get(type)?.(event);
        return event;
    }
}

function makeForm(oldTimestamp = '', { correction = false, currentUtc = '' } = {}) {
    const local = new FakeElement();
    local.type = 'datetime-local';
    local.dataset.currentUtc = currentUtc;
    const timestamp = new FakeElement(oldTimestamp);
    timestamp.name = 'measured_at';
    timestamp.type = 'hidden';
    const timezone = new FakeElement();
    timezone.name = 'measured_at_timezone';
    timezone.type = 'hidden';
    const error = new FakeElement();
    error.id = 'measured-at-error';
    const button = new FakeElement();
    const editToggle = new FakeElement();
    editToggle.checked = false;
    const timestampFieldset = new FakeElement();
    timestampFieldset.disabled = correction;
    timestamp.fieldset = timestampFieldset;
    timezone.fieldset = timestampFieldset;
    const fields = new Map([
        ['[data-measured-at-local]', local],
        ['[data-measured-at-value]', timestamp],
        ['[data-measured-at-timezone]', timezone],
        ['[data-measured-at-error]', error],
        ['button[type="submit"]', button],
        ['[data-timestamp-edit-toggle]', correction ? editToggle : null],
    ]);
    const form = new FakeElement();
    if (correction) form.dataset.healthReadingCorrection = 'true';
    form.querySelector = (selector) => fields.get(selector) ?? null;
    form.elements = [local, timestamp, timezone];
    return { form, local, timestamp, timezone, error, button, editToggle, timestampFieldset };
}

function initialize(elements) {
    initializeHealthReadingTimestampForms({ querySelectorAll: () => [elements.form] });
}

test('both creation forms render a nameless datetime-local control and hidden fixed request fields', () => {
    const blade = readFileSync(new URL('../../app/Modules/HealthData/Resources/views/index.blade.php', import.meta.url), 'utf8');
    const pressure = blade.split("route('health-data.pressure.store'")[1].split('</form>')[0];
    const glucose = blade.split("route('health-data.glucose.store'")[1].split('</form>')[0];

    for (const form of [pressure, glucose]) {
        assert.match(form, /data-health-reading-create/);
        assert.match(form, /data-measured-at-local type="datetime-local" step="1"/);
        assert.doesNotMatch(form, /data-measured-at-local[^>]*\bname=/);
        assert.match(form, /type="hidden" name="measured_at"/);
        assert.match(form, /type="hidden" name="measured_at_timezone" data-measured-at-timezone value="Asia\/Aden"/);
        assert.doesNotMatch(form, /<select[^>]*name="measured_at_timezone"/);
        assert.match(form, /التوقيت المحلي لعدن/);
    }
});

test('valid local input fills existing request fields and leaves normal form submission enabled', () => {
    const elements = makeForm();
    initialize(elements);
    elements.local.value = '2026-01-15T09:30:12';
    let prevented = false;
    elements.form.dispatch('submit', { preventDefault: () => { prevented = true; } });

    assert.equal(prevented, false);
    assert.equal(elements.timestamp.value, '2026-01-15T09:30:12+03:00');
    assert.equal(elements.timezone.value, 'Asia/Aden');
    assert.equal(elements.button.disabled, true);
    assert.equal(elements.error.hidden, true);

    const submittedData = new URLSearchParams(
        elements.form.elements
            .filter((control) => control.name && !control.disabled)
            .map((control) => [control.name, control.value]),
    );
    assert.deepEqual([...submittedData.entries()], [
        ['measured_at', '2026-01-15T09:30:12+03:00'],
        ['measured_at_timezone', 'Asia/Aden'],
    ]);
    assert.equal(submittedData.has('datetime-local'), false);
});

test('invalid or ambiguous local values prevent submission and show an accessible Arabic error', () => {
    for (const value of ['', '2026-02-30T09:30', '2026-01-15T24:00']) {
        const elements = makeForm();
        initialize(elements);
        elements.local.value = value;
        let prevented = false;
        elements.form.dispatch('submit', { preventDefault: () => { prevented = true; } });

        assert.equal(prevented, true);
        assert.equal(elements.error.hidden, false);
        assert.match(elements.error.textContent, /[؀-ۿ]/);
        assert.equal(elements.local.attributes.get('aria-invalid'), 'true');
        assert.equal(elements.local.attributes.get('aria-describedby'), 'measured-at-error');
        assert.equal(elements.local.focused, true);
        assert.equal(elements.button.disabled, false);
    }

    const elements = makeForm();
    initializeHealthReadingTimestampForms(
        { querySelectorAll: () => [elements.form] },
        () => { throw Object.assign(new Error('ambiguous'), { code: 'AMBIGUOUS_LOCAL_TIME' }); },
    );
    elements.local.value = '2026-01-15T09:30';
    let prevented = false;
    elements.form.dispatch('submit', { preventDefault: () => { prevented = true; } });
    assert.equal(prevented, true);
    assert.match(elements.error.textContent, /غير محدد بشكل فريد/);
});

test('editing the value clears the client validation message', () => {
    const elements = makeForm();
    initialize(elements);
    elements.local.value = 'invalid';
    elements.form.dispatch('submit', { preventDefault() {} });
    elements.local.value = '2026-01-15T09:30';
    elements.local.dispatch('input');

    assert.equal(elements.error.hidden, true);
    assert.equal(elements.error.textContent, '');
    assert.equal(elements.local.attributes.has('aria-invalid'), false);
});

test('a still-invalid edited value does not clear an existing validation message', () => {
    const elements = makeForm();
    initialize(elements);
    elements.local.value = 'invalid';
    elements.form.dispatch('submit', { preventDefault() {} });
    const originalMessage = elements.error.textContent;
    elements.local.value = '2026-02-30T09:30';
    elements.local.dispatch('input');

    assert.equal(elements.error.hidden, false);
    assert.equal(elements.error.textContent, originalMessage);
});

test('a repeated submit is blocked after conversion begins', () => {
    const elements = makeForm();
    initialize(elements);
    elements.local.value = '2026-01-15T09:30';
    elements.form.dispatch('submit', { preventDefault() {} });
    let prevented = false;
    elements.form.dispatch('submit', { preventDefault: () => { prevented = true; } });

    assert.equal(prevented, true);
});

test('validation redirect restores an explicit-offset instant as Aden local time', () => {
    const elements = makeForm('2026-01-15T06:30:12Z');
    initialize(elements);

    assert.equal(elements.local.value, '2026-01-15T09:30:12');
    assert.equal(elements.timezone.value, 'Asia/Aden');
});

test('old input without an explicit offset is not interpreted as a browser-local instant', () => {
    assert.equal(adenInstantToLocalDateTime('2026-01-15T06:30:12'), null);
    const elements = makeForm('2026-01-15 06:30:12');
    initialize(elements);
    assert.equal(elements.local.value, '');
});

test('correction form preserves the resolved-only gate and existing named hidden fields', () => {
    const blade = readFileSync(new URL('../../app/Modules/HealthData/Resources/views/show.blade.php', import.meta.url), 'utf8');
    assert.match(blade, /@if \(\$canEditTimestamp\)/);
    assert.match(blade, /data-health-reading-correction/);
    assert.match(blade, /data-measured-at-local data-current-utc=/);
    assert.match(blade, /id="correct-measured-at" data-measured-at-local data-current-utc=.{0,150}type="datetime-local"/);
    assert.doesNotMatch(blade, /data-measured-at-local[^>]*\bname=/);
    assert.match(blade, /type="hidden" name="measured_at"/);
    assert.match(blade, /type="hidden" name="measured_at_timezone" data-measured-at-timezone value="Asia\/Aden"/);
    assert.doesNotMatch(blade, /<select[^>]*name="measured_at_timezone"/);
});

test('valid timestamp correction submits converted request fields only when editing is enabled', () => {
    const elements = makeForm('', { correction: true, currentUtc: '2026-01-15 06:30:00' });
    initialize(elements);
    assert.equal(elements.local.value, '2026-01-15T09:30:00');
    elements.editToggle.checked = true;
    elements.timestampFieldset.disabled = false;
    elements.local.value = '2026-01-16T10:15:30';
    let prevented = false;
    elements.form.dispatch('submit', { preventDefault: () => { prevented = true; } });

    assert.equal(prevented, false);
    assert.equal(elements.timestamp.value, '2026-01-16T10:15:30+03:00');
    assert.equal(elements.timezone.value, 'Asia/Aden');
    const submittedData = new URLSearchParams(
        elements.form.elements
            .filter((control) => control.name && !control.disabled && !control.fieldset?.disabled)
            .map((control) => [control.name, control.value]),
    );
    assert.deepEqual([...submittedData.entries()], [
        ['measured_at', '2026-01-16T10:15:30+03:00'],
        ['measured_at_timezone', 'Asia/Aden'],
    ]);
});

test('unchecked timestamp correction leaves the existing correction submission unchanged', () => {
    const elements = makeForm('', { correction: true, currentUtc: '2026-01-15 06:30:00' });
    initialize(elements);
    elements.local.value = '2026-01-16T10:15:30';
    let prevented = false;
    elements.form.dispatch('submit', { preventDefault: () => { prevented = true; } });
    const submittedData = new URLSearchParams(
        elements.form.elements
            .filter((control) => control.name && !control.disabled && !control.fieldset?.disabled)
            .map((control) => [control.name, control.value]),
    );

    assert.equal(prevented, false);
    assert.equal(submittedData.has('measured_at'), false);
    assert.equal(submittedData.has('measured_at_timezone'), false);
});

test('invalid timestamp correction prevents submission and reports the Arabic error', () => {
    const elements = makeForm('', { correction: true, currentUtc: '2026-01-15 06:30:00' });
    initialize(elements);
    elements.editToggle.checked = true;
    elements.local.value = '2026-02-30T10:15';
    let prevented = false;
    elements.form.dispatch('submit', { preventDefault: () => { prevented = true; } });

    assert.equal(prevented, true);
    assert.match(elements.error.textContent, /تاريخ/);
});

test('correction validation redirect restores the explicit-offset old timestamp in Aden time', () => {
    const elements = makeForm('2026-01-15T06:30:12Z', { correction: true, currentUtc: '2025-12-31 00:00:00' });
    initialize(elements);

    assert.equal(elements.local.value, '2026-01-15T09:30:12');
});

test('existing UTC DATETIME values convert across UTC midnight for Aden display', () => {
    assert.equal(utcDatabaseDateTimeToAdenLocalDateTime('2026-01-01 22:30:00'), '2026-01-02T01:30:00');
    assert.equal(utcDatabaseDateTimeToAdenLocalDateTime('2026-01-01T22:30:00'), '2026-01-02T01:30:00');
    const formatted = formatUtcDatabaseDateTime('2026-01-01 22:30:00');
    assert.equal(typeof formatted, 'string');
    assert.notEqual(formatted, '2026-01-01 22:30:00');
    assert.match(formatted, /2 يناير 2026/);
    assert.match(formatted, /01:30:00/);
    assert.equal(utcDatabaseDateTimeToAdenLocalDateTime('2026-02-30 22:30:00'), null);
});

test('detail, history, and recent reading timestamps are marked for centralized Aden display', () => {
    const paths = [
        '../../app/Modules/HealthData/Resources/views/show.blade.php',
        '../../app/Modules/HealthData/Resources/views/history.blade.php',
        '../../app/Modules/HealthData/Resources/views/index.blade.php',
    ];
    for (const path of paths) {
        const blade = readFileSync(new URL(path, import.meta.url), 'utf8');
        assert.match(blade, /data-health-utc-timestamp data-utc-value=/);
        assert.match(blade, /timestamp_status[^\n]*resolved/);
    }
});
