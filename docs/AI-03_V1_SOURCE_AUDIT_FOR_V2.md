# AI-03 V1 Source Audit — Preparation for AI-03 V2 Contract Design

**Audit type:** Repository source and test inspection; documentation only
**Status:** Source review complete. No application code or tests were changed or run.
**Architecture constraint:** Python AI-03 remains the authoritative patient-data analytics calculator. Laravel authorizes, retrieves, prepares, calls, validates, and maps results; it must not independently reproduce AI-03 statistics.

## 1. Executive Summary

The repository contains an implemented, strict AI-03 V1 HTTP contract at POST /api/v1/analytics. It accepts one current period and, optionally, one rule-constrained preceding comparison period. Both blood-pressure and blood-glucose arrays are required for each supplied reading set, although either may be empty. A single response contains fixed aggregate, daily time-series, trend, data-quality, and period metadata for both metrics. The response echoes request_id and period/window identities, but the request has no operation_id and the contract does not represent a variable list of operations.

V1 supports glucose mean/minimum/maximum/count, glucose-by-context summaries, current-period daily glucose means, blood-pressure systolic/diastolic/pulse aggregates, current-period daily systolic/diastolic means, counts, and fixed metric trend outputs for an optional comparison. Trend eligibility is at least two eligible readings across two distinct local dates in both periods for that metric; pulse eligibility uses non-null pulse readings. Empty or insufficient data is represented in a successful typed response, not as an operation-level error.

V1 returns extrema values only. It receives timestamps but no source-reading ID, and neither aggregate output identifies which reading produced an extremum. Daily series includes every represented local date in the current window, including zero-count dates; data_quality.day_coverage separately reports metric-specific fully_missing_days for fully covered days with no eligible record and partial_coverage_days for partial boundary days. These fields are not named assistant operations and do not assert whether the patient measured or missed a scheduled measurement.

The key V2 contract gaps are named operation correlation/status, extrema timestamps and stable source references, flexible period/comparison groups, and explicit operation-level partial execution. A V2-compatible design must account for fixed V1 schemas, existing resource caps, the no-partial-response behavior on timeout, and the lack of any aggregate per-assistant-turn budget. The current source is sufficient to begin deliberate V2 contract design, but schema decisions and resource-budget policy remain open; this audit does not make those decisions.

## 2. Inspected Repository Scope

Inspection covered the Python application, schemas, analytics modules, middleware, error/logging paths, and relevant tests; Laravel analytics integration and current assistant date/fact/read limits were also inspected.

| Area | Source inspected |
|---|---|
| FastAPI initialization and route registration | python-service/app/main.py:20-87; python-service/app/api/v1/router.py:1-9 |
| AI-03 endpoint | python-service/app/api/v1/endpoints/analytics.py:1-23 |
| Request schema and period validation | python-service/app/schemas/analytics_request.py:1-299 |
| Response schema | python-service/app/schemas/analytics_response.py:1-239 |
| Calculation orchestration and timeout isolation | python-service/app/analytics/service.py:1-160; python-service/app/analytics/worker.py:1-21 |
| Calculators | python-service/app/analytics/blood_pressure.py; blood_glucose.py; _decimal.py; time_series.py; data_quality.py; trends.py |
| Resource middleware and service authentication | python-service/app/middleware/resource_limits.py:1-279; python-service/app/middleware/service_api_key.py:1-67 |
| Error handling and logging | python-service/app/core/errors.py:1-110; python-service/app/core/logging.py:1-15 |
| Analytics tests inspected | python-service/tests/test_analytics_calculations.py; test_analytics_schemas.py; test_analytics_endpoint.py; test_analytics_trends.py; test_analytics_time_series.py; test_analytics_data_quality.py; test_resource_limits.py; test_errors.py |
| Laravel orchestration and request construction | app/Modules/Intelligence/Application/AnalyticsApplicationService.php:18-127; AnalyticsReadingRepository.php:11-83; AnalyticsRequestBuilder.php:12-113 |
| Laravel HTTP client and response validation | app/Modules/Intelligence/Services/AnalyticsServiceClient.php:38-650 |
| Assistant limits and integration | app/Modules/Intelligence/Http/Requests/AssistantConversationRequest.php:13-116; AssistantConversationApplicationService.php:40-190; AssistantFactBuilder.php; AssistantHealthFactBuilder.php; AssistantMedicationFactBuilder.php; python-service/app/assistant/schemas.py:13,390-485; app/Modules/MedicationAdherence/Application/AssistantMedicationReadService.php:19-64 |
| Existing design reference | docs/AI-03_ANALYTICS_DESIGN.md (used as context only; implementation findings below are based on source) |

No relevant application source area was unavailable: both Python service and Laravel source are in this repository. No standalone AI-05-B or AI-06-02 reference was needed for this audit. Existing tests were read but not executed.

## 3. Actual V1 API Contract

### Endpoint and boundary

- POST /api/v1/analytics, implemented by analytics() in python-service/app/api/v1/endpoints/analytics.py:17-23. FastAPI applies AnalyticsResponseOutput as the response model.
- The service API-key middleware protects /api/* except GET /api/v1/health. Missing/incorrect credentials return 401; invalid server-side key configuration returns 503 (python-service/app/middleware/service_api_key.py:24-61). In main.py:77-80, the key middleware is registered outside resource protection, so protected requests are authenticated before analytics body inspection.
- Analytics work is delegated to an isolated subprocess. Input is not logged by the endpoint. Generic error handling avoids logging exception text/payloads (service.py:136-160; core/errors.py:103-110).

### Request fields

AnalyticsRequestInput is strict: extra fields are forbidden (analytics_request.py:19-21, 196-202). Required top-level fields:

| Field | Type/constraints |
|---|---|
| contract_version | Literal string "1" |
| request_id | UUID |
| as_of | ISO timestamp with timezone; must be UTC |
| analysis_period | Strict AnalysisPeriodInput |
| current_readings | Required MeasurementSetInput |
| comparison_readings | Optional MeasurementSetInput; required exactly when a comparison window is supplied |

AnalysisPeriodInput fields: period is 7d, 30d, 90d, or custom; timezone is an available IANA zone; custom periods require start_date and end_date as YYYY-MM-DD and end_date cannot precede start_date. Preset periods reject custom date fields. current_window is required, UTC, and positive duration; comparison_window is optional and has the same window shape (analytics_request.py:131-193).

Each MeasurementSetInput requires both blood_pressure_readings and blood_glucose_readings arrays; arrays may be empty. BP entries require measured_at, integer systolic and diastolic in 1..65,535, optional pulse in 1..65,535, and unit mmHg. Glucose entries require measured_at, positive finite decimal-string value (max 8 digits/3 decimal places), unit mg/dL or mmol/L, and context fasting, after_meal, random, or unspecified (analytics_request.py:86-128). Timestamps are timezone-aware ISO values normalized to UTC. No reading identifier or operation identifier is accepted.

### Period/window behavior

- Preset current dates end on the local as_of date and cover the selected inclusive 7/30/90 calendar days. Custom start cannot be after local as_of; custom future end is clipped to as_of when deriving current_window.
- Laravel must supply UTC half-open windows consistent with timezone, period, dates, and as_of. A timestamp at start is included; at end it is excluded.
- Comparison window and comparison_readings must be supplied together. Comparison must not overlap current and must end no later than current start.
- A partial current window (as_of before the nominal end of its local day) requires the immediately preceding equal elapsed-duration comparison. A complete current window requires the immediately preceding equal number of local calendar dates. The enclosing span of current plus comparison is capped at 365 local dates (analytics_request.py:216-299).

### Response fields

AnalyticsResponseOutput is strict and requires contract_version, algorithm_version, request_id, status, analysis, summary, metrics, time_series, trends, data_quality, and limitations (analytics_response.py:18-20, 223-239).

- analysis echoes period, timezone, UTC as_of, current_window, optional comparison_window.
- summary gives blood_pressure and blood_glucose statuses: complete, partial, or insufficient_data.
- metrics always contains blood_pressure and blood_glucose. BP includes overall reading_count, unit mmHg, and systolic/diastolic/pulse count, mean, minimum, maximum; pulse statistics ignore null pulse values. Glucose includes count, canonical mmol/L, mean/minimum/maximum, and the same statistics grouped by the four input contexts.
- time_series contains blood_pressure and blood_glucose daily arrays for the current window. A BP day contains date, reading_count, systolic_mean, diastolic_mean, coverage. A glucose day contains date, reading_count, mean, coverage. Empty represented dates are present with zero count and null means.
- trends has fixed systolic, diastolic, pulse, and blood_glucose entries. Each has status not_requested, complete, or insufficient_data; delta, percent_delta, and direction higher/lower/unchanged are nullable.
- data_quality contains received/included counts, after_as_of/outside_window exclusions, duplicate timestamp group and excess counts, null pulse counts, optional incomplete_current_day, metric-specific day coverage by current/comparison, and warnings.

### Validation and error envelope

Schema errors are HTTP 422 validation_error with a safe message and details limited to field locations and Pydantic error types (core/errors.py:90-101). Extra/unknown fields, invalid enums, malformed/naive timestamps, invalid units, inconsistent windows, and invalid date relationships fail request validation. Invalid but timezone-aware reading timestamps outside their supplied window or after as_of are accepted as input, excluded from calculation, and counted in data_quality rather than rejecting the whole request.

Observed endpoint-level errors: body too large is 413 request_too_large; count limit exceeded is 422 analysis_limit_exceeded; analytics timeout is 504 processing_timeout with a generic message; unexpected errors are 500 internal_error. Invalid credential is 401 service_authentication_failed; missing/invalid configured key is 503 service_authentication_unavailable. There is no V1 unsupported-operation error because operation selection is not a request concept; schema-invalid values/fields fail at request level.

## 4. Analytics Capability Matrix

| Capability | V1 Status | Endpoint/Schema | Implementation Evidence | Limitations |
|---|---|---|---|---|
| Mean glucose | Supported | POST /api/v1/analytics; BloodGlucoseMetricsOutput | blood_glucose.py:19-55; test_analytics_calculations.py::test_blood_glucose_single_and_multiple_mmol_readings | All eligible readings are averaged; canonical mmol/L; no source-level filters beyond window/as_of. |
| Minimum/maximum glucose values | Supported | Same; BloodGlucoseMetricsOutput | blood_glucose.py; test_analytics_calculations.py::test_blood_glucose_empty_statistics_and_contexts | Values only; no timestamp or source reading reference. |
| Glucose by context | Supported | Same; by_context schema | blood_glucose.py; test_analytics_calculations.py::test_all_glucose_contexts_have_independent_statistics_and_empty_groups | Fixed input context enum; not arbitrary groups. |
| Glucose daily series | Supported | Same; TimeSeriesOutput.blood_glucose | time_series.py:100-176; test_analytics_time_series.py | Current window only; daily mean/count/coverage, not individual readings. |
| BP aggregate statistics | Supported | Same; BloodPressureMetricsOutput | blood_pressure.py:10-38; test_analytics_calculations.py | Systolic/diastolic/pulse aggregates; null pulse excluded only from pulse sub-statistics. |
| BP daily series | Partially Supported | Same; TimeSeriesOutput.blood_pressure | time_series.py:124-148; test_analytics_time_series.py | Daily systolic/diastolic means and count for current only; no daily pulse mean or comparison daily series. |
| Reading counts | Supported | Same; metrics and data_quality counts | service.py:46-78; data_quality.py:205-222 | Counts are per fixed metric/window context, not selectable operation counts. received counts include supplied array entries; included counts reflect eligible window/as_of records. |
| Trends | Supported | Same; TrendsOutput | trends.py:42-136; test_analytics_trends.py | Fixed trend set. Requires at least two eligible values on two local dates in each period. Percent is null for zero comparison mean; no operation selection. |
| Current and comparison-period analytics | Partially Supported | AnalysisPeriodInput and comparison_readings | analytics_request.py:216-299; service.py:80-115 | One current and at most one prescribed preceding comparison. Metric aggregates/trends include both; time_series is current only. |
| Named assistant operation execution | Not Supported | No operation list in request schema | AnalyticsRequestInput fields at analytics_request.py:196-202 | Request is a fixed analytics bundle, not a multi-operation plan. |
| Per-operation no-data/partial status | Not Supported | Fixed category statuses only | service.py:65-78, 118-133; response schema | No operation IDs or independently failing operation results. Category statuses can be partial/insufficient_data. |
| Extrema timestamps/source IDs | Not Supported | No fields in request/response | Reading inputs at analytics_request.py:86-110; metric outputs at analytics_response.py:55-90 | Timestamp is received but is not carried into extrema outputs; source IDs are not accepted. |
| Named reading_days/missing_days | Partially Supported | time_series and data_quality.day_coverage | time_series.py:100-176; data_quality.py:85-111 | Related date coverage exists, but not named operation semantics; see Section 6. |
| Arbitrary comparison groups/multiple periods | Not Supported | Single comparison_window and comparison_readings | analytics_request.py:154-160, 248-274 | Only one current and optional rule-derived preceding comparison. |

## 5. Extrema and Source Reference Findings

V1 input timestamps are parsed, normalized to UTC, and used for window eligibility. The request does not include any source reading ID. The aggregate BP output contains value-only minimum/maximum fields per systolic, diastolic, and pulse statistic; the glucose output contains value-only minimum/maximum fields (analytics_request.py:86-110; analytics_response.py:55-90). The implementation uses min()/max() over values and does not return the matched input record (blood_pressure.py:10-20; blood_glucose.py).

Therefore:

1. Extrema value: supported.
2. Timestamp of the winning source reading: not supported by the analytics response.
3. Stable source reading identifier/reference: not supported by either contract.
4. Tie behavior: the emitted minimum/maximum value is unambiguous, but V1 does not select or disclose which tied reading is the source. The response makes no tie-selection guarantee.
5. Timezone boundary behavior: analytics windows are UTC half-open; local dates are derived for daily grouping. This does not add timestamp provenance to aggregate extrema.

The assistant can retrieve individual period readings through separate Laravel paths, but that is not an AI-03 extrema source reference and cannot be treated as an AI-03 operation result. Any future extrema provenance must be added to the AI-03 contract and preserve a source identity through input, eligibility filtering, tie policy, and response validation.

## 6. Reading Days and Missing Days Findings

time_series is generated for every local date with positive overlap in the current window (time_series.py:31-64, 100-176). Each metric’s daily row includes date and reading_count; zero-count rows have null means. Thus the date keys can show current-window dates with at least one eligible reading, and zero-count rows show dates without eligible readings. These rows are not a named operation result and there is no comparison-period daily series.

data_quality.day_coverage carries current and comparison entries separately, each with blood_pressure and blood_glucose entries (analytics_response.py:196-219). For each metric/window:

- fully_missing_days includes only fully covered local dates whose included reading count for that metric is zero (data_quality.py:85-111).
- partial_coverage_days includes every date whose requested window covers only part of that date, including a partial current date at as_of. It is a boundary/coverage classification, not evidence that measurements are absent or partial in a clinical sense.
- Coverage is metric-specific. A date may be fully missing for glucose and not for BP, or vice versa.
- Incomplete current day separately gives the local date, UTC cutoff, and BP/glucose reading counts through the cutoff.
- A wholly skipped local date is omitted rather than fabricated by time-series date coverage.

The reading arrays are the authorized records Laravel supplied. “No reading” means no eligible record reached the calculation for that metric/date. It does not establish that the patient did not measure, missed a scheduled reading, or missed medication. Also, future custom end dates are clipped at as_of, so future days are not reported as missing.

V1 can supply useful building blocks for reading-day and missing-day answers, but it does not provide an operation-level contract that names the requested metric/window/result or an explicit completeness guarantee for that operation. Consumers must preserve that distinction.

## 7. Period Comparison Findings

Comparison is optional and singular. When requested, the caller supplies one comparison_window and one comparison_readings set. The window must not overlap current and must match one of two rules: preceding equal elapsed duration when the current window is partial at as_of, or immediately preceding equal-length local calendar dates when current is complete (analytics_request.py:248-274).

Trend calculations are fixed per BP systolic, diastolic, pulse, and glucose. They compare means of eligible raw readings for each period, not the difference between daily means. Eligibility requires at least two values across at least two distinct local dates in each period. For pulse, only non-null values/dates qualify. Insufficient comparisons return insufficient_data and null trend values, while category/overall response status can be partial; the API still returns aggregate metrics and quality fields (trends.py:56-82, 91-136; service.py:65-133).

There is no arbitrary comparison-group identifier, multiple comparison list, non-adjacent comparison selection, or independently requested period bundle. Comparison support does not imply support for arbitrary operation-to-period pairings.

## 8. Multi-Operation and Batching Findings

One AI-03 request computes both fixed metrics and their fixed output families. It requires both metric arrays in current_readings, and both in comparison_readings when comparison is present. Therefore compatible BP and glucose analytics are batched together without a V2 change, even if a caller has no values for one metric (send an empty array).

The contract does not support multiple arbitrary current windows, multiple independent comparisons, arbitrary operation names, per-operation requested fields, dependencies, or operation_id. The response can be correlated to a request via request_id and to the period via analysis period/timezone/as_of/current_window/comparison_window. That permits Laravel to associate one response with one AI-03 request and window bundle; it does not correlate separate operation results within a bundle.

Current Laravel integration builds a request UUID and one V1 payload in AnalyticsRequestBuilder, calls AI-03 through AnalyticsApplicationService, and validates request/period/window correlation in AnalyticsServiceClient. The assistant statistics path invokes this existing analytics application service and maps validated fixed outputs into facts. These are integration-level request IDs/facts, not AI-03 operation IDs.

Compatible BP+glucose outputs are already one request. Separate calls could represent independently supported windows in a future orchestrator, but each call is a separate V1 bundle and the current assistant flow does not expose a V2 multi-operation fan-out contract. Splitting a single logical oversized range across calls would evade the intended per-request bounds unless a distinct aggregate turn budget also constrained it.

## 9. Failure and Partial-Result Findings

| Condition | Current observable behavior |
|---|---|
| Invalid schema, extra field, metric/unit/context invalid, invalid timestamp, period/window mismatch | Request-level HTTP 422 validation_error with safe field location/type details. |
| Body larger than 8 MiB | Request-level HTTP 413 request_too_large. |
| More than 10,000 items in any recognized metric/window array or more than 40,000 total | Request-level HTTP 422 analysis_limit_exceeded before Pydantic analytics parsing. |
| Empty metric arrays/current metric has no eligible records | HTTP 200 typed response; that metric status is insufficient_data. Both metrics empty yields overall insufficient_data; one unavailable and one complete yields partial. |
| Requested comparison lacks enough readings/dates | HTTP 200; affected trend is insufficient_data with null values and relevant category/overall status can be partial. There is no operation-level partial object. |
| Valid timestamps outside the supplied window or after as_of | Accepted but excluded and counted in data_quality. Out-of-window and after-as_of have separate counters; after-as_of takes precedence. |
| Custom start after local as_of; malformed/invalid period dates; invalid timezone/window | Request-level 422. A custom future end after a valid start is clipped to as_of when expected current_window is validated. |
| Analytics compute exceeds 10 seconds | Worker subprocess is terminated by subprocess timeout; route returns HTTP 504 processing_timeout. No partial response is returned. |
| Worker exits nonzero or emits invalid response | Generic unhandled HTTP 500 internal_error; no worker exception text/traceback is exposed. |
| Unsupported operation | No operation concept exists in V1; extra operation fields fail strict schema validation. |

The category-level status is complete, partial, or insufficient_data. There is no V1 field for per-operation unavailable, blocked_by_dependency, partial success, or truncation. An entire analytics response is validated against fixed response schema; partial compute failure does not produce a partial response.

## 10. Resource and Compatibility Constraints

### Verified AI-03 enforcement

| Limit | Source enforcement | Test evidence |
|---|---|---|
| Request body 8 MiB | Enforced by AnalyticsRequestResourceProtectionMiddleware, for POST /api/v1/analytics only; checks Content-Length and accumulated streamed bytes (resource_limits.py:13-16, 175-236). Over-limit returns 413 request_too_large. | test_resource_limits.py::test_body_below_limit_is_accepted_and_preserved; test_body_exactly_at_limit_is_accepted_and_preserved; test_body_above_limit_returns_safe_413; test_stream_without_content_length_is_still_protected; test_chunked_stream_exceeding_limit_returns_safe_413 |
| 10,000 readings per recognized array | Enforced before analytics schema parsing by scanning current/comparison BP/glucose arrays. | test_each_array_accepts_its_limit; test_each_array_rejects_one_over_its_limit |
| 40,000 total readings/request | Enforced by the same middleware, independently of each-array limit. | test_total_limit_accepts_40000_records; test_total_limit_is_checked_independently_of_array_limit |
| 365 local calendar dates in enclosing current+comparison span | Enforced in AnalyticsRequestInput._validate_supported_span (analytics_request.py:280-299), including the comparison window. | test_analytics_schemas.py::test_analysis_span_limit_includes_comparison_window; test_custom_window_at_supported_365_local_day_limit_is_valid |
| 10-second analytics compute timeout | Enforced by subprocess.run(timeout=10.0) in calculate_analytics_with_timeout (service.py:26, 136-160); the endpoint maps timeout to 504. | test_worker_timeout_terminates_computation_without_partial_result; test_timeout_maps_to_safe_504_without_partial_output |

The array counter recognizes the four approved arrays at the current_readings/comparison_readings paths and counts array elements before Pydantic object validation. Malformed JSON is passed to normal request parsing; recursion errors during the protection scan fail closed with 422. Count-limit failures use the generic safe message. The test suite includes nested/escaped key, duplicate-key, malformed JSON, and unrelated route/field cases.

### Assistant/Laravel compatibility limits

- Assistant HTTP validation defaults timezone to Asia/Aden, rejects future end dates, and limits a user-selected inclusive date range to 90 days (AssistantConversationRequest.php:73-110).
- AnalyticsReadingRepository.assistantPeriod returns at most 10 reading records and also obtains total_count; AssistantHealthFactBuilder marks the reading_set truncated when total_count exceeds returned records (AnalyticsReadingRepository.php:17-28; AssistantHealthFactBuilder.php:17-23). This is an individual record-list path, not an AI-03 aggregate limit.
- AssistantMedicationReadService has MAX_RESULTS=10 for occurrence/reminder reads; AssistantMedicationFactBuilder caps facts at 10 and exposes returned/total/truncated metadata (AssistantMedicationReadService.php:19-64; AssistantMedicationFactBuilder.php:14-65).
- Python MAX_ASSISTANT_FACTS=10 limits assistant-generation fact arrays, not AI-03 analytics reading arrays (assistant/schemas.py:13, 390-485).
- Laravel AnalyticsReadingRepository retrieves up to 10,001 per set so it can detect a 10,001st record; AnalyticsApplicationService rejects a set greater than 10,000. AnalyticsRequestBuilder checks per-array, total 40,000, and serialized 8 MiB body before sending (AnalyticsReadingRepository.php:14, 71-82; AnalyticsApplicationService.php:101-105; AnalyticsRequestBuilder.php:93-110).
- Laravel analytics app allows up to 365 local dates over the enclosing period and forms windows consistent with AI-03 rules. It authorizes before reading and calls the Python client (AnalyticsApplicationService.php:21, 56-105, 107-125).
- Laravel's analytics HTTP client has a default 2-second connection timeout and 12-second request timeout (AnalyticsServiceClient.php:61-66), while Python computation itself is capped at 10 seconds. These are different layers; V2 aggregate timing must include network/orchestration overhead and any serial calls.
- AnalyticsServiceClient validates response request_id plus period, timezone, as_of, current_window, and optional comparison_window against its request (AnalyticsServiceClient.php:175-205). It does not receive or verify assistant operation IDs because V1 has none.

These caps apply to different paths. They must not be combined into a higher allowance or silently increased during V2.

### Aggregate assistant-turn budget still undefined

The inspected V1 code enforces per-request limits only. It does not define an aggregate budget across a multi-call assistant turn. A V2 plan must explicitly decide how to bound:

1. Number of AI-03 calls.
2. Total readings across all calls, including repeated readings/windows.
3. Total AI-03 computation time, including sequential and/or concurrent calls.
4. Total request and response payload bytes across the turn.
5. Behavior on budget exhaustion: reject before retrieval where feasible, or return clearly unavailable operation results for work not submitted; never silently omit data or claim complete statistics.

The budget must account for overlap/duplicate windows so a caller cannot split one logical operation to bypass 10,000-per-array, 40,000-per-request, 8 MiB, or the 365-day span guard. No new aggregate numerical limits are approved by this audit.

## 11. V2 Extension Gap Matrix

| Proposed V2 Capability | Existing V1 Support | Required Extension | Compatibility Risk | Dependencies |
|---|---|---|---|---|
| Extrema timestamps | Value-only extrema supported; timestamp not returned | Return timestamp tied to the actual eligible minimum/maximum with defined tie policy | Existing consumers expect fixed strict response; ties and UTC/local display semantics | Preserve measured_at through filtering; choose tie rule; Laravel strict validator update |
| Source reading references | Not supported; no input ID | Add a stable, privacy-appropriate source reference to input and corresponding result | Referential integrity, identifier exposure, duplicate records | Laravel source identity/projection and authorization review |
| Named reading-days operations | Daily series dates/counts are building blocks, not operation output | Define named result shape, selected metric/window, and completeness semantics | Daily series only current window; zero-day semantics can be misread | Period identity and timezone/day coverage rules |
| Named missing-days operations | Metric/window fully_missing_days and partial_coverage_days exist in data_quality | Define operation result contract/status and whether partial boundary days are returned separately | Coverage metadata is not proof of missed measurement and is not identical to operation result | Define eligible-record meaning and handling of incomplete current day |
| Flexible comparison groups | One preceding comparison rule supported | Versioned schema for identified windows/groups and calculations per requested pair | Changed period identity, comparison semantics, calendar vs elapsed duration, compatibility | Product/clinical decision on allowable comparisons; resource limits |
| Multi-operation correlation | Request-level request_id and fixed response metric/window metadata only | Add explicit operation correlation or stable mapping contract | Strict V1 rejects unknown fields; cannot retrofit by sending operation_id | Laravel plan schema, correlation rules, V2 versioning |
| Partial operation status | Category statuses and whole-response failure only | Operation result envelope with status, values, units, period, reason/coverage | V1 has no per-operation isolation; status vocabulary may be misinterpreted | Failure isolation, no-data definition, Laravel final completeness mapping |
| Aggregate per-turn resource budgeting | Per-request limits only | Define aggregate call/read/time/byte budget and deterministic exhaustion behavior | Split calls may evade intent of per-request limits | Assistant orchestrator, duplicate-window accounting, concurrency policy |

## 12. Recommended V2 Design Questions

Resolve these before freezing schemas:

1. What constitutes an operation result, and which status/reason values distinguish no data, insufficient trend data, unsupported capability, partial coverage, and service failure?
2. Are result IDs attached to individual metric outputs, operation outputs, or a request-to-operation mapping maintained only by Laravel? AI-03 remains authoritative, and V1 strict fields cannot be extended in place.
3. What stable source reference may cross the service boundary, how is it scoped, and how are extrema ties resolved?
4. Are reading_days/missing_days based on all calendar dates in the requested half-open interval, only fully covered days, or an explicit partial-day category? How are incomplete current dates represented?
5. Which period forms and comparison rules are permitted: preceding equal elapsed duration, preceding equal local calendar dates, arbitrary named windows, or multiple pairwise comparisons?
6. Can the caller request only one metric/operation while retaining V1's fixed arrays and output bundle, or should V2 support selective outputs? How will V1 consumers coexist?
7. What guarantees identify a complete result if some inputs are omitted, unresolvable, invalid, or bounded upstream? The Laravel request builder currently reports omissions separately; the AI-03 request itself does not carry those omission counts.
8. What aggregate per-turn bounds apply to AI-03 calls, unique and repeated readings, total elapsed compute, concurrency, and combined payload sizes? What is the exact exhaustion response?
9. Should failures be isolated by operation, by metric, or by AI-03 request group? What may return partial success and what must fail as a whole?
10. How are algorithm_version changes documented, rolled out, and compared with contract_version? What response compatibility window is required?
11. Which exact current limits remain applicable to each assistant path (90 inclusive days, future-date rejection, 10-row record lists, 10 assistant facts, medication 10 results), and how do new operation plans preserve them?

## 13. Risks and Recommendations

### Priority 0

- Keep AI-03 as the sole authoritative calculator for patient analytics. Keep Laravel as auth/scope/retrieval/orchestration/validation/mapping; do not reproduce aggregate/trend formulas in Laravel.
- Version the V2 request and response rather than loosening V1's extra-forbid schemas. Maintain request_id and explicit period/window identity; add operation correlation only through an approved V2 contract.
- Define result status and partial failure semantics before implementing fan-out. Current 200 category-level partial status is not equivalent to per-operation partial execution.
- Specify the aggregate turn budget before enabling multiple calls. Enforce it alongside, not instead of, all V1 per-request guards.

### Priority 1

- Preserve extremum source identity through input normalization and eligibility filtering, and specify deterministic ties and timestamps before exposing extrema timestamps/references.
- Define reading-day and missing-day semantics precisely. Present absent records as data coverage, never as proof of patient behavior.
- Reuse V1 bundling for compatible BP+glucose calculations. Separate calls should represent independently requested supported windows, not chunks that circumvent limits.
- Keep current comparison rules explicit in compatibility fixtures; do not call a comparison “supported” merely because arbitrary windows can be retrieved by Laravel.

### Priority 2

- Maintain shared request/response fixtures across Laravel and Python and include both valid and rejected compatibility cases.
- Keep error responses safe and avoid patient payload logging. Review how Laravel diagnostics report builder omissions when defining whether analytics results can be considered complete.
- Retain test coverage for DST/skipped local dates, half-open boundaries, as_of cutoff, exact decimal conversion/rounding, empty/sparse data, window pairing, limit boundaries, authentication-before-body-inspection, and timeout cleanup.

## 14. Final Audit Conclusion

The source audit is complete for the repository's current AI-03 V1 implementation and its Laravel integration. The implementation supports deterministic fixed-bundle blood pressure and glucose statistics, daily current-window series, data-quality coverage, and one prescribed comparison trend set. The core V1 enforcement limits named in the request are present in source and have corresponding tests.

The repository is ready for the next step of V2 contract design review, with explicit unresolved decisions listed in Section 12. It is not ready for V2 implementation or for treating unsupported assistant operations as available. This report makes no schema or product decisions, changes no V1 behavior, and does not authorize implementation.

**Verification note:** Tests were inspected but not run. No application code, tests, configuration, or other documents were modified for this audit.
