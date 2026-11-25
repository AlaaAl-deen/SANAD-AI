"""Contract and orchestration tests using synthetic facts and fake providers."""

import json

import pytest
from pydantic import TypeAdapter, ValidationError

from app.assistant.prompts import build_provider_request
from app.assistant.schemas import (
    AssistantErrorCategory,
    AssistantResponse,
    AssistantRequest,
    AssistantStatus,
    ConversationIntent,
    ConversationRequest,
    DetailedExplanationRequest,
    GENERATION_FACT_TYPES,
    SummaryRequest,
)
from app.assistant.service import AssistantService
from app.providers.base import (
    ProviderError,
    ProviderErrorCategory,
    ProviderRequest,
    ProviderResult,
)


REQUEST_ID = "123e4567-e89b-42d3-a456-426614174000"


def fact(fact_id="f_00000001"):
    return {
        "fact_id": fact_id,
        "fact_type": "reading_count",
        "value": {"kind": "count", "metric": "bp_reading_count", "value": 4},
    }


def payload(request_type="summary", **updates):
    result = {
        "request_type": request_type,
        "request_id": REQUEST_ID,
        "language": "ar",
        "context": {"period": "7d", "timezone": "Asia/Aden", "as_of": "2026-11-25"},
        "facts": [fact()],
    }
    result.update(updates)
    return result


def validate_request(value):
    return TypeAdapter(AssistantRequest).validate_json(json.dumps(value))


def test_valid_summary_and_detailed_explanation_requests():
    summary = validate_request(payload())
    detail = validate_request(payload("detailed_explanation", scope="trends"))

    assert isinstance(summary, SummaryRequest)
    assert isinstance(detail, DetailedExplanationRequest)
    assert detail.scope.value == "trends"


@pytest.mark.parametrize("intent", [intent.value for intent in ConversationIntent])
def test_each_supported_conversation_intent_is_accepted(intent):
    request = validate_request(
        payload("conversation", intent=intent, scope="overall")
    )

    assert isinstance(request, ConversationRequest)
    assert request.intent.value == intent


@pytest.mark.parametrize(
    "change",
    [
        {"patient_id": "patient-1"},
        {"current_readings": {"blood_pressure_readings": []}},
        {"conversation_history": []},
        {"retrieval_instructions": "select * from readings"},
    ],
)
def test_unknown_identity_raw_reading_and_history_fields_are_rejected(change):
    with pytest.raises(ValidationError):
        validate_request(payload(**change))


def test_unknown_fields_and_unsupported_intents_are_rejected():
    with pytest.raises(ValidationError):
        validate_request(payload(unapproved=True))
    with pytest.raises(ValidationError):
        validate_request(payload("conversation", intent="diagnosis", scope="overall"))
    with pytest.raises(ValidationError):
        validate_request(payload("conversation", intent="direct_query", question="سؤال"))


@pytest.mark.parametrize(
    "unsafe_text",
    [
        "أنا أحمد، قراءة السكر كانت 280 mg/dL",
        "اسمي نورة وبريدي nora@example.test",
        "هاتف +1 555 234 5678، وقراءة الضغط 180/120",
    ],
)
def test_arbitrary_question_text_is_rejected_before_provider_boundary(unsafe_text):
    with pytest.raises(ValidationError):
        validate_request(
            payload("conversation", intent="analytics_explanation", scope="overall", question=unsafe_text)
        )


def test_duplicate_and_malformed_fact_ids_are_rejected():
    with pytest.raises(ValidationError):
        validate_request(payload(facts=[fact(), fact()]))
    with pytest.raises(ValidationError):
        validate_request(payload(facts=[fact("Bad ID")]))
    with pytest.raises(ValidationError):
        validate_request(payload(facts=[fact("john-doe")]))
    with pytest.raises(ValidationError):
        validate_request(payload(facts=[{**fact(), "fact_type": "raw_observation"}]))


def test_fact_values_are_typed_and_cannot_contain_raw_readings_or_identity():
    with pytest.raises(ValidationError):
        validate_request(payload(facts=[{**fact(), "value": {"kind": "count", "metric": "bp_reading_count", "value": True}}]))
    with pytest.raises(ValidationError):
        validate_request(payload(facts=[{**fact(), "patient_name": "synthetic name"}]))
    with pytest.raises(ValidationError):
        validate_request(
            payload(
                facts=[
                    {
                        "fact_id": "f_1234abcd",
                        "fact_type": "latest_reading",
                        "value": {
                            "kind": "latest_reading",
                            "measurement": "blood_pressure",
                            "recorded_date": "2026-11-25",
                            "systolic": 120,
                        },
                    }
                ]
            )
        )


def test_response_contract_preserves_metric_identity():
    response = AssistantResponse.model_validate_json(
        json.dumps({
            "request_id": REQUEST_ID,
            "status": "completed",
            "language": "ar",
            "facts": [fact()],
            "explanation": "يتضمن الملخص أربع قراءات مسجلة.",
            "referenced_fact_ids": ["f_00000001"],
        })
    )

    assert response.facts[0].value.metric == "bp_reading_count"


def test_numeric_facts_require_a_bounded_unit_and_decimal_value():
    statistic = {
        "fact_id": "f_00000003",
        "fact_type": "statistic",
        "value": {
            "kind": "statistic",
            "metric": "systolic",
            "status": "complete",
            "reading_count": 4,
            "mean": "120.50",
        },
        "unit": "mmHg",
    }
    assert validate_request(payload(facts=[statistic])).facts[0].unit == "mmHg"

    with pytest.raises(ValidationError):
        validate_request(payload(facts=[{**statistic, "unit": None}]))
    with pytest.raises(ValidationError):
        validate_request(
            payload(facts=[{**statistic, "value": {**statistic["value"], "mean": "Infinity"}}])
        )
    with pytest.raises(ValidationError):
        validate_request(
            payload(
                facts=[
                    {
                        **statistic,
                        "value": {**statistic["value"], "reading_count": 1},
                    }
                ]
            )
        )


@pytest.mark.parametrize(
    ("fact_type", "kind", "metric", "value", "unit"),
    [
        ("reading_count", "count", "bp_reading_count", {"value": 4}, None),
        ("reading_count", "count", "glucose_reading_count", {"value": 4}, None),
        ("statistic", "statistic", "systolic", {"status": "complete", "reading_count": 2, "mean": "120.00"}, "mmHg"),
        ("statistic", "statistic", "diastolic", {"status": "complete", "reading_count": 2, "mean": "80.00"}, "mmHg"),
        ("statistic", "statistic", "pulse", {"status": "complete", "reading_count": 2, "mean": "72.00"}, "bpm"),
        ("statistic", "statistic", "blood_glucose", {"status": "complete", "reading_count": 2, "mean": "5.50"}, "mmol/L"),
        ("trend", "trend", "systolic", {"status": "complete", "direction": "increasing", "delta": "2.00", "current_count": 2, "comparison_count": 2}, "mmHg"),
        ("trend", "trend", "diastolic", {"status": "complete", "direction": "decreasing", "delta": "-1.00", "current_count": 2, "comparison_count": 2}, "mmHg"),
        ("trend", "trend", "pulse", {"status": "complete", "direction": "stable", "delta": "0.00", "current_count": 2, "comparison_count": 2}, "bpm"),
        ("trend", "trend", "blood_glucose", {"status": "complete", "direction": "increasing", "delta": "0.50", "current_count": 2, "comparison_count": 2}, "mmol/L"),
        ("comparison", "comparison", "systolic", {"status": "complete", "current_value": "120.00", "comparison_value": "118.00", "current_count": 2, "comparison_count": 2}, "mmHg"),
        ("comparison", "comparison", "diastolic", {"status": "complete", "current_value": "80.00", "comparison_value": "81.00", "current_count": 2, "comparison_count": 2}, "mmHg"),
        ("comparison", "comparison", "pulse", {"status": "complete", "current_value": "72.00", "comparison_value": "70.00", "current_count": 2, "comparison_count": 2}, "bpm"),
        ("comparison", "comparison", "blood_glucose", {"status": "complete", "current_value": "5.50", "comparison_value": "5.00", "current_count": 2, "comparison_count": 2}, "mmol/L"),
    ],
)
def test_quantitative_fact_variants_accept_allowlisted_metric_identity(
    fact_type, kind, metric, value, unit
):
    quantitative_fact = {
        "fact_id": "f_00000002",
        "fact_type": fact_type,
        "value": {"kind": kind, "metric": metric, **value},
    }
    if unit is not None:
        quantitative_fact["unit"] = unit

    parsed = validate_request(payload(facts=[quantitative_fact]))

    assert parsed.facts[0].value.metric == metric


@pytest.mark.parametrize(
    ("fact_type", "kind", "metric", "value"),
    [
        ("reading_count", "count", "unknown_count", {"value": 1}),
        ("statistic", "statistic", "oxygen_saturation", {"status": "complete", "reading_count": 2, "mean": "98.00"}),
        ("trend", "trend", "oxygen_saturation", {"status": "complete", "direction": "stable", "delta": "0.00", "current_count": 2, "comparison_count": 2}),
        ("comparison", "comparison", "oxygen_saturation", {"status": "complete", "current_value": "72.00", "current_count": 2}),
    ],
)
def test_quantitative_facts_reject_invalid_or_missing_metric_identity(
    fact_type, kind, metric, value
):
    structured_value = {"kind": kind, **value}
    if metric is not None:
        structured_value["metric"] = metric
    with pytest.raises(ValidationError):
        validate_request(
            payload(
                facts=[{
                    "fact_id": "f_00000002",
                    "fact_type": fact_type,
                    "value": structured_value,
                    "unit": "mmol/L",
                }]
            )
        )


@pytest.mark.parametrize(
    ("fact_type", "kind", "value", "unit"),
    [
        ("reading_count", "count", {"metric": "bp_reading_count", "value": 1}, None),
        ("statistic", "statistic", {"metric": "systolic", "status": "complete", "reading_count": 2, "mean": "120.00"}, "mmHg"),
        ("trend", "trend", {"metric": "pulse", "status": "complete", "direction": "stable", "delta": "0.00", "current_count": 2, "comparison_count": 2}, "bpm"),
        ("comparison", "comparison", {"metric": "blood_glucose", "status": "complete", "current_value": "5.00", "current_count": 2}, "mmol/L"),
    ],
)
def test_quantitative_fact_variants_require_metric_identity(fact_type, kind, value, unit):
    fact_without_metric = {
        "fact_id": "f_00000002",
        "fact_type": fact_type,
        "value": {
            "kind": kind,
            **{key: item for key, item in value.items() if key != "metric"},
        },
    }
    if unit is not None:
        fact_without_metric["unit"] = unit
    with pytest.raises(ValidationError):
        validate_request(payload(facts=[fact_without_metric]))


def test_metric_identity_is_required_and_cannot_be_inferred_from_id_or_unit():
    ambiguous_statistic = {
        "fact_id": "f_00000002",
        "fact_type": "statistic",
        "value": {
            "kind": "statistic",
            "status": "complete",
            "reading_count": 2,
            "mean": "120.00",
        },
        "unit": "mmHg",
    }
    with pytest.raises(ValidationError):
        validate_request(payload(facts=[ambiguous_statistic]))


def test_quality_and_finding_facts_keep_their_existing_explicit_semantics():
    quality = {
        "fact_id": "f_00000002",
        "fact_type": "quality",
        "value": {"kind": "quality", "warnings": ["insufficient_data"]},
    }
    finding = {
        "fact_id": "f_00000003",
        "fact_type": "finding",
        "value": {"kind": "finding", "code": "no_readings"},
    }

    request = validate_request(payload(facts=[quality, finding]))

    assert request.facts[0].value.kind == "quality"
    assert request.facts[1].value.code == "no_readings"


@pytest.mark.parametrize(
    ("fact_type", "kind", "metric", "value"),
    [
        ("trend", "trend", "systolic", {"status": "complete", "direction": "stable", "delta": "0.00", "current_count": 1, "comparison_count": 2}),
        ("trend", "trend", "systolic", {"status": "complete", "direction": "stable", "delta": "0.00", "current_count": 2, "comparison_count": 1}),
        ("comparison", "comparison", "systolic", {"status": "complete", "current_value": "120.00", "current_count": 1}),
        ("comparison", "comparison", "systolic", {"status": "complete", "comparison_value": "118.00", "comparison_count": 1}),
    ],
)
def test_metric_identity_does_not_weaken_trend_or_comparison_sample_requirements(
    fact_type, kind, metric, value
):
    with pytest.raises(ValidationError):
        validate_request(
            payload(
                facts=[{
                    "fact_id": "f_00000002",
                    "fact_type": fact_type,
                    "value": {"kind": kind, "metric": metric, **value},
                    "unit": "mmHg",
                }]
            )
        )


class FakeProvider:
    def __init__(self, content=None, error=None):
        self.content = content or {
            "explanation": "توضح البيانات أربع قراءات مسجلة.",
            "referenced_fact_ids": ["f_00000001"],
        }
        self.error = error
        self.requests = []

    async def generate(self, request: ProviderRequest) -> ProviderResult:
        self.requests.append(request)
        if self.error is not None:
            raise self.error
        return ProviderResult(content=self.content, provider="fake", model="test-model")


@pytest.mark.anyio
async def test_orchestration_uses_provider_contract_prompt_type_and_known_fact_references():
    provider = FakeProvider()
    request = validate_request(
        payload("conversation", intent="period_comparison", scope="overall")
    )
    response = await AssistantService(provider, enabled=True).respond(request)

    assert len(provider.requests) == 1
    assert isinstance(provider.requests[0], ProviderRequest)
    assert "اشرح المقارنة" in provider.requests[0].task_input
    assert "f_00000001" in provider.requests[0].task_input
    assert response.status is AssistantStatus.COMPLETED
    assert response.facts == request.facts
    assert response.referenced_fact_ids == ["f_00000001"]


@pytest.mark.anyio
async def test_direct_queries_and_observation_facts_never_invoke_provider():
    provider = FakeProvider()
    direct_request = validate_request(
        payload("conversation", intent="direct_query", scope="blood_pressure")
    )
    direct_response = await AssistantService(provider, enabled=True).respond(direct_request)

    latest_observation = {
        "fact_id": "f_00000002",
        "fact_type": "latest_reading",
        "value": {
            "kind": "latest_reading",
            "measurement": "blood_pressure",
            "recorded_date": "2026-11-25",
        },
    }
    observation_request = validate_request(
        payload("conversation", intent="analytics_explanation", scope="overall", facts=[latest_observation])
    )
    observation_response = await AssistantService(provider, enabled=True).respond(observation_request)

    assert direct_response.error_category is AssistantErrorCategory.UNSUPPORTED_INPUT
    assert observation_response.error_category is AssistantErrorCategory.UNSUPPORTED_INPUT
    assert provider.requests == []


@pytest.mark.anyio
@pytest.mark.parametrize(
    "content",
    [
        {"explanation": "نص", "referenced_fact_ids": ["f_000000ff"]},
        {"explanation": "نص", "referenced_fact_ids": ["f_00000001", "f_00000001"]},
        {"explanation": "نص", "referenced_fact_ids": [], "mean": "120"},
        "not json",
    ],
)
async def test_invalid_output_and_unknown_or_duplicate_references_are_rejected(content):
    request = validate_request(payload())
    response = await AssistantService(FakeProvider(content=content), enabled=True).respond(request)

    assert response.error_category is AssistantErrorCategory.INVALID_OUTPUT
    assert response.explanation is None


@pytest.mark.anyio
async def test_disabled_or_insufficient_requests_do_not_call_provider():
    request = validate_request(payload())
    provider = FakeProvider()
    disabled = await AssistantService(provider, enabled=False).respond(request)
    empty_request = validate_request(payload(facts=[]))
    insufficient = await AssistantService(provider, enabled=True).respond(empty_request)

    assert disabled.error_category is AssistantErrorCategory.DISABLED
    assert insufficient.error_category is AssistantErrorCategory.INSUFFICIENT_DATA
    assert provider.requests == []


@pytest.mark.anyio
@pytest.mark.parametrize(
    ("provider_error", "expected"),
    [
        (ProviderError(ProviderErrorCategory.TIMEOUT), AssistantErrorCategory.TIMEOUT),
        (ProviderError(ProviderErrorCategory.UNAVAILABLE), AssistantErrorCategory.UNAVAILABLE),
        (ProviderError(ProviderErrorCategory.CONFIGURATION), AssistantErrorCategory.UNAVAILABLE),
        (ProviderError(ProviderErrorCategory.INVALID_RESPONSE), AssistantErrorCategory.INVALID_OUTPUT),
        (RuntimeError("private key and prompt detail"), AssistantErrorCategory.UNAVAILABLE),
    ],
)
async def test_provider_failures_map_to_safe_categories_without_leaking(provider_error, expected):
    request = validate_request(payload())
    response = await AssistantService(FakeProvider(error=provider_error), enabled=True).respond(request)

    assert response.error_category is expected
    assert "private key" not in response.model_dump_json()
    assert "prompt detail" not in response.model_dump_json()


def test_prompt_instructions_are_provider_neutral_and_task_specific():
    request = validate_request(payload("detailed_explanation", scope="blood_glucose"))
    provider_request = build_provider_request(request)

    assert "العربية الفصحى المبسطة" in provider_request.system_instruction
    assert "لا تشخّص" in provider_request.system_instruction
    assert "سكر الدم" in provider_request.task_input
    assert '"metric_legend"' in provider_request.task_input
    assert "systolic" in provider_request.task_input
    assert "ضغط الدم الانقباضي" in provider_request.task_input
    assert "لا تستنتج المقياس من الوحدة أو fact_id" in provider_request.system_instruction
    assert provider_request.output_schema is not None


def test_provider_boundary_has_explicit_fact_allowlist_and_no_question_field():
    request = validate_request(payload("conversation", intent="analytics_explanation", scope="trends"))
    provider_request = build_provider_request(request)

    assert GENERATION_FACT_TYPES == {
        "reading_count",
        "statistic",
        "trend",
        "comparison",
        "quality",
        "finding",
    }
    assert "latest_reading" not in GENERATION_FACT_TYPES
    assert "question" not in provider_request.task_input
    assert "النطاق" in provider_request.task_input
    assert "f_00000001" in provider_request.task_input


@pytest.mark.parametrize(
    ("intent", "scope", "expected_text"),
    [
        ("analytics_explanation", "trends", "اشرح المؤشرات"),
        ("period_comparison", "overall", "اشرح المقارنة"),
        ("data_quality", "data_quality", "جودة البيانات"),
    ],
)
def test_supported_explanation_intents_use_fixed_provider_templates(intent, scope, expected_text):
    request = validate_request(payload("conversation", intent=intent, scope=scope))
    provider_request = build_provider_request(request)

    assert expected_text in provider_request.task_input
