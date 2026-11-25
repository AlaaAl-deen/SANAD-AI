"""Contract and orchestration tests using synthetic facts and fake providers."""

import json

import pytest
from pydantic import TypeAdapter, ValidationError

from app.assistant.prompts import build_provider_request
from app.assistant.schemas import (
    AssistantErrorCategory,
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
        "value": {"kind": "count", "value": 4},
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
        validate_request(payload(facts=[{**fact(), "value": {"kind": "count", "value": True}}]))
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


def test_numeric_facts_require_a_bounded_unit_and_decimal_value():
    statistic = {
        "fact_id": "f_00000003",
        "fact_type": "statistic",
        "value": {
            "kind": "statistic",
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
