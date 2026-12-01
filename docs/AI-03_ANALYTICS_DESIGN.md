# AI-03 Deterministic Health Analytics Engine — Design Proposal

**Status:** Consolidated owner-approved design for final review. Section 9 records all 17 approved decisions and has no remaining open owner decisions. No analytics code, endpoints, or dependencies have been added.

## 1. Executive Summary

AI-03 should add a small, deterministic analytics package to the existing independent FastAPI service. It should validate a versioned, minimized request; calculate descriptive blood pressure and glucose summaries; aggregate readings by the patient's local calendar day while preserving UTC timestamps at the transport boundary; and return typed, versioned results with explicit limitations and data-quality counts.

Laravel remains responsible for authentication, patient/caregiver authorization, selecting the currently corrected readings, and retrieving the readings. The Python service receives no patient name, contact information, database connection, or correction history. It analyzes only the latest current values supplied by Laravel; previous correction snapshots are never included or combined.

The calculations describe the received records. They do not diagnose, classify clinical risk, advise treatment, or interpret a missing measurement as improvement or deterioration. No clinical reference ranges are proposed here.

## 2. Proposed Architecture

### Current foundation

**Status note (2026-11-28):** The design-stage implementation snapshot below predates the deployed source integration. The current router registers health, analytics, assistant-plan, and assistant endpoints; Laravel clients live in `app/Modules/Intelligence/Services`. `GET /api/v1/health` remains a process liveness check and does not inspect Gemini availability. The design constraints and contracts below remain subject to the implementation and current owner decisions.

**Historical foundation snapshot:** At the time this design proposal was written, `python-service/app/main.py` built the FastAPI application through `create_app`, mounted the v1 router, and installed shared error handlers; the router then registered only health. The current implementation has additional analytics and assistant routes as described in the status note above.

**Historical foundation snapshot:** The original foundation did not yet include the analytics package or Pandas/NumPy. The current `requirements.txt` and source include those implementation dependencies.

### Proposed additions for AI-03 (not created in this task)

```text
python-service/app/
  api/v1/
    endpoints/analytics.py       # thin HTTP adapter
  schemas/
    analytics_request.py         # strict Pydantic v2 input schemas
    analytics_response.py        # stable response schemas
  analytics/
    service.py                   # orchestration, no HTTP concerns
    periods.py                   # timezone-aware period boundaries
    blood_pressure.py            # pressure and pulse summaries
    blood_glucose.py             # unit normalization and summaries
    time_series.py               # daily grouping and comparison windows
    data_quality.py              # counts, duplicates, gaps, limitations
```

The route should parse and validate the request, call one application-level analytics function, and serialize a typed response. The analytics package should not import FastAPI, read configuration, access a database, call Laravel, or log request bodies. Avoid a plugin/provider pattern and a generic “metric engine” until a second real use case needs one.

Library responsibilities are deliberately narrow. **Pandas** handles timestamp operations, UTC/local timezone conversion, stable sorting/grouping, and construction of day-indexed time series. **Python `Decimal`** is authoritative for glucose conversion, summation, period/daily means, and final rounding. Never use Pandas or NumPy floating-point mean calculations for glucose; do not convert glucose values to `float64`. NumPy is optional for selection/count masks only, not authoritative health statistics. Pin compatible Pandas/NumPy versions in the AI-03 dependency change and test synthetic fixtures under supported Python 3.13 environments.

## 3. Input Contracts

These are proposed Pydantic v2 shapes, not current endpoints. JSON `contract_version` is independent of the FastAPI URL version. The Laravel-to-Python request should contain only measurements already authorized by Laravel.

### Proposed reading schemas

| Field | Blood pressure | Blood glucose |
|---|---|---|
| `measured_at` | Required timezone-aware ISO 8601 timestamp; normalized to UTC at the API boundary | Same |
| Measurement values | `systolic`, `diastolic`: integer 1–65,535; `pulse`: nullable integer 1–65,535 | `value`: positive decimal, at most 8 total digits and 3 fractional digits |
| `unit` | Required literal `mmHg` | Required literal `mg/dL` or `mmol/L` |
| `context` | Not applicable | Required literal `fasting`, `after_meal`, `random`, or `unspecified` |
| Unneeded fields | Exclude patient ID, recorder ID, notes, and correction history | Same |

Bounds and allowed values mirror the observed HealthData validation and storage where possible. In particular, Laravel validates pressure values as integers from 1 through 65,535 and glucose as positive with up to three decimal places; glucose units and contexts are allowlisted. The glucose database column is `decimal(8,3)`. The current write manager sets pressure unit to `mmHg` and defaults a missing glucose context to `unspecified`. The transport schema should require those stored values to be explicit.

Pydantic recommendations: `ConfigDict(extra="forbid")`; `StrictInt` for integer measurements so booleans and string/float coercion are rejected; `Decimal` for glucose with strict validation and finite-value checks; strict enum/literal units and contexts; and validators requiring offset-aware timestamps and UTC analysis boundaries. Require glucose JSON values as decimal strings (for example, `"5.275"`) to preserve the sender's exact decimal representation. Reject NaN/infinity, naive timestamps, unknown fields, unsupported units, and invalid enum values. Do not accept a patient identifier merely to echo it in the result.

Illustrative Pydantic v2 schema sketch (design only; not implemented):

```python
from datetime import date, datetime, timedelta, timezone
from decimal import Decimal, InvalidOperation
from typing import Literal
from uuid import UUID
from zoneinfo import ZoneInfo, ZoneInfoNotFoundError

from pydantic import AwareDatetime, BaseModel, ConfigDict, Field, StrictInt, field_validator, model_validator


class StrictInput(BaseModel):
    model_config = ConfigDict(extra="forbid")


class MeasurementReadingInput(StrictInput):
    measured_at: AwareDatetime

    @field_validator("measured_at")
    @classmethod
    def normalize_measured_at_to_utc(cls, value: datetime) -> datetime:
        # Preserve the represented instant; do not replace its timezone label.
        return value.astimezone(timezone.utc)


class BloodPressureReadingInput(MeasurementReadingInput):
    systolic: StrictInt = Field(ge=1, le=65535)
    diastolic: StrictInt = Field(ge=1, le=65535)
    pulse: StrictInt | None = Field(default=None, ge=1, le=65535)
    unit: Literal["mmHg"]


class BloodGlucoseReadingInput(MeasurementReadingInput):
    value: Decimal = Field(strict=True, gt=0, max_digits=8, decimal_places=3)
    unit: Literal["mg/dL", "mmol/L"]
    context: Literal["fasting", "after_meal", "random", "unspecified"]

    @field_validator("value", mode="before")
    @classmethod
    def parse_decimal_string(cls, value):
        if not isinstance(value, str):
            raise ValueError("value must be sent as a decimal string")
        try:
            parsed = Decimal(value)
        except InvalidOperation as exc:
            raise ValueError("value must be a valid decimal string") from exc
        if not parsed.is_finite():
            raise ValueError("value must be a finite decimal")
        return parsed


class UtcWindowInput(StrictInput):
    start_utc: AwareDatetime
    end_utc: AwareDatetime

    @model_validator(mode="after")
    def validate_utc_window(self):
        if self.start_utc.utcoffset() != timedelta(0) or self.end_utc.utcoffset() != timedelta(0):
            raise ValueError("window boundaries must be expressed in UTC")
        if self.end_utc <= self.start_utc:
            raise ValueError("window end must be after window start")
        return self


class AnalysisPeriodInput(StrictInput):
    period: Literal["7d", "30d", "90d", "custom"]
    timezone: str
    start_date: date | None = None
    end_date: date | None = None
    current_window: UtcWindowInput
    comparison_window: UtcWindowInput | None = None

    @field_validator("timezone")
    @classmethod
    def validate_timezone(cls, value: str) -> str:
        try:
            ZoneInfo(value)
        except (ZoneInfoNotFoundError, ValueError) as exc:
            raise ValueError("timezone must be a valid IANA zone") from exc
        return value

    @model_validator(mode="after")
    def validate_custom_dates(self):
        has_both_dates = self.start_date is not None and self.end_date is not None
        if self.period == "custom":
            if not has_both_dates:
                raise ValueError("custom periods require start_date and end_date")
            if self.end_date < self.start_date:
                raise ValueError("end_date must be on or after start_date")
        elif self.start_date is not None or self.end_date is not None:
            raise ValueError("preset periods do not accept custom dates")
        return self


def local_midnight_utc(day: date, zone: ZoneInfo) -> datetime:
    # Contract helper: apply all four explicit transition cases in Section 3.
    # Do not attach zone directly to a naive midnight and trust library defaults.
    return resolve_local_date_boundary(day, zone)


class MeasurementSetInput(StrictInput):
    blood_pressure_readings: list[BloodPressureReadingInput] = Field(default_factory=list)
    blood_glucose_readings: list[BloodGlucoseReadingInput] = Field(default_factory=list)


class AnalyticsRequestInput(StrictInput):
    contract_version: Literal["1"]
    request_id: UUID
    as_of: AwareDatetime
    analysis_period: AnalysisPeriodInput
    current_readings: MeasurementSetInput = Field(default_factory=MeasurementSetInput)
    comparison_readings: MeasurementSetInput | None = None

    @model_validator(mode="after")
    def validate_period_windows(self):
        period = self.analysis_period
        zone = ZoneInfo(period.timezone)
        local_as_of = self.as_of.astimezone(zone)

        if period.period == "custom":
            start_date = period.start_date
            end_date = period.end_date
            if start_date is None or end_date is None:
                raise ValueError("custom periods require start_date and end_date")
            if start_date > local_as_of.date():
                raise ValueError("custom period cannot start after the local as_of date")
            # A future end date is permitted; the current window is clipped at as_of.
        else:
            days = int(period.period.removesuffix("d"))
            end_date = local_as_of.date()
            start_date = end_date - timedelta(days=days - 1)

        current_start = local_midnight_utc(start_date, zone)
        nominal_end = local_midnight_utc(end_date + timedelta(days=1), zone)
        current_end = min(nominal_end, self.as_of.astimezone(timezone.utc))
        if current_end <= current_start:
            raise ValueError("current period must have positive elapsed duration")
        if (period.current_window.start_utc, period.current_window.end_utc) != (current_start, current_end):
            raise ValueError("current UTC window does not match period, timezone, and as_of")

        if (self.analysis_period.comparison_window is None) != (self.comparison_readings is None):
            raise ValueError("comparison window and comparison readings must be supplied together")

        comparison = period.comparison_window
        if comparison is not None:
            if comparison.end_utc > current_start:
                raise ValueError("comparison window must end at or before current start (no overlap)")
            if current_end < nominal_end:
                duration = current_end - current_start
                expected_comparison_end = current_start
                expected_comparison_start = expected_comparison_end - duration
            else:
                day_count = (end_date - start_date).days + 1
                expected_comparison_start = local_midnight_utc(start_date - timedelta(days=day_count), zone)
                expected_comparison_end = current_start
            if (comparison.start_utc, comparison.end_utc) != (
                expected_comparison_start,
                expected_comparison_end,
            ):
                raise ValueError("comparison UTC window does not match the current period rules")
        return self

    @field_validator("as_of")
    @classmethod
    def require_utc_as_of(cls, value: datetime) -> datetime:
        if value.utcoffset() != timedelta(0):
            raise ValueError("as_of must be expressed in UTC")
        return value.astimezone(timezone.utc)
```

The before-validator requires a JSON string and explicitly parses it to `Decimal`; `Field(gt=0, max_digits=8, decimal_places=3)` then checks positive value and precision, while the validator rejects non-finite values. This is compatible with FastAPI's normal Pydantic request-body validation. It rejects JSON numbers and booleans rather than coercing them. Decimal keeps the parsed scale/value representation where possible.

The illustrative `local_midnight_utc` helper is a contract abstraction for the deterministic transition policy in Section 3; its implementation must explicitly resolve folds, gaps, and skipped dates and must not use a naive `datetime.combine(..., tzinfo=zone)` as the resolver. The illustrative `AnalyticsRequestInput` validator verifies positive durations for both windows; zero UTC offsets; exact current boundaries derived from period, timezone, inclusive custom dates, and `as_of`; and comparison boundaries matching the documented preceding-window rule. Comparison must end at or before current start, so windows do not overlap and comparison precedes current. Comparison boundaries and `comparison_readings` must be supplied together. `UtcWindowInput` separately rejects non-UTC or non-positive windows.

### Period and request metadata

Proposed request fields:

- `contract_version`: literal `"1"`.
- `request_id`: opaque UUID generated by the calling service for traceability; it is not a patient identifier.
- `as_of`: required offset-aware UTC timestamp fixed by Laravel for reproducibility.
- `analysis_period`: the nested `AnalysisPeriodInput` shown in the schema, containing `period`, `timezone`, optional custom `start_date`/`end_date`, and required `current_window` plus optional `comparison_window` UTC boundaries.
- `current_readings`: `MeasurementSetInput` containing separate pressure and glucose arrays for the current window.
- `comparison_readings`: optional `MeasurementSetInput`; it must be present if and only if `analysis_period.comparison_window` is present. This keeps previous-period values distinct from current-period values throughout counting and analysis.

Preset current periods cover the last N local calendar dates through the local date containing `as_of`, inclusive. For Version 1 analytics UI requests, the frontend uses `Asia/Aden` and submits it in the existing `timezone` field. Custom `start_date` and `end_date` are inclusive local dates interpreted according to that submitted timezone. Owner-approved future-range behavior: reject a custom `start_date` after the local date containing `as_of` with HTTP 422 and `validation_error`. Permit an `end_date` after that local date, clip the current window at `as_of`, and do not count future dates as missing days. Laravel computes the explicit UTC boundaries and retrieves only readings with `timestamp_status = resolved` for those boundaries. Resolved `measured_at` values stored in offset-free MySQL `DATETIME` columns are UTC clock fields; Laravel serializes them as timezone-aware UTC timestamps without applying a legacy timezone conversion. Unresolved historical readings remain stored unchanged and are excluded before analytics input construction. Retrieval and comparison do not depend on `HEALTH_DATA_LEGACY_TIMEZONE`, which is retired and is not a runtime dependency. Laravel and Python processing and request schemas remain unchanged; the existing Laravel request accepts its existing `timezone` field and the AI-03 Python contract receives the resulting IANA identifier. Python validates that supplied timestamps and boundary fields are offset-aware UTC and analyzes each set only against its corresponding window. Both windows are half-open: include `start_utc`, exclude `end_utc`. Current `end_utc` is the earlier of the requested end-of-day boundary and `as_of`, so the current local day is cut off exactly at `as_of`.

Local date boundaries use a deterministic transition policy, applied equivalently in Laravel and Python. For a Version 1 analytics UI request, the frontend submits `Asia/Aden`; Laravel applies its existing request processing to the submitted timezone, and Python continues to validate the IANA identifier it receives. Compute the instant at which local date `d` begins: (1) if local midnight exists once, use that instant; (2) if midnight is ambiguous, choose its earliest occurrence chronologically; (3) if midnight is nonexistent but some portion of `d` exists, use the first valid instant belonging to `d`; (4) if the entire date is skipped, map its boundary to the first valid instant after the skipped date, shared with the next extant date boundary. A skipped date therefore has zero elapsed duration: do not fabricate a UTC interval, daily time-series entry, or `fully_missing_days` entry for it. A requested analysis window consisting only of that date has zero duration and is rejected by the existing positive-window validation with HTTP 422 `validation_error`. Boundary instants must be non-decreasing; consecutive boundaries are equal across a skipped date. Windows remain half-open `[start_utc, end_utc)`; adjacent local-date windows share the same boundary and cannot overlap or leave unintended gaps. The approved 365-local-calendar-day limit counts dates that actually intersect the enclosing half-open interval; a skipped date with no valid instant adds no elapsed measurement day and is not reported missing.

Laravel remains responsible for deriving requested UTC windows and fetching authorized readings. Python independently validates supplied UTC boundaries against period, timezone, and `as_of`. Neither service may rely on an unspecified library default for ambiguous/nonexistent midnights; they must implement the rules above identically. Keep shared synthetic boundary test vectors (timezone identifier, local date, expected UTC start/end, date existence/skipped classification, and IANA timezone database release) so both services verify identical UTC boundaries against the same recorded timezone database rules. Coordinate the data release across runtimes where possible; when a system database cannot be pinned, require conformance to the shared vectors before deployment or timezone-data updates.

When the current window is complete before `as_of`, the comparison window is the preceding equal-length set of local calendar dates. When the current window is cut short because its local end day contains `as_of`, set `comparison_window.end_utc = current_window.start_utc` and `comparison_window.start_utc = comparison_window.end_utc - (current_window.end_utc - current_window.start_utc)`. Thus comparison and current intervals have matching elapsed UTC duration; a partial current period is never compared with a full previous period. Laravel supplies readings in separate current/comparison arrays selected using these exact UTC boundaries. Python returns counts for each set separately. A prior-period reading supplied in `comparison_readings` is comparison input, not an excluded current reading.

The window rules must be implemented consistently by Laravel and Python and covered by shared contract examples/tests before integration. For HealthData UI submissions, the frontend converts the `datetime-local` wall time in `Asia/Aden` into the existing offset-aware `measured_at` plus `measured_at_timezone` request fields; the Laravel API contract and processing remain unchanged. At the Python contract boundary, every reading timestamp is timezone-aware UTC; Python normalizes aware instants to UTC with `astimezone(timezone.utc)`, preserving the represented instant, before sorting, boundary comparisons, local-date assignment, or duplicate detection. Offset-free reading timestamps are rejected by the Python contract. A well-formed record in its supplied set that lies after `as_of` is excluded with an `after_as_of` count; one outside that set's half-open window is counted as `outside_window`. Count each excluded record once, with `after_as_of` taking precedence if both predicates apply. Do not move a misplaced record from one set to the other automatically.

**Laravel/HealthData frontend timezone guidance:** blood pressure and blood glucose forms present native `datetime-local` values as `Asia/Aden` wall time, with no timezone selector or UTC-offset prompt. Frontend code converts ordinary local values to the existing offset-aware `measured_at` and `measured_at_timezone = Asia/Aden` request fields. The existing Laravel API contract, request validation, timestamp resolver, persistence, and processing are unchanged by this frontend policy; the API continues to validate the submitted timestamp and timezone fields and normalize the represented instant to UTC. The UI formats stored UTC timestamps for display in `Asia/Aden`. For analytics UI requests, the frontend submits `timezone = Asia/Aden` in the existing request shape; Laravel and Python continue to process the existing contract unchanged. Analytics queries include only resolved records. Historical unresolved readings remain unchanged and excluded; do not reinterpret them or resolved UTC values with `HEALTH_DATA_LEGACY_TIMEZONE`, which is retired. No migration or bulk rewrite is authorized. Preserve resolved-only timestamp correction and existing audit behavior. Frontend handling of local-time overlaps/gaps and browser timezone-database compatibility remain open as documented in [HTP-01_HEALTH_DATA_TIMEZONE_POLICY.md](HTP-01_HEALTH_DATA_TIMEZONE_POLICY.md).

### Example request

Synthetic example only:

```json
{
  "contract_version": "1",
  "request_id": "b645fbe5-093d-4aab-ae4b-d680035f12ac",
  "as_of": "2026-11-23T09:00:00Z",
  "analysis_period": {
    "period": "7d",
    "timezone": "Asia/Aden",
    "start_date": null,
    "end_date": null,
    "current_window": {
      "start_utc": "2026-11-16T21:00:00Z",
      "end_utc": "2026-11-23T09:00:00Z"
    },
    "comparison_window": {
      "start_utc": "2026-11-10T09:00:00Z",
      "end_utc": "2026-11-16T21:00:00Z"
    }
  },
  "current_readings": {
    "blood_pressure_readings": [
      {
        "measured_at": "2026-11-22T06:30:00Z",
        "systolic": 124,
        "diastolic": 79,
        "pulse": null,
        "unit": "mmHg"
      }
    ],
    "blood_glucose_readings": [
      {
        "measured_at": "2026-11-22T07:00:00Z",
        "value": "5.275",
        "unit": "mmol/L",
        "context": "fasting"
      },
      {
        "measured_at": "2026-11-23T05:45:00Z",
        "value": "99.000",
        "unit": "mg/dL",
        "context": "random"
      }
    ]
  },
  "comparison_readings": {
    "blood_pressure_readings": [],
    "blood_glucose_readings": []
  }
}
```

### Input validation and invalid records

Proposed behavior is all-or-nothing for malformed request envelopes or invalid reading records: return 422 with a stable generic validation message and safe field locations/error kinds; never return rejected values. `StrictInt` rejects JSON booleans, numeric strings, and floats for systolic, diastolic, and pulse. Glucose must arrive as a JSON string representing a finite positive decimal with no more than 8 total digits and 3 fractional digits; it must not be coerced from a JSON number, boolean, or float. Preserve that exact string through Decimal parsing. Do not silently discard an invalid record and present a partial analysis as complete. Empty arrays and nullable pulse are valid data, not validation errors. Structurally valid readings outside their assigned window or later than `as_of` are excluded and counted separately. Duplicate timestamps are retained as separate readings because timestamps alone do not prove duplicated measurements.

This policy treats transport integrity separately from analytics quality. The response reports valid-input limitations such as sparse days, null pulse, duplicate timestamps, and excluded readings. A malformed payload receives an error response rather than a result with invented “invalid row” counts. For each `window` (`current` or `comparison`) and each measurement type, report: (a) `received` records in that corresponding input array, (b) `included` records that fall within its explicit half-open UTC boundaries and are no later than `as_of`, and (c) disjoint `excluded.after_as_of` and `excluded.outside_window` counts. Classify an after-`as_of` record once as `after_as_of`, even if it is also outside the window. Prior-window input contributes to comparison received/included counts and never to current exclusions.

## 4. Statistical Formulas and Policies

All metrics use the readings that pass schema validation and fall inside the relevant current or comparison UTC interval. Values are not clinically classified. Glucose arithmetic must use an explicit `localcontext()`; never rely on Python's default Decimal context.

**Exact conversion and summation:** preserve each accepted decimal string as a `Decimal`. With at most 8 input digits and 3 fractional places, multiplication by the finite coefficient `Decimal("0.0555")` is exact when the context precision is at least 12 significant digits. For a set of N readings, exact summation needs at least `12 + ceil(log10(N))` significant digits (taking `ceil(log10(1))` as zero); use a context at least this large for conversion and sum operations. Do not quantize converted values, daily sums, or period sums. Daily and period aggregation use those exact sums.

**Means and division:** calculate each mean as Decimal `exact_sum / Decimal(reading_count)` under an explicit, deterministic context whose precision is derived from the maximum exact-sum precision and the approved maximum count. To ensure the eventual cent-rounding decision is correct even for values very close to a half-cent boundary, the implementation must either use an exact integer/remainder tie check or demonstrate a proven guard-precision bound for every allowed denominator before applying final quantization. Do not assume a generic fixed guard-digit count proves correctness. The owner-approved maximum is 10,000 readings per measurement array, so each individual mean denominator is at most 10,000. The selected context precision and proven guard bound remain implementation obligations: they must cover exact sums and every mean denominator through 10,000, as well as the additional division in percentage calculations and final quantization. No arbitrary fixed guard-digit count is sufficient. This does not authorize intermediate rounding.

**Final serialization:** only at the response serialization boundary, quantize each emitted decimal statistic to `Decimal("0.01")` with owner-approved `ROUND_HALF_EVEN` (round half to nearest even). Serialize as a fixed-scale decimal string with two decimal places; retain integer counts and pressure/pulse minima/maxima as integers. Daily values used in period comparisons remain unrounded until emitted.

### Blood pressure

For each of systolic and diastolic independently:

- `reading_count`: count of eligible readings with the required value.
- Systolic and diastolic are independently calculated metrics, each supporting `reading_count`, mean, minimum, and maximum. Do not calculate or expose a combined systolic/diastolic statistical mean.
- For each mean, accumulate eligible integer readings with an integer sum (`sum_int = Σ x_i`), then calculate `Decimal(sum_int) / Decimal(n)` under an explicit deterministic Decimal context and quantize only at serialization to two places with `ROUND_HALF_EVEN`. Size division precision/guard handling for the approved maximum of 10,000 readings per measurement array; do not claim exact division unless the implementation uses a proven exact remainder/tie method or a proven guard-precision bound covering every allowed denominator through 10,000. Never use binary floating point for emitted statistics.
- `minimum`, `maximum`: ordinary minimum and maximum over eligible readings.
- Core pressure values are required, so no missing systolic/diastolic is admitted by the request schema.

Pulse uses the non-null integer pulse values only. Report `pulse_count` separately; the pulse mean/minimum/maximum are `null` when `pulse_count = 0`. Accumulate pulse values as integers, divide `Decimal(integer_sum)` by `Decimal(pulse_count)` under the same explicit, deterministic division/guard policy as pressure means, then apply only final two-place `ROUND_HALF_EVEN` quantization. Do not use binary floating point for emitted statistics. Never substitute zero for a missing pulse and never use pulse count as the blood-pressure reading count. Missing optional pulse values alone do not change the blood-pressure metric status from complete to partial.

For each systolic, diastolic, and pulse metric, the period mean is the arithmetic mean of all eligible readings for that metric in the period (`Σ x_i / n`), not the arithmetic mean of daily means. Systolic and diastolic use their own eligible readings; pulse uses only non-null pulse values. For period and daily pressure/pulse means, accumulate integers, divide with Decimal under the same explicit context and approved-count-dependent guard policy above, and quantize only at final serialization using two-place `ROUND_HALF_EVEN`; no binary floating point is used for emitted statistics. Per local calendar date, report the number of readings and arithmetic means of systolic and diastolic. Include a date entry for every covered date in the requested period; days with no eligible readings have count 0 and null means. Daily pulse mean is null when all pulse values for that date are null.

### Blood glucose

Normalize all eligible samples to the owner-approved canonical unit `mmol/L` using full-precision `Decimal` conversion, without rounding converted samples, then calculate:

- `reading_count`: count of eligible readings after timestamp filtering.
- `mean`: `sum(normalized_x_i) / n`.
- `minimum`, `maximum`: ordinary minimum and maximum of normalized samples.
- Context groups: the same count/mean/minimum/maximum metrics independently for `fasting`, `after_meal`, `random`, and `unspecified`.

Accept input glucose values in `mg/dL` and `mmol/L`. Owner-approved canonical conversion is `mg/dL × Decimal("0.0555") = mmol/L`; use Decimal without intermediate rounding. Normalize all eligible values to `mmol/L`, and keep all Version 1 calculations and output statistics in `mmol/L`. Reverse conversion (`mmol/L ÷ Decimal("0.0555")`) is not part of the Version 1 analytics response or calculation path. Any future proposal to expose reverse-converted `mg/dL` values requires explicit owner approval of output precision and rounding before implementation. Use `Decimal`, not a binary float. NIDDK's *Diabetes in America* conversion appendix publishes this coefficient for glucose ([source](https://www.niddk.nih.gov/-/media/Files/Strategic-Plans/Diabetes-in-America-3rd-Edition/DIA_Conversions.pdf)). This is a unit conversion only, not a clinical threshold or claim of measurement accuracy. Conversion, summation, and daily/period aggregation remain unrounded; emitted decimal statistics use owner-approved two-place `ROUND_HALF_EVEN`. Test both accepted input units normalized to canonical `mmol/L`; reverse-converted `mg/dL` output is excluded from Version 1.

Daily time series and context grouping use local dates and the normalized unit. Empty context groups return count 0 and null statistics. A glucose value must be positive and finite; invalid values fail request validation rather than being coerced or dropped.

### Daily aggregation, trends, missingness, and outliers

- A daily aggregate is the arithmetic mean of that day's individual readings, with each reading equally weighted. It is not a time-weighted estimate.
- A `fully_missing_day` is an extant local calendar date with positive elapsed duration, wholly contained in a selected window, and zero included readings of that measurement type. It has count 0 and null daily metrics. A wholly skipped local date has zero elapsed duration and is omitted from daily time series, `fully_missing_days`, and `partial_coverage_days`; it is not a measurement day. A local date only partly covered by a window (including the current date cut off at `as_of`) is listed under `partial_coverage_days` and is never called fully missing, whether or not it has a reading. Specifically report the `incomplete_current_day` and its `as_of` cutoff separately when the current local date is truncated. Missing or incomplete days are not interpolated, forward-filled, or interpreted as health improvement or worsening.
- If comparison is enabled, use the explicit `comparison_window` supplied with the request and analyze only `comparison_readings` against it. For completed windows it is the preceding equal-length set of local calendar dates. If the current window is cut off at `as_of`, it is the immediately preceding UTC interval with exactly the same elapsed duration as the current interval. For a custom date range of D local dates that includes the local date containing `as_of`, use the same elapsed-time rule; for a completed custom range, use the D local dates immediately before `start_date`.
- **Owner-approved independent trend metrics:** calculate separate trends for `systolic`, `diastolic`, `pulse`, and `blood_glucose`; do not combine systolic and diastolic means or expose one aggregate blood-pressure trend. For each metric, compare the arithmetic mean of all eligible readings in the current period with that same metric's arithmetic mean in the comparison period; never compare daily means. Pulse uses only non-null pulse readings and has independent eligibility, so absent pulse cannot affect systolic or diastolic eligibility. Each result has `status`, `delta`, `percent_delta`, and `direction`. Status is `not_requested` when no comparison period is requested, `complete` when that metric meets the approved eligibility rule in both periods, and `insufficient_data` otherwise. For `not_requested` and `insufficient_data`, `delta`, `percent_delta`, and `direction` are null. For `complete`, compute delta and percentage from unrounded means, then serialize each decimal to two places using `ROUND_HALF_EVEN`; if the previous mean is zero, `percent_delta` is null. Direction is descriptive only and is based on the emitted rounded delta: positive is `higher`, negative is `lower`, and zero after rounding is `unchanged`. Do not use clinical interpretations such as “better,” “worse,” “safe,” “dangerous,” or “risk.”
- **Trend percentage precision:** for each metric calculate `percent_delta = 100 × (current_mean - comparison_mean) / comparison_mean` from the unrounded means, not from rounded means or rounded delta. Use Python `Decimal` with an explicit deterministic `localcontext()` and no binary floating point or intermediate rounding. The context/rounding strategy must guarantee the final two-place `ROUND_HALF_EVEN` result, including values arbitrarily close to a half-cent boundary: use either exact integer/remainder-based final rounding, or a mathematically proven precision and guard-digit bound covering every permitted input and denominator. The bound must account for exact sums and mean division for both periods, then the percentage formula's additional division, and final quantization. An arbitrary fixed guard-digit count is not a correctness guarantee. The owner-approved maximum is 10,000 readings per measurement array. Therefore the maximum mean denominator is 10,000 per metric period; the percentage calculation also has a second division involving both period means. The final context precision/guard bound must cover every such case up to that approved count and be proven for correct final rounding; do not substitute an arbitrary guard-digit count or claim a bound until demonstrated. If comparison mean is zero, return `percent_delta: null`.
- **Owner-approved trend eligibility:** for each of the four metrics independently, require at least 2 eligible readings across at least 2 distinct local dates in each period. For pulse, only non-null readings count. Otherwise that metric trend has status `insufficient_data` and null `delta`, `percent_delta`, and `direction`. Descriptive current count/mean/min/max remain available with one sample; do not imply inferential confidence.
- **Owner-approved outlier policy:** do not automatically reject or remove statistical outliers in Version 1. Include every schema-valid in-window value in calculations.
- **Owner-approved duplicate policy:** retain every reading. For each measurement type and window, among included readings only, define `duplicate_timestamp_groups` as the number of distinct UTC instants appearing at least twice (`Σ 1[frequency(timestamp)>1]`). Also report `duplicate_excess_readings = Σ(frequency(timestamp)-1)` for those groups. Excluded readings do not contribute to duplicate counts. Compare normalized UTC instants, so equivalent timestamps with different written offsets belong to the same group. Do not deduplicate on timestamp alone.

| Metric | Formula | Minimum data | Insufficient/null behavior |
|---|---|---|---|
| Count | Number of eligible non-null values | 0 | 0 |
| Mean | `Σx / n` | 1 | null when `n=0` |
| Minimum / maximum | `min(x)` / `max(x)` | 1 | null when `n=0` |
| Daily mean | `Σx_day / n_day` | 1 that day | null for a missing day |
| Pulse metrics | Same formulas over non-null pulse | 1 non-null pulse | null statistics when no pulse is present |
| Each metric trend delta | That metric current mean minus its comparison mean | 2 eligible readings across ≥2 local dates in each period | null with that trend status `insufficient_data` or `not_requested` |
| Trend percent | `100 × delta / prior mean` | Same as trend, prior mean nonzero | null when prior mean is zero or trend insufficient |

These rules are descriptive arithmetic. They are not clinical interpretation, reference ranges, diagnosis, or medical advice.

## 5. Output Contracts

Version 1 response contract: endpoint `/api/v1/analytics`, `contract_version: "1"`, and `algorithm_version: "1.0.0"`. Contract and algorithm versions are independent. Breaking request/response changes require a new major API/contract version; backward-compatible optional additions may remain within the current major version. Never silently change an existing field's meaning, type, or required status. Formula, eligibility, aggregation, rounding, or analytical-semantic changes require an algorithm version update; output-affecting bug fixes also require an algorithm version update and documentation. Give at least 90 days' notice before retiring a supported major API version, support an older major version during migration when it has active consumers, and do not retire it before Laravel's consumer has migrated. Document version changes and migration requirements. Do not include a generation timestamp in the deterministic result. Echo `request_id` and normalized analysis boundaries. Keep the product-facing grouping simple: `Blood Pressure Summary` (systolic, diastolic, optional pulse) and `Blood Glucose Summary` (glucose statistics). API metric-level counts and independent trends support Laravel's presentation and are mathematical summaries, not clinical interpretations.

### Stable error taxonomy

All Version 1 errors use the same safe envelope and generic message; `details` may contain safe field locations and error kinds only:

```json
{
  "error": {
    "code": "validation_error",
    "message": "The request could not be processed.",
    "details": []
  }
}
```

| HTTP status | Error code | Meaning |
|---:|---|---|
| 422 | `validation_error` | Invalid request structure, fields, values, timestamps, or unsupported contract version |
| 422 | `analysis_limit_exceeded` | Reading-count or supported analysis-span limit exceeded |
| 413 | `request_too_large` | Request body exceeds 8 MiB |
| 504 | `processing_timeout` | Analytics computation exceeds 10 seconds |
| 500 | `internal_error` | Unexpected internal failure |

Messages and codes are stable. Never echo submitted measurement values or expose exception messages, stack traces, tokens, request bodies, or internal implementation details. Use no additional error categories without explicit owner approval.
### Example response

Synthetic illustrative values, not health guidance. The `time_series` arrays below are abbreviated examples showing selected dates only; production responses must include an entry for every covered local calendar date, including zero-reading dates.

```json
{
  "contract_version": "1",
  "algorithm_version": "1.0.0",
  "request_id": "b645fbe5-093d-4aab-ae4b-d680035f12ac",
  "status": "partial",
  "analysis": {
    "period": "7d",
    "timezone": "Asia/Aden",
    "as_of": "2026-11-23T09:00:00Z",
    "current_window": {
      "start_utc": "2026-11-16T21:00:00Z",
      "end_utc": "2026-11-23T09:00:00Z"
    },
    "comparison_window": {
      "start_utc": "2026-11-10T09:00:00Z",
      "end_utc": "2026-11-16T21:00:00Z"
    }
  },
  "summary": {
    "blood_pressure": "partial",
    "blood_glucose": "partial"
  },
  "metrics": {
    "blood_pressure": {
      "reading_count": 1,
      "unit": "mmHg",
      "systolic": {"reading_count": 1, "mean": "124.00", "minimum": 124, "maximum": 124},
      "diastolic": {"reading_count": 1, "mean": "79.00", "minimum": 79, "maximum": 79},
      "pulse": {"reading_count": 0, "mean": null, "minimum": null, "maximum": null}
    },
    "blood_glucose": {
      "reading_count": 2,
      "unit": "mmol/L",
      "mean": "5.38",
      "minimum": "5.28",
      "maximum": "5.49",
      "by_context": {
        "fasting": {"reading_count": 1, "mean": "5.28", "minimum": "5.28", "maximum": "5.28"},
        "after_meal": {"reading_count": 0, "mean": null, "minimum": null, "maximum": null},
        "random": {"reading_count": 1, "mean": "5.49", "minimum": "5.49", "maximum": "5.49"},
        "unspecified": {"reading_count": 0, "mean": null, "minimum": null, "maximum": null}
      }
    }
  },
  "time_series": {
    "blood_pressure": [
      {"date": "2026-11-17", "reading_count": 0, "systolic_mean": null, "diastolic_mean": null, "coverage": "complete_day"},
      {"date": "2026-11-22", "reading_count": 1, "systolic_mean": "124.00", "diastolic_mean": "79.00", "coverage": "complete_day"}
    ],
    "blood_glucose": [
      {"date": "2026-11-22", "reading_count": 1, "mean": "5.28", "coverage": "complete_day"},
      {"date": "2026-11-23", "reading_count": 1, "mean": "5.49", "coverage": "partial_current_day"}
    ]
  },
  "trends": {
    "systolic": {"status": "insufficient_data", "delta": null, "percent_delta": null, "direction": null},
    "diastolic": {"status": "insufficient_data", "delta": null, "percent_delta": null, "direction": null},
    "pulse": {"status": "insufficient_data", "delta": null, "percent_delta": null, "direction": null},
    "blood_glucose": {"status": "insufficient_data", "delta": null, "percent_delta": null, "direction": null}
  },
  "data_quality": {
    "received": {
      "current": {"blood_pressure": 1, "blood_glucose": 2},
      "comparison": {"blood_pressure": 0, "blood_glucose": 0}
    },
    "included": {
      "current": {"blood_pressure": 1, "blood_glucose": 2},
      "comparison": {"blood_pressure": 0, "blood_glucose": 0}
    },
    "excluded": {
      "current": {
        "blood_pressure": {"after_as_of": 0, "outside_window": 0},
        "blood_glucose": {"after_as_of": 0, "outside_window": 0}
      },
      "comparison": {
        "blood_pressure": {"after_as_of": 0, "outside_window": 0},
        "blood_glucose": {"after_as_of": 0, "outside_window": 0}
      }
    },
    "duplicate_timestamp_groups": {
      "current": {"blood_pressure": 0, "blood_glucose": 0},
      "comparison": {"blood_pressure": 0, "blood_glucose": 0}
    },
    "duplicate_excess_readings": {
      "current": {"blood_pressure": 0, "blood_glucose": 0},
      "comparison": {"blood_pressure": 0, "blood_glucose": 0}
    },
    "null_pulse_count": {"current": 1, "comparison": 0},
    "incomplete_current_day": {
      "date": "2026-11-23",
      "cutoff_utc": "2026-11-23T09:00:00Z",
      "blood_pressure_readings": 0,
      "blood_glucose_readings": 1
    },
    "day_coverage": {
      "current": {
        "blood_pressure": {
          "fully_missing_days": ["2026-11-17", "2026-11-18", "2026-11-19", "2026-11-20", "2026-11-21"],
          "partial_coverage_days": ["2026-11-23"]
        },
        "blood_glucose": {
          "fully_missing_days": ["2026-11-17", "2026-11-18", "2026-11-19", "2026-11-20", "2026-11-21"],
          "partial_coverage_days": ["2026-11-23"]
        }
      },
      "comparison": {
        "blood_pressure": {
          "fully_missing_days": ["2026-11-11", "2026-11-12", "2026-11-13", "2026-11-14", "2026-11-15", "2026-11-16"],
          "partial_coverage_days": ["2026-11-10"]
        },
        "blood_glucose": {
          "fully_missing_days": ["2026-11-11", "2026-11-12", "2026-11-13", "2026-11-14", "2026-11-15", "2026-11-16"],
          "partial_coverage_days": ["2026-11-10"]
        }
      }
    },
    "warnings": ["Pulse values were absent; pulse sub-statistics are unavailable."]
  },
  "limitations": [
    "This response summarizes supplied measurements and does not diagnose or recommend treatment."
  ]
}
```

Fractional outputs are fixed-scale decimal strings so JSON consumers do not need to recover precision from binary floating-point values. The response's glucose mean is based on exact converted values `5.275` and `5.4945`, averaged before any output rounding; it is not based on already-rounded samples.

The example includes explicit boundaries and separate current/comparison counts. Because comparison readings are empty, trend statuses are insufficient and each metric/overall status is partial despite available current summaries. Missing local days are only fully missing if the whole local date is inside that window; boundary dates with partial time coverage are listed separately and are not misreported as fully missing. A production time series should contain every local date it covers, with a coverage label.

Status semantics (proposal):

- Metric `insufficient_data`: zero included current-period readings for that category. Return zero counts and null statistics even if comparison readings exist.
- Metric `complete`: at least one included current-period reading, and every explicitly requested output is calculable. No comparison requested means current descriptive outputs alone can be complete. Null optional pulse values do **not** make blood pressure partial; pulse sub-statistics alone have `insufficient_data` when no pulse is present.
- Metric `partial`: current descriptive outputs exist, but a requested systolic, diastolic, or glucose comparison/trend is unavailable or insufficient. Keep valid current statistics and mark each affected trend `insufficient_data` separately. The product-facing `Blood Pressure Summary` status is based on systolic and diastolic availability/trends; missing pulse values or an insufficient pulse trend alone do not make that summary partial. Pulse sub-statistics and pulse trend retain their own counts and statuses.
- Overall `complete`: both blood pressure and blood glucose metrics are complete.
- Overall `partial`: at least one category has current data but the two metrics are not both complete. Thus one empty measurement category plus one populated category is partial.
- Overall `insufficient_data`: neither category has an included current-period reading. Comparison-only values do not change this status.

Each of the four independent trend results uses `not_requested` when there is no comparison window; `complete` when that metric meets the minimum rule in both periods; and `insufficient_data` otherwise. For non-complete statuses, `delta`, `percent_delta`, and `direction` are null. For complete trends, delta and percentage are calculated from unrounded means, use explicit deterministic Decimal arithmetic, and serialize with exactly two fractional places and `ROUND_HALF_EVEN`. Percentage change is `100 × (current_mean - comparison_mean) / comparison_mean`; it is null when comparison mean is zero. The precision strategy must meet the proven-bound or exact-remainder requirement in Section 4 for both mean divisions and the additional percentage division. Direction is derived only from the emitted rounded delta (`higher`, `lower`, or `unchanged`), never from percent delta. No narrative health explanation belongs in this AI-03 response.

## 6. Validation, Resource Limits, and Error Handling

- Invalid JSON, unsupported contract version, malformed metadata, naive timestamps, invalid or unavailable IANA timezone identifiers, invalid values/units/contexts, and unknown fields return HTTP 422 with `validation_error`. Do not echo request values.
- The request body limit is 8 MiB and must be enforced before Pydantic parsing; exceedance returns HTTP 413 with `request_too_large`.
- Each of the four measurement arrays (current blood pressure, current glucose, comparison blood pressure, comparison glucose) is limited to 10,000 records. The total across all four arrays is limited to 40,000. A count limit violation returns HTTP 422 with `analysis_limit_exceeded`.
- Maximum analysis span is 365 local calendar days. Determine the enclosing half-open interval from the earliest requested window start to the latest requested window end, including both current and comparison windows, convert both boundaries to the request's analysis timezone, and count the local calendar dates intersected by that interval. The end is exclusive: if it falls exactly at local midnight, that date is not counted. This is a local calendar-day count, not elapsed UTC duration; DST changes do not convert it into a fixed-hour limit. A completely skipped local date has no valid instant, does not intersect the half-open interval, and contributes no measurement day to this count. Exceedance returns HTTP 422 with `analysis_limit_exceeded`.
- Analytics computation has a 10-second timeout. It covers the computation itself; on timeout return HTTP 504 with `processing_timeout` and never silently return partial results.
- Empty readings are valid and return HTTP 200 with per-metric `insufficient_data`, zero counts, null metrics, and a non-alarmist limitation.
- One measurement category may have data while the other is empty; return available metrics and mark overall status `partial`.
- If comparison data are insufficient, return current descriptive metrics and null fields with `insufficient_data` for each affected metric trend; keep independently sufficient trends complete and do not fail the entire analysis.
- Unexpected internal errors return HTTP 500 with `internal_error`; never include exception text, stack traces, or input payloads in the response.
- Keep the same `{ "error": { "code", "message", "details" } }` envelope for every error. `details` may include safe field locations and error kinds only. Messages remain generic and stable. Never expose measurement values, credentials, request bodies, exception details, stack traces, or internal implementation details. No extra error categories are permitted without explicit owner approval.
## 7. Testing Strategy

Use synthetic records only. Keep calculation tests pure and independent from FastAPI. Add HTTP tests with HTTPX ASGI transport for schema validation, response shape, and error privacy. Do not connect tests to Laravel, MySQL, Gemini, or an external network.

Minimum cases:

- Empty arrays and each metric independently empty; confirm one-empty-category overall `partial` and both-empty overall `insufficient_data` statuses.
- One reading, multiple readings, exact mean/min/max, rounding, and repeatable byte-equivalent JSON.
- Null pulse with a separate pulse count and null statistics when all pulses are absent.
- Glucose inputs in both accepted units normalized to `mmol/L`, mixed-unit aggregation, supported conversion samples, context grouping including empty groups, and canonical-output `ROUND_HALF_EVEN` boundaries; Version 1 does not test or expose reverse-converted output.
- Invalid pressure bounds, booleans/strings/floats for strict integer fields, non-string/non-finite glucose decimals, excess decimal precision, wrong unit/context, unknown fields, malformed or naive timestamp, and invalid timezone.
- Duplicate timestamps retained as separate values but surfaced as exact group and excess-reading counts by measurement type and window.
- Fully missing local days distinguished from partial-window days and the incomplete current day at the `as_of` cutoff.
- Readings at exact UTC start/end boundaries, exclusions counted once by type/window/reason, comparison readings kept out of current exclusions, offset normalization, timezone conversion, DST boundary behavior for relevant IANA zones, and `as_of` cutoff.
- Preset window start/end semantics and inclusive custom dates, including leap days.
- Independent systolic, diastolic, pulse, and glucose trends; per-metric adequate/insufficient samples, pulse nulls not affecting pressure trends, and `not_requested` behavior without a comparison window.
- Trend delta and percentage calculated from unrounded means, never from rounded means or rounded delta; percentage values near positive/negative half-cent boundaries; zero comparison mean returns null percentage.
- Decimal context precision/guard-boundary cases covering exact sums, both mean divisions, the additional percentage division, and final quantization; verify mathematically proven bounds for all denominators allowed by the owner-approved maximum count.
- Repeatable trend results using no binary floating point; direction from the emitted rounded delta (including a nonzero raw delta that rounds to `0.00`), never from percentage change.
- Outlier values included without silent deletion or clinical flagging.
- Current corrected values are used as supplied; previous/corrected snapshots are absent from schema and not averaged.
- Enforce the 8 MiB body cap before Pydantic parsing; test just-below and over-limit bodies and `request_too_large`.
- Test each of the four array limits at 10,000 and above, total 40,000 and above, the 365-local-date span including comparison and midnight/DST boundaries, and the 10-second processing timeout; verify stable error code/status/envelope and no partial timeout response.
- Test frontend conversion of `datetime-local` values in `Asia/Aden` to the existing offset-aware timestamp and IANA request fields; verify the unchanged Laravel resolver still validates the generated values and stores UTC. Test analytics UI submission of `timezone = Asia/Aden` through the existing request contract. Also retain resolved-only analytics retrieval for both measurement types, unchanged exclusion of unresolved historical records, UTC serialization of resolved database `DATETIME` values, comparison retrieval without legacy timezone configuration, local-time transition handling after its policy is approved, and Python rejection of naive request timestamps. Verify that `HEALTH_DATA_LEGACY_TIMEZONE` is not read by the analytics runtime.
- Test contract/algorithm version independence, breaking versus backward-compatible changes, and deprecation/migration rules.
- Test custom start after local `as_of` returns 422 `validation_error`, future end clipping, no future missing days, and matching-elapsed comparison boundaries.
- Normal local midnight maps to its unique instant; ambiguous local midnight selects the earliest occurrence; nonexistent midnight maps to the first valid instant of the date.
- A completely skipped local date has zero elapsed duration, no fabricated UTC interval, and no fully-missing-day entry; verify monotonic boundaries and adjacent dates without overlap or unintended gaps.
- Shared Laravel/Python test vectors assert identical UTC boundary values for normal, ambiguous, nonexistent, and skipped dates.
- Verify the 365-local-calendar-day limit around DST transitions and skipped dates, including the comparison window.
- Missing IANA database data or an invalid timezone identifier returns safe HTTP 422 `validation_error`, with no fixed-offset fallback; verify Windows with pinned `tzdata` and repeatability under the same timezone database version.
- Pydantic/OpenAPI contract snapshots to detect accidental response breaking changes.

## 8. Security and Privacy Considerations

- Laravel authorizes each actor and retrieves only the authorized patient readings before calling Python. The Python service does not accept authorization decisions from a caller and has no MySQL driver or credentials.
- Minimize input to measurements, periods, timezone, `as_of`, and opaque request ID. Do not send patient name, phone, email, notes, recorder ID, correction reasons, prior values, or correction history.
- Never log request bodies, measurements, patient references, tokens, or generated report text. Log only allowlisted operational fields such as request ID, outcome code, duration, and aggregate record counts if approved.
- Keep analytics deterministic and independent from Gemini; this scope contains no LLM provider or external call.
- Use synthetic data in fixtures, examples, tests, and performance profiles.
- Enforce the approved 8 MiB HTTP body limit before Pydantic parsing, 10,000-reading maximum for each of the four measurement arrays, 40,000 total readings per request, 365-local-calendar-day inclusive analysis span including comparison, and 10-second analytics-computation timeout. On timeout return the stable 504 error; never return partial analysis.
- For the frontend, present HealthData entry and display in `Asia/Aden`; convert `datetime-local` values into the existing offset-aware `measured_at` and `measured_at_timezone` fields, and submit `timezone = Asia/Aden` for analytics. Do not change Laravel or Python contracts or processing. The existing backend continues to normalize accepted timestamps to UTC and analytics continues to query only `timestamp_status = resolved`, interpret offset-free MySQL `DATETIME` clock fields as UTC, and serialize aware UTC timestamps. Preserve unresolved history unchanged and excluded. `HEALTH_DATA_LEGACY_TIMEZONE` remains retired. Keep Laravel's global timezone at UTC and keep medication scheduling and unrelated application behavior outside this policy.
- Supported Python deployments must provide a reliable IANA timezone database to `zoneinfo`. Pin `tzdata` as a future AI-03 dependency unless the deployment explicitly guarantees a maintained system IANA database; Windows development and environments without that guarantee must install the pinned `tzdata`. Control and document timezone database updates, coordinate the same release across Laravel and Python where possible, and require shared-vector conformance before deploying an update when system data cannot be pinned. Never fall back silently to fixed UTC offsets; invalid or unavailable zone identifiers use the safe HTTP 422 `validation_error` response.

## 9. Owner Decision Register

### Owner-approved decisions

All owner decisions for this design are resolved:

1. Canonical blood glucose output unit is `mmol/L`.
2. The glucose conversion coefficient is `Decimal("0.0555")`.
3. Emitted decimal statistics use two decimal places and `ROUND_HALF_EVEN` rounding.
4. No intermediate rounding occurs during conversion, summation, daily aggregation, or period aggregation.
5. Period means are arithmetic means of all eligible readings, not arithmetic means of daily means.
6. A trend is eligible only with at least two readings on at least two distinct local dates in each period.
7. Trend compares the arithmetic mean of all eligible current-period readings with the arithmetic mean of all eligible comparison-period readings.
8. Version 1 does not automatically remove or exclude outliers.
9. Duplicate timestamps retain all readings; report both the number of duplicate timestamp groups and excess reading count.
10. No medication analytics or doctor-specific features are included in this phase.
11. Independent trend metrics are calculated for systolic, diastolic, pulse, and blood glucose; each has independent eligibility, status, delta, percentage change, and direction.
12. Version 1 resource limits are: 8 MiB maximum HTTP request body (enforced before Pydantic parsing); 10,000 readings in each of the four current/comparison blood-pressure/glucose arrays; 40,000 total readings per request; 365 local calendar dates intersected by the enclosing half-open interval from earliest requested window start to latest requested window end, including comparison, measured in the analysis timezone (an end exactly at local midnight does not include that ending date); and a 10-second analytics-computation timeout with no partial result on timeout.
13. The owner-approved Version 1 frontend presents HealthData measurement times and analytics dates in `Asia/Aden`; users do not select or enter a timezone in those interfaces. HealthData forms use `datetime-local`, and frontend code prepares values for the existing `measured_at` plus `measured_at_timezone` contract. The analytics UI submits `timezone = Asia/Aden` in its existing contract. Backend APIs, schemas, validation, processing, UTC storage, timestamp metadata, and Python contract do not change under this UI policy. Unresolved historical readings remain unchanged and excluded; `HEALTH_DATA_LEGACY_TIMEZONE` remains retired. Laravel's global timezone remains UTC; medication scheduling and unrelated date/time behavior are unchanged. No migration or bulk rewrite is authorized.
14. Version 1 uses only these error mappings: HTTP 422 `validation_error` for invalid request structure, fields, values, timestamps, or unsupported contract version; HTTP 422 `analysis_limit_exceeded` for count/span limits; HTTP 413 `request_too_large` above 8 MiB; HTTP 504 `processing_timeout` above 10 seconds; and HTTP 500 `internal_error` for unexpected failures. All use the same generic safe envelope; `details` contain safe field locations/error kinds only; no submitted values, credentials, bodies, exception details, stack traces, or internal details are exposed. No extra error categories without approval.
15. A custom `start_date` after the local date containing `as_of` is rejected with HTTP 422 `validation_error`. A future custom `end_date` is permitted; current window is clipped at `as_of`; future dates are not missing days. A partial current window compares with the immediately preceding UTC interval of exactly equal elapsed duration. A completed custom window compares with the preceding equal-length local calendar dates.
16. API/contract and algorithm versions are independent. Endpoint is `/api/v1/analytics`, `contract_version` is `"1"`, and `algorithm_version` is `"1.0.0"` for current formulas. Breaking API/contract changes require a new major version; backward-compatible optional additions may stay in the current major, and existing fields' meaning/type/required status must not silently change. Formula, eligibility, aggregation, rounding, or analytical semantic changes and output-affecting bug fixes require a documented algorithm version update. Give at least 90 days' notice before retiring a supported major; support an older major during migration for active consumers and do not retire before Laravel migrates. Document version changes and migration requirements.
17. Version 1 accepts glucose input in `mg/dL` and `mmol/L`, normalizes all eligible values to `mmol/L`, and keeps all calculations and output statistics in `mmol/L`. It does not expose reverse-converted `mg/dL`; any future such output requires explicit owner approval of precision and rounding before implementation.

## 10. Recommended Implementation Sequence

1. Obtain final owner review and acceptance of this consolidated design.
2. Implement request-body size and per-array/total reading-count protections using the approved limits.
3. Add dependency pins and strict Pydantic request/response schemas; include a pinned `tzdata` dependency unless the target deployment explicitly guarantees a maintained system IANA database. Install the pinned `tzdata` in Windows development and any environment without that guarantee; document and control tzdata updates.
4. Apply the current frontend policy: present HealthData inputs and timestamp displays in `Asia/Aden`, convert `datetime-local` values into the existing API request format, and submit `timezone = Asia/Aden` from the analytics UI. Keep backend request contracts and processing unchanged. Continue retrieving only resolved readings, treating their stored `DATETIME` values as UTC clock fields, and serializing aware UTC timestamps; keep unresolved history unchanged and excluded. Python must continue rejecting naive request timestamps. See [HTP-01_HEALTH_DATA_TIMEZONE_POLICY.md](HTP-01_HEALTH_DATA_TIMEZONE_POLICY.md) for the authoritative frontend policy and its open decisions.
5. Implement pure blood-pressure and glucose calculations using the approved Decimal policy.
6. Implement daily time series, missing-day reporting, comparison windows, independent trends, and data-quality metadata.
7. Add the FastAPI analytics route after schemas and calculation services pass tests.
8. Add tests for every approved resource limit, error code, timestamp rule, versioning behavior, and analytical formula.
9. Complete the AI-03 implementation review before any Laravel integration.
10. Keep future Laravel integration as a separately reviewed scope.

## Source Findings Reviewed

- `app/Modules/HealthData/Http/Controllers/HealthDataController.php` — `storePressure`, `storeGlucose`, `correct`, `index`, `history`; current request validation, JSON responses, and authorized history/detail flow.
- `app/Modules/HealthData/Application/HealthReadingManager.php` — `recordPressure`, `recordGlucose`, `correct`, `authorize`; current unit/default handling, patient scoping, and current-value correction behavior.
- `app/Modules/HealthData/Models/BloodPressureReading.php` — `measured_at` immutable datetime cast and correction relationship.
- `app/Modules/HealthData/Models/BloodGlucoseReading.php` — decimal:3 value cast, immutable datetime cast, and correction relationship.
- `app/Modules/HealthData/Models/HealthReadingCorrection.php` — array casts and append-only model hooks.
- `database/migrations/2026_11_19_000001_create_health_data_tables.php` — observed column types, nullability, defaults, and foreign-key structure.
- `python-service/app/main.py`, `python-service/app/api/v1/router.py`, `python-service/app/core/config.py`, `python-service/app/core/errors.py`, `python-service/app/schemas/common.py`, and `python-service/requirements.txt` — existing Python app and dependency conventions.
- `docs/SP-003/08-SP003-DECISION-LOG.md` and `docs/SP-003/10-SP003-WP03-DETAILED-DESIGN.md` — existing UTC storage and display-timezone decisions for Identity event timestamps. These do not by themselves establish HealthData's handling of offset-free measurement input.

## Revision History
- **AI-03 timezone boundary clarification:** Defined deterministic UTC starts for normal, ambiguous, nonexistent, and wholly skipped local dates; clarified half-open adjacency, skipped-date/day-count semantics, Laravel/Python shared vectors with tzdb release identity, and reliable IANA database availability with future pinned `tzdata` where system data is not guaranteed. No approved decisions were changed and no tests or implementation were run.
- **AI-03 final owner decision consolidation:** Recorded approved decisions 11–17, including independent metric trends, exact V1 resource limits and error taxonomy, the then-approved Laravel legacy timestamp handling, custom future-date behavior, versioning, and no reverse-converted glucose output. The legacy timestamp handling recorded at that time was superseded by the current HTP-03-D policy below. Updated Sections 3–10 and removed resolved items from the open decision list. Documentation only; no implementation or tests were performed.

- **AI-03 final trend percentage precision clarification:** Specified unrounded Decimal percentage calculation, explicit context and correctness requirements for half-cent rounding, dependency of the precision bound on the approved reading-count limit, zero-mean behavior, and expanded future precision tests. Preserved emitted-delta direction semantics and all owner decisions; no tests or implementation were run.
- **AI-03 independent metric trends refinement:** Defined separate systolic, diastolic, pulse, and glucose trends with shared status/nullable fields, Decimal precision rules, and direction from emitted rounded delta; aligned the response example, blood-pressure product grouping, statuses, and test cases. Preserved all approved decisions and open owner decisions.
- **AI-03 final documentation refinement:** Defined integer accumulation and deterministic Decimal division/final rounding for pressure and pulse means; clarified reverse glucose conversion is outside canonical analytics and requires a separately approved output precision/rounding policy if exposed; labeled response time-series examples abbreviated while preserving full-date production coverage; recorded the existing fixed-scale decimal-string format as specified rather than open. Existing owner-approved decisions and Decimal precision caveats were preserved.
- **AI-03 final technical clarification:** Distinguished exact Decimal conversion/summation, Decimal division for means, and final two-decimal `ROUND_HALF_EVEN` serialization; specified precision sizing from input constraints and reading count, with division guard precision explicitly dependent on the still-unapproved maximum count; documented both glucose conversion directions and retained `mmol/L` as canonical output. No approved decisions were changed.
- **AI-03.1 final consolidation:** Recorded the ten owner-approved analytics decisions separately from open approvals; clarified decimal-string parsing, UTC timestamp normalization and cross-window validation; documented proposed future custom-range behavior and required resource protections with numerical limits pending approval. No code or configuration was changed.
- **AI-03.1 architecture review:** Matched the request example to the nested schema; defined strict integer and decimal-string validation; removed intermediate glucose rounding and selected final-only `ROUND_HALF_EVEN`; specified separate current/comparison UTC windows and counts, including the `as_of` cutoff and equal-elapsed comparison for partial periods; clarified metric/overall statuses, duplicate groups, and partial-day versus fully missing-day quality reporting. No application code, dependencies, Laravel files, or databases were changed.
- **HTP-03-D documentation reconciliation:** Replaced superseded legacy-timezone guidance with the current resolved-only analytics policy: resolved MySQL `DATETIME` values are UTC clock fields, unresolved history remains unchanged and excluded, and analytics has no `HEALTH_DATA_LEGACY_TIMEZONE` runtime dependency. Updated related implementation, testing, security, owner-decision, and sequence statements. Documentation only; no code or tests were changed.
- **Frontend-only timezone policy correction:** Clarified that `Asia/Aden` is a frontend presentation and request-preparation policy. The UI converts native `datetime-local` values into the existing HealthData request fields and submits `Asia/Aden` through the existing analytics request field; backend processing and both API contracts remain unchanged. Preserved UTC storage, metadata, unresolved-history exclusion, medication scheduling, and global Laravel timezone. Documented unresolved frontend transition-time and timezone-data questions; no code or tests were changed.

