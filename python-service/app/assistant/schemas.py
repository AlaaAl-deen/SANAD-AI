"""Strict, minimized request-scoped assistant contracts."""

from __future__ import annotations

import re
from datetime import date
from enum import StrEnum
from typing import Annotated, Literal, TypeAlias
from zoneinfo import ZoneInfo, ZoneInfoNotFoundError

from pydantic import BaseModel, ConfigDict, Field, StrictInt, StringConstraints, model_validator

MAX_ASSISTANT_FACTS = 10
_REQUEST_ID = re.compile(
    r"^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[1-8][0-9a-fA-F]{3}-"
    r"[89aAbB][0-9a-fA-F]{3}-[0-9a-fA-F]{12}$"
)
_FACT_ID = r"^f_[0-9a-f]{8}$"
_DECIMAL = r"^-?(?:0|[1-9][0-9]{0,11})(?:\.[0-9]{1,6})?$"
FactId = Annotated[str, StringConstraints(pattern=_FACT_ID, max_length=32)]
DecimalText = Annotated[str, StringConstraints(pattern=_DECIMAL, max_length=20)]
FactUnit = Literal["mmHg", "mg/dL", "mmol/L", "bpm", "%", "days"]
CountMetric = Literal["bp_reading_count", "glucose_reading_count"]
MeasurementMetric = Literal["systolic", "diastolic", "pulse", "blood_glucose"]


class StrictModel(BaseModel):
    model_config = ConfigDict(extra="forbid", strict=True)


class ConversationIntent(StrEnum):
    """Product intents; direct_query is routed by Laravel, never provider generation."""

    DIRECT_QUERY = "direct_query"
    ANALYTICS_EXPLANATION = "analytics_explanation"
    PERIOD_COMPARISON = "period_comparison"
    DATA_QUALITY = "data_quality"


class ExplanationScope(StrEnum):
    OVERALL = "overall"
    BLOOD_PRESSURE = "blood_pressure"
    BLOOD_GLUCOSE = "blood_glucose"
    TRENDS = "trends"
    DATA_QUALITY = "data_quality"


class AssistantErrorCategory(StrEnum):
    DISABLED = "disabled"
    UNAVAILABLE = "unavailable"
    TIMEOUT = "timeout"
    INVALID_OUTPUT = "invalid_output"
    INSUFFICIENT_DATA = "insufficient_data"
    UNSUPPORTED_INPUT = "unsupported_input"


class AssistantStatus(StrEnum):
    COMPLETED = "completed"
    ERROR = "error"


class FactKind(StrEnum):
    COUNT = "reading_count"
    STATISTIC = "statistic"
    TREND = "trend"
    COMPARISON = "comparison"
    QUALITY = "quality"
    LATEST_READING = "latest_reading"
    FINDING = "finding"


GENERATION_FACT_TYPES = frozenset(
    {
        FactKind.COUNT,
        FactKind.STATISTIC,
        FactKind.TREND,
        FactKind.COMPARISON,
        FactKind.QUALITY,
        FactKind.FINDING,
    }
)


class CountValue(StrictModel):
    kind: Literal["count"]
    metric: CountMetric
    value: StrictInt = Field(ge=0, le=1_000_000)


class StatisticValue(StrictModel):
    kind: Literal["statistic"]
    metric: MeasurementMetric
    status: Literal["complete", "partial", "insufficient_data"]
    reading_count: StrictInt = Field(ge=0, le=1_000_000)
    mean: DecimalText | None = None
    minimum: DecimalText | None = None
    maximum: DecimalText | None = None

    @model_validator(mode="after")
    def require_aggregate_sample(self) -> "StatisticValue":
        has_numeric_value = any(value is not None for value in (self.mean, self.minimum, self.maximum))
        if has_numeric_value and self.reading_count < 2:
            raise ValueError("individual observations are not assistant aggregate facts")
        return self


class TrendValue(StrictModel):
    kind: Literal["trend"]
    metric: MeasurementMetric
    status: Literal["complete", "insufficient_data", "not_requested"]
    direction: Literal["increasing", "decreasing", "stable"] | None = None
    delta: DecimalText | None = None
    percent_delta: DecimalText | None = None
    current_count: StrictInt | None = Field(default=None, ge=0, le=1_000_000)
    comparison_count: StrictInt | None = Field(default=None, ge=0, le=1_000_000)

    @model_validator(mode="after")
    def require_aggregate_samples(self) -> "TrendValue":
        has_result = self.direction is not None or self.delta is not None or self.percent_delta is not None
        if has_result and (self.current_count is None or self.current_count < 2
                           or self.comparison_count is None or self.comparison_count < 2):
            raise ValueError("trends require aggregate samples from both periods")
        return self


class ComparisonValue(StrictModel):
    kind: Literal["comparison"]
    metric: MeasurementMetric
    status: Literal["complete", "partial", "insufficient_data"]
    current_value: DecimalText | None = None
    comparison_value: DecimalText | None = None
    delta: DecimalText | None = None
    direction: Literal["increasing", "decreasing", "stable"] | None = None
    current_count: StrictInt | None = Field(default=None, ge=0, le=1_000_000)
    comparison_count: StrictInt | None = Field(default=None, ge=0, le=1_000_000)

    @model_validator(mode="after")
    def require_aggregate_samples(self) -> "ComparisonValue":
        if self.current_value is not None and (self.current_count is None or self.current_count < 2):
            raise ValueError("current comparison values require aggregate samples")
        if self.comparison_value is not None and (
            self.comparison_count is None or self.comparison_count < 2
        ):
            raise ValueError("comparison values require aggregate samples")
        if (self.delta is not None or self.direction is not None) and (
            self.current_count is None or self.current_count < 2
            or self.comparison_count is None or self.comparison_count < 2
        ):
            raise ValueError("comparison deltas require aggregate samples from both periods")
        return self


class QualityValue(StrictModel):
    kind: Literal["quality"]
    fully_missing_days: list[str] = Field(default_factory=list, max_length=90)
    partial_coverage_days: list[str] = Field(default_factory=list, max_length=90)
    warnings: list[Literal["incomplete_current_day", "duplicate_timestamps", "insufficient_data"]] = Field(
        default_factory=list, max_length=20
    )

    @model_validator(mode="after")
    def validate_days(self) -> "QualityValue":
        for days in (self.fully_missing_days, self.partial_coverage_days):
            if len(days) != len(set(days)):
                raise ValueError("quality dates must be unique")
            for day in days:
                if re.fullmatch(r"\d{4}-\d{2}-\d{2}", day) is None:
                    raise ValueError("quality dates must use YYYY-MM-DD")
                date.fromisoformat(day)
        return self


class LatestReadingValue(StrictModel):
    """Identifies the latest-record date without transmitting a raw measurement."""

    kind: Literal["latest_reading"]
    measurement: Literal["blood_pressure", "blood_glucose"]
    recorded_date: str = Field(pattern=r"^\d{4}-\d{2}-\d{2}$", max_length=10)

    @model_validator(mode="after")
    def validate_recorded_date(self) -> "LatestReadingValue":
        date.fromisoformat(self.recorded_date)
        return self


class FindingValue(StrictModel):
    kind: Literal["finding"]
    code: Literal[
        "no_readings",
        "data_insufficient",
        "period_complete",
        "comparison_unavailable",
        "latest_reading_unavailable",
    ]


FactValue: TypeAlias = Annotated[
    CountValue | StatisticValue | TrendValue | ComparisonValue | QualityValue | LatestReadingValue | FindingValue,
    Field(discriminator="kind"),
]


class AssistantFact(StrictModel):
    """Laravel builds facts from authorized AI-03 output; Python validates shape only.

    Fact IDs are request-scoped and do not prove origin or clinical correctness.
    """

    fact_id: FactId
    fact_type: FactKind
    value: FactValue
    unit: FactUnit | None = None

    @model_validator(mode="after")
    def type_matches_value(self) -> "AssistantFact":
        expected = {
            FactKind.COUNT: "count",
            FactKind.STATISTIC: "statistic",
            FactKind.TREND: "trend",
            FactKind.COMPARISON: "comparison",
            FactKind.QUALITY: "quality",
            FactKind.LATEST_READING: "latest_reading",
            FactKind.FINDING: "finding",
        }[self.fact_type]
        if self.value.kind != expected:
            raise ValueError("fact_type must match the structured value")
        has_numeric_value = (
            isinstance(self.value, StatisticValue)
            and any(value is not None for value in (self.value.mean, self.value.minimum, self.value.maximum))
        ) or (
            isinstance(self.value, TrendValue)
            and (self.value.delta is not None or self.value.percent_delta is not None)
        ) or (
            isinstance(self.value, ComparisonValue)
            and any(
                value is not None
                for value in (self.value.current_value, self.value.comparison_value, self.value.delta)
            )
        )
        if has_numeric_value and self.unit is None:
            raise ValueError("numeric facts require a unit")
        return self


class AssistantContext(StrictModel):
    period: Literal["7d", "30d", "90d", "custom"] | None = None
    timezone: str | None = Field(default=None, min_length=1, max_length=64)
    as_of: str | None = Field(default=None, pattern=r"^\d{4}-\d{2}-\d{2}$", max_length=10)

    @model_validator(mode="after")
    def validate_calendar_context(self) -> "AssistantContext":
        if self.timezone is not None:
            try:
                ZoneInfo(self.timezone)
            except (ZoneInfoNotFoundError, ValueError) as exc:
                raise ValueError("timezone must be an available IANA zone") from exc
        if self.as_of is not None:
            date.fromisoformat(self.as_of)
        return self


class AssistantRequestBase(StrictModel):
    request_id: str = Field(pattern=_REQUEST_ID.pattern, max_length=36)
    language: Literal["ar"] = "ar"
    context: AssistantContext = Field(default_factory=AssistantContext)
    facts: list[AssistantFact] = Field(max_length=MAX_ASSISTANT_FACTS)

    @model_validator(mode="after")
    def unique_request_fact_ids(self) -> "AssistantRequestBase":
        identifiers = [fact.fact_id for fact in self.facts]
        if len(identifiers) != len(set(identifiers)):
            raise ValueError("fact IDs must be unique within a request")
        return self


class SummaryRequest(AssistantRequestBase):
    request_type: Literal["summary"]


class DetailedExplanationRequest(AssistantRequestBase):
    request_type: Literal["detailed_explanation"]
    scope: ExplanationScope


class ConversationRequest(AssistantRequestBase):
    request_type: Literal["conversation"]
    intent: ConversationIntent
    scope: ExplanationScope


AssistantRequest: TypeAlias = Annotated[
    SummaryRequest | DetailedExplanationRequest | ConversationRequest,
    Field(discriminator="request_type"),
]


class GeneratedExplanation(StrictModel):
    explanation: str = Field(min_length=1, max_length=8_000)
    referenced_fact_ids: list[FactId] = Field(min_length=1, max_length=MAX_ASSISTANT_FACTS)

    @model_validator(mode="after")
    def unique_references(self) -> "GeneratedExplanation":
        if len(self.referenced_fact_ids) != len(set(self.referenced_fact_ids)):
            raise ValueError("fact references must be unique")
        if not self.explanation.strip():
            raise ValueError("explanation must not be blank")
        return self


class AssistantResponse(StrictModel):
    request_id: str = Field(pattern=_REQUEST_ID.pattern, max_length=36)
    status: AssistantStatus
    language: Literal["ar"] = "ar"
    facts: list[AssistantFact] = Field(default_factory=list, max_length=MAX_ASSISTANT_FACTS)
    explanation: str | None = Field(default=None, min_length=1, max_length=8_000)
    referenced_fact_ids: list[FactId] = Field(default_factory=list, max_length=MAX_ASSISTANT_FACTS)
    error_category: AssistantErrorCategory | None = None

    @model_validator(mode="after")
    def validate_response_state(self) -> "AssistantResponse":
        if self.status is AssistantStatus.COMPLETED:
            if self.explanation is None or not self.referenced_fact_ids or self.error_category is not None:
                raise ValueError("completed responses require an explanation and no error")
            if len(self.referenced_fact_ids) != len(set(self.referenced_fact_ids)):
                raise ValueError("fact references must be unique")
            allowed = {fact.fact_id for fact in self.facts}
            if len(allowed) != len(self.facts) or any(
                fact_id not in allowed for fact_id in self.referenced_fact_ids
            ):
                raise ValueError("response references a fact outside this request")
        elif self.facts or self.explanation is not None or self.referenced_fact_ids or self.error_category is None:
            raise ValueError("error responses require only a safe error category")
        return self
