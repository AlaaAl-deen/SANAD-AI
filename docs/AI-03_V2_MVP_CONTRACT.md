# AI-03 V2 MVP Contract

## Endpoint and compatibility

The independent endpoint is `POST /api/v2/analytics`. It uses the Python analytics service and its service API key middleware. V1 remains `POST /api/v1/analytics` with its existing request and response models. A request must use `contract_version: "2"`; V2 is not routed through V1. Assistant planning has a separate additive `POST /api/v2/assistant/plan` envelope; the existing V1 planner route and schema remain available.

Python owns calculations. Laravel owns patient authorization, database access, reading preparation, opaque-reference mapping, request orchestration, and mapping returned operation IDs to assistant operations. Legacy single-query assistant statistics continue through V1. Only Laravel-validated operation-list plans use V2.

## Request

The request is strict: unknown fields are rejected. All timestamps are ISO 8601 strings with UTC offsets. Periods are UTC half-open windows `[start_utc, end_utc)`. `as_of` must be UTC and each period must start before it. The requested `end_utc` is retained in the response; calculations use `effective_end_utc = min(end_utc, as_of)`. If the requested end is after `as_of`, readings inside the period but after `as_of` are rejected at request validation, not silently included or ignored. The IANA `timezone` determines local day grouping and trend eligibility.

```json
{
  "contract_version": "2",
  "request_id": "b645fbe5-093d-4aab-ae4b-d680035f12ac",
  "as_of": "2026-11-23T00:00:00Z",
  "timezone": "Asia/Aden",
  "periods": [
    {"period_id": "p1", "window": {"start_utc": "2026-11-20T00:00:00Z", "end_utc": "2026-11-23T00:00:00Z"}}
  ],
  "reading_sets": [
    {
      "reading_set_id": "r1",
      "period_id": "p1",
      "blood_pressure_readings": [],
      "blood_glucose_readings": [
        {"source_ref": "src_000000000000001", "measured_at": "2026-11-20T08:00:00Z", "value": "5.4", "unit": "mmol/L", "context": "unspecified"}
      ]
    }
  ],
  "operations": [
    {"operation_id": "op1", "operation": "aggregate", "metric": "blood_glucose", "period_id": "p1", "reading_set_id": "r1"},
    {"operation_id": "op2", "operation": "extrema", "metric": "blood_glucose", "period_id": "p1", "reading_set_id": "r1"}
  ]
}
```

IDs are unique within their respective collections. `request_id` is a UUID. A source reference is a 16–128 character ASCII token matching `[A-Za-z0-9_-]+`, unique within the request; it is opaque and has no meaning outside that request. A reading set belongs to one declared period, and operations can refer only to matching period and reading-set IDs.

Supported operations are `aggregate`, `extrema`, `daily_series`, `missing_days`, and `comparison`; metrics are `blood_glucose` and `blood_pressure`. Comparison specifies baseline and comparison period and reading-set IDs. The periods must be distinct, ordered, non-overlapping, and equal in elapsed UTC duration.

## Response

The strict response contains `contract_version`, `algorithm_version`, `request_id`, overall `status`, and one result for every accepted operation. Each result repeats its operation ID and metric, identifies the relevant period(s), and has an independent status plus typed data or a safe error.

```json
{
  "contract_version": "2",
  "algorithm_version": "2.0.0",
  "request_id": "b645fbe5-093d-4aab-ae4b-d680035f12ac",
  "status": "completed",
  "results": [
    {
      "operation_id": "op1",
      "operation": "aggregate",
      "metric": "blood_glucose",
      "periods": [{"period_id": "p1", "start_utc": "2026-11-20T00:00:00Z", "end_utc": "2026-11-23T00:00:00Z", "effective_end_utc": "2026-11-23T00:00:00Z"}],
      "status": "completed",
      "data": {"kind": "aggregate", "metric": "blood_glucose", "period_id": "p1", "reading_count": 1, "unit": "mmol/L", "glucose": {"reading_count": 1, "mean": "5.40", "minimum": "5.40", "maximum": "5.40"}, "blood_pressure": null},
      "error": null
    }
  ]
}
```

Aggregate glucose values use mmol/L. Blood pressure aggregation returns systolic, diastolic, and pulse statistics, retaining null pulse semantics. Extrema report each component's value, original UTC timestamp, and `source_ref`. Equal extrema are resolved by earliest UTC timestamp, then lexicographically smallest `source_ref` using ASCII ordering. Glucose extrema are reported in canonical mmol/L.

Daily series returns local-date rows with reading count, metric means, and coverage (`complete_day`, `partial_coverage_day`, or `partial_current_day`). When a window is clipped at `as_of`, its local current date is labeled `partial_current_day` if the date is not fully elapsed. Other incomplete calendar boundaries are `partial_coverage_day`. Missing-days output separates `fully_missing_days` from `partial_coverage_days`; only fully covered local days with no eligible readings appear in the former. Missing readings do not imply non-adherence. Future dates are not synthesized.

Comparison returns aggregates for both periods and change values for the requested metric. Differences are comparison minus baseline. Percentage change is `difference / baseline mean * 100` when defined. Direction is `higher`, `lower`, or `unchanged`. Existing V1 trend eligibility is preserved: each period needs at least two readings across at least two distinct local dates for the metric. Pulse may be insufficient independently when nullable pulse values do not meet that rule. Zero baseline means cannot currently arise because validated glucose and pressure readings are positive; the undefined percentage case remains represented as null if input rules ever permit it.

Operation statuses are `completed`, `no_data`, `insufficient_data`, `partial`, `unsupported`, and `failed`. These describe each operation's outcome/data availability: `no_data` and `insufficient_data` are successfully executed operations; `partial` means the operation produced a usable but incomplete result, such as an `as_of`-clipped analysis window or a comparison with one insufficient component. Partial calendar-day coverage is expressed only by the per-day coverage fields and does not make an otherwise completed operation `partial`. Calculation errors return `failed` with a fixed safe code/message and do not stop other operations. `unsupported` is reserved in the contract; all five MVP operations are implemented.

The top-level status describes request execution, separate from data availability: `completed` means every operation finished execution successfully, including `no_data`, `insufficient_data`, and operation-level `partial`; `partial` means at least one operation finished while another had an execution failure (`failed` or `unsupported`); `failed` means all requested operations had execution failures. Thus missing patient readings are not a service failure. A request-level/global worker timeout returns the existing safe HTTP 504 and no partial results.

## Validation, limits, and errors

Malformed JSON and schema/reference/unit/timestamp errors are request-level validation failures (HTTP 422). Invalid JSON is left to the established parser behavior. Resource violations use safe errors: body over 8 MiB returns 413; more than 10,000 readings in a metric array or 40,000 total readings returns 422. The enclosing local-date span is limited to 365 calendar dates. Computation has a 10-second worker timeout. Authentication behavior is shared with the existing service and was not changed.

V1 and V2 share the existing analytics calculations and resource ceilings. V1's public contract and calculations remain in place. Laravel batches up to 8 operations and 4 distinct periods into one V2 request. It reuses one prepared reading set per period/metric, observes Python's 10,000-reading per-array ceiling and a 40,000 total-reading ceiling, rejects over-limit sets without truncation, and retains the existing body-size limit. A monotonic 30-second assistant-turn budget bounds planner, analytics, and assistant-generation HTTP calls using the smaller of remaining time and each existing configured timeout. The repository does not contain PHP-FPM, hosting, or proxy timeout settings; deployed outer timeouts must be confirmed to exceed 30 seconds.
