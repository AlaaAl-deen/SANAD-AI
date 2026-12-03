"""Single-request assistant orchestration over the provider-neutral interface."""

from __future__ import annotations

import hashlib
import json
import logging
import re
import unicodedata
from datetime import date, datetime, time, timedelta
from decimal import Decimal, InvalidOperation
from zoneinfo import ZoneInfo, ZoneInfoNotFoundError

from pydantic import ValidationError

from app.assistant.prompts import build_education_provider_request, build_provider_request
from app.assistant.planner import (
    matches_blood_pressure_summary_last_seven_days_intent,
    matches_glucose_average_last_seven_days_intent,
    matches_glucose_compound_last_seven_days_intent,
    matches_glucose_missing_days_current_month_intent,
    matches_glucose_weekly_follow_up_intent,
    matches_glucose_weekly_comparison_intent,
    is_emergency_related_question,
    explicit_health_status_metric,
)
from app.assistant.schemas import (
    AssistantErrorCategory,
    AssistantRequest,
    AssistantResponse,
    AssistantResponseEnvelope,
    AssistantStatus,
    ConversationIntent,
    ConversationRequest,
    DIRECT_CONVERSATION_FACT_TYPES,
    GeneratedExplanation,
    GeneratedEducationExplanation,
    EducationRequest,
    EducationResponse,
    GENERATION_FACT_TYPES,
)
from app.providers.base import (
    ProviderError,
    ProviderErrorCategory,
    ProviderResult,
    TextGenerationProvider,
)
from app.providers.diagnostics import generation_context

logger = logging.getLogger("sanad_ai")
_LEGACY_ANALYTICS_FACT_KINDS = frozenset({"count", "statistic", "trend", "comparison", "quality"})
_ANALYTICS_FINDING_CODES = frozenset({
    "no_readings", "data_insufficient", "period_complete", "comparison_unavailable",
    "latest_reading_unavailable",
})

class AssistantService:
    """Generate one grounded explanation without retaining request content."""

    def __init__(self, provider: TextGenerationProvider | None, *, enabled: bool) -> None:
        self._provider = provider
        self._enabled = enabled

    async def respond(self, request: AssistantRequest) -> AssistantResponseEnvelope:
        if isinstance(request, EducationRequest):
            return await self._respond_education(request)
        provider_error_category: ProviderErrorCategory | None = None
        provider_http_status: int | None = None
        if not self._enabled:
            return self._finish(request, self._error(request, AssistantErrorCategory.DISABLED))
        direct = isinstance(request, ConversationRequest) and request.intent is ConversationIntent.DIRECT_QUERY
        allowed_types = GENERATION_FACT_TYPES | (DIRECT_CONVERSATION_FACT_TYPES if direct else set())
        if any(fact.fact_type not in allowed_types for fact in request.facts):
            return self._finish(request, self._error(request, AssistantErrorCategory.UNSUPPORTED_INPUT))
        question = getattr(request, "question", None)
        if question is None:
            question = ""
        is_weekly_follow_up = matches_glucose_weekly_follow_up_intent(question)
        if is_weekly_follow_up and getattr(request.context, "follow_up_reference", None) != "blood_glucose_average":
            return self._finish(request, self._error(request, AssistantErrorCategory.UNSUPPORTED_INPUT))
        if not request.facts:
            return self._finish(request, self._error(request, AssistantErrorCategory.INSUFFICIENT_DATA))
        qualitative_status_metric = explicit_health_status_metric(question)
        if matches_glucose_missing_days_current_month_intent(question):
            return self._finish(request, self._glucose_missing_days_current_month_response(request))
        if qualitative_status_metric is None and matches_blood_pressure_summary_last_seven_days_intent(question):
            return self._finish(request, self._blood_pressure_summary_response(request))
        if matches_glucose_compound_last_seven_days_intent(question):
            return self._finish(request, self._glucose_compound_response(request))
        if matches_glucose_weekly_comparison_intent(question):
            response = self._glucose_weekly_comparison_response(request)
            return self._finish(request, response)
        if is_weekly_follow_up:
            response = self._glucose_weekly_comparison_response(request)
            return self._finish(request, response)
        if matches_glucose_average_last_seven_days_intent(question):
            response = self._glucose_average_response(request)
            if response is not None:
                return self._finish(request, response)
        if any(self._is_analytics_fact(fact) for fact in request.facts):
            try:
                response = self._render_analytics_facts(request)
            except (KeyError, TypeError, ValueError, InvalidOperation):
                response = self._error(request, AssistantErrorCategory.INVALID_OUTPUT)
            return self._finish(request, response)
        if self._provider is None:
            return self._finish(request, self._error(request, AssistantErrorCategory.UNAVAILABLE))

        try:
            with generation_context("final_response_generation", request.request_id):
                provider_result = await self._provider.generate(build_provider_request(request))
        except ProviderError as exc:
            provider_error_category = exc.category
            status = getattr(exc, "http_status", None)
            if isinstance(status, int) and not isinstance(status, bool) and 100 <= status <= 599:
                provider_http_status = status
            return self._finish(
                request,
                self._error(request, self._map_provider_error(exc.category)),
                provider_error_category=provider_error_category,
                provider_http_status=provider_http_status,
            )
        except Exception:
            # Never propagate provider internals or request content to public callers.
            provider_error_category = ProviderErrorCategory.UNKNOWN
            return self._finish(
                request,
                self._error(request, AssistantErrorCategory.UNAVAILABLE),
                provider_error_category=provider_error_category,
            )

        if not isinstance(provider_result, ProviderResult):
            return self._finish(request, self._error(request, AssistantErrorCategory.INVALID_OUTPUT))

        try:
            generated = self._parse_generated(provider_result.content)
            allowed_fact_ids = {fact.fact_id for fact in request.facts}
            if any(fact_id not in allowed_fact_ids for fact_id in generated.referenced_fact_ids):
                return self._finish(request, self._error(request, AssistantErrorCategory.INVALID_OUTPUT))
        except (ValueError, TypeError, ValidationError, json.JSONDecodeError):
            return self._finish(request, self._error(request, AssistantErrorCategory.INVALID_OUTPUT))

        response = AssistantResponse(
            request_id=request.request_id,
            status=AssistantStatus.COMPLETED,
            language=request.language,
            facts=request.facts,
            explanation=generated.explanation,
            referenced_fact_ids=generated.referenced_fact_ids,
        )
        completed_response = self._finish(request, response)
        return completed_response

    @staticmethod
    def _is_analytics_fact(fact) -> bool:
        kind = getattr(getattr(fact, "value", None), "kind", None)
        if kind in _LEGACY_ANALYTICS_FACT_KINDS or kind == "analytics_operation":
            return True
        return kind == "finding" and getattr(fact.value, "code", None) in _ANALYTICS_FINDING_CODES

    def _render_analytics_facts(self, request: AssistantRequest) -> AssistantResponse:
        """Render validated analytics facts without provider-authored claims."""
        kinds = {getattr(fact.value, "kind", None) for fact in request.facts}
        if kinds == {"analytics_operation"}:
            if not isinstance(request, ConversationRequest) or request.intent is not ConversationIntent.DIRECT_QUERY:
                return self._error(request, AssistantErrorCategory.INVALID_OUTPUT)
            return self._analytics_operations_response(request)
        if not kinds.issubset(_LEGACY_ANALYTICS_FACT_KINDS | {"finding"}):
            return self._error(request, AssistantErrorCategory.INVALID_OUTPUT)
        return self._legacy_analytics_response(request)

    def _legacy_analytics_response(self, request: AssistantRequest) -> AssistantResponse:
        """Render the legacy V1 analytics facts emitted by Laravel."""
        facts = request.facts
        period = self._legacy_period_label(request.context)
        count_facts: dict[str, int] = {}
        rendered: list[str] = []
        seen: set[tuple[str, str]] = set()
        unit_for_metric = {
            "blood_glucose": "mmol/L", "systolic": "mmHg", "diastolic": "mmHg", "pulse": "bpm",
        }
        label_for_metric = {
            "blood_glucose": "سكر الدم", "systolic": "الضغط الانقباضي",
            "diastolic": "الضغط الانبساطي", "pulse": "النبض",
        }

        for fact in facts:
            value = fact.value
            kind = value.kind
            metric = getattr(value, "metric", None)
            if kind == "count":
                if metric not in {"glucose_reading_count", "bp_reading_count"}:
                    return self._error(request, AssistantErrorCategory.INVALID_OUTPUT)
                if metric in count_facts:
                    return self._error(request, AssistantErrorCategory.INVALID_OUTPUT)
                count_facts[metric] = value.value

        for fact in facts:
            value = fact.value
            kind = value.kind
            metric = getattr(value, "metric", None)
            if kind == "count":
                label = "قراءات سكر الدم" if metric == "glucose_reading_count" else "قراءات ضغط الدم"
                if value.value == 0:
                    rendered.append(f"لا توجد {label} مسجلة {period}.")
                else:
                    rendered.append(f"عدد {label} المسجلة: {value.value} {period}.")
            elif kind == "statistic":
                if metric not in unit_for_metric or fact.unit != unit_for_metric[metric]:
                    return self._error(request, AssistantErrorCategory.INVALID_OUTPUT)
                key = (kind, metric)
                if key in seen:
                    return self._error(request, AssistantErrorCategory.INVALID_OUTPUT)
                seen.add(key)
                count_key = {
                    "blood_glucose": "glucose_reading_count",
                    "systolic": "bp_reading_count",
                    "diastolic": "bp_reading_count",
                }.get(metric)
                if count_key is not None and count_key in count_facts and count_facts[count_key] != value.reading_count:
                    return self._error(request, AssistantErrorCategory.INVALID_OUTPUT)
                if (metric == "pulse" and "bp_reading_count" in count_facts
                        and value.reading_count > count_facts["bp_reading_count"]):
                    return self._error(request, AssistantErrorCategory.INVALID_OUTPUT)
                numeric = [value.mean, value.minimum, value.maximum]
                present = sum(item is not None for item in numeric)
                if value.status == "complete" and (value.reading_count < 2 or present != 3):
                    return self._error(request, AssistantErrorCategory.INVALID_OUTPUT)
                if value.status == "partial" and (value.reading_count < 2 or present not in (1, 2)):
                    return self._error(request, AssistantErrorCategory.INVALID_OUTPUT)
                if value.status == "insufficient_data" and (value.reading_count >= 2 or present != 0):
                    return self._error(request, AssistantErrorCategory.INVALID_OUTPUT)
                [Decimal(item) for item in numeric if item is not None]
                if value.minimum is not None and value.maximum is not None and Decimal(value.minimum) > Decimal(value.maximum):
                    return self._error(request, AssistantErrorCategory.INVALID_OUTPUT)
                if value.mean is not None and (
                    value.minimum is not None and Decimal(value.mean) < Decimal(value.minimum)
                    or value.maximum is not None and Decimal(value.mean) > Decimal(value.maximum)
                ):
                    return self._error(request, AssistantErrorCategory.INVALID_OUTPUT)
                if value.status == "insufficient_data":
                    rendered.append(f"لا تتوفر بيانات كافية لعرض إحصاءات {label_for_metric[metric]} {period}.")
                    continue
                parts = []
                for field, label in (("mean", "المتوسط"), ("minimum", "الأدنى"), ("maximum", "الأعلى")):
                    number = getattr(value, field)
                    if number is not None:
                        parts.append(f"{label} {number}")
                status = " (بعض الإحصاءات غير متاحة)" if value.status == "partial" else ""
                rendered.append(f"{label_for_metric[metric]}: " + "، ".join(parts)
                                + f" {fact.unit} {period}{status}.")
            elif kind == "trend":
                if metric not in unit_for_metric or fact.unit != unit_for_metric[metric]:
                    return self._error(request, AssistantErrorCategory.INVALID_OUTPUT)
                key = (kind, metric)
                if key in seen:
                    return self._error(request, AssistantErrorCategory.INVALID_OUTPUT)
                seen.add(key)
                if value.status == "not_requested":
                    return self._error(request, AssistantErrorCategory.INVALID_OUTPUT)
                if value.status == "insufficient_data":
                    if any(item is not None for item in (value.direction, value.delta, value.percent_delta)):
                        return self._error(request, AssistantErrorCategory.INVALID_OUTPUT)
                    rendered.append(f"لا تتوفر بيانات كافية لتحديد اتجاه {label_for_metric[metric]} {period}.")
                    continue
                if (value.direction is None or value.delta is None or value.current_count is None
                        or value.comparison_count is None or value.current_count < 2 or value.comparison_count < 2):
                    return self._error(request, AssistantErrorCategory.INVALID_OUTPUT)
                delta = Decimal(value.delta)
                expected_direction = "stable" if delta == 0 else "increasing" if delta > 0 else "decreasing"
                if value.direction != expected_direction:
                    return self._error(request, AssistantErrorCategory.INVALID_OUTPUT)
                direction = {"increasing": "ارتفاع", "decreasing": "انخفاض", "stable": "استقرار"}[value.direction]
                percent = f"، والتغير النسبي {value.percent_delta}%" if value.percent_delta is not None else ""
                rendered.append(f"اتجاه {label_for_metric[metric]}: {direction} بمقدار {value.delta} {fact.unit}{percent} مقارنة بالفترة المقارنة.")
            elif kind == "comparison":
                if metric not in unit_for_metric or fact.unit != unit_for_metric[metric]:
                    return self._error(request, AssistantErrorCategory.INVALID_OUTPUT)
                key = (kind, metric)
                if key in seen:
                    return self._error(request, AssistantErrorCategory.INVALID_OUTPUT)
                seen.add(key)
                values = (value.current_value, value.comparison_value, value.delta, value.direction)
                if value.status == "insufficient_data":
                    if any(item is not None for item in values):
                        return self._error(request, AssistantErrorCategory.INVALID_OUTPUT)
                    rendered.append(f"لا تتوفر بيانات كافية لإتمام مقارنة {label_for_metric[metric]} {period}.")
                    continue
                if value.status == "complete" and any(item is None for item in values):
                    return self._error(request, AssistantErrorCategory.INVALID_OUTPUT)
                if value.status == "partial" and value.delta is not None:
                    if value.current_value is None or value.comparison_value is None or value.direction is None:
                        return self._error(request, AssistantErrorCategory.INVALID_OUTPUT)
                if value.delta is not None and value.direction is not None:
                    delta = Decimal(value.delta)
                    expected_direction = "stable" if delta == 0 else "increasing" if delta > 0 else "decreasing"
                    if value.direction != expected_direction:
                        return self._error(request, AssistantErrorCategory.INVALID_OUTPUT)
                phrase = f"مقارنة {label_for_metric[metric]}: الحالية {value.current_value if value.current_value is not None else 'غير متاحة'}، والمقارنة {value.comparison_value if value.comparison_value is not None else 'غير متاحة'}"
                if value.delta is not None:
                    direction = {"increasing": "أعلى", "decreasing": "أقل", "stable": "مساوية"}[value.direction]
                    phrase += f"؛ الفرق {direction} بمقدار {value.delta} {fact.unit}"
                if value.status == "partial":
                    phrase += "؛ النتيجة جزئية"
                rendered.append(phrase + f" {period}.")
            elif kind == "quality":
                full = value.fully_missing_days
                partial = value.partial_coverage_days
                if not set(full).isdisjoint(partial):
                    return self._error(request, AssistantErrorCategory.INVALID_OUTPUT)
                if request.context.start_date is not None:
                    start, end = date.fromisoformat(request.context.start_date), date.fromisoformat(request.context.end_date)
                    if any(not start <= date.fromisoformat(day) <= end for day in [*full, *partial]):
                        return self._error(request, AssistantErrorCategory.INVALID_OUTPUT)
                key = (kind, "quality")
                if key in seen:
                    return self._error(request, AssistantErrorCategory.INVALID_OUTPUT)
                seen.add(key)
                if full:
                    rendered.append("الأيام الكاملة بلا قراءات: " + "، ".join(full) + f" {period}.")
                if partial:
                    rendered.append("أيام التغطية الجزئية: " + "، ".join(partial) + f" {period}.")
                warning_text = {
                    "incomplete_current_day": "الفترة الحالية غير مكتملة حتى وقت التحليل",
                    "duplicate_timestamps": "توجد مجموعات من القياسات ذات التوقيت المكرر",
                    "insufficient_data": "البيانات غير كافية لبعض الإحصاءات",
                }
                rendered.extend(warning_text[warning] + "." for warning in value.warnings)
                if not full and not partial and not value.warnings:
                    return self._error(request, AssistantErrorCategory.INVALID_OUTPUT)
            elif kind == "finding":
                messages = {
                    "no_readings": "لا توجد قراءات مسجلة.",
                    "data_insufficient": "لا تتوفر بيانات كافية لإتمام التحليل.",
                    "period_complete": "اكتملت الفترة المحددة.",
                    "comparison_unavailable": "لا يمكن إتمام المقارنة من البيانات المتاحة.",
                    "latest_reading_unavailable": "لا توجد قراءة حديثة متاحة.",
                }
                message = messages.get(value.code)
                if message is None:
                    return self._error(request, AssistantErrorCategory.INVALID_OUTPUT)
                rendered.append(message)
            else:
                return self._error(request, AssistantErrorCategory.INVALID_OUTPUT)

        qualitative_metric = (
            explicit_health_status_metric(request.question)
            if isinstance(request, ConversationRequest) and request.question is not None
            else None
        )
        if qualitative_metric is not None:
            count_key = "glucose_reading_count" if qualitative_metric == "blood_glucose" else "bp_reading_count"
            reading_count = count_facts.get(count_key)
            if reading_count is None:
                return self._error(request, AssistantErrorCategory.INVALID_OUTPUT)
            metric_label = "سكر الدم" if qualitative_metric == "blood_glucose" else "ضغط الدم"
            if reading_count == 0:
                explanation = f"لا توجد قراءات {metric_label} مسجلة {period}، لذلك لا تتوفر بيانات لتقييم مستواه خلال هذه الفترة."
            elif reading_count == 1:
                explanation = f"تتوفر قراءة واحدة فقط لـ{metric_label} {period}. لا تكفي قراءة واحدة لتحديد ما إذا كان المستوى مرتفعًا أو منخفضًا أو طبيعيًا."
            else:
                statistic_metrics = {"blood_glucose"} if qualitative_metric == "blood_glucose" else {"systolic", "diastolic", "pulse"}
                statistics = []
                for fact in facts:
                    value = fact.value
                    if value.kind != "statistic" or value.metric not in statistic_metrics:
                        continue
                    fields = [(label, getattr(value, field)) for field, label in (
                        ("mean", "المتوسط"), ("minimum", "الأدنى"), ("maximum", "الأعلى"),
                    ) if getattr(value, field) is not None]
                    if fields:
                        metric_name = label_for_metric[value.metric]
                        statistics.append(f"{metric_name}: " + "، ".join(f"{label} {number}" for label, number in fields)
                            + f" {fact.unit}")
                if statistics:
                    explanation = (f"تتوفر {reading_count} قراءة لـ{metric_label} {period}. "
                        + "؛ ".join(statistics)
                        + ". لا تحدد هذه الإحصاءات وحدها ما إذا كانت القراءات مرتفعة أو منخفضة أو طبيعية؛ "
                        "لذلك لا أستنتج تصنيفًا صحيًا أو تشخيصًا.")
                else:
                    explanation = (f"تتوفر {reading_count} قراءة لـ{metric_label} {period}، "
                        "لكن لا تتوفر إحصاءات كافية لتقييمها أو تصنيفها صحيًا.")
            return AssistantResponse(
                request_id=request.request_id,
                status=AssistantStatus.COMPLETED,
                language=request.language,
                facts=facts,
                explanation=explanation,
                referenced_fact_ids=[fact.fact_id for fact in facts],
            )

        if not rendered:
            return self._error(request, AssistantErrorCategory.INVALID_OUTPUT)
        return AssistantResponse(
            request_id=request.request_id,
            status=AssistantStatus.COMPLETED,
            language=request.language,
            facts=facts,
            explanation="؛ ".join(rendered),
            referenced_fact_ids=[fact.fact_id for fact in facts],
        )

    @staticmethod
    def _legacy_period_label(context) -> str:
        if context.start_date is not None and context.end_date is not None:
            return f"للفترة من {context.start_date} إلى {context.end_date}"
        if context.period is not None:
            return f"للفترة المحددة ({context.period}) حتى {context.as_of}" if context.as_of else f"للفترة المحددة ({context.period})"
        return "للفترة المحددة"

    async def _respond_education(self, request: EducationRequest) -> EducationResponse:
        if self._is_emergency_question(request.question):
            return self._finish(request, EducationResponse(
                request_id=request.request_id,
                status=AssistantStatus.COMPLETED,
                language="ar",
                explanation="قد تتطلب هذه الأعراض مساعدة عاجلة. اتصل بخدمات الطوارئ المحلية الآن أو توجّه إلى أقرب قسم طوارئ. لا أستطيع تشخيص السبب هنا.",
            ))
        if not self._enabled:
            return self._finish(request, self._education_error(request, AssistantErrorCategory.DISABLED))
        if self._provider is None:
            return self._finish(request, self._education_error(request, AssistantErrorCategory.UNAVAILABLE))
        try:
            with generation_context("final_response_generation", request.request_id):
                result = await self._provider.generate(build_education_provider_request(request))
        except ProviderError as exc:
            return self._finish(request, self._education_error(request, self._map_provider_error(exc.category)))
        except Exception:
            return self._finish(request, self._education_error(request, AssistantErrorCategory.UNAVAILABLE))
        if not isinstance(result, ProviderResult):
            return self._finish(request, self._education_error(request, AssistantErrorCategory.INVALID_OUTPUT))
        try:
            generated = self._parse_education_generated(result.content)
        except (ValueError, TypeError, ValidationError, json.JSONDecodeError):
            return self._finish(request, self._education_error(request, AssistantErrorCategory.INVALID_OUTPUT))
        if self._is_unsafe_education_explanation(generated.explanation):
            return self._finish(request, self._education_error(request, AssistantErrorCategory.INVALID_OUTPUT))
        return self._finish(request, EducationResponse(
            request_id=request.request_id,
            status=AssistantStatus.COMPLETED,
            language="ar",
            explanation=generated.explanation,
        ))

    @staticmethod
    def _is_emergency_question(question: str) -> bool:
        return is_emergency_related_question(question)

    @staticmethod
    def _is_unsafe_education_explanation(explanation: str) -> bool:
        normalized = unicodedata.normalize("NFKC", explanation).replace("ـ", "")
        normalized = "".join(c for c in normalized if unicodedata.category(c) != "Mn")
        normalized = normalized.translate(str.maketrans({"أ": "ا", "إ": "ا", "آ": "ا", "ة": "ه"}))
        diagnosis_patterns = (
            r"(?:انت|انتي)\s+(?:مصاب|مصابه|مريض|مريضه)",
            r"(?:انت|انتي)\s+(?:سليم|سليمه|غير مصاب|غير مصابه)",
            r"(?:لديك|عندك)\s+(?:مرض|سكري|ضغط مرتفع)",
        )
        medication_change = re.search(
            r"(?<!لا\s)(?:غير|غيّر|اوقف|أوقف|ابدأ|زد|ارفع|اخفض|خفض)\s.{0,24}(?:جرعتك|الجرعه|دواءك|دوائك|الدواء)",
            normalized,
        )
        return bool(medication_change or any(re.search(pattern, normalized) for pattern in diagnosis_patterns))

    @staticmethod
    def _parse_education_generated(content: str | dict) -> GeneratedEducationExplanation:
        if isinstance(content, str):
            def reject_constant(value: str) -> None:
                raise ValueError(f"invalid JSON constant: {value}")
            payload = json.loads(content, parse_constant=reject_constant)
        elif isinstance(content, dict):
            payload = content
        else:
            raise TypeError("provider content must be text or an object")
        return GeneratedEducationExplanation.model_validate(payload)

    @staticmethod
    def _education_error(request: EducationRequest, category: AssistantErrorCategory) -> EducationResponse:
        return EducationResponse(
            request_id=request.request_id,
            status=AssistantStatus.ERROR,
            language="ar",
            error_category=category,
        )

    def _glucose_weekly_comparison_response(self, request: AssistantRequest) -> AssistantResponse:
        """Render only validated AI-03 comparison facts for the second golden scenario."""
        if (not isinstance(request, ConversationRequest) or request.intent is not ConversationIntent.DIRECT_QUERY
                or request.context.timezone != "Asia/Aden" or len(request.facts) != 1):
            return self._error(request, AssistantErrorCategory.UNSUPPORTED_INPUT)
        fact = request.facts[0]
        value = fact.value
        if (getattr(value, "kind", None) != "analytics_operation" or value.operation != "comparison"
                or value.metric != "blood_glucose" or len(value.periods) != 2):
            return self._error(request, AssistantErrorCategory.INVALID_OUTPUT)

        periods = value.periods
        baseline_period, current_period = periods
        try:
            baseline_start_date = date.fromisoformat(baseline_period["start_date"])
            baseline_end_date = date.fromisoformat(baseline_period["end_date"])
            current_start_date = date.fromisoformat(current_period["start_date"])
            current_end_date = date.fromisoformat(current_period["end_date"])
            as_of_date = date.fromisoformat(request.context.as_of)
        except (KeyError, TypeError, ValueError):
            return self._error(request, AssistantErrorCategory.INVALID_OUTPUT)
        if (current_end_date != as_of_date or current_start_date.weekday() != 5
                or baseline_start_date != current_start_date - timedelta(days=7)
                or baseline_end_date != current_end_date - timedelta(days=7)):
            return self._error(request, AssistantErrorCategory.INVALID_OUTPUT)
        if baseline_period.get("period_id") == current_period.get("period_id"):
            return self._error(request, AssistantErrorCategory.INVALID_OUTPUT)

        try:
            zone = ZoneInfo("Asia/Aden")

            def utc_instant(period: dict, key: str) -> datetime:
                raw = period.get(key)
                if not isinstance(raw, str):
                    raise ValueError("missing timestamp")
                instant = datetime.fromisoformat(raw.replace("Z", "+00:00"))
                if instant.utcoffset() != timedelta(0):
                    raise ValueError("timestamp is not UTC")
                return instant

            baseline_start = utc_instant(baseline_period, "start_utc")
            baseline_end = utc_instant(baseline_period, "end_utc")
            baseline_effective_end = utc_instant(baseline_period, "effective_end_utc")
            current_start = utc_instant(current_period, "start_utc")
            current_end = utc_instant(current_period, "end_utc")
            current_effective_end = utc_instant(current_period, "effective_end_utc")
            for start, end, effective, expected_start_date, expected_end_date in (
                (baseline_start, baseline_end, baseline_effective_end, baseline_start_date, baseline_end_date),
                (current_start, current_end, current_effective_end, current_start_date, current_end_date),
            ):
                if (start.astimezone(zone).date() != expected_start_date
                        or start.astimezone(zone).time() != time.min
                        or end <= start or effective <= start or effective > end
                        or end.astimezone(zone).date() != expected_end_date
                        or effective.astimezone(zone).date() != expected_end_date):
                    return self._error(request, AssistantErrorCategory.INVALID_OUTPUT)
            if (current_start - baseline_start != timedelta(days=7)
                    or current_end - baseline_end != timedelta(days=7)
                    or current_end - current_start != baseline_end - baseline_start):
                return self._error(request, AssistantErrorCategory.INVALID_OUTPUT)
        except (ValueError, ZoneInfoNotFoundError):
            return self._error(request, AssistantErrorCategory.INVALID_OUTPUT)

        if value.status == "failed":
            if value.data is not None or value.error_code != "calculation_failed":
                return self._error(request, AssistantErrorCategory.INVALID_OUTPUT)
            return self._error(request, AssistantErrorCategory.UNAVAILABLE)
        if value.status == "unsupported":
            if value.data is not None or value.error_code != "unsupported_operation":
                return self._error(request, AssistantErrorCategory.INVALID_OUTPUT)
            return self._error(request, AssistantErrorCategory.UNSUPPORTED_INPUT)

        data = value.data
        if (not isinstance(data, dict) or data.get("kind") != "comparison"
                or data.get("metric") != "blood_glucose"):
            return self._error(request, AssistantErrorCategory.INVALID_OUTPUT)
        if value.error_code is not None:
            return self._error(request, AssistantErrorCategory.INVALID_OUTPUT)
        baseline = data.get("baseline")
        current = data.get("comparison")
        change = data.get("blood_glucose_change")
        if not isinstance(baseline, dict) or not isinstance(current, dict):
            return self._error(request, AssistantErrorCategory.INVALID_OUTPUT)
        for aggregate, period in ((baseline, baseline_period), (current, current_period)):
            stats = aggregate.get("glucose")
            count = aggregate.get("reading_count")
            if (aggregate.get("period_id") != period.get("period_id")
                    or aggregate.get("metric") != "blood_glucose"
                    or aggregate.get("unit") != "mmol/L"
                    or not isinstance(count, int) or isinstance(count, bool) or count < 0
                    or not isinstance(stats, dict) or stats.get("reading_count") != count):
                return self._error(request, AssistantErrorCategory.INVALID_OUTPUT)
            mean = stats.get("mean")
            if count == 0 and mean is not None:
                return self._error(request, AssistantErrorCategory.INVALID_OUTPUT)
            if count > 0 and (not isinstance(mean, str) or re.fullmatch(r"[0-9]+\.[0-9]{2}", mean) is None):
                return self._error(request, AssistantErrorCategory.INVALID_OUTPUT)

        period_labels = (
            f"الأسبوع السابق من {baseline_period['start_date']} إلى {baseline_period['end_date']}",
            f"الأسبوع الحالي من {current_period['start_date']} إلى {current_period['end_date']}",
        )
        if value.status == "no_data":
            if (baseline["reading_count"] > 0 and current["reading_count"] > 0) or change is not None:
                return self._error(request, AssistantErrorCategory.INVALID_OUTPUT)
            message = f"لا تتوفر قراءات في إحدى الفترتين، لذلك لا يمكن تحديد المقارنة بين {period_labels[0]} و{period_labels[1]}."
        elif value.status == "insufficient_data":
            if (baseline["reading_count"] == 0 or current["reading_count"] == 0
                    or not isinstance(change, dict) or change.get("status") != "insufficient_data"
                    or any(change.get(key) is not None for key in ("difference", "absolute_difference", "percentage_difference", "direction"))):
                return self._error(request, AssistantErrorCategory.INVALID_OUTPUT)
            message = (
                f"متوسط {period_labels[0]} هو {baseline['glucose']['mean']} mmol/L، ومتوسط {period_labels[1]} "
                f"هو {current['glucose']['mean']} mmol/L. لا تكفي البيانات لتحديد اتجاه موثوق للمقارنة."
            )
        elif value.status in ("completed", "partial"):
            if (baseline["reading_count"] == 0 or current["reading_count"] == 0
                    or not isinstance(change, dict) or change.get("status") != "completed"):
                return self._error(request, AssistantErrorCategory.INVALID_OUTPUT)
            difference = change.get("difference")
            absolute_difference = change.get("absolute_difference")
            direction = change.get("direction")
            percentage_difference = change.get("percentage_difference")
            if (not isinstance(difference, str) or re.fullmatch(r"-?[0-9]+\.[0-9]{2}", difference) is None
                    or not isinstance(absolute_difference, str) or re.fullmatch(r"[0-9]+\.[0-9]{2}", absolute_difference) is None
                    or direction not in {"higher", "lower", "unchanged"}
                    or (percentage_difference is not None and (not isinstance(percentage_difference, str)
                        or re.fullmatch(r"-?[0-9]+\.[0-9]{2}", percentage_difference) is None))):
                return self._error(request, AssistantErrorCategory.INVALID_OUTPUT)
            comparison_text = {
                "higher": "متوسط الأسبوع الحالي أعلى من متوسط الأسبوع السابق",
                "lower": "متوسط الأسبوع الحالي أقل من متوسط الأسبوع السابق",
                "unchanged": "متوسط الأسبوع الحالي مساوٍ لمتوسط الأسبوع السابق وفق الدقة المعروضة",
            }[direction]
            message = (
                f"متوسط {period_labels[0]} هو {baseline['glucose']['mean']} mmol/L، ومتوسط {period_labels[1]} "
                f"هو {current['glucose']['mean']} mmol/L. {comparison_text} بمقدار {difference} mmol/L."
            )
            clipped_periods = []
            for label, end, effective in (
                ("الأسبوع السابق", baseline_end, baseline_effective_end),
                ("الأسبوع الحالي", current_end, current_effective_end),
            ):
                if effective < end:
                    clipped_periods.append(f"{label} حتى {effective.astimezone(zone).strftime('%Y-%m-%d %H:%M:%S')} بتوقيت Asia/Aden")
            if value.status == "partial":
                message += " النتيجة جزئية وفق مخرجات التحليل."
                if clipped_periods:
                    message += " والتغطية المسجلة: " + "، ".join(clipped_periods) + "."
                else:
                    message += " لا تتوفر بيانات كافية لتحديد سبب الجزئية من حدود الفترة وحدها."
            elif clipped_periods:
                return self._error(request, AssistantErrorCategory.INVALID_OUTPUT)
        else:
            return self._error(request, AssistantErrorCategory.INVALID_OUTPUT)

        return AssistantResponse(
            request_id=request.request_id, status=AssistantStatus.COMPLETED, language="ar",
            facts=request.facts, explanation=message, referenced_fact_ids=[fact.fact_id],
        )

    def _glucose_average_response(self, request: AssistantRequest) -> AssistantResponse:
        """Return exact factual wording for the first approved golden scenario."""
        if not isinstance(request, ConversationRequest) or request.intent is not ConversationIntent.DIRECT_QUERY:
            return self._error(request, AssistantErrorCategory.INVALID_OUTPUT)
        if len(request.facts) != 1:
            return self._error(request, AssistantErrorCategory.INVALID_OUTPUT)
        fact = request.facts[0]
        value = fact.value
        if (getattr(value, "kind", None) != "analytics_operation" or value.operation != "aggregate"
                or value.metric != "blood_glucose" or len(value.periods) != 1):
            return self._error(request, AssistantErrorCategory.INVALID_OUTPUT)
        period = value.periods[0]
        start_date, end_date = period.get("start_date"), period.get("end_date")
        try:
            period_start = date.fromisoformat(start_date)
            period_end = date.fromisoformat(end_date)
            as_of_date = date.fromisoformat(request.context.as_of)
        except (TypeError, ValueError):
            return self._error(request, AssistantErrorCategory.INVALID_OUTPUT)
        if period_end != as_of_date or (period_end - period_start).days != 6:
            return self._error(request, AssistantErrorCategory.INVALID_OUTPUT)

        if value.status == "failed":
            if value.data is not None or value.error_code != "calculation_failed":
                return self._error(request, AssistantErrorCategory.INVALID_OUTPUT)
            return self._error(request, AssistantErrorCategory.UNAVAILABLE)
        if value.status == "unsupported":
            if value.data is not None or value.error_code != "unsupported_operation":
                return self._error(request, AssistantErrorCategory.INVALID_OUTPUT)
            return self._error(request, AssistantErrorCategory.UNSUPPORTED_INPUT)

        data = value.data
        if not isinstance(data, dict) or data.get("kind") != "aggregate" or data.get("metric") != "blood_glucose":
            return self._error(request, AssistantErrorCategory.INVALID_OUTPUT)
        period_id = period.get("period_id")
        if data.get("period_id") != period_id or data.get("unit") != "mmol/L":
            return self._error(request, AssistantErrorCategory.INVALID_OUTPUT)
        unit = data["unit"]
        reading_count = data.get("reading_count")
        glucose = data.get("glucose")
        if (not isinstance(reading_count, int) or isinstance(reading_count, bool) or reading_count < 0
                or not isinstance(glucose, dict) or glucose.get("reading_count") != reading_count):
            return self._error(request, AssistantErrorCategory.INVALID_OUTPUT)
        mean = glucose.get("mean")

        period_label = f"من {start_date} إلى {end_date}"
        cutoff_label = ""
        requested_end = period.get("end_utc")
        effective_end = period.get("effective_end_utc")
        start_utc = period.get("start_utc")
        if not all(isinstance(item, str) for item in (start_utc, requested_end, effective_end)):
            return self._error(request, AssistantErrorCategory.INVALID_OUTPUT)
        try:
            start_instant = datetime.fromisoformat(start_utc.replace("Z", "+00:00"))
            requested_instant = datetime.fromisoformat(requested_end.replace("Z", "+00:00"))
            effective_instant = datetime.fromisoformat(effective_end.replace("Z", "+00:00"))
            zone_name = request.context.timezone or "Asia/Aden"
            instants = (start_instant, requested_instant, effective_instant)
            if any(instant.utcoffset() != timedelta(0) for instant in instants):
                return self._error(request, AssistantErrorCategory.INVALID_OUTPUT)
            local_effective = effective_instant.astimezone(ZoneInfo(zone_name))
            expected_start = datetime.combine(period_start, datetime.min.time(), tzinfo=ZoneInfo(zone_name)).astimezone(start_instant.tzinfo)
            expected_end_date = period_end + timedelta(days=1)
            expected_end = datetime.combine(expected_end_date, datetime.min.time(), tzinfo=ZoneInfo(zone_name)).astimezone(requested_instant.tzinfo)
            if start_instant != expected_start or requested_instant != expected_end:
                return self._error(request, AssistantErrorCategory.INVALID_OUTPUT)
            if effective_instant <= start_instant or effective_instant > requested_instant:
                return self._error(request, AssistantErrorCategory.INVALID_OUTPUT)
            is_clipped = effective_instant < requested_instant
            if is_clipped:
                cutoff_time = local_effective.strftime("%H:%M:%S")
                if local_effective.microsecond:
                    cutoff_time += f".{local_effective.microsecond:06d}"
                cutoff_label = f" (حتى {cutoff_time} بتوقيت {zone_name})"
            if value.status == "completed" and is_clipped:
                return self._error(request, AssistantErrorCategory.INVALID_OUTPUT)
            if value.status == "partial" and (not is_clipped or local_effective.date() != period_end):
                return self._error(request, AssistantErrorCategory.INVALID_OUTPUT)
        except (ValueError, ZoneInfoNotFoundError):
            return self._error(request, AssistantErrorCategory.INVALID_OUTPUT)
        period_label += cutoff_label

        if value.status == "no_data":
            if reading_count != 0 or mean is not None:
                return self._error(request, AssistantErrorCategory.INVALID_OUTPUT)
            message = f"لا توجد قراءات سكر مسجلة للفترة {period_label}."
        elif value.status == "insufficient_data":
            if mean is not None:
                return self._error(request, AssistantErrorCategory.INVALID_OUTPUT)
            message = f"لا تتوفر بيانات كافية لحساب متوسط السكر للفترة {period_label}."
        elif value.status in ("completed", "partial"):
            if reading_count == 0 or not isinstance(mean, str) or re.fullmatch(r"[0-9]+\.[0-9]{2}", mean) is None:
                return self._error(request, AssistantErrorCategory.INVALID_OUTPUT)
            message = f"متوسط مستوى السكر للفترة {period_label} هو {mean} {unit}."
            if value.status == "partial":
                message += " النتيجة جزئية؛ يغطي التحليل البيانات حتى هذا الوقت من اليوم."
        else:
            return self._error(request, AssistantErrorCategory.INVALID_OUTPUT)

        return AssistantResponse(
            request_id=request.request_id, status=AssistantStatus.COMPLETED, language="ar",
            facts=request.facts, explanation=message, referenced_fact_ids=[fact.fact_id],
        )

    def _blood_pressure_summary_response(self, request: AssistantRequest) -> AssistantResponse:
        """Render the validated AI-03 blood pressure aggregate without interpretation."""
        if (not isinstance(request, ConversationRequest) or request.intent is not ConversationIntent.DIRECT_QUERY
                or request.context.timezone != "Asia/Aden" or len(request.facts) != 1):
            return self._error(request, AssistantErrorCategory.INVALID_OUTPUT)
        fact = request.facts[0]
        value = fact.value
        if (getattr(value, "kind", None) != "analytics_operation"
                or value.operation_id != "blood_pressure_summary_last_7_days"
                or value.operation != "aggregate" or value.metric != "blood_pressure" or len(value.periods) != 1):
            return self._error(request, AssistantErrorCategory.INVALID_OUTPUT)
        period = value.periods[0]
        try:
            start_date = date.fromisoformat(period["start_date"])
            end_date = date.fromisoformat(period["end_date"])
            as_of = date.fromisoformat(request.context.as_of)
        except (KeyError, TypeError, ValueError):
            return self._error(request, AssistantErrorCategory.INVALID_OUTPUT)
        if (period.get("period_id") != "blood_pressure_last_7_days" or end_date != as_of
                or (end_date - start_date).days != 6):
            return self._error(request, AssistantErrorCategory.INVALID_OUTPUT)
        start_utc, requested_end, effective_end = period.get("start_utc"), period.get("end_utc"), period.get("effective_end_utc")
        if not all(isinstance(item, str) for item in (start_utc, requested_end, effective_end)):
            return self._error(request, AssistantErrorCategory.INVALID_OUTPUT)
        try:
            zone = ZoneInfo("Asia/Aden")
            start_instant = datetime.fromisoformat(start_utc.replace("Z", "+00:00"))
            requested_instant = datetime.fromisoformat(requested_end.replace("Z", "+00:00"))
            effective_instant = datetime.fromisoformat(effective_end.replace("Z", "+00:00"))
            expected_start = datetime.combine(start_date, datetime.min.time(), tzinfo=zone).astimezone(start_instant.tzinfo)
            expected_end = datetime.combine(end_date + timedelta(days=1), datetime.min.time(), tzinfo=zone).astimezone(requested_instant.tzinfo)
            if (any(item.utcoffset() != timedelta(0) for item in (start_instant, requested_instant, effective_instant))
                    or start_instant != expected_start or requested_instant != expected_end
                    or effective_instant <= start_instant or effective_instant > requested_instant):
                return self._error(request, AssistantErrorCategory.INVALID_OUTPUT)
        except (ValueError, ZoneInfoNotFoundError):
            return self._error(request, AssistantErrorCategory.INVALID_OUTPUT)
        clipped = effective_instant < requested_instant
        if (value.status == "partial" and not clipped) or (value.status == "completed" and clipped):
            return self._error(request, AssistantErrorCategory.INVALID_OUTPUT)
        period_label = f"من {start_date.isoformat()} إلى {end_date.isoformat()}"
        if clipped:
            local_end = effective_instant.astimezone(zone)
            period_label += f" (حتى {local_end.strftime('%H:%M:%S')} بتوقيت Asia/Aden)"
        if value.status in ("failed", "unsupported"):
            expected_error = "calculation_failed" if value.status == "failed" else "unsupported_operation"
            if value.data is not None or value.error_code != expected_error:
                return self._error(request, AssistantErrorCategory.INVALID_OUTPUT)
            return self._error(request, AssistantErrorCategory.UNAVAILABLE if value.status == "failed" else AssistantErrorCategory.UNSUPPORTED_INPUT)
        if value.error_code is not None:
            return self._error(request, AssistantErrorCategory.INVALID_OUTPUT)
        data = value.data
        if (not isinstance(data, dict) or data.get("kind") != "aggregate" or data.get("metric") != "blood_pressure"
                or data.get("period_id") != "blood_pressure_last_7_days" or data.get("unit") != "mmHg"):
            return self._error(request, AssistantErrorCategory.INVALID_OUTPUT)
        count, pressure = data.get("reading_count"), data.get("blood_pressure")
        if (not isinstance(count, int) or isinstance(count, bool) or count < 0 or not isinstance(pressure, dict)
                or pressure.get("reading_count") != count or pressure.get("unit") != "mmHg"):
            return self._error(request, AssistantErrorCategory.INVALID_OUTPUT)
        for component_name in ("systolic", "diastolic", "pulse"):
            stats = pressure.get(component_name)
            if (not isinstance(stats, dict) or not isinstance(stats.get("reading_count"), int)
                    or isinstance(stats.get("reading_count"), bool) or not 0 <= stats["reading_count"] <= count):
                return self._error(request, AssistantErrorCategory.INVALID_OUTPUT)
            if component_name in ("systolic", "diastolic") and stats["reading_count"] != count:
                return self._error(request, AssistantErrorCategory.INVALID_OUTPUT)
            if stats["reading_count"] == 0:
                if any(stats.get(key) is not None for key in ("mean", "minimum", "maximum")):
                    return self._error(request, AssistantErrorCategory.INVALID_OUTPUT)
            elif value.status == "insufficient_data" and all(stats.get(key) is None for key in ("mean", "minimum", "maximum")):
                continue
            elif (not isinstance(stats.get("mean"), str) or re.fullmatch(r"[0-9]+\.[0-9]{2}", stats["mean"]) is None
                    or not isinstance(stats.get("minimum"), int) or isinstance(stats.get("minimum"), bool)
                    or not isinstance(stats.get("maximum"), int) or isinstance(stats.get("maximum"), bool)
                    or stats["minimum"] < 1 or stats["maximum"] < stats["minimum"]):
                return self._error(request, AssistantErrorCategory.INVALID_OUTPUT)
        if value.status == "no_data":
            if count != 0 or any(pressure[name]["reading_count"] != 0 for name in ("systolic", "diastolic", "pulse")):
                return self._error(request, AssistantErrorCategory.INVALID_OUTPUT)
            return AssistantResponse(request_id=request.request_id, status=AssistantStatus.COMPLETED, language="ar",
                facts=request.facts, explanation=f"لا توجد قراءات ضغط دم مسجلة للفترة {period_label}.", referenced_fact_ids=[fact.fact_id])
        if value.status == "insufficient_data":
            return AssistantResponse(request_id=request.request_id, status=AssistantStatus.COMPLETED, language="ar",
                facts=request.facts, explanation=f"لا تتوفر بيانات كافية لتلخيص ضغط الدم للفترة {period_label}.", referenced_fact_ids=[fact.fact_id])
        if value.status not in ("completed", "partial") or count < 1:
            return self._error(request, AssistantErrorCategory.INVALID_OUTPUT)

        def component(name: str, arabic_label: str) -> str | None:
            stats = pressure.get(name)
            if not isinstance(stats, dict) or not isinstance(stats.get("reading_count"), int) or isinstance(stats.get("reading_count"), bool):
                raise ValueError("invalid blood pressure statistic")
            if stats["reading_count"] < 0:
                raise ValueError("invalid blood pressure count")
            if stats["reading_count"] == 0:
                if any(stats.get(key) is not None for key in ("mean", "minimum", "maximum")):
                    raise ValueError("empty component contains values")
                return None
            mean, minimum, maximum = stats.get("mean"), stats.get("minimum"), stats.get("maximum")
            if (not isinstance(mean, str) or re.fullmatch(r"[0-9]+\.[0-9]{2}", mean) is None
                    or not isinstance(minimum, int) or isinstance(minimum, bool)
                    or not isinstance(maximum, int) or isinstance(maximum, bool)
                    or minimum < 1 or maximum < minimum):
                raise ValueError("invalid blood pressure values")
            return f"{arabic_label}: المتوسط {mean} mmHg، الأدنى {minimum} mmHg، الأعلى {maximum} mmHg"

        try:
            clauses = [component("systolic", "الضغط الانقباضي"), component("diastolic", "الضغط الانبساطي")]
            pulse = component("pulse", "النبض")
            if pulse is not None:
                pulse = pulse.replace(" mmHg", " نبضة/دقيقة")
                clauses.append(pulse)
        except ValueError:
            return self._error(request, AssistantErrorCategory.INVALID_OUTPUT)
        message = f"ملخص ضغط الدم للفترة {period_label}: " + "؛ ".join(clause for clause in clauses if clause is not None) + "."
        if value.status == "partial":
            message += " البيانات جزئية حتى الوقت المذكور من اليوم."
        return AssistantResponse(request_id=request.request_id, status=AssistantStatus.COMPLETED, language="ar",
            facts=request.facts, explanation=message, referenced_fact_ids=[fact.fact_id])

    def _glucose_missing_days_current_month_response(self, request: AssistantRequest) -> AssistantResponse:
        """Render only AI-03's fully covered and partial glucose day classifications."""
        if (not isinstance(request, ConversationRequest) or request.intent is not ConversationIntent.DIRECT_QUERY
                or request.context.timezone != "Asia/Aden" or len(request.facts) != 1):
            return self._error(request, AssistantErrorCategory.INVALID_OUTPUT)
        fact = request.facts[0]
        value = fact.value
        if (getattr(value, "kind", None) != "analytics_operation"
                or value.operation_id != "glucose_missing_days_current_month"
                or value.operation != "missing_days" or value.metric != "blood_glucose" or len(value.periods) != 1):
            return self._error(request, AssistantErrorCategory.INVALID_OUTPUT)
        period = value.periods[0]
        try:
            start_date = date.fromisoformat(period["start_date"])
            end_date = date.fromisoformat(period["end_date"])
            as_of = date.fromisoformat(request.context.as_of)
        except (KeyError, TypeError, ValueError):
            return self._error(request, AssistantErrorCategory.INVALID_OUTPUT)
        if (period.get("period_id") != "glucose_current_month" or end_date != as_of
                or start_date != end_date.replace(day=1)):
            return self._error(request, AssistantErrorCategory.INVALID_OUTPUT)
        start_utc, requested_end, effective_end = period.get("start_utc"), period.get("end_utc"), period.get("effective_end_utc")
        if not all(isinstance(item, str) for item in (start_utc, requested_end, effective_end)):
            return self._error(request, AssistantErrorCategory.INVALID_OUTPUT)
        try:
            zone = ZoneInfo("Asia/Aden")
            start_instant = datetime.fromisoformat(start_utc.replace("Z", "+00:00"))
            requested_instant = datetime.fromisoformat(requested_end.replace("Z", "+00:00"))
            effective_instant = datetime.fromisoformat(effective_end.replace("Z", "+00:00"))
            expected_start = datetime.combine(start_date, datetime.min.time(), tzinfo=zone).astimezone(start_instant.tzinfo)
            expected_end = datetime.combine(end_date + timedelta(days=1), datetime.min.time(), tzinfo=zone).astimezone(requested_instant.tzinfo)
            if (any(item.utcoffset() != timedelta(0) for item in (start_instant, requested_instant, effective_instant))
                    or start_instant != expected_start or requested_instant != expected_end
                    or effective_instant <= start_instant or effective_instant > requested_instant
                    or effective_instant.astimezone(zone).date() != end_date):
                return self._error(request, AssistantErrorCategory.INVALID_OUTPUT)
        except (ValueError, ZoneInfoNotFoundError):
            return self._error(request, AssistantErrorCategory.INVALID_OUTPUT)
        clipped = effective_instant < requested_instant
        if (value.status == "partial" and not clipped) or (value.status == "completed" and clipped):
            return self._error(request, AssistantErrorCategory.INVALID_OUTPUT)
        if value.status in ("failed", "unsupported"):
            expected_error = "calculation_failed" if value.status == "failed" else "unsupported_operation"
            if value.data is not None or value.error_code != expected_error:
                return self._error(request, AssistantErrorCategory.INVALID_OUTPUT)
            return self._error(request, AssistantErrorCategory.UNAVAILABLE if value.status == "failed" else AssistantErrorCategory.UNSUPPORTED_INPUT)
        if value.error_code is not None:
            return self._error(request, AssistantErrorCategory.INVALID_OUTPUT)
        data = value.data
        if (not isinstance(data, dict) or data.get("kind") != "missing_days"
                or data.get("metric") != "blood_glucose" or data.get("period_id") != "glucose_current_month"):
            return self._error(request, AssistantErrorCategory.INVALID_OUTPUT)
        fully_missing, partial_days = data.get("fully_missing_days"), data.get("partial_coverage_days")
        if not isinstance(fully_missing, list) or not isinstance(partial_days, list):
            return self._error(request, AssistantErrorCategory.INVALID_OUTPUT)
        try:
            full_dates = [date.fromisoformat(day) for day in fully_missing]
            partial_dates = [date.fromisoformat(day) for day in partial_days]
        except (TypeError, ValueError):
            return self._error(request, AssistantErrorCategory.INVALID_OUTPUT)
        if (len(full_dates) != len(set(full_dates)) or len(partial_dates) != len(set(partial_dates))
                or not set(full_dates).isdisjoint(partial_dates)
                or any(day < start_date or day > end_date for day in full_dates + partial_dates)
                or end_date in full_dates):
            return self._error(request, AssistantErrorCategory.INVALID_OUTPUT)
        if value.status in ("no_data", "insufficient_data"):
            if full_dates or (value.status == "insufficient_data" and partial_dates):
                return self._error(request, AssistantErrorCategory.INVALID_OUTPUT)
            month_label = f"شهر {self._arabic_month(start_date.month)} {start_date.year}"
            if value.status == "no_data":
                message = (f"لا توجد قراءات سكر مسجلة خلال {month_label} حتى الآن. "
                    "لذلك لا تتوفر بيانات لتحديد أيام عدم التسجيل المكتملة.")
                message += " اليوم الحالي لم ينتهِ بعد."
            else:
                message = f"لا تتوفر بيانات كافية لتحديد أيام عدم تسجيل السكر خلال {month_label}."
            return AssistantResponse(request_id=request.request_id, status=AssistantStatus.COMPLETED, language="ar",
                facts=request.facts, explanation=message, referenced_fact_ids=[fact.fact_id])
        if value.status not in ("completed", "partial") or not clipped or end_date not in partial_dates:
            return self._error(request, AssistantErrorCategory.INVALID_OUTPUT)

        month_label = f"شهر {self._arabic_month(start_date.month)} {start_date.year}"
        full_text = "، ".join(day.isoformat() for day in full_dates) if full_dates else "لا توجد أيام مكتملة بلا قراءات"
        message = f"أيام عدم تسجيل قراءات السكر المكتملة خلال {month_label}: {full_text}."
        if partial_dates:
            message += " أيام التغطية الجزئية: " + "، ".join(day.isoformat() for day in partial_dates) + ". لا تُعد هذه الأيام أيامًا مكتملة بلا قراءات."
        return AssistantResponse(request_id=request.request_id, status=AssistantStatus.COMPLETED, language="ar",
            facts=request.facts, explanation=message, referenced_fact_ids=[fact.fact_id])

    @staticmethod
    def _arabic_month(month: int) -> str:
        return ("يناير", "فبراير", "مارس", "أبريل", "مايو", "يونيو", "يوليو", "أغسطس", "سبتمبر", "أكتوبر", "نوفمبر", "ديسمبر")[month - 1]

    def _glucose_compound_response(self, request: AssistantRequest) -> AssistantResponse:
        """Render the three approved glucose facts without generated numerical claims."""
        if (not isinstance(request, ConversationRequest) or request.intent is not ConversationIntent.DIRECT_QUERY
                or request.context.timezone != "Asia/Aden" or len(request.facts) != 3):
            return self._error(request, AssistantErrorCategory.INVALID_OUTPUT)
        expected = {
            "glucose_average_last_7_days": "aggregate",
            "glucose_maximum_last_7_days": "extrema",
            "glucose_missing_days_last_7_days": "missing_days",
        }
        by_id = {}
        for fact in request.facts:
            value = fact.value
            if (getattr(value, "kind", None) != "analytics_operation" or value.operation_id not in expected
                    or value.operation != expected[value.operation_id] or value.metric != "blood_glucose"
                    or len(value.periods) != 1):
                return self._error(request, AssistantErrorCategory.INVALID_OUTPUT)
            by_id[value.operation_id] = fact
        if set(by_id) != set(expected):
            return self._error(request, AssistantErrorCategory.INVALID_OUTPUT)

        values = {operation_id: fact.value for operation_id, fact in by_id.items()}
        periods = [value.periods[0] for value in values.values()]
        canonical_period = periods[0]
        try:
            start_date = date.fromisoformat(canonical_period["start_date"])
            end_date = date.fromisoformat(canonical_period["end_date"])
            as_of = date.fromisoformat(request.context.as_of)
        except (KeyError, TypeError, ValueError):
            return self._error(request, AssistantErrorCategory.INVALID_OUTPUT)
        if (canonical_period.get("period_id") != "glucose_last_7_days" or end_date != as_of
                or (end_date - start_date).days != 6
                or any(period != canonical_period for period in periods[1:])):
            return self._error(request, AssistantErrorCategory.INVALID_OUTPUT)

        start_utc = canonical_period.get("start_utc")
        requested_end = canonical_period.get("end_utc")
        effective_end = canonical_period.get("effective_end_utc")
        if not all(isinstance(item, str) for item in (start_utc, requested_end, effective_end)):
            return self._error(request, AssistantErrorCategory.INVALID_OUTPUT)
        try:
            start_instant = datetime.fromisoformat(start_utc.replace("Z", "+00:00"))
            requested_instant = datetime.fromisoformat(requested_end.replace("Z", "+00:00"))
            effective_instant = datetime.fromisoformat(effective_end.replace("Z", "+00:00"))
            zone = ZoneInfo("Asia/Aden")
            expected_start = datetime.combine(start_date, datetime.min.time(), tzinfo=zone).astimezone(start_instant.tzinfo)
            expected_end = datetime.combine(end_date + timedelta(days=1), datetime.min.time(), tzinfo=zone).astimezone(requested_instant.tzinfo)
            if (any(item.utcoffset() != timedelta(0) for item in (start_instant, requested_instant, effective_instant))
                    or start_instant != expected_start or requested_instant != expected_end
                    or effective_instant <= start_instant or effective_instant > requested_instant):
                return self._error(request, AssistantErrorCategory.INVALID_OUTPUT)
            clipped = effective_instant < requested_instant
            usable_statuses = [value.status for value in values.values() if value.status in ("completed", "partial")]
            if (clipped and "completed" in usable_statuses) or (not clipped and "partial" in usable_statuses):
                return self._error(request, AssistantErrorCategory.INVALID_OUTPUT)
            cutoff = effective_instant.astimezone(zone).strftime("%H:%M:%S") if clipped else None
        except (ValueError, ZoneInfoNotFoundError):
            return self._error(request, AssistantErrorCategory.INVALID_OUTPUT)

        aggregate = values["glucose_average_last_7_days"]
        extrema = values["glucose_maximum_last_7_days"]
        missing = values["glucose_missing_days_last_7_days"]
        rendered: list[str] = []
        failures = 0
        failed_labels: list[str] = []
        for value, label in ((aggregate, "متوسط السكر"), (extrema, "أعلى قراءة"), (missing, "أيام عدم تسجيل القراءات")):
            if value.status in ("failed", "unsupported"):
                if value.data is not None or value.error_code != ("calculation_failed" if value.status == "failed" else "unsupported_operation"):
                    return self._error(request, AssistantErrorCategory.INVALID_OUTPUT)
                rendered.append(f"تعذر تحديد {label} بسبب مشكلة في هذه العملية")
                failed_labels.append(label)
                failures += 1
                continue
            data = value.data
            expected_kind = expected[value.operation_id]
            if not isinstance(data, dict) or data.get("kind") != expected_kind or data.get("metric") != "blood_glucose" or data.get("period_id") != "glucose_last_7_days":
                return self._error(request, AssistantErrorCategory.INVALID_OUTPUT)
            suffix = " (نتيجة جزئية حتى " + cutoff + " بتوقيت Asia/Aden)" if value.status == "partial" else ""
            if expected_kind == "aggregate":
                count, glucose = data.get("reading_count"), data.get("glucose")
                if (not isinstance(count, int) or isinstance(count, bool) or count < 0 or data.get("unit") != "mmol/L"
                        or not isinstance(glucose, dict) or glucose.get("reading_count") != count):
                    return self._error(request, AssistantErrorCategory.INVALID_OUTPUT)
                mean = glucose.get("mean")
                if value.status == "no_data":
                    if count != 0 or mean is not None: return self._error(request, AssistantErrorCategory.INVALID_OUTPUT)
                    rendered.append("لا توجد قراءات مسجلة لحساب متوسط السكر" + suffix)
                elif value.status == "insufficient_data":
                    if mean is not None: return self._error(request, AssistantErrorCategory.INVALID_OUTPUT)
                    rendered.append("لا تتوفر بيانات كافية لحساب متوسط السكر" + suffix)
                elif value.status in ("completed", "partial"):
                    if count < 1 or not isinstance(mean, str) or re.fullmatch(r"[0-9]+\.[0-9]{2}", mean) is None:
                        return self._error(request, AssistantErrorCategory.INVALID_OUTPUT)
                    rendered.append(f"متوسط السكر {mean} mmol/L" + suffix)
                else: return self._error(request, AssistantErrorCategory.INVALID_OUTPUT)
            elif expected_kind == "extrema":
                count, maximum = data.get("source_reading_count"), data.get("glucose_maximum")
                if not isinstance(count, int) or isinstance(count, bool) or count < 0:
                    return self._error(request, AssistantErrorCategory.INVALID_OUTPUT)
                if value.status == "no_data":
                    if count != 0 or maximum is not None: return self._error(request, AssistantErrorCategory.INVALID_OUTPUT)
                    rendered.append("لا توجد قراءات مسجلة لتحديد أعلى قراءة" + suffix)
                elif value.status == "insufficient_data":
                    if maximum is not None: return self._error(request, AssistantErrorCategory.INVALID_OUTPUT)
                    rendered.append("لا تتوفر بيانات كافية لتحديد أعلى قراءة" + suffix)
                elif value.status in ("completed", "partial"):
                    if count < 1 or not isinstance(maximum, dict) or not isinstance(maximum.get("value"), str) or re.fullmatch(r"[0-9]+\.[0-9]{2}", maximum["value"]) is None:
                        return self._error(request, AssistantErrorCategory.INVALID_OUTPUT)
                    rendered.append(f"أعلى قراءة {maximum['value']} mmol/L" + suffix)
                else: return self._error(request, AssistantErrorCategory.INVALID_OUTPUT)
            else:
                fully_missing, partial_days = data.get("fully_missing_days"), data.get("partial_coverage_days")
                if not isinstance(fully_missing, list) or not isinstance(partial_days, list):
                    return self._error(request, AssistantErrorCategory.INVALID_OUTPUT)
                try:
                    parsed = [date.fromisoformat(day) for day in fully_missing]
                    partial_parsed = [date.fromisoformat(day) for day in partial_days]
                except (TypeError, ValueError):
                    return self._error(request, AssistantErrorCategory.INVALID_OUTPUT)
                if (len(parsed) != len(set(parsed)) or len(partial_parsed) != len(set(partial_parsed))
                        or not set(parsed).isdisjoint(partial_parsed)
                        or any(day < start_date or day > end_date for day in parsed + partial_parsed)):
                    return self._error(request, AssistantErrorCategory.INVALID_OUTPUT)
                if (value.status == "no_data" and parsed) or (value.status == "insufficient_data" and (parsed or partial_parsed)):
                    return self._error(request, AssistantErrorCategory.INVALID_OUTPUT)
                if value.status == "no_data":
                    rendered.append("لا توجد قراءات سكر مسجلة خلال هذه الفترة، لذلك لا تتوفر بيانات لتحديد أيام عدم التسجيل المكتملة" + suffix)
                    if end_date in partial_parsed:
                        rendered[-1] += "; اليوم الحالي لم ينتهِ بعد"
                else:
                    days_text = "، ".join(day.isoformat() for day in parsed) if parsed else "لا توجد أيام كاملة بلا قراءات"
                    rendered.append("أيام عدم التسجيل الكاملة: " + days_text + suffix)
                if partial_parsed:
                    rendered[-1] += "؛ أيام التغطية الجزئية: " + "، ".join(day.isoformat() for day in partial_parsed)

        if failures == 3:
            return self._error(request, AssistantErrorCategory.UNAVAILABLE)
        period_label = f"للفترة من {start_date.isoformat()} إلى {end_date.isoformat()}"
        message = "؛ ".join(rendered) + "، " + period_label + "."
        if failed_labels:
            message += " النتيجة جزئية لتعذر تنفيذ: " + "، ".join(failed_labels) + "."
        return AssistantResponse(request_id=request.request_id, status=AssistantStatus.COMPLETED, language="ar",
            facts=request.facts, explanation=message, referenced_fact_ids=[fact.fact_id for fact in request.facts])

    def _analytics_operations_response(self, request: ConversationRequest) -> AssistantResponse:
        """Render every validated operation fact without relying on generated prose."""
        rendered: list[str] = []
        execution_failures = 0
        for fact in request.facts:
            value = fact.value
            labels = {
                "aggregate": "الملخص",
                "extrema": "القيم القصوى والدنيا",
                "daily_series": "القراءات اليومية",
                "missing_days": "أيام التغطية والغياب",
                "comparison": "المقارنة",
            }
            label = labels.get(value.operation)
            if label is None or value.metric not in {"blood_glucose", "blood_pressure"}:
                return self._error(request, AssistantErrorCategory.INVALID_OUTPUT)
            if value.status in ("failed", "unsupported"):
                if value.data is not None or value.error_code != (
                    "calculation_failed" if value.status == "failed" else "unsupported_operation"
                ):
                    return self._error(request, AssistantErrorCategory.INVALID_OUTPUT)
                execution_failures += 1
                rendered.append(f"{label}: تعذر تنفيذ هذه العملية.")
                continue
            if value.data is None or value.error_code is not None:
                return self._error(request, AssistantErrorCategory.INVALID_OUTPUT)
            text = self._render_analytics_operation(
                value, request.context.timezone or "Asia/Aden", request.context.as_of,
            )
            if text is None:
                return self._error(request, AssistantErrorCategory.INVALID_OUTPUT)
            rendered.append(f"{label}: {text}")

        if execution_failures == len(request.facts):
            return self._error(request, AssistantErrorCategory.UNAVAILABLE)
        return AssistantResponse(
            request_id=request.request_id,
            status=AssistantStatus.COMPLETED,
            language="ar",
            facts=request.facts,
            explanation="؛ ".join(rendered),
            referenced_fact_ids=[fact.fact_id for fact in request.facts],
        )

    @staticmethod
    def _render_analytics_operation(value, timezone_name: str = "Asia/Aden", as_of_date: str | None = None) -> str | None:
        data = value.data
        metric = value.metric
        unit = "mmol/L" if metric == "blood_glucose" else "mmHg"
        period_labels = []
        if value.status == "partial":
            try:
                zone = ZoneInfo(timezone_name)
                if not isinstance(value.periods, list) or not value.periods:
                    return None
                clipped_periods = 0
                for item in value.periods:
                    if not isinstance(item, dict):
                        return None
                    start_raw = item.get("start_utc")
                    end_raw = item.get("end_utc")
                    effective_raw = item.get("effective_end_utc")
                    if not all(isinstance(raw, str) and raw for raw in (start_raw, end_raw, effective_raw)):
                        return None
                    start = datetime.fromisoformat(start_raw.replace("Z", "+00:00"))
                    end = datetime.fromisoformat(end_raw.replace("Z", "+00:00"))
                    effective = datetime.fromisoformat(effective_raw.replace("Z", "+00:00"))
                    if any(instant.tzinfo is None or instant.utcoffset() is None
                           or instant.utcoffset().total_seconds() != 0 for instant in (start, end, effective)):
                        return None
                    if not start < effective <= end:
                        return None
                    label = f"من {item['start_date']} إلى {item['end_date']}"
                    if effective < end:
                        local_cutoff = effective.astimezone(zone)
                        cutoff = local_cutoff.strftime("%Y-%m-%d %H:%M:%S")
                        if local_cutoff.microsecond:
                            cutoff += f".{local_cutoff.microsecond:06d}".rstrip("0")
                        label += f" (تنتهي التغطية الفعلية عند {cutoff} بتوقيت {timezone_name})"
                        clipped_periods += 1
                    period_labels.append(label)
                if clipped_periods == 0:
                    return None
            except (KeyError, TypeError, ValueError, ZoneInfoNotFoundError):
                return None
        else:
            period_labels = [
                f"من {item['start_date']} إلى {item['end_date']}" for item in value.periods
            ]
        period_text = "، ".join(period_labels)
        if value.operation == "comparison" and value.status in ("no_data", "insufficient_data"):
            return AssistantService._render_unavailable_comparison(value)
        if value.status == "no_data" and value.operation == "missing_days":
            full_days, partial_days = data.get("fully_missing_days"), data.get("partial_coverage_days")
            if not isinstance(full_days, list) or full_days or not isinstance(partial_days, list):
                return None
            text = f"لا توجد قراءات مسجلة للفترة {period_text}، لذلك لا تتوفر بيانات لتحديد أيام عدم التسجيل المكتملة"
            end_date = None
            if value.periods:
                period = value.periods[0]
                try:
                    end_date = period["end_date"]
                except (KeyError, TypeError):
                    return None
            if end_date == as_of_date:
                text += "; اليوم الحالي لم ينتهِ بعد"
            if partial_days:
                text += "; أيام التغطية الجزئية: " + "، ".join(partial_days)
            return text + "."
        if value.status == "no_data":
            return f"لا توجد بيانات مسجلة للفترة {period_text}."
        if value.status == "insufficient_data":
            return f"لا تتوفر بيانات كافية لإتمام التحليل للفترة {period_text}."
        if value.status not in ("completed", "partial"):
            return None
        suffix = " (نتيجة جزئية)" if value.status == "partial" else ""

        if value.operation == "aggregate":
            stats = data.get("glucose") if metric == "blood_glucose" else data.get("blood_pressure")
            if not isinstance(stats, dict):
                return None
            if metric == "blood_glucose":
                mean = stats.get("mean")
                if not isinstance(mean, str): return None
                return f"متوسط سكر الدم {mean} {unit} للفترة {period_text}{suffix}."
            systolic, diastolic = stats.get("systolic"), stats.get("diastolic")
            if not isinstance(systolic, dict) or not isinstance(diastolic, dict): return None
            if not isinstance(systolic.get("mean"), str) or not isinstance(diastolic.get("mean"), str): return None
            pressure_parts = [
                f"متوسط الانقباضي {systolic['mean']} {unit}",
                f"متوسط الانبساطي {diastolic['mean']} {unit}",
            ]
            pulse = stats.get("pulse")
            if isinstance(pulse, dict) and isinstance(pulse.get("mean"), str):
                pressure_parts.append(f"متوسط النبض {pulse['mean']} bpm")
            return f"{'، '.join(pressure_parts)} للفترة {period_text}{suffix}."

        if value.operation == "extrema":
            if metric == "blood_glucose":
                maximum = data.get("glucose_maximum")
                minimum = data.get("glucose_minimum")
                if maximum is None or minimum is None: return None
                return f"أعلى قراءة {maximum['value']} وأدناها {minimum['value']} {unit} للفترة {period_text}{suffix}."
            pressure = data.get("blood_pressure")
            if not isinstance(pressure, dict): return None
            parts = []
            for metric, label, unit in (("systolic", "انقباضي", "mmHg"), ("diastolic", "انبساطي", "mmHg"), ("pulse", "نبض", "bpm")):
                minimum, maximum = pressure.get(f"{metric}_minimum"), pressure.get(f"{metric}_maximum")
                if minimum is not None and maximum is not None:
                    parts.append(f"{label}: الأدنى {minimum['value']} والأعلى {maximum['value']} {unit}")
            if not parts: return None
            return f"{ '، '.join(parts)} للفترة {period_text}{suffix}."

        if value.operation == "missing_days":
            full_days, partial_days = data.get("fully_missing_days"), data.get("partial_coverage_days")
            if not isinstance(full_days, list) or not isinstance(partial_days, list): return None
            full_text = "، ".join(full_days) if full_days else "لا توجد أيام كاملة بلا قراءات"
            text = f"الأيام الكاملة بلا قراءات: {full_text}"
            if partial_days: text += "; أيام التغطية الجزئية: " + "، ".join(partial_days)
            return text + f" للفترة {period_text}{suffix}."

        if value.operation == "daily_series":
            days = data.get("glucose_days") if metric == "blood_glucose" else data.get("blood_pressure_days")
            if not isinstance(days, list) or not days: return None
            entries = []
            for day in days:
                if not isinstance(day, dict) or not isinstance(day.get("date"), str): return None
                if metric == "blood_glucose":
                    result = day.get("mean")
                    if result is None: result = "لا توجد قراءة"
                    elif not isinstance(result, str): return None
                    else: result += f" {unit}"
                else:
                    systolic, diastolic = day.get("systolic_mean"), day.get("diastolic_mean")
                    result = "لا توجد قراءة" if systolic is None and diastolic is None else f"انقباضي {systolic} وانبساطي {diastolic} {unit}"
                entries.append(f"{day['date']}: {result} ({day.get('coverage')})")
            partial_period = f" للفترة {period_text}" if value.status == "partial" else ""
            return "؛ ".join(entries) + partial_period + suffix + "."

        if value.operation == "comparison":
            baseline, current = data.get("baseline"), data.get("comparison")
            if not isinstance(baseline, dict) or not isinstance(current, dict): return None
            if metric == "blood_glucose":
                baseline_mean = (baseline.get("glucose") or {}).get("mean")
                current_mean = (current.get("glucose") or {}).get("mean")
                change = data.get("blood_glucose_change")
                if not isinstance(baseline_mean, str) or not isinstance(current_mean, str): return None
                text = f"متوسط الفترة الأولى {baseline_mean} {unit} ومتوسط الفترة الثانية {current_mean} {unit}"
                if isinstance(change, dict) and change.get("status") == "completed":
                    direction = {"higher": "أعلى", "lower": "أقل", "unchanged": "مساوٍ"}.get(change.get("direction"))
                    difference = change.get("difference")
                    if direction is None or not isinstance(difference, str): return None
                    text += f"؛ الفرق {direction} بمقدار {difference} {unit}"
                else:
                    text += "؛ لا تكفي البيانات لتحديد الفرق"
                return text + f" للفترة {period_text}{suffix}."
            baseline_bp = baseline.get("blood_pressure")
            current_bp = current.get("blood_pressure")
            if not isinstance(baseline_bp, dict) or not isinstance(current_bp, dict): return None
            parts = []
            for key, label, unit, change_key in (
                ("systolic", "الانقباضي", "mmHg", "systolic_change"),
                ("diastolic", "الانبساطي", "mmHg", "diastolic_change"),
                ("pulse", "النبض", "bpm", "pulse_change"),
            ):
                before = baseline_bp.get(key, {}).get("mean")
                after = current_bp.get(key, {}).get("mean")
                if before is None and after is None: continue
                if before is not None and not isinstance(before, str): return None
                if after is not None and not isinstance(after, str): return None
                phrase = f"{label}: السابق {before if before is not None else 'غير متاح'}، والحالي {after if after is not None else 'غير متاح'} {unit}"
                change = data.get(change_key)
                if isinstance(change, dict) and change.get("status") == "completed":
                    direction = {"higher": "أعلى", "lower": "أقل", "unchanged": "مساوٍ"}.get(change.get("direction"))
                    difference = change.get("difference")
                    if direction is None or not isinstance(difference, str): return None
                    phrase += f"؛ الفرق {direction} بمقدار {difference} {unit}"
                elif isinstance(change, dict) and change.get("status") == "insufficient_data":
                    phrase += "؛ لا تكفي البيانات لتحديد الفرق"
                parts.append(phrase)
            if not parts: return None
            return "؛ ".join(parts) + f" للفترتين {period_text}{suffix}."
        return None

    @staticmethod
    def _render_unavailable_comparison(value) -> str | None:
        """Preserve period aggregates when a comparison itself is unavailable."""
        data = value.data
        metric = value.metric
        if (not isinstance(data, dict) or data.get("kind") != "comparison"
                or data.get("metric") != metric or value.error_code is not None
                or not isinstance(value.periods, list) or len(value.periods) != 2):
            return None

        periods = value.periods
        if any(not isinstance(period, dict) or any(
            not isinstance(period.get(key), str) or not period.get(key)
            for key in ("period_id", "start_date", "end_date")
        ) for period in periods):
            return None

        baseline, comparison = data.get("baseline"), data.get("comparison")
        if not isinstance(baseline, dict) or not isinstance(comparison, dict):
            return None
        expected_unit = "mmol/L" if metric == "blood_glucose" else "mmHg"

        def valid_mean(stats: dict, count: int) -> bool:
            mean = stats.get("mean")
            if "mean" not in stats:
                return False
            if count == 0:
                return mean is None
            return isinstance(mean, str) and re.fullmatch(r"[0-9]+\.[0-9]{2}", mean) is not None

        def valid_aggregate(aggregate: dict, period: dict) -> bool:
            count = aggregate.get("reading_count")
            if (aggregate.get("period_id") != period["period_id"]
                    or aggregate.get("metric") != metric or aggregate.get("unit") != expected_unit
                    or not isinstance(count, int) or isinstance(count, bool) or count < 0):
                return False
            if metric == "blood_glucose":
                stats = aggregate.get("glucose")
                return (aggregate.get("blood_pressure") is None and isinstance(stats, dict)
                        and stats.get("reading_count") == count
                        and isinstance(stats.get("reading_count"), int)
                        and not isinstance(stats.get("reading_count"), bool)
                        and valid_mean(stats, count))

            pressure = aggregate.get("blood_pressure")
            if (aggregate.get("glucose") is not None or not isinstance(pressure, dict)
                    or pressure.get("unit") != "mmHg" or pressure.get("reading_count") != count
                    or not isinstance(pressure.get("reading_count"), int)
                    or isinstance(pressure.get("reading_count"), bool)):
                return False
            for component in ("systolic", "diastolic", "pulse"):
                stats = pressure.get(component)
                component_count = stats.get("reading_count") if isinstance(stats, dict) else None
                if (not isinstance(stats, dict) or not isinstance(component_count, int)
                        or isinstance(component_count, bool) or not 0 <= component_count <= count
                        or not valid_mean(stats, component_count)):
                    return False
            return True

        if (not valid_aggregate(baseline, periods[0])
                or not valid_aggregate(comparison, periods[1])):
            return None
        if [periods[0]["period_id"], periods[1]["period_id"]] != [
            baseline["period_id"], comparison["period_id"],
        ]:
            return None

        all_change_keys = ("blood_glucose_change", "systolic_change", "diastolic_change", "pulse_change")
        if (not all(key in data for key in all_change_keys)
                or (metric == "blood_glucose" and any(data[key] is not None for key in all_change_keys[1:]))
                or (metric == "blood_pressure" and data["blood_glucose_change"] is not None)):
            return None
        change_keys = (("blood_glucose_change",) if metric == "blood_glucose" else
                       ("systolic_change", "diastolic_change", "pulse_change"))
        changes = [data.get(key) for key in change_keys]
        if value.status == "no_data":
            if (baseline["reading_count"] > 0 and comparison["reading_count"] > 0
                    or any(change is not None for change in changes)):
                return None
        elif value.status == "insufficient_data":
            if baseline["reading_count"] == 0 or comparison["reading_count"] == 0:
                return None
            insufficient_changes = [
                isinstance(change, dict) and change.get("status") == "insufficient_data"
                for change in changes
            ]
            # AI-03 marks a blood-pressure comparison insufficient when either
            # the systolic or diastolic comparison cannot be calculated. Pulse
            # alone being insufficient is represented by an operation-level
            # partial result instead.
            if not any(insufficient_changes[:2] if metric == "blood_pressure" else insufficient_changes):
                return None
            for change in changes:
                if not isinstance(change, dict) or change.get("status") not in {"completed", "insufficient_data"}:
                    return None
                required_change_fields = {
                    "status", "difference", "absolute_difference", "percentage_difference", "direction",
                }
                if not required_change_fields.issubset(change):
                    return None
                if change["status"] == "insufficient_data" and any(
                    change.get(key) is not None for key in (
                        "difference", "absolute_difference", "percentage_difference", "direction",
                    )
                ):
                    return None
                if change["status"] == "completed":
                    if (not isinstance(change.get("difference"), str)
                            or re.fullmatch(r"-?[0-9]+\.[0-9]{2}", change["difference"]) is None
                            or not isinstance(change.get("absolute_difference"), str)
                            or re.fullmatch(r"[0-9]+\.[0-9]{2}", change["absolute_difference"]) is None
                            or change.get("direction") not in {"higher", "lower", "unchanged"}
                            or (change.get("percentage_difference") is not None
                                and (not isinstance(change["percentage_difference"], str)
                                     or re.fullmatch(r"-?[0-9]+\.[0-9]{2}", change["percentage_difference"]) is None))):
                        return None
        else:
            return None

        labels = [f"الفترة {index} من {period['start_date']} إلى {period['end_date']}"
                  for index, period in enumerate(periods, start=1)]

        def available_means(aggregate: dict) -> list[str]:
            if metric == "blood_glucose":
                mean = aggregate["glucose"]["mean"]
                return [f"متوسط السكر {mean} mmol/L"] if mean is not None else []
            pressure = aggregate["blood_pressure"]
            means = []
            for component, label, unit in (
                ("systolic", "الانقباضي", "mmHg"),
                ("diastolic", "الانبساطي", "mmHg"),
                ("pulse", "النبض", "bpm"),
            ):
                mean = pressure[component]["mean"]
                if mean is not None:
                    means.append(f"متوسط {label} {mean} {unit}")
            return means

        if value.status == "no_data":
            summaries = []
            empty_periods = []
            for aggregate, label in zip((baseline, comparison), labels, strict=True):
                if aggregate["reading_count"] == 0:
                    empty_periods.append(label)
                    continue
                means = available_means(aggregate)
                if means:
                    summaries.append(f"في {label}: " + "، ".join(means))
                else:
                    summaries.append(f"توجد قراءات في {label} لكن لا يتوفر متوسط صالح")
            if not empty_periods:
                return None
            return ("؛ ".join(summaries + [f"لا توجد قراءات مسجلة في {label}" for label in empty_periods])
                    + ". لا يمكن إتمام المقارنة لأن إحدى الفترتين تفتقر إلى القراءات.")

        summaries = []
        for aggregate, label in zip((baseline, comparison), labels, strict=True):
            means = available_means(aggregate)
            if means:
                summaries.append(f"في {label}: " + "، ".join(means))
        if not summaries:
            return None
        return ("؛ ".join(summaries)
                + ". لا تكفي البيانات لتحديد فرق أو اتجاه موثوق للمقارنة.")

    def _finish(
        self,
        request: AssistantRequest | EducationRequest,
        response: AssistantResponseEnvelope,
        *,
        provider_error_category: ProviderErrorCategory | None = None,
        provider_http_status: int | None = None,
    ) -> AssistantResponse:
        """Record fixed, request-scoped diagnostic metadata without content."""
        try:
            metadata = {
                "event": "assistant.response.diagnostic",
                "correlation_id": hashlib.sha256(request.request_id.encode("ascii")).hexdigest()[:16],
                "ai_enabled": self._enabled,
                "provider_available": self._provider is not None,
                "provider_error_category": (
                    provider_error_category.value if provider_error_category is not None else None
                ),
                "provider_http_status": provider_http_status,
                "assistant_status": response.status.value,
                "assistant_error_category": (
                    response.error_category.value if response.error_category is not None else None
                ),
            }
            logger.info("assistant.response.diagnostic %s", json.dumps(metadata, separators=(",", ":")))
        except Exception:
            # Temporary diagnostics must never change response handling.
            pass
        return response

    @staticmethod
    def _parse_generated(content: str | dict) -> GeneratedExplanation:
        if isinstance(content, str):
            def reject_constant(value: str) -> None:
                raise ValueError(f"invalid JSON constant: {value}")

            payload = json.loads(content, parse_constant=reject_constant)
        elif isinstance(content, dict):
            payload = content
        else:
            raise TypeError("provider content must be text or an object")
        return GeneratedExplanation.model_validate(payload)

    @staticmethod
    def _map_provider_error(category: ProviderErrorCategory) -> AssistantErrorCategory:
        if category is ProviderErrorCategory.TIMEOUT:
            return AssistantErrorCategory.TIMEOUT
        if category is ProviderErrorCategory.INVALID_RESPONSE:
            return AssistantErrorCategory.INVALID_OUTPUT
        return AssistantErrorCategory.UNAVAILABLE

    @staticmethod
    def _error(request: AssistantRequest, category: AssistantErrorCategory) -> AssistantResponse:
        return AssistantResponse(
            request_id=request.request_id,
            status=AssistantStatus.ERROR,
            language=request.language,
            error_category=category,
        )
