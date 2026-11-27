import assert from 'node:assert/strict';
import { createHash, webcrypto } from 'node:crypto';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import {
    buildAnalyticsPayload,
    getAnalyticsUiState,
    initializeAnalyticsControls,
    validateCompositeAnalyticsResponse,
    validateAnalyticsResponse,
} from '../../resources/js/intelligence/analytics-controls.js';

// The browser diagnostics are intentionally metadata-only; keep normal test
// output quiet and let the dedicated diagnostic test capture its event.
console.info = () => {};

class FakeElement {
    constructor(value = '', tagName = 'div') {
        this.value = value;
        this.tagName = tagName;
        this.hidden = false;
        this.disabled = false;
        this.checked = false;
        this.required = false;
        this._textContent = '';
        this.dataset = {};
        this.attributes = new Map();
        this.listeners = new Map();
        this.children = [];
    }

    addEventListener(type, callback) {
        const handlers = this.listeners.get(type) ?? [];
        handlers.push(callback);
        this.listeners.set(type, handlers);
    }

    setAttribute(name, value) { this.attributes.set(name, value); }
    removeAttribute(name) { this.attributes.delete(name); }
    focus() { this.focused = true; }
    append(child) { this.children.push(child); }
    replaceChildren(...children) { this.children = children; }
    get childElementCount() { return this.children.length; }
    set textContent(value) { this._textContent = String(value); this.children = []; }
    get textContent() { return this._textContent + this.children.map((child) => child.textContent).join(''); }

    async click() {
        let result;
        for (const handler of this.listeners.get('click') ?? []) {
            result = handler({ preventDefault() { this.defaultPrevented = true; } });
        }
        return result;
    }

    async change(type = 'change') {
        for (const handler of this.listeners.get(type) ?? []) await handler();
    }
}

function fixture(httpClient = { post: async () => ({ data: compositeResponseFixture() }) }) {
    const period = new FakeElement('7d');
    const customRange = new FakeElement();
    const timezone = new FakeElement('');
    const startDate = new FakeElement('');
    const endDate = new FakeElement('');
    const comparison = new FakeElement();
    const submit = new FakeElement();
    const status = new FakeElement();
    const selectionError = new FakeElement();
    const loadingLabel = new FakeElement();
    const readyLabel = new FakeElement();
    const initialEmpty = new FakeElement();
    const results = new FakeElement();
    results.hidden = true;
    const smartSummaryEmpty = new FakeElement();
    const smartSummaryLoading = new FakeElement();
    smartSummaryLoading.hidden = true;
    const smartSummaryError = new FakeElement();
    smartSummaryError.textContent = 'تعذر إعداد الملخص الذكي حالياً. يرجى المحاولة لاحقاً.';
    smartSummaryError.hidden = true;
    const smartSummaryCompleted = new FakeElement();
    smartSummaryCompleted.hidden = true;
    const smartSummaryExplanation = new FakeElement();
    const smartSummaryReferences = new FakeElement();
    smartSummaryReferences.hidden = true;
    const smartSummaryFacts = new FakeElement('', 'ul');
    const metricKeys = [
        'summary.blood_pressure', 'summary.blood_glucose', 'blood_pressure.reading_count',
        ...['systolic', 'diastolic', 'pulse'].flatMap((metric) => ['mean', 'minimum', 'maximum'].map((field) => `blood_pressure.${metric}.${field}`)),
        'blood_pressure.systolic.unit', 'blood_pressure.diastolic.unit',
        'blood_glucose.reading_count', ...['mean', 'minimum', 'maximum'].map((field) => `blood_glucose.${field}`),
        'blood_glucose.unit',
        ...['fasting', 'after_meal', 'random', 'unspecified'].flatMap((context) => [
            `blood_glucose.by_context.${context}.reading_count`,
            ...['mean', 'minimum', 'maximum'].map((field) => `blood_glucose.by_context.${context}.${field}`),
        ]),
    ];
    const metricSlots = metricKeys.map((key) => {
        const slot = new FakeElement();
        slot.dataset.analyticsMetric = key;
        return slot;
    });
    const chartSvgs = Object.fromEntries(['blood_pressure', 'blood_glucose'].map((key) => {
        const svg = new FakeElement('', 'svg');
        svg.setAttribute('hidden', '');
        return [key, svg];
    }));
    const chartEmpty = Object.fromEntries(['blood_pressure', 'blood_glucose'].map((key) => [key, new FakeElement()]));
    const chartTables = Object.fromEntries(['blood_pressure', 'blood_glucose'].map((key) => [key, new FakeElement('tbody')]));
    const trends = new FakeElement();
    const qualityOverview = new FakeElement();
    const qualityDetails = new FakeElement();
    const options = ['7d', '30d', '90d', 'custom'].map((value) => {
        const option = new FakeElement();
        option.dataset.analyticsPeriodOption = value;
        return option;
    });
    const elements = new Map([
        ['[data-analytics-period]', period],
        ['[data-analytics-custom-range]', customRange],
        ['[data-analytics-timezone-value]', timezone],
        ['[data-analytics-start-date]', startDate],
        ['[data-analytics-end-date]', endDate],
        ['[name="include_comparison"]', comparison],
        ['[data-analytics-submit]', submit],
        ['[data-analytics-request-status]', status],
        ['[data-analytics-selection-error]', selectionError],
        ['[data-analytics-button-loading]', loadingLabel],
        ['[data-analytics-button-ready]', readyLabel],
        ['[data-analytics-initial-empty]', initialEmpty],
        ['[data-analytics-results]', results],
        ['[data-smart-summary-empty]', smartSummaryEmpty],
        ['[data-smart-summary-loading]', smartSummaryLoading],
        ['[data-smart-summary-error]', smartSummaryError],
        ['[data-smart-summary-completed]', smartSummaryCompleted],
        ['[data-smart-summary-explanation]', smartSummaryExplanation],
        ['[data-smart-summary-references]', smartSummaryReferences],
        ['[data-smart-summary-facts]', smartSummaryFacts],
        ['[data-analytics-chart="blood_pressure"]', chartSvgs.blood_pressure],
        ['[data-analytics-chart="blood_glucose"]', chartSvgs.blood_glucose],
        ['[data-analytics-chart-empty="blood_pressure"]', chartEmpty.blood_pressure],
        ['[data-analytics-chart-empty="blood_glucose"]', chartEmpty.blood_glucose],
        ['[data-analytics-chart-table="blood_pressure"]', chartTables.blood_pressure],
        ['[data-analytics-chart-table="blood_glucose"]', chartTables.blood_glucose],
        ['[data-analytics-trends]', trends],
        ['[data-analytics-quality-overview]', qualityOverview],
        ['[data-analytics-quality-details]', qualityDetails],
    ]);
    const section = {
        dataset: { analyticsEndpoint: '/api/v1/patient-profiles/77/analytics/report' },
        attributes: new Map(),
        querySelector: (selector) => elements.get(selector) ?? null,
        querySelectorAll: (selector) => selector === '[data-analytics-period-option]' ? options
            : selector === '[data-analytics-metric]' ? metricSlots : [],
        setAttribute(name, value) { this.attributes.set(name, value); },
    };
    const root = { querySelectorAll: (selector) => selector === '[data-analytics-controls]' ? [section] : [] };
    const documentObject = {
        createElement: (tag) => new FakeElement('', tag),
        createElementNS: (_namespace, tag) => new FakeElement('', tag),
    };
    const compositeHttpClient = {
        post: async (...args) => {
            const result = await httpClient.post(...args);
            // Existing analytics-rendering tests use AI-03 fixtures; model their composite envelope here.
            if (result?.data?.contract_version === '1') {
                return { ...result, data: compositeResponseFixture(result.data) };
            }
            return result;
        },
    };
    initializeAnalyticsControls(root, { httpClient: compositeHttpClient, documentObject });
    return { root, section, elements, period, customRange, timezone, startDate, endDate,
        comparison, submit, status, selectionError, loadingLabel, readyLabel, initialEmpty, results,
        smartSummaryEmpty, smartSummaryLoading, smartSummaryError, smartSummaryCompleted,
        smartSummaryExplanation, smartSummaryReferences, smartSummaryFacts,
        metricSlots, options, chartSvgs, chartEmpty, chartTables, trends, qualityOverview, qualityDetails, httpClient };
}

function responseFixture(overrides = {}) {
    const statistic = { reading_count: 2, mean: '121.00', minimum: 118, maximum: 124 };
    const glucoseStatistic = { reading_count: 1, mean: '6.38', minimum: '5.83', maximum: '6.94' };
    const trend = { status: 'not_requested', delta: null, percent_delta: null, direction: null };
    const counts = { current: { blood_pressure: 0, blood_glucose: 0 }, comparison: { blood_pressure: 0, blood_glucose: 0 } };
    const qualityCounts = () => structuredClone(counts);
    return {
        contract_version: '1', algorithm_version: '1.0.0',
        request_id: 'd32cc520-2f52-47b4-bc95-7f4589a3f421',
        status: 'insufficient_data',
        analysis: {
            period: '7d', timezone: 'Asia/Aden', as_of: '2026-11-25T12:00:00.000000Z',
            current_window: { start_utc: '2026-11-18T00:00:00Z', end_utc: '2026-11-25T12:00:00Z' },
            comparison_window: null,
        },
        summary: { blood_pressure: 'complete', blood_glucose: 'complete' },
        metrics: {
            blood_pressure: { reading_count: 2, unit: 'mmHg', systolic: structuredClone(statistic), diastolic: { ...structuredClone(statistic), mean: '79.00', minimum: 76, maximum: 82 }, pulse: { ...structuredClone(statistic), reading_count: 1, mean: '75.00', minimum: 75, maximum: 75 } },
            blood_glucose: { reading_count: 2, unit: 'mmol/L', mean: '6.38', minimum: '5.83', maximum: '6.94',
                by_context: { fasting: structuredClone(glucoseStatistic), after_meal: { ...structuredClone(glucoseStatistic), reading_count: 0, mean: null, minimum: null, maximum: null }, random: { ...structuredClone(glucoseStatistic), reading_count: 0, mean: null, minimum: null, maximum: null }, unspecified: { ...structuredClone(glucoseStatistic), reading_count: 0, mean: null, minimum: null, maximum: null } } },
        },
        time_series: {
            blood_pressure: [
                { date: '2026-11-22', reading_count: 1, systolic_mean: '121.00', diastolic_mean: '79.00', coverage: 'complete_day' },
            ],
            blood_glucose: [
                { date: '2026-11-22', reading_count: 1, mean: '6.38', coverage: 'complete_day' },
            ],
        },
        trends: { systolic: structuredClone(trend), diastolic: structuredClone(trend), pulse: structuredClone(trend), blood_glucose: structuredClone(trend) },
        data_quality: {
            received: qualityCounts(), included: qualityCounts(),
            excluded: { current: { blood_pressure: { after_as_of: 0, outside_window: 0 }, blood_glucose: { after_as_of: 0, outside_window: 0 } }, comparison: { blood_pressure: { after_as_of: 0, outside_window: 0 }, blood_glucose: { after_as_of: 0, outside_window: 0 } } },
            duplicate_timestamp_groups: qualityCounts(), duplicate_excess_readings: qualityCounts(),
            null_pulse_count: { current: 0, comparison: 0 }, incomplete_current_day: null,
            day_coverage: { current: { blood_pressure: { fully_missing_days: [], partial_coverage_days: [] }, blood_glucose: { fully_missing_days: [], partial_coverage_days: [] } }, comparison: { blood_pressure: { fully_missing_days: [], partial_coverage_days: [] }, blood_glucose: { fully_missing_days: [], partial_coverage_days: [] } } },
            warnings: [],
        },
        limitations: [],
        ...overrides,
    };
}

function assistantSummaryFixture(overrides = {}) {
    return {
        request_id: 'd32cc520-2f52-47b4-bc95-7f4589a3f421',
        status: 'completed', language: 'ar',
        facts: [{
            fact_id: 'f_1234abcd', fact_type: 'reading_count',
            value: { kind: 'count', metric: 'bp_reading_count', value: 2 }, unit: null,
        }],
        explanation: 'ملخص تجريبي.', referenced_fact_ids: ['f_1234abcd'], error_category: null,
        ...overrides,
    };
}

function compositeResponseFixture(analytics = responseFixture(), assistantSummary = assistantSummaryFixture()) {
    return { analytics, assistant_summary: assistantSummary };
}

function descendants(node, tagName) {
    return node.children.flatMap((child) => [
        ...(child.tagName === tagName ? [child] : []),
        ...descendants(child, tagName),
    ]);
}

test('preset request uses composite Laravel endpoint, POST, fixed timezone, boolean comparison, and no dates', async () => {
    let request;
    const view = fixture({ post: async (...args) => { request = args; return { data: responseFixture() }; } });
    view.comparison.checked = true;

    await view.submit.click();

    assert.equal(request[0], '/api/v1/patient-profiles/77/analytics/report');
    assert.equal(typeof request[1], 'object');
    assert.deepEqual(request[1], { period: '7d', timezone: 'Asia/Aden', include_comparison: true });
    assert.equal(typeof request[1].include_comparison, 'boolean');
    assert.equal(request[2].timeout, 30000);
    assert.equal(request[2].withCredentials, true);
    assert.equal(request[2].withXSRFToken, true);
});

test('patient workspace supplies the composite report route to the analytics controls', () => {
    const blade = readFileSync(new URL('../../resources/views/patient-workspace/show.blade.php', import.meta.url), 'utf8');
    assert.match(blade, /route\('api\.v1\.intelligence\.analytics\.report'/);
    assert.doesNotMatch(blade, /route\('api\.v1\.intelligence\.analytics\.analyze'/);
});

test('valid composite response renders only nested analytics through the existing pipeline', async () => {
    const analytics = responseFixture({ status: 'complete' });
    const composite = compositeResponseFixture(analytics, assistantSummaryFixture({ explanation: 'ignored by analytics UI' }));
    const view = fixture({ post: async () => ({ data: composite }) });

    await view.submit.click();

    assert.equal(validateCompositeAnalyticsResponse(composite, { period: '7d', timezone: 'Asia/Aden' }), analytics);
    assert.equal(getAnalyticsUiState(view.section).response, analytics);
    assert.equal(Object.hasOwn(getAnalyticsUiState(view.section).response, 'assistant_summary'), false);
    assert.equal(view.results.hidden, false);
    assert.equal(view.metricSlots.find((slot) => slot.dataset.analyticsMetric === 'blood_glucose.mean').textContent, '6.38');
});

test('completed summary renders Arabic paragraphs as safe text and clears the loading state', async () => {
    const explanation = 'السطر الأول.\n\nالسطر الثاني <img src=x onerror=alert(1)>.';
    const view = fixture({ post: async () => ({ data: compositeResponseFixture(responseFixture({ status: 'complete' }), assistantSummaryFixture({ explanation })) }) });
    const pending = view.submit.click();
    assert.equal(view.smartSummaryLoading.hidden, false);
    await pending;

    assert.equal(view.smartSummaryCompleted.hidden, false);
    assert.equal(view.smartSummaryError.hidden, true);
    assert.equal(view.smartSummaryLoading.hidden, true);
    assert.equal(view.smartSummaryExplanation.textContent, explanation);
    assert.equal(view.smartSummaryExplanation.children.length, 0);
    assert.equal(view.results.hidden, false);
});

test('only referenced facts are rendered and opaque fact IDs remain hidden', async () => {
    const referenced = {
        fact_id: 'f_1234abcd', fact_type: 'reading_count',
        value: { kind: 'count', metric: 'bp_reading_count', value: 2 }, unit: null,
    };
    const unreferenced = {
        fact_id: 'f_deadbeef', fact_type: 'statistic',
        value: { kind: 'statistic', metric: 'systolic', status: 'complete', reading_count: 2, mean: '120.00', minimum: '118', maximum: '122' }, unit: 'mmHg',
    };
    const summary = assistantSummaryFixture({ facts: [referenced, unreferenced], referenced_fact_ids: ['f_1234abcd'] });
    const view = fixture({ post: async () => ({ data: compositeResponseFixture(responseFixture({ status: 'complete' }), summary) }) });

    await view.submit.click();

    assert.equal(view.smartSummaryReferences.hidden, false);
    assert.equal(view.smartSummaryFacts.children.length, 1);
    assert.equal(view.smartSummaryFacts.textContent, 'عدد قراءات ضغط الدم: 2');
    assert.doesNotMatch(view.smartSummaryFacts.textContent, /الضغط الانقباضي|f_1234abcd|f_deadbeef/);
});

test('referenced statistic facts preserve backend values, metric label, and unit', async () => {
    const statistic = {
        fact_id: 'f_abc12345', fact_type: 'statistic', unit: 'mmHg',
        value: { kind: 'statistic', metric: 'systolic', status: 'complete', reading_count: 3, mean: '121.50', minimum: '118', maximum: '125' },
    };
    const summary = assistantSummaryFixture({ facts: [statistic], referenced_fact_ids: ['f_abc12345'] });
    const view = fixture({ post: async () => ({ data: compositeResponseFixture(responseFixture({ status: 'complete' }), summary) }) });

    await view.submit.click();

    assert.equal(view.smartSummaryFacts.children.length, 1);
    assert.match(view.smartSummaryFacts.textContent, /الضغط الانقباضي/);
    assert.match(view.smartSummaryFacts.textContent, /121\.50/);
    assert.match(view.smartSummaryFacts.textContent, /118/);
    assert.match(view.smartSummaryFacts.textContent, /125/);
    assert.match(view.smartSummaryFacts.textContent, /mmHg/);
    assert.doesNotMatch(view.smartSummaryFacts.textContent, /f_abc12345/);
});

test('completed explanation without references omits the references section', async () => {
    const summary = assistantSummaryFixture({ referenced_fact_ids: [] });
    const view = fixture({ post: async () => ({ data: compositeResponseFixture(responseFixture({ status: 'complete' }), summary) }) });

    await view.submit.click();

    assert.equal(view.smartSummaryCompleted.hidden, false);
    assert.equal(view.smartSummaryExplanation.textContent, 'ملخص تجريبي.');
    assert.equal(view.smartSummaryReferences.hidden, true);
    assert.equal(view.smartSummaryFacts.children.length, 0);
});

test('assistant-level error does not prevent valid analytics from rendering', async () => {
    const analytics = responseFixture({ status: 'complete' });
    const assistantError = assistantSummaryFixture({
        status: 'error', facts: [], explanation: null, referenced_fact_ids: [], error_category: 'disabled',
    });
    const view = fixture({ post: async () => ({ data: compositeResponseFixture(analytics, assistantError) }) });

    await view.submit.click();

    assert.equal(getAnalyticsUiState(view.section).phase, 'success');
    assert.equal(getAnalyticsUiState(view.section).response, analytics);
    assert.equal(view.results.hidden, false);
    assert.match(view.status.textContent, /اكتمل/);
    assert.equal(view.smartSummaryError.hidden, false);
    assert.match(view.smartSummaryError.textContent, /تعذر إعداد الملخص الذكي/);
    assert.doesNotMatch(view.smartSummaryError.textContent, /disabled|API|Gemini/);
});

test('Smart Summary diagnostics log only booleans and a hashed correlation token', async () => {
    const analytics = responseFixture({ status: 'complete' });
    const assistantError = assistantSummaryFixture({
        status: 'error', facts: [], explanation: null, referenced_fact_ids: [], error_category: 'unavailable',
    });
    const view = fixture({ post: async () => ({ data: compositeResponseFixture(analytics, assistantError) }) });
    const originalInfo = console.info;
    const originalCrypto = Object.getOwnPropertyDescriptor(globalThis, 'crypto');
    let diagnosticEvent;
    let diagnostic;

    Object.defineProperty(globalThis, 'crypto', { configurable: true, value: webcrypto });
    console.info = (event, metadata) => {
        if (event === 'intelligence.smart_summary.frontend_diagnostic') {
            diagnosticEvent = event;
            diagnostic = metadata;
        }
    };
    try {
        await view.submit.click();
    } finally {
        console.info = originalInfo;
        if (originalCrypto) Object.defineProperty(globalThis, 'crypto', originalCrypto);
        else delete globalThis.crypto;
    }

    assert.equal(diagnosticEvent, 'intelligence.smart_summary.frontend_diagnostic');
    assert.equal(diagnostic.correlation_id, createHash('sha256').update(analytics.request_id).digest('hex').slice(0, 16));
    assert.deepEqual({
        composite_analytics_response_valid: diagnostic.composite_analytics_response_valid,
        summary_status_completed: diagnostic.summary_status_completed,
        request_id_matches: diagnostic.request_id_matches,
        language_is_arabic: diagnostic.language_is_arabic,
        explanation_nonblank_within_bounds: diagnostic.explanation_nonblank_within_bounds,
        facts_array_valid: diagnostic.facts_array_valid,
        referenced_fact_ids_array_valid: diagnostic.referenced_fact_ids_array_valid,
        error_category_is_null: diagnostic.error_category_is_null,
        rendering_completed_without_exception: diagnostic.rendering_completed_without_exception,
    }, {
        composite_analytics_response_valid: true,
        summary_status_completed: false,
        request_id_matches: true,
        language_is_arabic: true,
        explanation_nonblank_within_bounds: false,
        facts_array_valid: true,
        referenced_fact_ids_array_valid: true,
        error_category_is_null: false,
        rendering_completed_without_exception: true,
    });
    assert.equal(Object.keys(diagnostic).length, 11);
    assert.doesNotMatch(JSON.stringify(diagnostic), /ملخص تجريبي|f_1234abcd|unavailable/);
});

test('unavailable assistant summary does not prevent valid analytics from rendering', async () => {
    const analytics = responseFixture({ status: 'complete' });
    const assistantUnavailable = assistantSummaryFixture({
        status: 'error', facts: [], explanation: null, referenced_fact_ids: [], error_category: 'unavailable',
    });
    const view = fixture({ post: async () => ({ data: compositeResponseFixture(analytics, assistantUnavailable) }) });

    await view.submit.click();

    assert.equal(getAnalyticsUiState(view.section).phase, 'success');
    assert.equal(getAnalyticsUiState(view.section).response, analytics);
    assert.equal(view.results.hidden, false);
    assert.equal(view.smartSummaryError.hidden, false);
});

test('missing assistant summary leaves valid analytics visible and shows unavailable state', async () => {
    const analytics = responseFixture({ status: 'complete' });
    const view = fixture({ post: async () => ({ data: { analytics } }) });

    await view.submit.click();

    assert.equal(getAnalyticsUiState(view.section).phase, 'success');
    assert.equal(getAnalyticsUiState(view.section).response, analytics);
    assert.equal(view.results.hidden, false);
    assert.equal(view.smartSummaryError.hidden, false);
});

test('empty or malformed completed explanation shows unavailable without affecting analytics', async (t) => {
    for (const explanation of ['', '   ', null, 42]) {
        await t.test(String(explanation), async () => {
            const summary = assistantSummaryFixture({ explanation });
            const view = fixture({ post: async () => ({ data: compositeResponseFixture(responseFixture({ status: 'complete' }), summary) }) });

            await view.submit.click();

            assert.equal(getAnalyticsUiState(view.section).phase, 'success');
            assert.equal(view.results.hidden, false);
            assert.equal(view.smartSummaryError.hidden, false);
            assert.equal(view.smartSummaryCompleted.hidden, true);
        });
    }
});

test('invalid or unknown fact references are ignored safely', async () => {
    const summary = assistantSummaryFixture({ referenced_fact_ids: ['bad-id', 'f_ffffffff'] });
    const view = fixture({ post: async () => ({ data: compositeResponseFixture(responseFixture({ status: 'complete' }), summary) }) });

    await view.submit.click();

    assert.equal(getAnalyticsUiState(view.section).phase, 'success');
    assert.equal(view.smartSummaryCompleted.hidden, false);
    assert.equal(view.smartSummaryExplanation.textContent, 'ملخص تجريبي.');
    assert.equal(view.smartSummaryReferences.hidden, true);
    assert.equal(view.smartSummaryFacts.children.length, 0);
});

test('Smart Summary rendering failure cannot remove successfully rendered analytics', async () => {
    const view = fixture();
    Object.defineProperty(view.smartSummaryExplanation, 'textContent', {
        configurable: true,
        set() { throw new Error('synthetic summary DOM failure'); },
        get() { return ''; },
    });

    await view.submit.click();

    assert.equal(getAnalyticsUiState(view.section).phase, 'success');
    assert.equal(view.results.hidden, false);
    assert.equal(view.metricSlots.find((slot) => slot.dataset.analyticsMetric === 'blood_glucose.mean').textContent, '6.38');
    assert.equal(view.smartSummaryError.hidden, false);
});

test('malformed composite response missing analytics uses the safe analytics error state', async () => {
    const view = fixture({ post: async () => ({ data: { assistant_summary: assistantSummaryFixture() } }) });

    await view.submit.click();

    assert.equal(getAnalyticsUiState(view.section).phase, 'error');
    assert.equal(view.results.hidden, true);
    assert.match(view.status.textContent, /تعذر إكمال التحليل/);
});

test('invalid nested analytics payload uses the safe analytics error state', async () => {
    const view = fixture({ post: async () => ({
        data: compositeResponseFixture({ ...responseFixture(), status: 'invented' }),
    }) });

    await view.submit.click();

    assert.equal(getAnalyticsUiState(view.section).phase, 'error');
    assert.equal(view.results.hidden, true);
    assert.match(view.status.textContent, /تعذر إكمال التحليل/);
});

test('period controls map to the supported values and custom dates are sent only for custom', () => {
    assert.deepEqual(buildAnalyticsPayload({ period: '90d', startDate: '2026-11-01', endDate: '2026-11-02' }), {
        period: '90d', timezone: 'Asia/Aden', include_comparison: false,
    });
    assert.deepEqual(buildAnalyticsPayload({ period: 'custom', startDate: '2026-11-01', endDate: '2026-11-02', includeComparison: true }), {
        period: 'custom', timezone: 'Asia/Aden', include_comparison: true,
        start_date: '2026-11-01', end_date: '2026-11-02',
    });
});

test('invalid custom dates and reversed ranges prevent submission', async () => {
    let called = false;
    const view = fixture({ post: async () => { called = true; } });
    await view.options[3].click();
    assert.equal(view.submit.disabled, true);
    view.startDate.value = '2026-11-03';
    view.endDate.value = '2026-11-02';
    await view.endDate.change();
    assert.equal(view.submit.disabled, true);
    assert.match(view.selectionError.textContent, /البداية/);
    await view.submit.click();
    assert.equal(called, false);
    assert.equal(view.startDate.attributes.get('aria-invalid'), 'true');
    await view.options[0].click();
    assert.equal(view.selectionError.hidden, true);
    assert.equal(view.startDate.attributes.has('aria-invalid'), false);
});

test('loading prevents duplicate submissions and a valid response enters success state', async () => {
    let resolveRequest;
    let calls = 0;
    const view = fixture({ post: () => { calls += 1; return new Promise((resolve) => { resolveRequest = resolve; }); } });
    const first = view.submit.click();
    assert.equal(view.submit.disabled, true);
    assert.equal(view.loadingLabel.hidden, false);
    assert.equal(view.smartSummaryLoading.hidden, false);
    assert.equal(view.section.attributes.get('aria-busy'), 'true');
    await view.submit.click();
    assert.equal(calls, 1);
    resolveRequest({ data: responseFixture() });
    await first;
    assert.equal(getAnalyticsUiState(view.section).phase, 'success');
    assert.equal(getAnalyticsUiState(view.section).response.status, 'insufficient_data');
    assert.match(view.status.textContent, /اكتمل التحليل/);
    assert.equal(view.initialEmpty.hidden, true);
    assert.equal(view.results.hidden, false);
    assert.equal(view.smartSummaryLoading.hidden, true);
    assert.equal(view.smartSummaryCompleted.hidden, false);
});

test('renders blood pressure and glucose metrics from the validated response with units and precision intact', async () => {
    const view = fixture();
    await view.submit.click();
    const value = (key) => view.metricSlots.find((slot) => slot.dataset.analyticsMetric === key).textContent;

    assert.equal(value('blood_pressure.reading_count'), '2 قراءة');
    assert.equal(value('blood_pressure.systolic.mean'), '121.00');
    assert.equal(value('blood_pressure.systolic.unit'), 'mmHg');
    assert.equal(value('blood_pressure.systolic.minimum'), '118');
    assert.equal(value('blood_pressure.diastolic.mean'), '79.00');
    assert.equal(value('blood_pressure.pulse.mean'), '75.00');
    assert.equal(value('blood_glucose.reading_count'), '2 قراءة');
    assert.equal(value('blood_glucose.mean'), '6.38');
    assert.equal(value('blood_glucose.unit'), 'mmol/L');
    assert.equal(value('blood_glucose.minimum'), '5.83');
    assert.equal(value('blood_glucose.maximum'), '6.94');
    assert.equal(value('blood_glucose.by_context.fasting.mean'), '6.38');
    assert.equal(value('blood_glucose.by_context.after_meal.reading_count'), 'لا تتوفر بيانات');
    assert.equal(value('blood_glucose.by_context.after_meal.mean'), 'لا تتوفر بيانات');
});

test('summary statuses are rendered independently and null statistics show unavailable data', async () => {
    const response = responseFixture({
        summary: { blood_pressure: 'partial', blood_glucose: 'insufficient_data' },
        metrics: {
            ...responseFixture().metrics,
            blood_pressure: { ...responseFixture().metrics.blood_pressure, pulse: { reading_count: 0, mean: null, minimum: null, maximum: null } },
            blood_glucose: { reading_count: 0, unit: 'mmol/L', mean: null, minimum: null, maximum: null,
                by_context: Object.fromEntries(['fasting', 'after_meal', 'random', 'unspecified'].map((key) => [key, { reading_count: 0, mean: null, minimum: null, maximum: null }])) },
        },
    });
    const view = fixture({ post: async () => ({ data: response }) });
    await view.submit.click();
    const value = (key) => view.metricSlots.find((slot) => slot.dataset.analyticsMetric === key).textContent;

    assert.equal(value('summary.blood_pressure'), 'الملخص متاح، لكن بعض البيانات غير مكتملة.');
    assert.equal(value('summary.blood_glucose'), 'لا تتوفر بيانات كافية لعرض هذا المؤشر.');
    assert.equal(value('blood_pressure.pulse.mean'), 'لا تتوفر بيانات');
    assert.equal(value('blood_glucose.mean'), 'لا تتوفر بيانات');
    assert.equal(value('blood_glucose.by_context.fasting.reading_count'), 'لا تتوفر بيانات');
    assert.equal(value('blood_glucose.by_context.fasting.minimum'), 'لا تتوفر بيانات');
});

test('valid response with no readings in either category shows safe empty metrics and no charts', async () => {
    const emptyIntegerStatistic = () => ({ reading_count: 0, mean: null, minimum: null, maximum: null });
    const emptyGlucoseStatistic = () => ({ reading_count: 0, mean: null, minimum: null, maximum: null });
    const emptyResponse = responseFixture({
        status: 'insufficient_data',
        summary: { blood_pressure: 'insufficient_data', blood_glucose: 'insufficient_data' },
        metrics: {
            blood_pressure: { reading_count: 0, unit: 'mmHg', systolic: emptyIntegerStatistic(), diastolic: emptyIntegerStatistic(), pulse: emptyIntegerStatistic() },
            blood_glucose: { reading_count: 0, unit: 'mmol/L', mean: null, minimum: null, maximum: null,
                by_context: Object.fromEntries(['fasting', 'after_meal', 'random', 'unspecified'].map((key) => [key, emptyGlucoseStatistic()])) },
        },
        time_series: { blood_pressure: [], blood_glucose: [] },
        trends: Object.fromEntries(['systolic', 'diastolic', 'pulse', 'blood_glucose'].map((key) => [key,
            { status: 'insufficient_data', delta: null, percent_delta: null, direction: null }])),
        data_quality: {
            ...responseFixture().data_quality,
            received: { current: { blood_pressure: 0, blood_glucose: 0 }, comparison: { blood_pressure: 0, blood_glucose: 0 } },
            included: { current: { blood_pressure: 0, blood_glucose: 0 }, comparison: { blood_pressure: 0, blood_glucose: 0 } },
        },
    });
    const view = fixture({ post: async () => ({ data: emptyResponse }) });
    await view.submit.click();

    const value = (key) => view.metricSlots.find((slot) => slot.dataset.analyticsMetric === key).textContent;
    assert.equal(getAnalyticsUiState(view.section).phase, 'success');
    assert.equal(getAnalyticsUiState(view.section).response, emptyResponse);
    assert.equal(value('blood_pressure.reading_count'), '0 قراءة');
    assert.equal(value('blood_pressure.systolic.mean'), 'لا تتوفر بيانات');
    assert.equal(value('blood_pressure.diastolic.mean'), 'لا تتوفر بيانات');
    assert.equal(value('blood_glucose.reading_count'), '0 قراءة');
    assert.equal(value('blood_glucose.mean'), 'لا تتوفر بيانات');
    assert.equal(value('blood_glucose.minimum'), 'لا تتوفر بيانات');
    assert.equal(value('blood_glucose.by_context.fasting.mean'), 'لا تتوفر بيانات');
    assert.match(value('summary.blood_pressure'), /لا تتوفر بيانات كافية/);
    assert.match(value('summary.blood_glucose'), /لا تتوفر بيانات كافية/);
    assert.match(view.chartEmpty.blood_pressure.textContent, /لا توجد قراءات متاحة/);
    assert.match(view.chartEmpty.blood_glucose.textContent, /لا توجد قراءات متاحة/);
    for (const svg of Object.values(view.chartSvgs)) {
        assert.equal(svg.attributes.has('hidden'), true);
        assert.equal(svg.children.length, 0);
    }
    assert.doesNotMatch(view.metricSlots.map((slot) => slot.textContent).join(' '), /121\.00|6\.38|5\.83|6\.94/);
});

test('glucose-only response renders glucose values and chart without fabricated blood pressure data', async () => {
    const emptyPressure = () => ({ reading_count: 0, mean: null, minimum: null, maximum: null });
    const response = responseFixture({
        summary: { blood_pressure: 'insufficient_data', blood_glucose: 'complete' },
        metrics: {
            blood_pressure: { reading_count: 0, unit: 'mmHg', systolic: emptyPressure(), diastolic: emptyPressure(), pulse: emptyPressure() },
            blood_glucose: { ...responseFixture().metrics.blood_glucose, reading_count: 1,
                by_context: { ...responseFixture().metrics.blood_glucose.by_context, fasting: { ...responseFixture().metrics.blood_glucose.by_context.fasting, reading_count: 1 } } },
        },
        time_series: { blood_pressure: [], blood_glucose: [
            { date: '2026-11-22', reading_count: 1, mean: '6.38', coverage: 'complete_day' },
        ] },
        data_quality: {
            ...responseFixture().data_quality,
            received: { current: { blood_pressure: 0, blood_glucose: 1 }, comparison: { blood_pressure: 0, blood_glucose: 0 } },
            included: { current: { blood_pressure: 0, blood_glucose: 1 }, comparison: { blood_pressure: 0, blood_glucose: 0 } },
        },
    });
    const view = fixture({ post: async () => ({ data: response }) });
    await view.submit.click();

    const value = (key) => view.metricSlots.find((slot) => slot.dataset.analyticsMetric === key).textContent;
    assert.equal(value('summary.blood_pressure'), 'لا تتوفر بيانات كافية لعرض هذا المؤشر.');
    assert.equal(value('blood_pressure.reading_count'), '0 قراءة');
    assert.equal(value('blood_pressure.systolic.mean'), 'لا تتوفر بيانات');
    assert.equal(value('blood_pressure.diastolic.minimum'), 'لا تتوفر بيانات');
    assert.equal(value('blood_glucose.reading_count'), '1 قراءة');
    assert.equal(value('blood_glucose.mean'), '6.38');
    assert.equal(value('blood_glucose.unit'), 'mmol/L');
    assert.equal(view.chartSvgs.blood_pressure.attributes.has('hidden'), true);
    assert.equal(view.chartSvgs.blood_pressure.children.length, 0);
    assert.equal(view.chartSvgs.blood_glucose.attributes.has('hidden'), false);
    assert.equal(descendants(view.chartSvgs.blood_glucose, 'circle').length, 1);
    assert.doesNotMatch(view.metricSlots.map((slot) => slot.textContent).join(' '), /121\.00|118|124|79\.00/);
});

test('requested comparison with no comparison readings keeps current metrics and shows insufficient trends', async () => {
    const emptyTrend = { status: 'insufficient_data', delta: null, percent_delta: null, direction: null };
    const response = responseFixture({
        analysis: { ...responseFixture().analysis, comparison_window: { start_utc: '2026-11-11T00:00:00Z', end_utc: '2026-11-18T00:00:00Z' } },
        trends: Object.fromEntries(['systolic', 'diastolic', 'pulse', 'blood_glucose'].map((key) => [key, { ...emptyTrend }])),
        data_quality: {
            ...responseFixture().data_quality,
            received: { current: { blood_pressure: 2, blood_glucose: 2 }, comparison: { blood_pressure: 0, blood_glucose: 0 } },
            included: { current: { blood_pressure: 2, blood_glucose: 2 }, comparison: { blood_pressure: 0, blood_glucose: 0 } },
        },
    });
    const view = fixture({ post: async (_url, payload) => {
        assert.equal(payload.include_comparison, true);
        return { data: response };
    } });
    view.comparison.checked = true;
    await view.submit.click();

    const value = (key) => view.metricSlots.find((slot) => slot.dataset.analyticsMetric === key).textContent;
    assert.equal(value('blood_pressure.systolic.mean'), '121.00');
    assert.equal(value('blood_glucose.mean'), '6.38');
    assert.equal(view.trends.children.length, 4);
    assert.equal(view.trends.children.every((card) => card.textContent.includes('لا تتوفر بيانات كافية لحساب الاتجاه.')), true);
    assert.equal(view.qualityOverview.textContent.includes('فترة المقارنة: ضغط الدم 0، سكر الدم 0'), true);
    assert.doesNotMatch(view.trends.textContent, /0\.00|0%/);
});

test('charts preserve returned dates and series, use coverage markers, and never plot null or zero-count values', async () => {
    const response = responseFixture({
        time_series: {
            blood_pressure: [
                { date: '2026-11-20', reading_count: 1, systolic_mean: '120.00', diastolic_mean: '80.00', coverage: 'complete_day' },
                { date: '2026-11-22', reading_count: 0, systolic_mean: null, diastolic_mean: null, coverage: 'complete_day' },
                { date: '2026-11-23', reading_count: 1, systolic_mean: '122.00', diastolic_mean: '82.00', coverage: 'partial_current_day' },
                { date: '2026-11-24', reading_count: 1, systolic_mean: null, diastolic_mean: '83.00', coverage: 'partial_coverage_day' },
            ],
            blood_glucose: [
                { date: '2026-11-20', reading_count: 1, mean: '6.00', coverage: 'complete_day' },
                { date: '2026-11-22', reading_count: 0, mean: null, coverage: 'complete_day' },
                { date: '2026-11-23', reading_count: 1, mean: '6.50', coverage: 'partial_current_day' },
            ],
        },
    });
    const view = fixture({ post: async () => ({ data: response }) });
    await view.submit.click();

    const bpSvg = view.chartSvgs.blood_pressure;
    assert.equal(bpSvg.attributes.has('hidden'), false);
    assert.equal(bpSvg.attributes.get('aria-label').includes('تغطية يوم جزئية'), true);
    assert.equal(descendants(bpSvg, 'circle').length, 5);
    assert.equal(descendants(bpSvg, 'path').length, 1);
    assert.equal(descendants(bpSvg, 'text').filter((item) => item.textContent === '2026-11-20').length, 1);
    const bpRows = view.chartTables.blood_pressure.children;
    assert.deepEqual(bpRows.map((row) => row.children[0].textContent), ['2026-11-20', '2026-11-22', '2026-11-23', '2026-11-24']);
    assert.equal(bpRows[1].textContent.includes('لا توجد قراءات مسجلة.'), true);
    assert.equal(bpRows[3].textContent.includes('لا تتوفر بيانات.'), true);
    assert.equal(view.chartSvgs.blood_glucose.attributes.has('hidden'), false);
    assert.equal(descendants(view.chartSvgs.blood_glucose, 'circle').length, 2);
    assert.equal(view.chartTables.blood_glucose.children.length, 3);
});

test('empty series display an accessible empty state and no fabricated SVG readings', async () => {
    const view = fixture({ post: async () => ({ data: responseFixture({ time_series: { blood_pressure: [], blood_glucose: [] } }) }) });
    await view.submit.click();
    for (const type of ['blood_pressure', 'blood_glucose']) {
        assert.equal(view.chartSvgs[type].attributes.has('hidden'), true);
        assert.match(view.chartEmpty[type].textContent, /لا توجد قراءات متاحة/);
        assert.equal(view.chartSvgs[type].children.length, 0);
        assert.equal(view.chartTables[type].children.length, 1);
    }
});

test('trends present all independent statuses and neutral direction without inferring or inventing pulse units', async () => {
    const complete = (direction, delta, percent_delta) => ({ status: 'complete', delta, percent_delta, direction });
    const response = responseFixture({ trends: {
        systolic: complete('higher', '2.00', '1.67'),
        diastolic: complete('lower', '-1.00', '-1.25'),
        pulse: complete('unchanged', '0.00', null),
        blood_glucose: { status: 'insufficient_data', delta: null, percent_delta: null, direction: null },
    } });
    const view = fixture({ post: async () => ({ data: response }) });
    await view.submit.click();
    const cards = view.trends.children;

    assert.equal(cards.length, 4);
    assert.match(cards[0].textContent, /أعلى/);
    assert.match(cards[0].textContent, /2\.00 mmHg/);
    assert.match(cards[0].textContent, /1\.67%/);
    assert.match(cards[1].textContent, /أقل/);
    assert.match(cards[1].textContent, /-1\.25%/);
    assert.match(cards[2].textContent, /دون تغيير/);
    assert.doesNotMatch(cards[2].textContent, /0\.00/);
    assert.match(cards[2].textContent, /نسبة التغير غير متاحة/);
    assert.match(cards[3].textContent, /لا تتوفر بيانات كافية لحساب الاتجاه/);
    assert.doesNotMatch(cards[2].textContent, /نبضة|دقيقة|mmHg/);
});

test('not-requested trends explain disabled comparison rather than missing data', async () => {
    const view = fixture();
    await view.submit.click();
    assert.equal(view.trends.children.length, 4);
    assert.equal(view.trends.children.every((card) => card.textContent.includes('لم يتم تفعيل مقارنة الفترة السابقة.')), true);
});

test('data quality shows current counts, comparison only when requested, exclusions, duplicates, pulse gaps, coverage, cutoff and plain-text warnings', async () => {
    const response = responseFixture({
        analysis: { ...responseFixture().analysis, comparison_window: { start_utc: '2026-11-11T00:00:00Z', end_utc: '2026-11-18T00:00:00Z' } },
        data_quality: {
            received: { current: { blood_pressure: 4, blood_glucose: 3 }, comparison: { blood_pressure: 2, blood_glucose: 1 } },
            included: { current: { blood_pressure: 3, blood_glucose: 2 }, comparison: { blood_pressure: 2, blood_glucose: 1 } },
            excluded: { current: { blood_pressure: { after_as_of: 1, outside_window: 0 }, blood_glucose: { after_as_of: 0, outside_window: 1 } }, comparison: { blood_pressure: { after_as_of: 0, outside_window: 0 }, blood_glucose: { after_as_of: 0, outside_window: 0 } } },
            duplicate_timestamp_groups: { current: { blood_pressure: 1, blood_glucose: 0 }, comparison: { blood_pressure: 0, blood_glucose: 0 } },
            duplicate_excess_readings: { current: { blood_pressure: 2, blood_glucose: 0 }, comparison: { blood_pressure: 0, blood_glucose: 0 } },
            null_pulse_count: { current: 2, comparison: 0 },
            incomplete_current_day: { date: '2026-11-24', cutoff_utc: '2026-11-24T12:30:00Z', blood_pressure_readings: 2, blood_glucose_readings: 1 },
            day_coverage: {
                current: { blood_pressure: { fully_missing_days: ['2026-11-21'], partial_coverage_days: ['2026-11-24'] }, blood_glucose: { fully_missing_days: [], partial_coverage_days: ['2026-11-24'] } },
                comparison: { blood_pressure: { fully_missing_days: ['2026-11-13'], partial_coverage_days: [] }, blood_glucose: { fully_missing_days: [], partial_coverage_days: [] } },
            },
            warnings: ['<b>تحذير نصي</b>'],
        },
    });
    const view = fixture({ post: async () => ({ data: response }) });
    await view.submit.click();
    const overview = view.qualityOverview.textContent;
    const details = view.qualityDetails.textContent;

    assert.match(overview, /ضغط الدم 4، سكر الدم 3/);
    assert.match(overview, /الفترة الحالية/);
    assert.match(overview, /فترة المقارنة/);
    assert.match(details, /قراءة بعد وقت التحليل/);
    assert.match(details, /قراءة خارج الفترة المحددة/);
    assert.match(details, /مجموعات أوقات متطابقة/);
    assert.match(details, /قراءات زائدة/);
    assert.match(details, /دون قيمة نبض/);
    assert.match(details, /لم تُسجل قراءات في هذا اليوم/);
    assert.match(details, /بيانات هذا اليوم غير مكتملة/);
    assert.match(details, /التاريخ: 2026-11-24/);
    assert.doesNotMatch(details, /2026-11-24T12:30:00Z/);
    assert.match(details, /تحذير نصي/);
    assert.equal(details.includes('<b>تحذير نصي</b>'), true);
    assert.equal(view.qualityDetails.children.some((item) => item.tagName === 'b'), false);
});

test('data quality omits comparison zeros and handles null incomplete day and empty warnings', async () => {
    const view = fixture();
    await view.submit.click();
    const overview = view.qualityOverview.textContent;
    const details = view.qualityDetails.textContent;
    assert.match(overview, /لم يتم تفعيل مقارنة الفترة السابقة/);
    assert.doesNotMatch(overview, /فترة المقارنة: ضغط الدم 0/);
    assert.match(details, /لا توجد ملاحظات إضافية ضمن بيانات هذه الفترة/);
    assert.doesNotMatch(details, /ملاحظات التحليل/);
});

test('complete, partial, and insufficient_data are successful analysis outcomes', async (t) => {
    for (const status of ['complete', 'partial', 'insufficient_data']) {
        await t.test(status, async () => {
            const view = fixture({ post: async () => ({ data: responseFixture({ status }) }) });
            await view.submit.click();
            assert.equal(getAnalyticsUiState(view.section).phase, 'success');
            assert.equal(getAnalyticsUiState(view.section).response.status, status);
        });
    }
});

test('custom controls submit exact dates and preset changes remove them', async () => {
    let submitted;
    const view = fixture({ post: async (_url, payload) => { submitted = payload; return { data: responseFixture({ analysis: { ...responseFixture().analysis, period: payload.period } }) }; } });
    await view.options[3].click();
    view.startDate.value = '2026-11-01';
    view.endDate.value = '2026-11-10';
    await view.endDate.change('input');
    await view.submit.click();
    assert.equal(submitted.start_date, '2026-11-01');
    assert.equal(submitted.end_date, '2026-11-10');
    await view.options[1].click();
    assert.deepEqual(buildAnalyticsPayload({ period: '30d', startDate: '2026-11-01', endDate: '2026-11-10' }), {
        period: '30d', timezone: 'Asia/Aden', include_comparison: false,
    });
});

test('malformed successful response is a safe response error rather than a network error', async () => {
    const view = fixture({ post: async () => ({ data: { request_id: 'bad', internal: 'private' } }) });
    await view.submit.click();
    assert.equal(getAnalyticsUiState(view.section).phase, 'error');
    assert.match(view.status.textContent, /تعذر إكمال التحليل/);
    assert.doesNotMatch(view.status.textContent, /private|bad/);
    assert.equal(view.results.hidden, true);
});

test('empty response is rejected and no fabricated values are rendered', async () => {
    const view = fixture({ post: async () => ({ data: null }) });
    await view.submit.click();
    assert.equal(getAnalyticsUiState(view.section).phase, 'error');
    assert.equal(view.results.hidden, true);
    assert.equal(view.metricSlots.every((slot) => slot.textContent === ''), true);
});

test('each missing required response section is rejected without rendering partial results', async (t) => {
    for (const section of ['metrics', 'time_series', 'trends', 'data_quality', 'analysis', 'summary', 'limitations']) {
        await t.test(section, async () => {
            const malformed = responseFixture();
            delete malformed[section];
            const view = fixture({ post: async () => ({ data: malformed }) });
            await view.submit.click();

            assert.equal(getAnalyticsUiState(view.section).phase, 'error');
            assert.equal(getAnalyticsUiState(view.section).response, null);
            assert.equal(view.results.hidden, true);
            assert.match(view.status.textContent, /تعذر إكمال التحليل/);
            assert.equal(view.metricSlots.every((slot) => slot.textContent === ''), true);
            assert.equal(view.trends.children.length, 0);
            assert.equal(view.qualityOverview.textContent, '');
            assert.equal(view.qualityDetails.textContent, '');
            for (const svg of Object.values(view.chartSvgs)) {
                assert.equal(svg.attributes.has('hidden'), true);
                assert.equal(svg.children.length, 0);
            }
        });
    }
});

test('HTTP and network failures map to safe Arabic messages without upstream details', async (t) => {
    const cases = [
        [401, 'انتهت جلسة الدخول'], [403, 'ليس لديك صلاحية'], [413, 'يتجاوز الحد المسموح'],
        [422, 'بيانات غير صحيحة'], [502, 'تعذر الاتصال بخدمة التحليلات'], [504, 'وقتاً أطول'],
    ];
    for (const [status, message] of cases) await t.test(String(status), async () => {
        const view = fixture({ post: async () => { throw { response: { status, data: { message: 'private upstream data' } } }; } });
        await view.submit.click();
        assert.match(view.status.textContent, new RegExp(message));
        assert.doesNotMatch(view.status.textContent, /private upstream data/);
    });
    const network = fixture({ post: async () => { throw new Error('socket detail secret'); } });
    await network.submit.click();
    assert.match(network.status.textContent, /تحقق من الاتصال/);
    assert.doesNotMatch(network.status.textContent, /socket detail secret/);
});

test('stale response after selection change cannot replace newer UI state', async () => {
    let resolveRequest;
    const view = fixture({ post: () => new Promise((resolve) => { resolveRequest = resolve; }) });
    const pending = view.submit.click();
    view.options[1].click();
    resolveRequest({ data: responseFixture({ analysis: { ...responseFixture().analysis, period: '7d' } }) });
    await pending;
    assert.equal(getAnalyticsUiState(view.section).phase, 'idle');
    assert.equal(getAnalyticsUiState(view.section).response, null);
    assert.equal(view.initialEmpty.hidden, false);
});

test('failed analytics request can be retried successfully and clears the prior safe error', async () => {
    let calls = 0;
    const view = fixture({ post: async () => {
        calls += 1;
        if (calls === 1) throw { response: { status: 502, data: { message: 'private upstream detail' } } };
        return { data: responseFixture({ status: 'complete' }) };
    } });

    await view.submit.click();
    assert.equal(getAnalyticsUiState(view.section).phase, 'error');
    assert.match(view.status.textContent, /تعذر الاتصال بخدمة التحليلات/);
    assert.doesNotMatch(view.status.textContent, /private upstream detail/);
    assert.equal(view.submit.disabled, false);
    assert.equal(view.loadingLabel.hidden, true);
    assert.equal(view.smartSummaryLoading.hidden, true);
    assert.equal(view.results.hidden, true);
    assert.equal(view.metricSlots.every((slot) => slot.textContent === ''), true);

    const retry = view.submit.click();
    assert.equal(view.submit.disabled, true);
    assert.equal(view.loadingLabel.hidden, false);
    assert.equal(view.results.hidden, true);
    await retry;

    assert.equal(calls, 2);
    assert.equal(getAnalyticsUiState(view.section).phase, 'success');
    assert.equal(view.submit.disabled, false);
    assert.equal(view.loadingLabel.hidden, true);
    assert.equal(view.status.hidden, false);
    assert.match(view.status.textContent, /اكتمل/);
    assert.doesNotMatch(view.status.textContent, /تعذر الاتصال|private upstream detail/);
    assert.equal(view.results.hidden, false);
    assert.equal(view.metricSlots.find((slot) => slot.dataset.analyticsMetric === 'blood_glucose.mean').textContent, '6.38');
});

test('Axios timeout shows a safe retry message, ends loading, and permits a successful retry', async () => {
    let calls = 0;
    const view = fixture({ post: async (_url, _payload, config) => {
        calls += 1;
        assert.equal(config.timeout, 30000);
        if (calls === 1) {
            throw Object.assign(new Error('private socket timeout detail'), { code: 'ECONNABORTED' });
        }
        return { data: responseFixture({ status: 'complete' }) };
    } });

    await view.submit.click();
    assert.equal(getAnalyticsUiState(view.section).phase, 'error');
    assert.match(view.status.textContent, /استغرق طلب التحليل وقتاً أطول من المسموح/);
    assert.match(view.status.textContent, /المحاولة مجدداً/);
    assert.doesNotMatch(view.status.textContent, /private socket timeout detail|ECONNABORTED/);
    assert.equal(view.section.attributes.get('aria-busy'), 'false');
    assert.equal(view.loadingLabel.hidden, true);
    assert.equal(view.submit.disabled, false);

    await view.submit.click();
    assert.equal(calls, 2);
    assert.equal(getAnalyticsUiState(view.section).phase, 'success');
    assert.equal(view.section.attributes.get('aria-busy'), 'false');
    assert.equal(view.loadingLabel.hidden, true);
    assert.equal(view.submit.disabled, false);
    assert.equal(view.results.hidden, false);
    assert.doesNotMatch(view.status.textContent, /استغرق طلب التحليل|private socket timeout detail/);
});

test('newer request after a selection change wins when the aborted older request settles last', async () => {
    const requests = [];
    const view = fixture({ post: (_url, payload, config) => new Promise((resolve, reject) => {
        requests.push({ payload, config, resolve, reject });
    }) });

    const requestA = view.submit.click();
    assert.equal(requests.length, 1);
    assert.equal(requests[0].payload.period, '7d');

    await view.options[1].click();
    assert.equal(requests[0].config.signal.aborted, true);
    const requestB = view.submit.click();
    assert.equal(requests.length, 2);
    assert.equal(requests[1].payload.period, '30d');

    const newerResponse = responseFixture({
        status: 'complete',
        analysis: { ...responseFixture().analysis, period: '30d' },
        metrics: { ...responseFixture().metrics, blood_glucose: { ...responseFixture().metrics.blood_glucose, mean: '7.42' } },
    });
    requests[1].resolve({ data: newerResponse });
    await requestB;
    assert.equal(getAnalyticsUiState(view.section).phase, 'success');
    assert.equal(getAnalyticsUiState(view.section).response, newerResponse);
    assert.equal(view.metricSlots.find((slot) => slot.dataset.analyticsMetric === 'blood_glucose.mean').textContent, '7.42');

    requests[0].resolve({ data: responseFixture({ analysis: { ...responseFixture().analysis, period: '7d' } }) });
    await requestA;
    assert.equal(getAnalyticsUiState(view.section).phase, 'success');
    assert.equal(getAnalyticsUiState(view.section).response, newerResponse);
    assert.equal(view.metricSlots.find((slot) => slot.dataset.analyticsMetric === 'blood_glucose.mean').textContent, '7.42');
    assert.equal(view.status.hidden, false);
    assert.match(view.status.textContent, /اكتمل/);
    assert.equal(view.submit.disabled, false);
});

test('a timed-out aborted request cannot replace a newer successful result or message', async () => {
    const requests = [];
    const view = fixture({ post: (_url, payload, config) => new Promise((resolve, reject) => {
        requests.push({ payload, config, resolve, reject });
    }) });

    const olderRequest = view.submit.click();
    await view.options[2].click();
    assert.equal(requests[0].config.signal.aborted, true);
    const newerRequest = view.submit.click();
    const latestResponse = responseFixture({
        status: 'complete',
        analysis: { ...responseFixture().analysis, period: '90d' },
        metrics: { ...responseFixture().metrics, blood_glucose: { ...responseFixture().metrics.blood_glucose, mean: '8.16' } },
    });
    requests[1].resolve({ data: latestResponse });
    await newerRequest;

    requests[0].reject(Object.assign(new Error('private timeout details'), { code: 'ECONNABORTED' }));
    await olderRequest;
    assert.equal(getAnalyticsUiState(view.section).phase, 'success');
    assert.equal(getAnalyticsUiState(view.section).response, latestResponse);
    assert.equal(view.metricSlots.find((slot) => slot.dataset.analyticsMetric === 'blood_glucose.mean').textContent, '8.16');
    assert.match(view.status.textContent, /اكتمل/);
    assert.doesNotMatch(view.status.textContent, /استغرق طلب التحليل|private timeout details/);
    assert.equal(view.section.attributes.get('aria-busy'), 'false');
    assert.equal(view.submit.disabled, false);
});

test('selection changes and a new pending analysis hide all previous result sections', async () => {
    let resolveSecond;
    let calls = 0;
    const view = fixture({ post: () => {
        calls += 1;
        if (calls === 1) return Promise.resolve({ data: responseFixture({ status: 'complete' }) });
        return new Promise((resolve) => { resolveSecond = resolve; });
    } });
    await view.submit.click();
    assert.equal(view.results.hidden, false);
    assert.equal(view.chartSvgs.blood_pressure.children.length > 0, true);
    assert.equal(view.trends.children.length, 4);
    assert.notEqual(view.qualityOverview.textContent, '');

    view.comparison.checked = true;
    await view.comparison.change();
    assert.equal(getAnalyticsUiState(view.section).response, null);
    assert.equal(view.results.hidden, true);
    assert.equal(view.status.hidden, true);
    assert.equal(view.initialEmpty.hidden, false);
    assert.equal(view.smartSummaryLoading.hidden, true);
    assert.equal(view.smartSummaryEmpty.hidden, false);

    const nextRequest = view.submit.click();
    assert.equal(view.results.hidden, true);
    assert.equal(view.loadingLabel.hidden, false);
    assert.equal(view.smartSummaryLoading.hidden, false);
    assert.equal(view.status.hidden, false);
    assert.match(view.status.textContent, /جارٍ تحليل/);
    resolveSecond({ data: responseFixture({ status: 'partial' }) });
    await nextRequest;
    assert.equal(view.results.hidden, false);
    assert.equal(view.smartSummaryLoading.hidden, true);
    assert.equal(getAnalyticsUiState(view.section).phase, 'success');
});

test('response validation checks metadata and rejects invalid calendar/time values', () => {
    const selection = { period: '7d', timezone: 'Asia/Aden' };
    assert.equal(validateAnalyticsResponse(responseFixture(), selection).status, 'insufficient_data');
    const malformed = responseFixture({ analysis: { ...responseFixture().analysis, as_of: '2026-02-30T25:00:00Z' } });
    assert.throws(() => validateAnalyticsResponse(malformed, selection), { code: 'INVALID_ANALYTICS_RESPONSE' });
    assert.throws(() => validateAnalyticsResponse(responseFixture(), { ...selection, period: '30d' }));
});

test('the browser does not log request or response data', () => {
    const source = readFileSync(new URL('../../resources/js/intelligence/analytics-controls.js', import.meta.url), 'utf8');
    assert.equal((source.match(/console\.info\(/g) ?? []).length, 1);
    assert.doesNotMatch(source, /console\.(?:log|debug|warn|error)/);
    assert.match(source, /intelligence\.smart_summary\.frontend_diagnostic/);
});
