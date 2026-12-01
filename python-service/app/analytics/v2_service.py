"""Operation-isolated execution for the AI-03 V2 analytics MVP."""

from __future__ import annotations

import subprocess
import sys
from collections import defaultdict
from datetime import date, datetime, timedelta, timezone
from decimal import Decimal
from pathlib import Path
from zoneinfo import ZoneInfo

from app.analytics._decimal import fixed_two_decimal
from app.analytics.blood_glucose import (
    CANONICAL_GLUCOSE_UNIT,
    _normalize_to_mmol_l,
    calculate_blood_glucose,
)
from app.analytics.blood_pressure import calculate_blood_pressure
from app.analytics.service import AnalyticsComputationTimeout, COMPUTATION_TIMEOUT_SECONDS
from app.analytics.time_series import _covered_days, _eligible_readings_and_dates
from app.analytics.trends import _make_trend, _pressure_metric
from app.schemas.analytics_request import UtcWindowInput
from app.schemas.analytics_v2_request import (
    AggregateOperationInput,
    AnalyticsV2Request,
    ComparisonOperationInput,
    DailySeriesOperationInput,
    ExtremaOperationInput,
    MissingDaysOperationInput,
    PeriodInput,
    ReadingSetInput,
)
from app.schemas.analytics_v2_response import (
    AnalyticsV2Response,
    BloodPressureStatistics,
    ChangeStatistic,
    ComparisonData,
    DailySeriesData,
    GlucoseDay,
    GlucoseStatistics,
    IntegerStatistics,
    MissingDaysData,
    OperationResultOutput,
    PeriodAggregate,
    PeriodIdentityOutput,
    PressureDay,
    PressureExtrema,
    PressureExtremum,
    GlucoseExtremum,
    AggregateData,
    ExtremaData,
)

UTC = timezone.utc
CONTRACT_VERSION = "2"
ALGORITHM_VERSION = "2.0.0"
SAFE_TIMEOUT_MESSAGE = "The request could not be processed."
_SAFE_OPERATION_FAILURE = "This operation could not be processed."


def _effective_end(period: PeriodInput, as_of: datetime) -> datetime:
    return min(period.window.end_utc.astimezone(UTC), as_of.astimezone(UTC))


def _eligible(readings, period: PeriodInput, as_of: datetime) -> list:
    start = period.window.start_utc.astimezone(UTC)
    end = _effective_end(period, as_of)
    return [
        reading
        for reading in readings
        if start <= reading.measured_at.astimezone(UTC) < end
        and reading.measured_at.astimezone(UTC) <= as_of.astimezone(UTC)
    ]


def _reading_set_map(request: AnalyticsV2Request) -> dict[str, ReadingSetInput]:
    return {reading_set.reading_set_id: reading_set for reading_set in request.reading_sets}


def _period_map(request: AnalyticsV2Request) -> dict[str, PeriodInput]:
    return {period.period_id: period for period in request.periods}


def _metric_readings(reading_set: ReadingSetInput, metric: str, period: PeriodInput, as_of: datetime) -> list:
    readings = (
        reading_set.blood_glucose_readings
        if metric == "blood_glucose"
        else reading_set.blood_pressure_readings
    )
    return _eligible(readings, period, as_of)


def _identity(period: PeriodInput, as_of: datetime) -> dict:
    return {
        "period_id": period.period_id,
        "start_utc": period.window.start_utc,
        "end_utc": period.window.end_utc,
        "effective_end_utc": _effective_end(period, as_of),
    }


def _glucose_statistics(readings) -> GlucoseStatistics:
    result = calculate_blood_glucose(readings)
    return GlucoseStatistics(
        reading_count=result.reading_count,
        mean=result.mean,
        minimum=result.minimum,
        maximum=result.maximum,
    )


def _pressure_statistics(readings) -> BloodPressureStatistics:
    result = calculate_blood_pressure(readings)
    return BloodPressureStatistics.model_validate(result.model_dump(mode="json"))


def _period_aggregate(period_id: str, metric: str, readings) -> PeriodAggregate:
    if metric == "blood_glucose":
        stats = _glucose_statistics(readings)
        return PeriodAggregate(
            period_id=period_id,
            metric=metric,
            reading_count=stats.reading_count,
            unit=CANONICAL_GLUCOSE_UNIT,
            glucose=stats,
            blood_pressure=None,
        )
    stats = _pressure_statistics(readings)
    return PeriodAggregate(
        period_id=period_id,
        metric=metric,
        reading_count=stats.reading_count,
        unit="mmHg",
        glucose=None,
        blood_pressure=stats,
    )


def _extremum(readings, value_for, *, maximum: bool):
    if not readings:
        return None
    target = (max if maximum else min)(value_for(reading) for reading in readings)
    tied = [reading for reading in readings if value_for(reading) == target]
    selected = min(
        tied,
        key=lambda reading: (
            reading.measured_at.astimezone(UTC),
            reading.source_ref,
        ),
    )
    return selected


def _run_aggregate(operation: AggregateOperationInput, period: PeriodInput, reading_set: ReadingSetInput, request: AnalyticsV2Request) -> tuple[str, object]:
    readings = _metric_readings(reading_set, operation.metric, period, request.as_of)
    if operation.metric == "blood_glucose":
        result = calculate_blood_glucose(readings)
        data = AggregateData(
            kind="aggregate",
            metric="blood_glucose",
            period_id=period.period_id,
            reading_count=result.reading_count,
            unit=CANONICAL_GLUCOSE_UNIT,
            glucose=GlucoseStatistics(reading_count=result.reading_count, mean=result.mean, minimum=result.minimum, maximum=result.maximum),
            blood_pressure=None,
        )
    else:
        result = calculate_blood_pressure(readings)
        data = AggregateData(
            kind="aggregate",
            metric="blood_pressure",
            period_id=period.period_id,
            reading_count=result.reading_count,
            unit="mmHg",
            glucose=None,
            blood_pressure=BloodPressureStatistics.model_validate(result.model_dump(mode="json")),
        )
    if not readings:
        return "no_data", data
    return ("partial" if _effective_end(period, request.as_of) < period.window.end_utc else "completed"), data


def _run_extrema(operation: ExtremaOperationInput, period: PeriodInput, reading_set: ReadingSetInput, request: AnalyticsV2Request) -> tuple[str, object]:
    readings = _metric_readings(reading_set, operation.metric, period, request.as_of)
    if operation.metric == "blood_glucose":
        minimum = _extremum(readings, _normalize_to_mmol_l, maximum=False)
        maximum = _extremum(readings, _normalize_to_mmol_l, maximum=True)
        def project(reading):
            return None if reading is None else GlucoseExtremum(
                value=fixed_two_decimal(_normalize_to_mmol_l(reading)),
                measured_at=reading.measured_at.astimezone(UTC),
                source_ref=reading.source_ref,
            )
        data = ExtremaData(
            kind="extrema",
            metric="blood_glucose",
            period_id=period.period_id,
            source_reading_count=len(readings),
            glucose_minimum=project(minimum),
            glucose_maximum=project(maximum),
            blood_pressure=None,
        )
    else:
        def pressure_extremum(field: str, maximum: bool):
            candidates = [reading for reading in readings if field != "pulse" or reading.pulse is not None]
            selected = _extremum(candidates, lambda reading: getattr(reading, field), maximum=maximum)
            return None if selected is None else PressureExtremum(
                value=getattr(selected, field),
                measured_at=selected.measured_at.astimezone(UTC),
                source_ref=selected.source_ref,
            )
        data = ExtremaData(
            kind="extrema",
            metric="blood_pressure",
            period_id=period.period_id,
            source_reading_count=len(readings),
            glucose_minimum=None,
            glucose_maximum=None,
            blood_pressure=PressureExtrema(
                systolic_minimum=pressure_extremum("systolic", False),
                systolic_maximum=pressure_extremum("systolic", True),
                diastolic_minimum=pressure_extremum("diastolic", False),
                diastolic_maximum=pressure_extremum("diastolic", True),
                pulse_minimum=pressure_extremum("pulse", False),
                pulse_maximum=pressure_extremum("pulse", True),
            ),
        )
    if not readings:
        return "no_data", data
    return ("partial" if _effective_end(period, request.as_of) < period.window.end_utc else "completed"), data


def _period_window(period: PeriodInput, as_of: datetime) -> UtcWindowInput:
    # PeriodInput already validated the requested UTC window and request-level
    # validation ensures the effective end remains after the start.
    return UtcWindowInput.model_construct(
        start_utc=period.window.start_utc,
        end_utc=_effective_end(period, as_of),
    )


def _run_daily_series(operation: DailySeriesOperationInput, period: PeriodInput, reading_set: ReadingSetInput, request: AnalyticsV2Request) -> tuple[str, object]:
    readings = _metric_readings(reading_set, operation.metric, period, request.as_of)
    window = _period_window(period, request.as_of)
    eligible, local_dates = _eligible_readings_and_dates(readings, window, request.timezone)
    grouped: dict[date, list] = defaultdict(list)
    for reading, local_date in zip(eligible, local_dates, strict=True):
        grouped[local_date].append(reading)
    zone = ZoneInfo(request.timezone)
    coverage = _covered_days(window.start_utc, window.end_utc, request.as_of, zone)
    status = (
        "partial"
        if _effective_end(period, request.as_of) < period.window.end_utc
        else "completed"
    )

    if operation.metric == "blood_glucose":
        days = []
        for day, label in coverage:
            day_readings = grouped.get(day, [])
            values = [_normalize_to_mmol_l(reading) for reading in day_readings]
            mean = fixed_two_decimal(sum(values, Decimal("0")), len(values)) if values else None
            days.append(GlucoseDay(date=day, reading_count=len(day_readings), mean=mean, coverage=label))
        return status, DailySeriesData(
            kind="daily_series", metric="blood_glucose", period_id=period.period_id, glucose_days=days, blood_pressure_days=None
        )

    days = []
    for day, label in coverage:
        day_readings = grouped.get(day, [])
        systolic_mean = fixed_two_decimal(sum(item.systolic for item in day_readings), len(day_readings)) if day_readings else None
        diastolic_mean = fixed_two_decimal(sum(item.diastolic for item in day_readings), len(day_readings)) if day_readings else None
        days.append(PressureDay(
            date=day, reading_count=len(day_readings), systolic_mean=systolic_mean,
            diastolic_mean=diastolic_mean, coverage=label,
        ))
    return status, DailySeriesData(
        kind="daily_series", metric="blood_pressure", period_id=period.period_id, glucose_days=None, blood_pressure_days=days
    )


def _run_missing_days(operation: MissingDaysOperationInput, period: PeriodInput, reading_set: ReadingSetInput, request: AnalyticsV2Request) -> tuple[str, object]:
    readings = _metric_readings(reading_set, operation.metric, period, request.as_of)
    window = _period_window(period, request.as_of)
    _, local_dates = _eligible_readings_and_dates(readings, window, request.timezone)
    counts: dict[date, int] = defaultdict(int)
    for local_date in local_dates:
        counts[local_date] += 1
    covered = _covered_days(window.start_utc, window.end_utc, request.as_of, ZoneInfo(request.timezone))
    data = MissingDaysData(
        kind="missing_days",
        metric=operation.metric,
        period_id=period.period_id,
        fully_missing_days=(
            [] if not readings else
            [day for day, label in covered if label == "complete_day" and counts[day] == 0]
        ),
        partial_coverage_days=[day for day, label in covered if label != "complete_day"],
    )
    if not readings:
        return "no_data", data
    return (
        "partial"
        if _effective_end(period, request.as_of) < period.window.end_utc
        else "completed"
    ), data


def _decimal_change(current_values, baseline_values, current_dates: set[date], baseline_dates: set[date]) -> ChangeStatistic:
    trend = _make_trend(current_values, current_dates, baseline_values, baseline_dates)
    if trend.status != "complete":
        return ChangeStatistic(
            status="insufficient_data", difference=None, absolute_difference=None,
            percentage_difference=None, direction=None,
        )
    difference = Decimal(trend.delta)
    return ChangeStatistic(
        status="completed",
        difference=trend.delta,
        absolute_difference=fixed_two_decimal(abs(difference)),
        percentage_difference=trend.percent_delta,
        direction=trend.direction,
    )


def _dates(readings, timezone_name: str, *, non_null_pulse: bool = False) -> set[date]:
    zone = ZoneInfo(timezone_name)
    return {
        reading.measured_at.astimezone(UTC).astimezone(zone).date()
        for reading in readings
        if not non_null_pulse or reading.pulse is not None
    }


def _run_comparison(operation: ComparisonOperationInput, periods: dict[str, PeriodInput], reading_sets: dict[str, ReadingSetInput], request: AnalyticsV2Request) -> tuple[str, object]:
    baseline_period = periods[operation.baseline_period_id]
    current_period = periods[operation.comparison_period_id]
    baseline_set = reading_sets[operation.baseline_reading_set_id]
    current_set = reading_sets[operation.comparison_reading_set_id]
    baseline_readings = _metric_readings(baseline_set, operation.metric, baseline_period, request.as_of)
    current_readings = _metric_readings(current_set, operation.metric, current_period, request.as_of)
    baseline = _period_aggregate(baseline_period.period_id, operation.metric, baseline_readings)
    comparison = _period_aggregate(current_period.period_id, operation.metric, current_readings)
    base = {
        "kind": "comparison", "metric": operation.metric,
        "baseline": baseline, "comparison": comparison,
        "blood_glucose_change": None, "systolic_change": None,
        "diastolic_change": None, "pulse_change": None,
    }

    if not baseline_readings or not current_readings:
        return "no_data", ComparisonData.model_validate(base)

    if operation.metric == "blood_glucose":
        baseline_values = [_normalize_to_mmol_l(reading) for reading in baseline_readings]
        current_values = [_normalize_to_mmol_l(reading) for reading in current_readings]
        change = _decimal_change(
            current_values, baseline_values,
            _dates(current_readings, request.timezone), _dates(baseline_readings, request.timezone),
        )
        base["blood_glucose_change"] = change
        result = ComparisonData.model_validate(base)
        if change.status != "completed":
            return "insufficient_data", result
        if (
            _effective_end(baseline_period, request.as_of) < baseline_period.window.end_utc
            or _effective_end(current_period, request.as_of) < current_period.window.end_utc
        ):
            return "partial", result
        return "completed", result

    all_changes: dict[str, ChangeStatistic] = {}
    for metric_field in ("systolic", "diastolic", "pulse"):
        baseline_values = _pressure_metric(baseline_readings, metric_field)
        current_values = _pressure_metric(current_readings, metric_field)
        all_changes[metric_field] = _decimal_change(
            current_values,
            baseline_values,
            _dates(current_readings, request.timezone, non_null_pulse=metric_field == "pulse"),
            _dates(baseline_readings, request.timezone, non_null_pulse=metric_field == "pulse"),
        )
    base["systolic_change"] = all_changes["systolic"]
    base["diastolic_change"] = all_changes["diastolic"]
    base["pulse_change"] = all_changes["pulse"]
    result = ComparisonData.model_validate(base)
    if all_changes["systolic"].status != "completed" or all_changes["diastolic"].status != "completed":
        return "insufficient_data", result
    if all_changes["pulse"].status != "completed":
        return "partial", result
    if (
        _effective_end(baseline_period, request.as_of) < baseline_period.window.end_utc
        or _effective_end(current_period, request.as_of) < current_period.window.end_utc
    ):
        return "partial", result
    return "completed", result


def _execute_operation(operation, periods, reading_sets, request):
    if isinstance(operation, ComparisonOperationInput):
        status, data = _run_comparison(operation, periods, reading_sets, request)
        return status, data, [periods[operation.baseline_period_id], periods[operation.comparison_period_id]]

    period = periods[operation.period_id]
    reading_set = reading_sets[operation.reading_set_id]
    if isinstance(operation, AggregateOperationInput):
        status, data = _run_aggregate(operation, period, reading_set, request)
    elif isinstance(operation, ExtremaOperationInput):
        status, data = _run_extrema(operation, period, reading_set, request)
    elif isinstance(operation, DailySeriesOperationInput):
        status, data = _run_daily_series(operation, period, reading_set, request)
    elif isinstance(operation, MissingDaysOperationInput):
        status, data = _run_missing_days(operation, period, reading_set, request)
    else:
        raise NotImplementedError
    return status, data, [period]


def calculate_analytics_v2(request: AnalyticsV2Request) -> AnalyticsV2Response:
    """Execute each accepted operation independently; failures are isolated."""
    periods = _period_map(request)
    reading_sets = _reading_set_map(request)
    results = []
    for operation in request.operations:
        try:
            status, data, used_periods = _execute_operation(operation, periods, reading_sets, request)
            results.append(OperationResultOutput(
                operation_id=operation.operation_id,
                operation=operation.operation,
                metric=operation.metric,
                periods=[_identity(period, request.as_of) for period in used_periods],
                status=status,
                data=data,
                error=None,
            ))
        except Exception:
            used_periods = (
                [periods[operation.baseline_period_id], periods[operation.comparison_period_id]]
                if isinstance(operation, ComparisonOperationInput)
                else [periods[operation.period_id]]
            )
            results.append(OperationResultOutput(
                operation_id=operation.operation_id,
                operation=operation.operation,
                metric=operation.metric,
                periods=[_identity(period, request.as_of) for period in used_periods],
                status="failed",
                data=None,
                error={"code": "calculation_failed", "message": _SAFE_OPERATION_FAILURE},
            ))

    statuses = [result.status for result in results]
    execution_failures = {"failed", "unsupported"}
    failed_count = sum(status in execution_failures for status in statuses)
    if failed_count == 0:
        overall = "completed"
    elif failed_count < len(statuses):
        overall = "partial"
    else:
        overall = "failed"
    return AnalyticsV2Response(
        contract_version=CONTRACT_VERSION,
        algorithm_version=ALGORITHM_VERSION,
        request_id=request.request_id,
        status=overall,
        results=results,
    )


def calculate_analytics_v2_with_timeout(
    request: AnalyticsV2Request,
    *,
    timeout_seconds: float = COMPUTATION_TIMEOUT_SECONDS,
) -> AnalyticsV2Response:
    """Run V2 operation processing in the same bounded worker model as V1."""
    service_root = Path(__file__).resolve().parents[2]
    try:
        completed = subprocess.run(
            [sys.executable, "-m", "app.analytics.v2_worker"],
            input=request.model_dump_json().encode("utf-8"),
            stdout=subprocess.PIPE,
            stderr=subprocess.DEVNULL,
            cwd=service_root,
            timeout=timeout_seconds,
            check=False,
        )
    except subprocess.TimeoutExpired:
        raise AnalyticsComputationTimeout from None
    if completed.returncode != 0:
        raise RuntimeError("analytics worker failed")
    try:
        return AnalyticsV2Response.model_validate_json(completed.stdout)
    except Exception:
        raise RuntimeError("analytics worker failed") from None
