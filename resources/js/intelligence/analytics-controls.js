import axios from 'axios';

const ANALYTICS_TIME_ZONE = 'Asia/Aden';
const PERIODS = new Set(['7d', '30d', '90d', 'custom']);
const ANALYSIS_STATUSES = new Set(['complete', 'partial', 'insufficient_data']);
const TREND_STATUSES = new Set(['not_requested', 'complete', 'insufficient_data']);
const COVERAGE_VALUES = new Set(['complete_day', 'partial_current_day', 'partial_coverage_day']);
const uiStates = new WeakMap();
const FACT_ID_PATTERN = /^f_[0-9a-f]{8}$/;
const UUID_PATTERN = /^[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i;
const DECIMAL_TEXT_PATTERN = /^-?(?:0|[1-9][0-9]{0,11})(?:\.[0-9]{1,6})?$/;
const ALLOWED_FACT_UNITS = new Set(['mmHg', 'mg/dL', 'mmol/L', 'bpm', '%', 'days']);
const MEASUREMENT_LABELS = {
    systolic: 'الضغط الانقباضي',
    diastolic: 'الضغط الانبساطي',
    pulse: 'النبض',
    blood_glucose: 'سكر الدم',
};
const MEASUREMENT_UNITS = {
    systolic: 'mmHg',
    diastolic: 'mmHg',
    pulse: 'bpm',
    blood_glucose: 'mmol/L',
};
const COUNT_LABELS = {
    bp_reading_count: 'عدد قراءات ضغط الدم',
    glucose_reading_count: 'عدد قراءات سكر الدم',
};

const HTTP_ERROR_MESSAGES = {
    401: 'انتهت جلسة الدخول، يرجى تسجيل الدخول مجدداً.',
    403: 'ليس لديك صلاحية الوصول إلى هذه البيانات.',
    413: 'حجم البيانات المطلوبة يتجاوز الحد المسموح.',
    422: 'تعذر تنفيذ الطلب بسبب بيانات غير صحيحة. راجع الفترة الزمنية المحددة.',
    502: 'تعذر الاتصال بخدمة التحليلات حالياً.',
    504: 'استغرق التحليل وقتاً أطول من المتوقع. يرجى المحاولة مجدداً.',
};
// The composite endpoint calls the analytics and assistant services sequentially (12s each).
const ANALYTICS_REQUEST_TIMEOUT_MS = 30_000;
const SUMMARY_STATUS_MESSAGES = {
    complete: 'البيانات المتاحة كافية لعرض الملخص.',
    partial: 'الملخص متاح، لكن بعض البيانات غير مكتملة.',
    insufficient_data: 'لا تتوفر بيانات كافية لعرض هذا المؤشر.',
};
const UNAVAILABLE_METRIC = 'لا تتوفر بيانات';

/** Initialize period selection and the Laravel analytics request lifecycle. */
export function initializeAnalyticsControls(root = document, { httpClient = axios, documentObject = globalThis.document } = {}) {
    const states = new Map();
    root.querySelectorAll('[data-analytics-controls]').forEach((section) => {
        const state = initializeSection(section, httpClient, documentObject);
        if (state) states.set(section, state);
    });
    return states;
}

export function getAnalyticsUiState(section) {
    const state = uiStates.get(section);
    if (!state) return null;
    return {
        phase: state.phase,
        response: state.response,
        selection: state.selection ? { ...state.selection } : null,
    };
}

/** Build the unchanged Laravel request contract from user-selected controls. */
export function buildAnalyticsPayload({ period, startDate = '', endDate = '', includeComparison = false }) {
    if (!PERIODS.has(period)) throw selectionError('INVALID_PERIOD');

    const payload = {
        period,
        timezone: ANALYTICS_TIME_ZONE,
        include_comparison: includeComparison === true,
    };

    if (period === 'custom') {
        if (!isCalendarDate(startDate) || !isCalendarDate(endDate)) {
            throw selectionError('CUSTOM_DATES_REQUIRED');
        }
        if (startDate > endDate) throw selectionError('INVALID_DATE_RANGE');
        payload.start_date = startDate;
        payload.end_date = endDate;
    }

    return payload;
}

/** Validate the response fields Laravel promises before storing it for presentation. */
export function validateAnalyticsResponse(response, expectedSelection) {
    if (!isRecord(response)
        || response.contract_version !== '1'
        || typeof response.algorithm_version !== 'string'
        || response.algorithm_version.length === 0
        || typeof response.request_id !== 'string'
        || !/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i.test(response.request_id)
        || !ANALYSIS_STATUSES.has(response.status)
        || !isAnalysis(response.analysis, expectedSelection)
        || !isSummary(response.summary)
        || !isMetrics(response.metrics)
        || !isTimeSeries(response.time_series)
        || !isTrends(response.trends)
        || !isDataQuality(response.data_quality)
        || !isStringList(response.limitations)) {
        throw responseValidationError();
    }

    return response;
}

/** Validate the composite envelope and adapt only its analytics payload for the existing UI. */
export function validateCompositeAnalyticsResponse(response, expectedSelection) {
    if (!isRecord(response)
        || !Object.hasOwn(response, 'analytics')) {
        throw responseValidationError();
    }

    // Assistant errors are independent of deterministic analytics and are not rendered here.
    return validateAnalyticsResponse(response.analytics, expectedSelection);
}

function initializeSection(section, httpClient, documentObject) {
    const period = section.querySelector('[data-analytics-period]');
    const customRange = section.querySelector('[data-analytics-custom-range]');
    const timezone = section.querySelector('[data-analytics-timezone-value]');
    const startDate = section.querySelector('[data-analytics-start-date]');
    const endDate = section.querySelector('[data-analytics-end-date]');
    const comparison = section.querySelector('[name="include_comparison"]');
    const submit = section.querySelector('[data-analytics-submit]');
    const status = section.querySelector('[data-analytics-request-status]');
    const selectionError = section.querySelector('[data-analytics-selection-error]');
    const loadingLabel = section.querySelector('[data-analytics-button-loading]');
    const readyLabel = section.querySelector('[data-analytics-button-ready]');
    const initialEmpty = section.querySelector('[data-analytics-initial-empty]');
    const results = section.querySelector('[data-analytics-results]');
    const periodOptions = [...section.querySelectorAll('[data-analytics-period-option]')];
    const endpoint = section.dataset.analyticsEndpoint;
    const smartSummary = {
        empty: section.querySelector('[data-smart-summary-empty]'),
        loading: section.querySelector('[data-smart-summary-loading]'),
        error: section.querySelector('[data-smart-summary-error]'),
        completed: section.querySelector('[data-smart-summary-completed]'),
        explanation: section.querySelector('[data-smart-summary-explanation]'),
        references: section.querySelector('[data-smart-summary-references]'),
        facts: section.querySelector('[data-smart-summary-facts]'),
        content: section.querySelector('[data-smart-summary-content]'),
        toggle: section.querySelector('[data-smart-summary-toggle]'),
    };

    if (!period || !customRange || !timezone || !startDate || !endDate || !comparison
        || !submit || !status || !selectionError || !loadingLabel || !readyLabel || !endpoint
        || !results || periodOptions.length === 0) return null;

    if (smartSummary.toggle && smartSummary.content && smartSummary.explanation) {
        const updateSmartSummaryDisclosure = () => {
            smartSummary.content.classList.remove('is-collapsed');
            const explanation = smartSummary.explanation;
            const lineHeight = Number.parseFloat(documentObject.defaultView?.getComputedStyle(explanation).lineHeight) || 28.8;
            const hasMoreText = explanation.scrollHeight > lineHeight * 4 + 1;
            const hasReferences = smartSummary.references && !smartSummary.references.hidden;
            const needsDisclosure = hasMoreText || hasReferences;
            smartSummary.toggle.hidden = !needsDisclosure;
            smartSummary.toggle.setAttribute('aria-expanded', 'false');
            if (needsDisclosure) {
                smartSummary.content.classList.add('is-collapsed');
                smartSummary.toggle.textContent = 'قراءة الملخص الكامل';
            }
        };
        smartSummary.toggle.addEventListener('click', () => {
            const expanded = smartSummary.toggle.getAttribute('aria-expanded') === 'true';
            smartSummary.toggle.setAttribute('aria-expanded', String(!expanded));
            smartSummary.content.classList.toggle('is-collapsed', expanded);
            smartSummary.toggle.textContent = expanded ? 'قراءة الملخص الكامل' : 'إخفاء التفاصيل';
        });
        smartSummary.updateDisclosure = updateSmartSummaryDisclosure;
    }

    const state = {
        phase: 'idle',
        response: null,
        selection: null,
        sequence: 0,
        controller: null,
        payload: null,
    };
    uiStates.set(section, state);

    timezone.value = ANALYTICS_TIME_ZONE;

    function selectionValue() {
        return {
            period: period.value,
            startDate: startDate.value,
            endDate: endDate.value,
            includeComparison: comparison.checked === true,
        };
    }

    function displayState(phase, message = '') {
        state.phase = phase;
        section.dataset.analyticsState = phase;
        section.setAttribute('aria-busy', String(phase === 'loading'));
        status.textContent = message;
        status.hidden = message === '';
        status.setAttribute('role', phase === 'error' ? 'alert' : 'status');
        loadingLabel.hidden = phase !== 'loading';
        readyLabel.hidden = phase === 'loading';
    }

    function renderSelectionError(message = '') {
        selectionError.textContent = message;
        selectionError.hidden = message === '';
        for (const input of [startDate, endDate]) {
            if (message) {
                input.setAttribute('aria-invalid', 'true');
            } else {
                input.removeAttribute('aria-invalid');
            }
        }
    }

    function updatePeriodButtons() {
        const isCustom = period.value === 'custom';
        customRange.hidden = !isCustom;
        customRange.disabled = !isCustom;
        startDate.required = isCustom;
        endDate.required = isCustom;
        periodOptions.forEach((option) => {
            const selected = option.dataset.analyticsPeriodOption === period.value;
            option.setAttribute('aria-pressed', String(selected));
            if (option.dataset.analyticsPeriodOption === 'custom') {
                option.setAttribute('aria-expanded', String(isCustom));
            }
        });
    }

    function getPayloadOrError() {
        try {
            const payload = buildAnalyticsPayload(selectionValue());
            return { payload, message: '' };
        } catch (error) {
            const messages = {
                CUSTOM_DATES_REQUIRED: 'يرجى تحديد تاريخ البداية والنهاية.',
                INVALID_DATE_RANGE: 'يجب أن يكون تاريخ البداية قبل تاريخ النهاية أو مطابقاً له.',
            };
            return { payload: null, message: messages[error?.code] ?? 'يرجى اختيار فترة زمنية صحيحة.' };
        }
    }

    function updateSubmitAvailability() {
        const validation = getPayloadOrError();
        renderSelectionError(period.value === 'custom' ? validation.message : '');
        submit.disabled = state.phase === 'loading' || validation.payload === null;
    }

    function cancelForSelectionChange() {
        if (state.controller) {
            state.sequence += 1;
            state.controller.abort();
            state.controller = null;
        }
        if (state.phase !== 'idle') displayState('idle');
        state.response = null;
        state.selection = null;
        state.payload = null;
        if (initialEmpty) initialEmpty.hidden = false;
        results.hidden = true;
        if (smartSummary.content) smartSummary.content.classList.remove('is-collapsed');
        if (smartSummary.toggle) {
            smartSummary.toggle.hidden = true;
            smartSummary.toggle.setAttribute('aria-expanded', 'false');
            smartSummary.toggle.textContent = 'قراءة الملخص الكامل';
        }
        try { setSmartSummaryState(smartSummary, 'empty'); } catch { /* Keep analytics controls usable if summary UI fails. */ }
    }

    function onSelectionChange() {
        cancelForSelectionChange();
        updateSubmitAvailability();
    }

    function selectPeriod(option) {
        const value = option.dataset.analyticsPeriodOption;
        if (!PERIODS.has(value)) return;
        period.value = value;
        updatePeriodButtons();
        onSelectionChange();
    }

    periodOptions.forEach((option) => option.addEventListener('click', () => selectPeriod(option)));
    startDate.addEventListener('input', onSelectionChange);
    startDate.addEventListener('change', onSelectionChange);
    endDate.addEventListener('input', onSelectionChange);
    endDate.addEventListener('change', onSelectionChange);
    comparison.addEventListener('change', onSelectionChange);

    updatePeriodButtons();
    updateSubmitAvailability();

    submit.addEventListener('click', async (event) => {
        event.preventDefault();
        if (state.phase === 'loading') return;

        const validation = getPayloadOrError();
        if (!validation.payload) {
            renderSelectionError(validation.message);
            (startDate.value === '' ? startDate : endDate).focus();
            return;
        }

        const sequence = ++state.sequence;
        const smartSummaryDiagnostics = {
            composite_analytics_response_valid: false,
            summary_status_completed: false,
            request_id_matches: false,
            language_is_arabic: false,
            explanation_nonblank_within_bounds: false,
            facts_array_valid: false,
            referenced_fact_ids_array_valid: false,
            error_category_is_null: false,
            rendering_completed_without_exception: false,
        };
        let diagnosticRequestId = null;
        const controller = new AbortController();
        state.controller = controller;
        state.payload = validation.payload;
        state.selection = {
            period: validation.payload.period,
            timezone: validation.payload.timezone,
            include_comparison: validation.payload.include_comparison,
            ...(validation.payload.period === 'custom'
                ? { start_date: validation.payload.start_date, end_date: validation.payload.end_date }
                : {}),
        };
        state.response = null;
        results.hidden = true;
        renderSelectionError();
        displayState('loading', 'جارٍ تحليل القراءات…');
        try { setSmartSummaryState(smartSummary, 'loading'); } catch { /* Summary is optional. */ }
        submit.disabled = true;

        try {
            const result = await httpClient.post(endpoint, validation.payload, {
                timeout: ANALYTICS_REQUEST_TIMEOUT_MS,
                signal: controller.signal,
                withCredentials: true,
                withXSRFToken: true,
            });
            if (sequence !== state.sequence) return;

            const response = validateCompositeAnalyticsResponse(result?.data, validation.payload);
            smartSummaryDiagnostics.composite_analytics_response_valid = true;
            diagnosticRequestId = response.request_id;
            state.response = response;
            renderAnalyticsPresentation(section, response, documentObject);
            results.hidden = false;
            if (initialEmpty) initialEmpty.hidden = true;
            const successMessages = {
                complete: 'اكتمل تحليل القراءات.',
                partial: 'اكتمل التحليل مع بيانات جزئية.',
                insufficient_data: 'اكتمل التحليل، لكن لا تتوفر بيانات كافية للفترة المحددة.',
            };
            displayState('success', successMessages[response.status]);
            const summary = result?.data?.assistant_summary;
            smartSummaryDiagnostics.summary_status_completed = isRecord(summary)
                && summary.status === 'completed';
            smartSummaryDiagnostics.request_id_matches = isRecord(summary)
                && summary.request_id === response.request_id;
            smartSummaryDiagnostics.language_is_arabic = isRecord(summary) && summary.language === 'ar';
            smartSummaryDiagnostics.explanation_nonblank_within_bounds = isRecord(summary)
                && typeof summary.explanation === 'string'
                && summary.explanation.trim() !== ''
                && summary.explanation.length <= 8000;
            smartSummaryDiagnostics.facts_array_valid = isRecord(summary)
                && Array.isArray(summary.facts) && summary.facts.length <= 10;
            smartSummaryDiagnostics.referenced_fact_ids_array_valid = isRecord(summary)
                && Array.isArray(summary.referenced_fact_ids) && summary.referenced_fact_ids.length <= 10;
            smartSummaryDiagnostics.error_category_is_null = isRecord(summary)
                && summary.error_category === null;
            try {
                renderSmartSummary(
                    smartSummary,
                    summary,
                    response.request_id,
                    documentObject,
                );
                smartSummaryDiagnostics.rendering_completed_without_exception = true;
            } catch {
                try { setSmartSummaryState(smartSummary, 'error'); } catch { /* Never let summary rendering hide analytics. */ }
            }
        } catch (error) {
            if (sequence !== state.sequence || controller.signal.aborted || isCanceledRequest(error)) return;
            state.response = null;
            displayState('error', errorMessage(error));
            try { setSmartSummaryState(smartSummary, 'error'); } catch { /* Summary is optional. */ }
        } finally {
            if (sequence === state.sequence) {
                state.controller = null;
                updateSubmitAvailability();
            }
            await logSmartSummaryDiagnostics(diagnosticRequestId, smartSummaryDiagnostics);
        }
    });

    return state;
}

async function logSmartSummaryDiagnostics(requestId, diagnostics) {
    try {
        let correlationId = null;
        if (typeof requestId === 'string'
            && globalThis.crypto?.subtle
            && typeof globalThis.TextEncoder === 'function') {
            const digest = await globalThis.crypto.subtle.digest(
                'SHA-256',
                new globalThis.TextEncoder().encode(requestId),
            );
            correlationId = [...new Uint8Array(digest)]
                .map((byte) => byte.toString(16).padStart(2, '0'))
                .join('')
                .slice(0, 16);
        }
        console.info('intelligence.smart_summary.frontend_diagnostic', {
            event: 'intelligence.smart_summary.frontend_diagnostic',
            correlation_id: correlationId,
            ...diagnostics,
        });
    } catch {
        // Diagnostics must never change the user-visible result.
    }
}

function setSmartSummaryState(elements, state) {
    const safely = (operation) => { try { operation(); } catch { /* Each summary node is optional to analytics. */ } };
    if (state !== 'completed') {
        if (elements.explanation) safely(() => { elements.explanation.textContent = ''; });
        if (elements.facts) safely(() => elements.facts.replaceChildren());
        if (elements.references) safely(() => { elements.references.hidden = true; });
    }
    if (elements.empty) safely(() => { elements.empty.hidden = state !== 'empty'; });
    if (elements.loading) safely(() => { elements.loading.hidden = state !== 'loading'; });
    if (elements.error) safely(() => { elements.error.hidden = state !== 'error'; });
    if (elements.completed) safely(() => { elements.completed.hidden = state !== 'completed'; });
}

function renderSmartSummary(elements, summary, expectedRequestId, documentObject) {
    if (!isCompletedAssistantSummary(summary, expectedRequestId)) {
        setSmartSummaryState(elements, 'error');
        return;
    }

    const factsById = new Map();
    const duplicateFactIds = new Set();
    for (const fact of summary.facts) {
        if (!isRenderableAssistantFact(fact)) continue;
        if (factsById.has(fact.fact_id)) {
            factsById.delete(fact.fact_id);
            duplicateFactIds.add(fact.fact_id);
        } else if (!duplicateFactIds.has(fact.fact_id)) {
            factsById.set(fact.fact_id, fact);
        }
    }
    const referencedFacts = [];
    const seenReferences = new Set();
    for (const factId of summary.referenced_fact_ids) {
        if (typeof factId !== 'string' || !FACT_ID_PATTERN.test(factId) || seenReferences.has(factId)) continue;
        seenReferences.add(factId);
        const fact = duplicateFactIds.has(factId) ? null : factsById.get(factId);
        if (fact) referencedFacts.push(fact);
    }

    elements.explanation.textContent = summary.explanation;
    const factItems = referencedFacts.map((fact) => {
        const item = documentObject.createElement('li');
        item.textContent = formatAssistantFact(fact);
        return item;
    });
    elements.facts.replaceChildren(...factItems);
    elements.references.hidden = factItems.length === 0;
    setSmartSummaryState(elements, 'completed');
    elements.updateDisclosure?.();
}

function isCompletedAssistantSummary(summary, expectedRequestId) {
    return isRecord(summary)
        && summary.status === 'completed'
        && summary.request_id === expectedRequestId
        && typeof summary.request_id === 'string'
        && UUID_PATTERN.test(summary.request_id)
        && summary.language === 'ar'
        && typeof summary.explanation === 'string'
        && summary.explanation.trim() !== ''
        && summary.explanation.length <= 8000
        && Array.isArray(summary.facts)
        && summary.facts.length <= 10
        && Array.isArray(summary.referenced_fact_ids)
        && summary.referenced_fact_ids.length <= 10
        && summary.error_category === null;
}

function isRenderableAssistantFact(fact) {
    if (!isRecord(fact)
        || typeof fact.fact_id !== 'string'
        || !FACT_ID_PATTERN.test(fact.fact_id)
        || !isRecord(fact.value)
        || !(fact.unit === null || fact.unit === undefined || ALLOWED_FACT_UNITS.has(fact.unit))) return false;

    const { fact_type: type, value } = fact;
    if (type === 'reading_count') {
        return value.kind === 'count'
            && Object.hasOwn(COUNT_LABELS, value.metric)
            && (fact.unit === null || fact.unit === undefined)
            && isNonNegativeInteger(value.value)
            && value.value <= 1_000_000;
    }
    if (type === 'statistic') {
        return value.kind === 'statistic'
            && Object.hasOwn(MEASUREMENT_LABELS, value.metric)
            && fact.unit === MEASUREMENT_UNITS[value.metric]
            && ['complete', 'partial', 'insufficient_data'].includes(value.status)
            && isNonNegativeInteger(value.reading_count)
            && value.reading_count <= 1_000_000
            && ['mean', 'minimum', 'maximum'].some((field) => isNullableDecimalText(value[field]))
            && value.reading_count >= 2;
    }
    if (type === 'trend') {
        return value.kind === 'trend'
            && Object.hasOwn(MEASUREMENT_LABELS, value.metric)
            && fact.unit === MEASUREMENT_UNITS[value.metric]
            && value.status === 'complete'
            && ['increasing', 'decreasing', 'stable'].includes(value.direction)
            && isDecimalText(value.delta)
            && (value.percent_delta === null || isDecimalText(value.percent_delta))
            && isNonNegativeInteger(value.current_count) && value.current_count >= 2
            && isNonNegativeInteger(value.comparison_count) && value.comparison_count >= 2;
    }
    if (type === 'quality') {
        return value.kind === 'quality'
            && (fact.unit === null || fact.unit === undefined)
            && Array.isArray(value.warnings)
            && value.warnings.length > 0
            && value.warnings.every((warning) => ['incomplete_current_day', 'duplicate_timestamps', 'insufficient_data'].includes(warning));
    }
    return false;
}

function formatAssistantFact(fact) {
    const { fact_type: type, value, unit } = fact;
    if (type === 'reading_count') return `${COUNT_LABELS[value.metric]}: ${value.value}`;
    if (type === 'statistic') {
        const fields = [
            ['mean', 'المتوسط'], ['minimum', 'الحد الأدنى'], ['maximum', 'الحد الأعلى'],
        ].filter(([key]) => value[key] !== null && value[key] !== undefined)
            .map(([key, label]) => `${label}: ${value[key]} ${unit}`);
        return `${MEASUREMENT_LABELS[value.metric]} (${value.reading_count} قراءة)؛ ${fields.join('؛ ')}`;
    }
    if (type === 'trend') {
        const directions = { increasing: 'اتجاه تصاعدي', decreasing: 'اتجاه تنازلي', stable: 'اتجاه مستقر' };
        const samples = `${value.current_count} / ${value.comparison_count}`;
        const percent = value.percent_delta === null ? '' : `؛ التغير النسبي: ${value.percent_delta}%`;
        return `${MEASUREMENT_LABELS[value.metric]}: ${directions[value.direction]}؛ التغير: ${value.delta} ${unit}${percent}؛ عدد القراءات (الحالية/المقارنة): ${samples}`;
    }
    const warnings = {
        incomplete_current_day: 'الفترة الحالية غير مكتملة',
        duplicate_timestamps: 'توجد طوابع زمنية مكررة',
        insufficient_data: 'البيانات غير كافية لبعض المؤشرات',
    };
    return `ملاحظات جودة البيانات: ${value.warnings.map((warning) => warnings[warning]).join('؛ ')}`;
}

function isDecimalText(value) {
    return typeof value === 'string' && DECIMAL_TEXT_PATTERN.test(value);
}

function isNullableDecimalText(value) {
    return value === null || isDecimalText(value);
}

export function renderAnalyticsPresentation(section, response, documentObject = globalThis.document) {
    renderAnalyticsMetrics(section, response);
    renderTimeSeriesChart(section, 'blood_pressure', response.time_series.blood_pressure, documentObject);
    renderTimeSeriesChart(section, 'blood_glucose', response.time_series.blood_glucose, documentObject);
    renderTrends(section, response.trends, documentObject);
    renderDataQuality(section, response, documentObject);
}

function renderAnalyticsMetrics(section, response) {
    const slots = section.querySelectorAll('[data-analytics-metric]');
    const values = new Map();
    const set = (key, value) => values.set(key, value === null || value === undefined ? UNAVAILABLE_METRIC : String(value));
    const pressure = response?.metrics?.blood_pressure;
    const glucose = response?.metrics?.blood_glucose;
    const summary = response?.summary;

    if (isRecord(pressure) && isRecord(glucose) && isRecord(summary)) {
        set('summary.blood_pressure', SUMMARY_STATUS_MESSAGES[summary.blood_pressure] ?? UNAVAILABLE_METRIC);
        set('summary.blood_glucose', SUMMARY_STATUS_MESSAGES[summary.blood_glucose] ?? UNAVAILABLE_METRIC);
        set('blood_pressure.reading_count', `${pressure.reading_count} قراءة`);
        set('blood_pressure.systolic.unit', pressure.unit);
        set('blood_pressure.diastolic.unit', pressure.unit);
        for (const metric of ['systolic', 'diastolic', 'pulse']) {
            const statistic = pressure[metric];
            if (!isRecord(statistic)) continue;
            for (const field of ['mean', 'minimum', 'maximum']) {
                set(`blood_pressure.${metric}.${field}`, statistic.reading_count === 0 ? null : statistic[field]);
            }
        }
        set('blood_glucose.reading_count', `${glucose.reading_count} قراءة`);
        set('blood_glucose.unit', glucose.unit);
        for (const field of ['mean', 'minimum', 'maximum']) {
            set(`blood_glucose.${field}`, glucose.reading_count === 0 ? null : glucose[field]);
        }
        for (const context of ['fasting', 'after_meal', 'random', 'unspecified']) {
            const statistic = glucose.by_context?.[context];
            if (!isRecord(statistic)) continue;
            const prefix = `blood_glucose.by_context.${context}`;
            const count = statistic.reading_count;
            set(`${prefix}.reading_count`, count === 0 ? UNAVAILABLE_METRIC : `${count} قراءة`);
            for (const field of ['mean', 'minimum', 'maximum']) {
                set(`${prefix}.${field}`, count === 0 ? null : statistic[field]);
            }
        }
    }

    slots.forEach((slot) => {
        slot.textContent = values.get(slot.dataset.analyticsMetric) ?? UNAVAILABLE_METRIC;
    });
}

const COVERAGE_LABELS = {
    complete_day: 'تغطية يوم كامل',
    partial_current_day: 'اليوم الحالي غير مكتمل',
    partial_coverage_day: 'تغطية جزئية لهذا اليوم',
};
const TREND_METRICS = {
    systolic: { label: 'الضغط الانقباضي', unit: 'mmHg' },
    diastolic: { label: 'الضغط الانبساطي', unit: 'mmHg' },
    pulse: { label: 'النبض', unit: null },
    blood_glucose: { label: 'سكر الدم', unit: 'mmol/L' },
};
const DIRECTION_LABELS = { higher: 'أعلى', lower: 'أقل', unchanged: 'دون تغيير' };
const ANALYTICS_TIME_FORMATTER = new Intl.DateTimeFormat('ar-u-ca-gregory', {
    timeZone: ANALYTICS_TIME_ZONE,
    calendar: 'gregory',
    dateStyle: 'long',
    timeStyle: 'short',
});

function renderTimeSeriesChart(section, type, days, documentObject) {
    const svg = section.querySelector(`[data-analytics-chart="${type}"]`);
    const empty = section.querySelector(`[data-analytics-chart-empty="${type}"]`);
    const tableBody = section.querySelector(`[data-analytics-chart-table="${type}"]`);
    if (!svg || !empty || !tableBody || !documentObject) return;

    svg.replaceChildren();
    tableBody.replaceChildren();
    const pressure = type === 'blood_pressure';
    const series = pressure
        ? [
            { key: 'systolic_mean', label: 'الضغط الانقباضي', className: 'systolic' },
            { key: 'diastolic_mean', label: 'الضغط الانبساطي', className: 'diastolic' },
        ]
        : [{ key: 'mean', label: 'متوسط سكر الدم', className: 'glucose' }];
    const hasUsablePoint = days.some((day) => day.reading_count > 0
        && series.some(({ key }) => day[key] !== null && Number.isFinite(Number(day[key]))));

    if (hasUsablePoint) {
        svg.removeAttribute('hidden');
    } else {
        svg.setAttribute('hidden', '');
    }
    empty.hidden = hasUsablePoint;
    empty.textContent = hasUsablePoint
        ? ''
        : 'لا توجد قراءات متاحة لعرضها في هذا الرسم خلال الفترة المختارة.';
    svg.setAttribute('aria-label', pressure
        ? 'رسم بياني لمتوسط الضغط الانقباضي والانبساطي اليومي بوحدة mmHg؛ الأيام الأقدم إلى اليمين والأحدث إلى اليسار. النقاط المفتوحة تمثل تغطية يوم جزئية.'
        : 'رسم بياني لمتوسط سكر الدم اليومي بوحدة mmol/L؛ الأيام الأقدم إلى اليمين والأحدث إلى اليسار. النقاط المفتوحة تمثل تغطية يوم جزئية.');

    renderChartTable(tableBody, days, series, documentObject);
    if (!hasUsablePoint) return;

    const values = days.flatMap((day) => series
        .filter(({ key }) => day.reading_count > 0 && day[key] !== null)
        .map(({ key }) => Number(day[key])));
    let minimum = Math.min(...values);
    let maximum = Math.max(...values);
    if (minimum === maximum) {
        const padding = Math.max(Math.abs(minimum) * 0.05, 1);
        minimum -= padding;
        maximum += padding;
    }

    const chart = { left: 56, right: 700, top: 20, bottom: 218, width: 644, height: 198 };
    const makeSvg = (tag, text = '', attributes = {}) => createNode(documentObject, tag, text, attributes, true);
    for (let tick = 0; tick <= 4; tick += 1) {
        const ratio = tick / 4;
        const y = chart.bottom - ratio * chart.height;
        const value = minimum + ratio * (maximum - minimum);
        svg.append(makeSvg('line', '', { x1: chart.left, y1: y, x2: chart.right, y2: y, class: 'analytics-chart-gridline' }));
        svg.append(makeSvg('text', formatAxisValue(value, pressure), { x: chart.left - 8, y: y + 4, class: 'analytics-chart-y-label', 'text-anchor': 'end' }));
    }

    const xPosition = (index) => days.length <= 1
        ? (chart.left + chart.right) / 2
        : chart.right - index * (chart.width / (days.length - 1));
    const yPosition = (value) => chart.bottom - ((value - minimum) / (maximum - minimum)) * chart.height;
    const labelStride = Math.max(1, Math.ceil(days.length / 6));
    days.forEach((day, index) => {
        if (index % labelStride === 0 || index === days.length - 1) {
            svg.append(makeSvg('text', day.date, {
                x: xPosition(index), y: chart.bottom + 25, class: 'analytics-chart-x-label', 'text-anchor': 'middle',
            }));
        }
    });

    series.forEach(({ key, label, className }) => {
        let segment = [];
        const flush = () => {
            if (segment.length > 1) {
                const path = segment.map(({ x, y }, index) => `${index === 0 ? 'M' : 'L'} ${x} ${y}`).join(' ');
                svg.append(makeSvg('path', '', { d: path, class: `analytics-chart-line analytics-chart-line--${className}` }));
            }
            segment = [];
        };

        days.forEach((day, index) => {
            const value = day.reading_count > 0 && day[key] !== null ? Number(day[key]) : null;
            if (value === null || !Number.isFinite(value)) {
                flush();
                return;
            }

            const point = { x: xPosition(index), y: yPosition(value) };
            segment.push(point);
            const partial = day.coverage !== 'complete_day';
            const circle = makeSvg('circle', '', {
                cx: point.x, cy: point.y, r: 4.5,
                class: `analytics-chart-point analytics-chart-point--${className}${partial ? ' analytics-chart-point--partial' : ''}`,
            });
            const title = makeSvg('title', `${day.date} — ${label}: ${day[key]}${pressure ? ' mmHg' : ' mmol/L'}؛ ${COVERAGE_LABELS[day.coverage]}`);
            circle.append(title);
            svg.append(circle);
        });
        flush();
    });
}

function renderChartTable(tableBody, days, series, documentObject) {
    if (days.length === 0) {
        const row = createNode(documentObject, 'tr');
        const cell = createNode(documentObject, 'td', 'لا توجد أيام ضمن بيانات الرسم.', { colspan: String(series.length + 3) });
        row.append(cell);
        tableBody.append(row);
        return;
    }

    days.forEach((day) => {
        const row = createNode(documentObject, 'tr');
        appendCell(row, day.date, documentObject, 'th', { scope: 'row' });
        appendCell(row, String(day.reading_count), documentObject);
        series.forEach(({ key }) => {
            const value = day.reading_count === 0
                ? 'لا توجد قراءات مسجلة.'
                : day[key] === null ? 'لا تتوفر بيانات.' : String(day[key]);
            appendCell(row, value, documentObject);
        });
        appendCell(row, COVERAGE_LABELS[day.coverage], documentObject);
        tableBody.append(row);
    });
}

function renderTrends(section, trends, documentObject) {
    const container = section.querySelector('[data-analytics-trends]');
    if (!container || !documentObject) return;
    container.replaceChildren();

    Object.entries(TREND_METRICS).forEach(([key, metric]) => {
        const trend = trends[key];
        const card = createNode(documentObject, 'article', '', { class: 'patient-workspace-analytics-trend-card' });
        card.append(createNode(documentObject, 'h5', metric.label));

        if (trend.status === 'not_requested') {
            card.append(createNode(documentObject, 'p', 'لم يتم تفعيل مقارنة الفترة السابقة.'));
        } else if (trend.status === 'insufficient_data') {
            card.append(createNode(documentObject, 'p', 'لا تتوفر بيانات كافية لحساب الاتجاه.'));
        } else {
            card.append(createNode(documentObject, 'p', `الاتجاه: ${DIRECTION_LABELS[trend.direction]}`));
            if (metric.unit && trend.delta !== null) {
                card.append(createNode(documentObject, 'p', `فرق المتوسط: ${trend.delta} ${metric.unit}`));
            }
            card.append(createNode(documentObject, 'p', trend.percent_delta === null
                ? 'نسبة التغير غير متاحة.'
                : `نسبة التغير: ${trend.percent_delta}%`));
        }

        container.append(card);
    });
}

function renderDataQuality(section, response, documentObject) {
    const overview = section.querySelector('[data-analytics-quality-overview]');
    const details = section.querySelector('[data-analytics-quality-details]');
    if (!overview || !details || !documentObject) return;
    overview.replaceChildren();
    details.replaceChildren();

    const quality = response.data_quality;
    const comparisonRequested = response.analysis.comparison_window !== null;
    const overviewLine = (label, counts) => `${label}: ضغط الدم ${counts.blood_pressure}، سكر الدم ${counts.blood_glucose}`;
    overview.append(createNode(documentObject, 'p', overviewLine('القراءات المستلمة في الفترة الحالية', quality.received.current)));
    overview.append(createNode(documentObject, 'p', overviewLine('القراءات المشمولة في التحليل الحالي', quality.included.current)));
    if (comparisonRequested) {
        overview.append(createNode(documentObject, 'p', overviewLine('القراءات المستلمة في فترة المقارنة', quality.received.comparison)));
        overview.append(createNode(documentObject, 'p', overviewLine('القراءات المشمولة في فترة المقارنة', quality.included.comparison)));
    } else {
        overview.append(createNode(documentObject, 'p', 'لم يتم تفعيل مقارنة الفترة السابقة.'));
    }

    const addSection = (heading, paragraphs) => {
        if (paragraphs.length === 0) return;
        const block = createNode(documentObject, 'section', '', { class: 'patient-workspace-analytics-quality-group' });
        block.append(createNode(documentObject, 'h5', heading));
        paragraphs.forEach((text) => block.append(createNode(documentObject, 'p', text)));
        details.append(block);
    };
    const windows = comparisonRequested ? ['current', 'comparison'] : ['current'];
    const windowLabel = { current: 'الفترة الحالية', comparison: 'فترة المقارنة' };
    const typeLabel = { blood_pressure: 'ضغط الدم', blood_glucose: 'سكر الدم' };

    const excluded = [];
    const duplicates = [];
    const pulse = [];
    for (const window of windows) {
        for (const type of ['blood_pressure', 'blood_glucose']) {
            const item = quality.excluded[window][type];
            if (item.after_as_of > 0) excluded.push(`${windowLabel[window]} — ${typeLabel[type]}: ${item.after_as_of} قراءة بعد وقت التحليل.`);
            if (item.outside_window > 0) excluded.push(`${windowLabel[window]} — ${typeLabel[type]}: ${item.outside_window} قراءة خارج الفترة المحددة.`);
            const groups = quality.duplicate_timestamp_groups[window][type];
            const excess = quality.duplicate_excess_readings[window][type];
            if (groups > 0 || excess > 0) duplicates.push(`${windowLabel[window]} — ${typeLabel[type]}: ${groups} مجموعات أوقات متطابقة، و${excess} قراءات زائدة ضمن هذه المجموعات.`);
        }
        if (quality.null_pulse_count[window] > 0) pulse.push(`${windowLabel[window]}: ${quality.null_pulse_count[window]} قراءة ضغط دون قيمة نبض.`);
    }
    addSection('القراءات المستبعدة', excluded);
    addSection('تكرار وقت القياس', duplicates);
    addSection('قيم النبض غير المتوفرة', pulse);

    const coverage = [];
    for (const window of windows) {
        for (const type of ['blood_pressure', 'blood_glucose']) {
            const days = quality.day_coverage[window][type];
            for (const date of days.fully_missing_days) coverage.push(`${windowLabel[window]} — ${typeLabel[type]}، ${date}: لم تُسجل قراءات في هذا اليوم.`);
            for (const date of days.partial_coverage_days) coverage.push(`${windowLabel[window]} — ${typeLabel[type]}، ${date}: بيانات هذا اليوم غير مكتملة.`);
        }
    }
    addSection('تغطية الأيام', coverage);

    if (quality.incomplete_current_day !== null) {
        const day = quality.incomplete_current_day;
        addSection('اليوم الحالي غير مكتمل', [
            `التاريخ: ${day.date}.`,
            `حتى وقت ${formatCutoffInAden(day.cutoff_utc)}: ضغط الدم ${day.blood_pressure_readings} قراءة، وسكر الدم ${day.blood_glucose_readings} قراءة.`,
        ]);
    }
    addSection('ملاحظات التحليل', quality.warnings);
    if (details.childElementCount === 0) {
        details.append(createNode(documentObject, 'p', 'لا توجد ملاحظات إضافية ضمن بيانات هذه الفترة.'));
    }
}

function formatCutoffInAden(value) {
    const instant = new Date(value);
    return Number.isFinite(instant.getTime()) ? ANALYTICS_TIME_FORMATTER.format(instant) : 'الوقت غير متاح';
}

function formatAxisValue(value, integer) {
    return integer ? Number(value).toFixed(0) : Number(value).toFixed(2);
}

function createNode(documentObject, tag, text = '', attributes = {}, svg = false) {
    const element = svg
        ? documentObject.createElementNS('http://www.w3.org/2000/svg', tag)
        : documentObject.createElement(tag);
    if (text !== '') element.textContent = text;
    for (const [key, value] of Object.entries(attributes)) element.setAttribute(key, String(value));
    return element;
}

function appendCell(row, text, documentObject, tag = 'td', attributes = {}) {
    row.append(createNode(documentObject, tag, text, attributes));
}

function errorMessage(error) {
    const status = error?.response?.status;
    if (Object.hasOwn(HTTP_ERROR_MESSAGES, status)) return HTTP_ERROR_MESSAGES[status];
    if (error?.code === 'ECONNABORTED' || error?.code === 'ETIMEDOUT') {
        return 'استغرق طلب التحليل وقتاً أطول من المسموح. يرجى المحاولة مجدداً.';
    }
    if (error?.response) return 'تعذر إكمال التحليل حالياً. يرجى المحاولة مجدداً.';
    if (error?.code === 'INVALID_ANALYTICS_RESPONSE') return 'تعذر إكمال التحليل حالياً. يرجى المحاولة مجدداً.';
    return 'تعذر الاتصال بالخادم. تحقق من الاتصال وحاول مجدداً.';
}

function responseValidationError() {
    return Object.assign(new TypeError('Invalid analytics response'), { code: 'INVALID_ANALYTICS_RESPONSE' });
}

function isCanceledRequest(error) {
    return error?.name === 'CanceledError' || error?.code === 'ERR_CANCELED';
}

function selectionError(code) {
    return Object.assign(new TypeError('Invalid analytics selection'), { code });
}

function isCalendarDate(value) {
    const match = /^(\d{4})-(\d{2})-(\d{2})$/.exec(value);
    if (!match) return false;
    const year = Number(match[1]);
    const month = Number(match[2]);
    const day = Number(match[3]);
    if (year < 1 || month < 1 || month > 12 || day < 1 || day > 31) return false;
    const candidate = new Date(0);
    candidate.setUTCFullYear(year, month - 1, day);
    candidate.setUTCHours(0, 0, 0, 0);
    return candidate.getUTCFullYear() === year
        && candidate.getUTCMonth() + 1 === month
        && candidate.getUTCDate() === day;
}

function isRecord(value) {
    return typeof value === 'object' && value !== null && !Array.isArray(value);
}

function hasKeys(value, keys) {
    return isRecord(value) && keys.every((key) => Object.hasOwn(value, key));
}

function isNonNegativeInteger(value) {
    return Number.isInteger(value) && value >= 0;
}

function isStringList(value) {
    return Array.isArray(value) && value.every((item) => typeof item === 'string');
}

function isUtcDateTime(value) {
    if (typeof value !== 'string') return false;
    const match = /^(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2}):(\d{2})(?:\.(\d{1,6}))?(?:Z|\+00:00)$/.exec(value);
    if (!match) return false;
    const [, yearText, monthText, dayText, hourText, minuteText, secondText] = match;
    const year = Number(yearText);
    const month = Number(monthText);
    const day = Number(dayText);
    const hour = Number(hourText);
    const minute = Number(minuteText);
    const second = Number(secondText);
    if (year < 1 || month < 1 || month > 12 || day < 1 || hour > 23 || minute > 59 || second > 59) return false;
    return isCalendarDate(`${yearText}-${monthText}-${dayText}`);
}

function isWindow(value) {
    return hasKeys(value, ['start_utc', 'end_utc'])
        && isUtcDateTime(value.start_utc)
        && isUtcDateTime(value.end_utc)
        && Date.parse(value.end_utc) > Date.parse(value.start_utc);
}

function isAnalysis(value, expected) {
    return hasKeys(value, ['period', 'timezone', 'as_of', 'current_window', 'comparison_window'])
        && value.period === expected.period
        && value.timezone === expected.timezone
        && isUtcDateTime(value.as_of)
        && isWindow(value.current_window)
        && (value.comparison_window === null || isWindow(value.comparison_window));
}

function isSummary(value) {
    return hasKeys(value, ['blood_pressure', 'blood_glucose'])
        && ANALYSIS_STATUSES.has(value.blood_pressure)
        && ANALYSIS_STATUSES.has(value.blood_glucose);
}

function isDecimalStatistic(value) {
    return value === null || (typeof value === 'string' && /^\d+\.\d{2}$/.test(value));
}

function isIntegerStatistic(value) {
    return hasKeys(value, ['reading_count', 'mean', 'minimum', 'maximum'])
        && isNonNegativeInteger(value.reading_count)
        && isDecimalStatistic(value.mean)
        && (value.minimum === null || (Number.isInteger(value.minimum) && value.minimum >= 1 && value.minimum <= 65_535))
        && (value.maximum === null || (Number.isInteger(value.maximum) && value.maximum >= 1 && value.maximum <= 65_535));
}

function isGlucoseStatistic(value) {
    return hasKeys(value, ['reading_count', 'mean', 'minimum', 'maximum'])
        && isNonNegativeInteger(value.reading_count)
        && isDecimalStatistic(value.mean)
        && isDecimalStatistic(value.minimum)
        && isDecimalStatistic(value.maximum);
}

function isMetrics(value) {
    if (!hasKeys(value, ['blood_pressure', 'blood_glucose'])) return false;
    const pressure = value.blood_pressure;
    const glucose = value.blood_glucose;
    if (!hasKeys(pressure, ['reading_count', 'unit', 'systolic', 'diastolic', 'pulse'])
        || !isNonNegativeInteger(pressure.reading_count)
        || pressure.unit !== 'mmHg'
        || !isIntegerStatistic(pressure.systolic)
        || !isIntegerStatistic(pressure.diastolic)
        || !isIntegerStatistic(pressure.pulse)
        || !hasKeys(glucose, ['reading_count', 'unit', 'mean', 'minimum', 'maximum', 'by_context'])
        || !isNonNegativeInteger(glucose.reading_count)
        || glucose.unit !== 'mmol/L'
        || !isDecimalStatistic(glucose.mean)
        || !isDecimalStatistic(glucose.minimum)
        || !isDecimalStatistic(glucose.maximum)
        || !hasKeys(glucose.by_context, ['fasting', 'after_meal', 'random', 'unspecified'])) return false;

    return ['fasting', 'after_meal', 'random', 'unspecified']
        .every((context) => isGlucoseStatistic(glucose.by_context[context]));
}

function isDateString(value) {
    return typeof value === 'string' && /^\d{4}-\d{2}-\d{2}$/.test(value) && isCalendarDate(value);
}

function isTimeSeries(value) {
    if (!hasKeys(value, ['blood_pressure', 'blood_glucose'])
        || !Array.isArray(value.blood_pressure) || !Array.isArray(value.blood_glucose)) return false;
    const pressureValid = value.blood_pressure.every((day) => hasKeys(day, [
        'date', 'reading_count', 'systolic_mean', 'diastolic_mean', 'coverage',
    ]) && isDateString(day.date)
        && isNonNegativeInteger(day.reading_count)
        && isDecimalStatistic(day.systolic_mean)
        && isDecimalStatistic(day.diastolic_mean)
        && COVERAGE_VALUES.has(day.coverage));
    const glucoseValid = value.blood_glucose.every((day) => hasKeys(day, [
        'date', 'reading_count', 'mean', 'coverage',
    ]) && isDateString(day.date)
        && isNonNegativeInteger(day.reading_count)
        && isDecimalStatistic(day.mean)
        && COVERAGE_VALUES.has(day.coverage));
    return pressureValid && glucoseValid;
}

function isTrends(value) {
    const metrics = ['systolic', 'diastolic', 'pulse', 'blood_glucose'];
    return hasKeys(value, metrics) && metrics.every((metric) => {
        const trend = value[metric];
        return hasKeys(trend, ['status', 'delta', 'percent_delta', 'direction'])
            && TREND_STATUSES.has(trend.status)
            && (trend.delta === null || (typeof trend.delta === 'string' && /^-?\d+\.\d{2}$/.test(trend.delta)))
            && (trend.percent_delta === null || (typeof trend.percent_delta === 'string' && /^-?\d+\.\d{2}$/.test(trend.percent_delta)))
            && (trend.direction === null || ['higher', 'lower', 'unchanged'].includes(trend.direction))
            && (trend.status === 'complete'
                ? trend.delta !== null && trend.direction !== null
                : trend.delta === null && trend.percent_delta === null && trend.direction === null);
    });
}

function isWindowCounts(value) {
    return hasKeys(value, ['current', 'comparison'])
        && ['current', 'comparison'].every((window) => hasKeys(value[window], ['blood_pressure', 'blood_glucose'])
            && isNonNegativeInteger(value[window].blood_pressure)
            && isNonNegativeInteger(value[window].blood_glucose));
}

function isWindowExcluded(value) {
    return hasKeys(value, ['current', 'comparison'])
        && ['current', 'comparison'].every((window) => hasKeys(value[window], ['blood_pressure', 'blood_glucose'])
            && ['blood_pressure', 'blood_glucose'].every((type) => hasKeys(value[window][type], ['after_as_of', 'outside_window'])
                && isNonNegativeInteger(value[window][type].after_as_of)
                && isNonNegativeInteger(value[window][type].outside_window)));
}

function isWindowDuplicates(value) {
    return isWindowCounts(value);
}

function isDayCoverage(value) {
    return hasKeys(value, ['current', 'comparison'])
        && ['current', 'comparison'].every((window) => hasKeys(value[window], ['blood_pressure', 'blood_glucose'])
            && ['blood_pressure', 'blood_glucose'].every((type) => hasKeys(value[window][type], ['fully_missing_days', 'partial_coverage_days'])
                && isStringList(value[window][type].fully_missing_days)
                && value[window][type].fully_missing_days.every(isDateString)
                && isStringList(value[window][type].partial_coverage_days)
                && value[window][type].partial_coverage_days.every(isDateString)));
}

function isDataQuality(value) {
    if (!hasKeys(value, [
        'received', 'included', 'excluded', 'duplicate_timestamp_groups', 'duplicate_excess_readings',
        'null_pulse_count', 'incomplete_current_day', 'day_coverage', 'warnings',
    ]) || !isWindowCounts(value.received)
        || !isWindowCounts(value.included)
        || !isWindowExcluded(value.excluded)
        || !isWindowDuplicates(value.duplicate_timestamp_groups)
        || !isWindowDuplicates(value.duplicate_excess_readings)
        || !hasKeys(value.null_pulse_count, ['current', 'comparison'])
        || !isNonNegativeInteger(value.null_pulse_count.current)
        || !isNonNegativeInteger(value.null_pulse_count.comparison)
        || !isDayCoverage(value.day_coverage)
        || !isStringList(value.warnings)) return false;

    const incomplete = value.incomplete_current_day;
    return incomplete === null || (hasKeys(incomplete, [
        'date', 'cutoff_utc', 'blood_pressure_readings', 'blood_glucose_readings',
    ]) && isDateString(incomplete.date)
        && isUtcDateTime(incomplete.cutoff_utc)
        && isNonNegativeInteger(incomplete.blood_pressure_readings)
        && isNonNegativeInteger(incomplete.blood_glucose_readings));
}
