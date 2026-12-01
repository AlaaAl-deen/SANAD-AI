"""Strict request contract for the isolated AI-03 V2 analytics MVP."""

from __future__ import annotations

from datetime import datetime, timedelta, timezone
from typing import Annotated, Literal, Union
from zoneinfo import ZoneInfo, ZoneInfoNotFoundError

from pydantic import Field, StringConstraints, field_validator, model_validator

from app.schemas.analytics_request import (
    BloodGlucoseReadingInput,
    BloodPressureReadingInput,
    StrictInput,
    UtcWindowInput,
    MAX_ANALYSIS_LOCAL_DAYS,
    local_midnight_utc,
)

UTC = timezone.utc
Identifier = Annotated[str, StringConstraints(min_length=1, max_length=64, pattern=r"^[A-Za-z0-9][A-Za-z0-9._:-]*$")]
SourceReference = Annotated[str, StringConstraints(min_length=16, max_length=128, pattern=r"^[A-Za-z0-9_-]+$")]
Metric = Literal["blood_glucose", "blood_pressure"]


class V2BloodPressureReadingInput(BloodPressureReadingInput):
    source_ref: SourceReference


class V2BloodGlucoseReadingInput(BloodGlucoseReadingInput):
    source_ref: SourceReference


class ReadingSetInput(StrictInput):
    reading_set_id: Identifier
    period_id: Identifier
    blood_pressure_readings: list[V2BloodPressureReadingInput]
    blood_glucose_readings: list[V2BloodGlucoseReadingInput]


class PeriodInput(StrictInput):
    period_id: Identifier
    window: UtcWindowInput


class PeriodOperationInput(StrictInput):
    operation_id: Identifier
    metric: Metric
    period_id: Identifier
    reading_set_id: Identifier


class AggregateOperationInput(PeriodOperationInput):
    operation: Literal["aggregate"]


class ExtremaOperationInput(PeriodOperationInput):
    operation: Literal["extrema"]


class DailySeriesOperationInput(PeriodOperationInput):
    operation: Literal["daily_series"]


class MissingDaysOperationInput(PeriodOperationInput):
    operation: Literal["missing_days"]


class ComparisonOperationInput(StrictInput):
    operation_id: Identifier
    operation: Literal["comparison"]
    metric: Metric
    baseline_period_id: Identifier
    comparison_period_id: Identifier
    baseline_reading_set_id: Identifier
    comparison_reading_set_id: Identifier


OperationInput = Annotated[
    Union[
        AggregateOperationInput,
        ExtremaOperationInput,
        DailySeriesOperationInput,
        MissingDaysOperationInput,
        ComparisonOperationInput,
    ],
    Field(discriminator="operation"),
]


class AnalyticsV2Request(StrictInput):
    contract_version: Literal["2"]
    request_id: str
    as_of: datetime
    timezone: str
    periods: list[PeriodInput] = Field(min_length=1)
    reading_sets: list[ReadingSetInput] = Field(min_length=1)
    operations: list[OperationInput] = Field(min_length=1)

    @field_validator("request_id")
    @classmethod
    def validate_request_id(cls, value: str) -> str:
        from uuid import UUID

        try:
            UUID(value)
        except (TypeError, ValueError) as exc:
            raise ValueError("request_id must be a UUID") from exc
        return value

    @field_validator("as_of", mode="before")
    @classmethod
    def require_timestamp_string(cls, value: object) -> object:
        if not isinstance(value, str):
            raise ValueError("as_of must be an ISO 8601 string")
        return value

    @field_validator("as_of")
    @classmethod
    def require_utc_as_of(cls, value: datetime) -> datetime:
        if value.utcoffset() != timedelta(0):
            raise ValueError("as_of must be expressed in UTC")
        return value.astimezone(UTC)

    @field_validator("timezone")
    @classmethod
    def validate_timezone(cls, value: str) -> str:
        try:
            ZoneInfo(value)
        except (ZoneInfoNotFoundError, ValueError) as exc:
            raise ValueError("timezone must be an available IANA zone") from exc
        return value

    @model_validator(mode="after")
    def validate_references_and_periods(self):
        period_by_id = {period.period_id: period for period in self.periods}
        if len(period_by_id) != len(self.periods):
            raise ValueError("period_id values must be unique")

        reading_set_by_id = {reading_set.reading_set_id: reading_set for reading_set in self.reading_sets}
        if len(reading_set_by_id) != len(self.reading_sets):
            raise ValueError("reading_set_id values must be unique")

        if any(reading_set.period_id not in period_by_id for reading_set in self.reading_sets):
            raise ValueError("every reading set must reference an existing period")

        operation_ids = [operation.operation_id for operation in self.operations]
        if len(set(operation_ids)) != len(operation_ids):
            raise ValueError("operation_id values must be unique")

        source_refs: set[str] = set()
        for reading_set in self.reading_sets:
            period = period_by_id[reading_set.period_id]
            for reading in (*reading_set.blood_pressure_readings, *reading_set.blood_glucose_readings):
                if reading.source_ref in source_refs:
                    raise ValueError("source_ref values must be unique within a request")
                source_refs.add(reading.source_ref)
                measured_at = reading.measured_at.astimezone(UTC)
                if not (period.window.start_utc <= measured_at < period.window.end_utc):
                    raise ValueError("reading timestamp must fall within its associated period")
                if measured_at > self.as_of:
                    raise ValueError("reading timestamp cannot be after as_of")

        for operation in self.operations:
            if isinstance(operation, ComparisonOperationInput):
                if operation.baseline_period_id == operation.comparison_period_id:
                    raise ValueError("comparison must reference two different periods")
                baseline = period_by_id.get(operation.baseline_period_id)
                comparison = period_by_id.get(operation.comparison_period_id)
                baseline_set = reading_set_by_id.get(operation.baseline_reading_set_id)
                comparison_set = reading_set_by_id.get(operation.comparison_reading_set_id)
                if baseline is None or comparison is None or baseline_set is None or comparison_set is None:
                    raise ValueError("comparison references an unknown period or reading set")
                if baseline_set.period_id != baseline.period_id or comparison_set.period_id != comparison.period_id:
                    raise ValueError("comparison reading sets must match their periods")
                if baseline.window.end_utc > comparison.window.start_utc:
                    raise ValueError("baseline period must precede comparison without overlap")
                if baseline.window.end_utc - baseline.window.start_utc != comparison.window.end_utc - comparison.window.start_utc:
                    raise ValueError("comparison periods must have equal elapsed duration")
                continue

            period = period_by_id.get(operation.period_id)
            reading_set = reading_set_by_id.get(operation.reading_set_id)
            if period is None or reading_set is None:
                raise ValueError("operation references an unknown period or reading set")
            if reading_set.period_id != period.period_id:
                raise ValueError("operation reading set must belong to its period")

        zone = ZoneInfo(self.timezone)
        windows = [period.window for period in self.periods]
        if any(window.start_utc >= self.as_of for window in windows):
            raise ValueError("periods must start before as_of")
        _validate_enclosing_span(windows, zone)
        return self


def _validate_enclosing_span(windows: list[UtcWindowInput], zone: ZoneInfo) -> None:
    start = min(window.start_utc for window in windows)
    end = max(window.end_utc for window in windows)
    day = start.astimezone(zone).date()
    last_day = end.astimezone(zone).date()
    covered_days = 0
    while day <= last_day:
        day_start = local_midnight_utc(day, zone)
        day_end = local_midnight_utc(day + timedelta(days=1), zone)
        if max(start, day_start) < min(end, day_end):
            covered_days += 1
            if covered_days > MAX_ANALYSIS_LOCAL_DAYS:
                raise ValueError("analysis span exceeds the supported local date limit")
        day += timedelta(days=1)
