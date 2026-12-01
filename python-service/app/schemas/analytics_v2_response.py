"""Strict response contract for the isolated AI-03 V2 analytics MVP."""

from datetime import date, datetime, timedelta, timezone
from typing import Annotated, Literal, Union

from pydantic import BaseModel, ConfigDict, Field, StringConstraints, field_validator, model_validator

from app.schemas.analytics_v2_request import Identifier, Metric

UTC = timezone.utc
SignedDecimal = Annotated[str, StringConstraints(pattern=r"^-?[0-9]+\.[0-9]{2}$")]
UnsignedDecimal = Annotated[str, StringConstraints(pattern=r"^[0-9]+\.[0-9]{2}$")]
OperationStatus = Literal["completed", "no_data", "insufficient_data", "partial", "unsupported", "failed"]
Coverage = Literal["complete_day", "partial_current_day", "partial_coverage_day"]


class StrictOutput(BaseModel):
    model_config = ConfigDict(extra="forbid", strict=True)


class PeriodIdentityOutput(StrictOutput):
    period_id: Identifier
    start_utc: datetime
    end_utc: datetime
    effective_end_utc: datetime

    @field_validator("start_utc", "end_utc", "effective_end_utc")
    @classmethod
    def require_utc(cls, value: datetime) -> datetime:
        if value.utcoffset() != timedelta(0):
            raise ValueError("period timestamps must be UTC")
        return value.astimezone(UTC)

    @model_validator(mode="after")
    def validate_order(self):
        if self.end_utc <= self.start_utc or self.effective_end_utc <= self.start_utc:
            raise ValueError("period output must have positive effective duration")
        if self.effective_end_utc > self.end_utc:
            raise ValueError("effective period end cannot exceed requested end")
        return self


class IntegerStatistics(StrictOutput):
    reading_count: int = Field(ge=0)
    mean: UnsignedDecimal | None
    minimum: int | None = Field(ge=1, le=65_535)
    maximum: int | None = Field(ge=1, le=65_535)


class GlucoseStatistics(StrictOutput):
    reading_count: int = Field(ge=0)
    mean: UnsignedDecimal | None
    minimum: UnsignedDecimal | None
    maximum: UnsignedDecimal | None


class BloodPressureStatistics(StrictOutput):
    reading_count: int = Field(ge=0)
    unit: Literal["mmHg"]
    systolic: IntegerStatistics
    diastolic: IntegerStatistics
    pulse: IntegerStatistics


class AggregateData(StrictOutput):
    kind: Literal["aggregate"]
    metric: Metric
    period_id: Identifier
    reading_count: int = Field(ge=0)
    unit: Literal["mmol/L", "mmHg"]
    glucose: GlucoseStatistics | None
    blood_pressure: BloodPressureStatistics | None

    @model_validator(mode="after")
    def validate_metric_payload(self):
        if self.metric == "blood_glucose":
            if self.unit != "mmol/L" or self.glucose is None or self.blood_pressure is not None:
                raise ValueError("glucose aggregate is inconsistent")
        elif self.unit != "mmHg" or self.blood_pressure is None or self.glucose is not None:
            raise ValueError("blood pressure aggregate is inconsistent")
        return self


class GlucoseExtremum(StrictOutput):
    value: UnsignedDecimal
    measured_at: datetime
    source_ref: str

    @field_validator("measured_at")
    @classmethod
    def require_utc(cls, value: datetime) -> datetime:
        if value.utcoffset() != timedelta(0):
            raise ValueError("extremum timestamp must be UTC")
        return value.astimezone(UTC)


class PressureExtremum(StrictOutput):
    value: int = Field(ge=1, le=65_535)
    measured_at: datetime
    source_ref: str

    @field_validator("measured_at")
    @classmethod
    def require_utc(cls, value: datetime) -> datetime:
        if value.utcoffset() != timedelta(0):
            raise ValueError("extremum timestamp must be UTC")
        return value.astimezone(UTC)


class PressureExtrema(StrictOutput):
    systolic_minimum: PressureExtremum | None
    systolic_maximum: PressureExtremum | None
    diastolic_minimum: PressureExtremum | None
    diastolic_maximum: PressureExtremum | None
    pulse_minimum: PressureExtremum | None
    pulse_maximum: PressureExtremum | None


class ExtremaData(StrictOutput):
    kind: Literal["extrema"]
    metric: Metric
    period_id: Identifier
    source_reading_count: int = Field(ge=0)
    glucose_minimum: GlucoseExtremum | None
    glucose_maximum: GlucoseExtremum | None
    blood_pressure: PressureExtrema | None

    @model_validator(mode="after")
    def validate_metric_payload(self):
        if self.metric == "blood_glucose":
            if self.blood_pressure is not None:
                raise ValueError("glucose extrema cannot contain pressure extrema")
        elif self.blood_pressure is None or self.glucose_minimum is not None or self.glucose_maximum is not None:
            raise ValueError("blood pressure extrema are inconsistent")
        return self


class GlucoseDay(StrictOutput):
    date: date
    reading_count: int = Field(ge=0)
    mean: UnsignedDecimal | None
    coverage: Coverage


class PressureDay(StrictOutput):
    date: date
    reading_count: int = Field(ge=0)
    systolic_mean: UnsignedDecimal | None
    diastolic_mean: UnsignedDecimal | None
    coverage: Coverage


class DailySeriesData(StrictOutput):
    kind: Literal["daily_series"]
    metric: Metric
    period_id: Identifier
    glucose_days: list[GlucoseDay] | None
    blood_pressure_days: list[PressureDay] | None

    @model_validator(mode="after")
    def validate_metric_payload(self):
        if self.metric == "blood_glucose":
            if self.glucose_days is None or self.blood_pressure_days is not None:
                raise ValueError("glucose daily series is inconsistent")
        elif self.blood_pressure_days is None or self.glucose_days is not None:
            raise ValueError("blood pressure daily series is inconsistent")
        return self


class MissingDaysData(StrictOutput):
    kind: Literal["missing_days"]
    metric: Metric
    period_id: Identifier
    fully_missing_days: list[date]
    partial_coverage_days: list[date]


class PeriodAggregate(StrictOutput):
    period_id: Identifier
    metric: Metric
    reading_count: int = Field(ge=0)
    unit: Literal["mmol/L", "mmHg"]
    glucose: GlucoseStatistics | None
    blood_pressure: BloodPressureStatistics | None

    @model_validator(mode="after")
    def validate_metric_payload(self):
        if self.metric == "blood_glucose":
            if self.unit != "mmol/L" or self.glucose is None or self.blood_pressure is not None:
                raise ValueError("glucose period aggregate is inconsistent")
        elif self.unit != "mmHg" or self.blood_pressure is None or self.glucose is not None:
            raise ValueError("blood pressure period aggregate is inconsistent")
        return self


class ChangeStatistic(StrictOutput):
    status: Literal["completed", "insufficient_data"]
    difference: SignedDecimal | None
    absolute_difference: UnsignedDecimal | None
    percentage_difference: SignedDecimal | None
    direction: Literal["higher", "lower", "unchanged"] | None

    @model_validator(mode="after")
    def validate_status_fields(self):
        fields = (self.difference, self.absolute_difference, self.direction)
        if self.status == "completed" and any(value is None for value in fields):
            raise ValueError("completed change requires a difference and direction")
        if self.status == "insufficient_data" and any(value is not None for value in fields):
            raise ValueError("insufficient change fields must be null")
        return self


class ComparisonData(StrictOutput):
    kind: Literal["comparison"]
    metric: Metric
    baseline: PeriodAggregate
    comparison: PeriodAggregate
    blood_glucose_change: ChangeStatistic | None
    systolic_change: ChangeStatistic | None
    diastolic_change: ChangeStatistic | None
    pulse_change: ChangeStatistic | None

    @model_validator(mode="after")
    def validate_metric_changes(self):
        if self.baseline.metric != self.metric or self.comparison.metric != self.metric:
            raise ValueError("comparison aggregates must match comparison metric")
        if self.baseline.period_id == self.comparison.period_id:
            raise ValueError("comparison output must contain two distinct periods")
        if self.metric == "blood_glucose":
            if any(value is not None for value in (self.systolic_change, self.diastolic_change, self.pulse_change)):
                raise ValueError("glucose comparison cannot contain pressure changes")
        elif self.blood_glucose_change is not None:
            raise ValueError("blood pressure comparison cannot contain glucose changes")
        return self


OperationData = Annotated[
    Union[AggregateData, ExtremaData, DailySeriesData, MissingDaysData, ComparisonData],
    Field(discriminator="kind"),
]


class OperationError(StrictOutput):
    code: Literal["unsupported_operation", "calculation_failed"]
    message: str


class OperationResultOutput(StrictOutput):
    operation_id: Identifier
    operation: Literal["aggregate", "extrema", "daily_series", "missing_days", "comparison"]
    metric: Metric
    periods: list[PeriodIdentityOutput]
    status: OperationStatus
    data: OperationData | None
    error: OperationError | None

    @model_validator(mode="after")
    def validate_result(self):
        if self.status in ("failed", "unsupported"):
            if self.data is not None or self.error is None:
                raise ValueError("failed operation requires safe error and no data")
            return self
        if self.error is not None or self.data is None:
            raise ValueError("usable operation result requires data and no error")
        if self.data.kind != self.operation or self.data.metric != self.metric:
            raise ValueError("operation result data does not match operation")
        if len(self.periods) != (2 if self.operation == "comparison" else 1):
            raise ValueError("operation result has incorrect period identity count")
        period_ids = [period.period_id for period in self.periods]
        if isinstance(self.data, ComparisonData):
            data_period_ids = [self.data.baseline.period_id, self.data.comparison.period_id]
        else:
            data_period_ids = [self.data.period_id]
        if period_ids != data_period_ids:
            raise ValueError("operation result period identities do not match its data")
        if self.status == "no_data":
            if isinstance(self.data, AggregateData):
                if self.data.reading_count != 0:
                    raise ValueError("no_data aggregate must have zero readings")
                stats = self.data.glucose if self.metric == "blood_glucose" else self.data.blood_pressure
                if self.metric == "blood_glucose":
                    if any(getattr(stats, field) is not None for field in ("mean", "minimum", "maximum")):
                        raise ValueError("no_data aggregate cannot contain statistics")
                elif any(
                    getattr(getattr(stats, component), field) is not None
                    for component in ("systolic", "diastolic", "pulse")
                    for field in ("mean", "minimum", "maximum")
                ):
                    raise ValueError("no_data aggregate cannot contain statistics")
            elif isinstance(self.data, ExtremaData):
                if self.data.source_reading_count != 0:
                    raise ValueError("no_data extrema must have zero readings")
                if self.metric == "blood_glucose":
                    if self.data.glucose_minimum is not None or self.data.glucose_maximum is not None:
                        raise ValueError("no_data extrema cannot contain values")
                elif any(getattr(self.data.blood_pressure, field) is not None for field in (
                    "systolic_minimum", "systolic_maximum", "diastolic_minimum", "diastolic_maximum",
                    "pulse_minimum", "pulse_maximum",
                )):
                    raise ValueError("no_data extrema cannot contain values")
            elif isinstance(self.data, ComparisonData):
                if self.data.baseline.reading_count > 0 and self.data.comparison.reading_count > 0:
                    raise ValueError("no_data comparison requires an empty period")
                if any(getattr(self.data, field) is not None for field in (
                    "blood_glucose_change", "systolic_change", "diastolic_change", "pulse_change",
                )):
                    raise ValueError("no_data comparison cannot contain changes")
            elif isinstance(self.data, MissingDaysData):
                if self.data.fully_missing_days:
                    raise ValueError("no_data missing_days cannot classify complete days as missing")
        if self.status == "insufficient_data" and isinstance(self.data, ComparisonData):
            changes = (
                [self.data.blood_glucose_change]
                if self.metric == "blood_glucose"
                else [self.data.systolic_change, self.data.diastolic_change, self.data.pulse_change]
            )
            if (self.data.baseline.reading_count == 0 or self.data.comparison.reading_count == 0
                    or not any(change is not None and change.status == "insufficient_data" for change in changes)):
                raise ValueError("insufficient_data comparison contradicts its data")
        return self


class AnalyticsV2Response(StrictOutput):
    contract_version: Literal["2"]
    algorithm_version: str = Field(min_length=1)
    request_id: str
    status: Literal["completed", "partial", "failed"]
    results: list[OperationResultOutput]

