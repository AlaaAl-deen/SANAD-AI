from contextlib import asynccontextmanager

import pytest
from httpx import ASGITransport, AsyncClient

from app.assistant.schemas import AssistantResponse, AssistantStatus, AssistantTurnPlan, EducationResponse
from app.assistant.planner import AssistantPlanner
from app.core.config import Settings
from app.main import create_app
from app.providers.base import ProviderError, ProviderErrorCategory, ProviderRequest, ProviderResult

pytestmark = pytest.mark.anyio
SERVICE_API_KEY = "synthetic-test-service-key"
REQUEST_ID = "b645fbe5-093d-4aab-ae4b-d680035f12ac"


def summary_payload(**extra):
    return {
        "request_id": REQUEST_ID,
        "request_type": "summary",
        "language": "ar",
        "context": {"period": "7d", "timezone": "Asia/Riyadh", "as_of": "2026-11-25"},
        "facts": [{
            "fact_id": "f_1234abcd",
            "fact_type": "reading_count",
            "value": {"kind": "count", "metric": "bp_reading_count", "value": 4},
        }],
        **extra,
    }


def provider_payload(**extra):
    """Use an actual non-analytics finding for provider-path endpoint tests."""
    return summary_payload(
        facts=[{
            "fact_id": "f_1234abcd",
            "fact_type": "finding",
            "value": {"kind": "finding", "code": "no_medications"},
        }],
        **extra,
    )


class FakeProvider:
    def __init__(self, *, error=None):
        self.calls = []
        self.error = error

    async def generate(self, request: ProviderRequest) -> ProviderResult:
        self.calls.append(request)
        if self.error is not None:
            raise self.error
        return ProviderResult(
            content={
                "explanation": "لا توجد أدوية مسجلة.",
                "referenced_fact_ids": ["f_1234abcd"],
            },
            provider="fake",
            model="test-model",
        )


@asynccontextmanager
async def enabled_client(provider):
    application = create_app(
        settings=Settings(
            _env_file=None,
            ai_enabled=True,
            ai_provider="fake",
            service_api_key=SERVICE_API_KEY,
        ),
        provider_factories={"fake": lambda settings: provider},
    )
    async with application.router.lifespan_context(application):
        async with AsyncClient(
            transport=ASGITransport(app=application, raise_app_exceptions=False),
            base_url="http://testserver",
            headers={"X-Service-API-Key": SERVICE_API_KEY},
        ) as client:
            yield application, client


async def test_valid_authenticated_request_returns_validated_assistant_response(caplog):
    provider = FakeProvider()
    async with enabled_client(provider) as (application, client):
        response = await client.post("/api/v1/assistant", json=provider_payload())

    assert response.status_code == 200
    result = AssistantResponse.model_validate_json(response.text)
    assert result.status is AssistantStatus.COMPLETED
    assert result.explanation == "لا توجد أدوية مسجلة."
    assert result.referenced_fact_ids == ["f_1234abcd"]
    assert len(provider.calls) == 1
    assert "synthetic-test-service-key" not in caplog.text
    assert "f_1234abcd" not in caplog.text
    assert "Asia/Riyadh" not in caplog.text
    assert result.explanation not in caplog.text
    assert application.state.text_generation_provider is None


@pytest.mark.parametrize(("message", "expected"), [
    ("السلام عليكم", "وعليكم السلام ورحمة الله وبركاته"),
    ("شكراً لك", "العفو، يسعدني مساعدتك"),
    ("مع السلامة", "في أمان الله"),
])
async def test_standalone_social_plan_endpoint_returns_local_conversational_contract_without_provider(
    message, expected, monkeypatch,
):
    async def forbidden_legacy_plan(self, request):
        raise AssertionError("legacy planner must not be called for a standalone social message")

    monkeypatch.setattr(AssistantPlanner, "plan", forbidden_legacy_plan)
    provider = FakeProvider()
    async with enabled_client(provider) as (application, client):
        response = await client.post("/api/v2/assistant/plan", json={
            "request_id": REQUEST_ID,
            "question": message,
            "context": {"timezone": "Asia/Riyadh", "as_of": "2026-11-25"},
        })

    assert response.status_code == 200
    assert response.json() == {
        "status": "planned",
        "plan_type": "conversational",
        "conversational_response": expected,
    }
    result = AssistantTurnPlan.model_validate_json(response.text)
    assert result.plan_type == "conversational"
    assert result.conversational_response == expected
    assert result.query_type is None
    assert result.metric is None
    assert result.periods == []
    assert result.operations == []
    assert provider.calls == []
    assert application.state.text_generation_provider is None


async def test_standalone_social_endpoint_works_without_planner():
    provider = FakeProvider()
    async with enabled_client(provider) as (application, client):
        application.state.assistant_planner = None
        response = await client.post("/api/v2/assistant/plan", json={
            "request_id": REQUEST_ID,
            "question": "شكراً لك",
            "context": {"timezone": "Asia/Riyadh", "as_of": "2026-11-25"},
        })

    assert response.status_code == 200
    assert response.json() == {
        "status": "planned",
        "plan_type": "conversational",
        "conversational_response": "العفو، يسعدني مساعدتك",
    }
    assert provider.calls == []


async def test_social_endpoint_preserves_authentication_and_request_validation():
    application = create_app(settings=Settings(
        _env_file=None,
        ai_enabled=False,
        service_api_key=SERVICE_API_KEY,
    ))
    async with application.router.lifespan_context(application):
        async with AsyncClient(
            transport=ASGITransport(app=application, raise_app_exceptions=False),
            base_url="http://testserver",
            headers={"X-Service-API-Key": SERVICE_API_KEY},
        ) as client:
            client.headers.pop("X-Service-API-Key")
            unauthenticated = await client.post("/api/v2/assistant/plan", json={
                "request_id": REQUEST_ID,
                "question": "السلام عليكم",
                "context": {"timezone": "Asia/Riyadh", "as_of": "2026-11-25"},
            })
            client.headers["X-Service-API-Key"] = "synthetic-invalid-service-key"
            invalid_key = await client.post("/api/v2/assistant/plan", json={
                "request_id": REQUEST_ID,
                "question": "السلام عليكم",
                "context": {"timezone": "Asia/Riyadh", "as_of": "2026-11-25"},
            })
            client.headers["X-Service-API-Key"] = SERVICE_API_KEY
            invalid = await client.post("/api/v2/assistant/plan", json={
                "request_id": REQUEST_ID,
                "context": {"timezone": "Asia/Riyadh", "as_of": "2026-11-25"},
            })
            valid = await client.post("/api/v2/assistant/plan", json={
                "request_id": REQUEST_ID,
                "question": "السلام عليكم",
                "context": {"timezone": "Asia/Riyadh", "as_of": "2026-11-25"},
            })

    assert unauthenticated.status_code == 401
    assert unauthenticated.json()["error"]["code"] == "service_authentication_failed"
    assert invalid_key.status_code == 401
    assert invalid_key.json()["error"]["code"] == "service_authentication_failed"
    assert "synthetic-invalid-service-key" not in invalid_key.text
    assert invalid.status_code == 422
    assert invalid.json()["error"]["code"] == "validation_error"
    assert valid.status_code == 200
    assert valid.json() == {
        "status": "planned",
        "plan_type": "conversational",
        "conversational_response": "وعليكم السلام ورحمة الله وبركاته",
    }


async def test_mixed_social_messages_continue_through_real_plan_turn(monkeypatch):
    messages = [
        "السلام عليكم، كم قراءة السكر عندي؟",
        "مرحباً، ما معنى ضغط الدم؟",
        "شكراً، هل يمكنك شرح نتيجة التحليل؟",
        "يعطيك العافية، ما الأدوية المسجلة عندي؟",
    ]
    received_by_core = []

    class DeterministicPlannerProvider:
        def __init__(self):
            self.calls = []

        async def generate(self, request: ProviderRequest) -> ProviderResult:
            self.calls.append(request)
            if "ما الأدوية المسجلة عندي؟" in request.task_input:
                payload = {
                    "status": "planned",
                    "plan_type": "legacy",
                    "query_type": "medication_list",
                    "metric": None,
                    "start_date": None,
                    "end_date": None,
                    "periods": [],
                    "operations": [],
                }
            elif "كم قراءة السكر عندي؟" in request.task_input:
                payload = {
                    "status": "planned",
                    "plan_type": "legacy",
                    "query_type": "latest_reading",
                    "metric": "blood_glucose",
                    "start_date": None,
                    "end_date": None,
                    "periods": [],
                    "operations": [],
                }
            elif "ما معنى ضغط الدم؟" in request.task_input:
                payload = {"status": "planned", "plan_type": "education"}
            else:
                payload = {
                    "status": "ambiguous",
                    "plan_type": None,
                    "clarification_target": None,
                    "query_type": None,
                    "metric": None,
                    "start_date": None,
                    "end_date": None,
                    "periods": [],
                    "operations": [],
                }
            return ProviderResult(
                content=payload,
                provider="fake",
                model="test-model",
            )

    real_core = AssistantPlanner._plan_turn_core

    async def record_core(self, request):
        received_by_core.append(request.question)
        return await real_core(self, request)

    monkeypatch.setattr(AssistantPlanner, "_plan_turn_core", record_core)
    provider = DeterministicPlannerProvider()
    async with enabled_client(provider) as (_, client):
        responses = []
        for message in messages:
            responses.append(await client.post("/api/v2/assistant/plan", json={
                "request_id": REQUEST_ID,
                "question": message,
                "context": {"timezone": "Asia/Riyadh", "as_of": "2026-11-25"},
            }))

    assert received_by_core == messages
    assert len(responses) == len(messages)
    for response in responses:
        assert response.status_code == 200
        result = AssistantTurnPlan.model_validate_json(response.text)
        assert result.plan_type != "conversational"
        assert result.conversational_response is None
    assert all(any(message in call.task_input for message in messages) for call in provider.calls)


@pytest.mark.parametrize("message", [
    "السلام عليكم، كم كان ضغطي أمس؟",
    "صباح الخير، ما أسباب السكري من النوع الثاني؟",
    "شكراً، ما آخر قراءة للسكر؟",
])
async def test_mixed_social_health_endpoint_preserves_original_and_returns_non_conversational_plan(message, monkeypatch):
    received = []

    async def deterministic_health_plan(self, request):
        received.append(request.question)
        return AssistantTurnPlan.model_validate({
            "status": "planned", "plan_type": "legacy", "query_type": "latest_reading",
            "metric": "blood_glucose" if "السكر" in request.question else "blood_pressure",
            "start_date": None, "end_date": None, "periods": [], "operations": [],
        })

    monkeypatch.setattr(AssistantPlanner, "plan_turn", deterministic_health_plan)
    provider = FakeProvider()
    async with enabled_client(provider) as (_, client):
        response = await client.post("/api/v2/assistant/plan", json={
            "request_id": REQUEST_ID,
            "question": message,
            "context": {"timezone": "Asia/Riyadh", "as_of": "2026-11-25"},
        })

    assert response.status_code == 200
    assert response.json()["plan_type"] == "legacy"
    assert "conversational_response" not in response.json()
    assert received == [message]
    assert provider.calls == []


async def test_endpoint_reuses_one_lifecycle_managed_provider_for_multiple_requests():
    provider = FakeProvider()
    constructor_calls = []

    def construct(settings):
        constructor_calls.append(settings.ai_provider)
        return provider

    application = create_app(
        settings=Settings(
            _env_file=None,
            ai_enabled=True,
            ai_provider="fake",
            service_api_key=SERVICE_API_KEY,
        ),
        provider_factories={"fake": construct},
    )
    async with application.router.lifespan_context(application):
        managed_provider = application.state.text_generation_provider
        service = application.state.assistant_service
        async with AsyncClient(
            transport=ASGITransport(app=application, raise_app_exceptions=False),
            base_url="http://testserver",
            headers={"X-Service-API-Key": SERVICE_API_KEY},
        ) as client:
            first = await client.post("/api/v1/assistant", json=provider_payload())
            second = await client.post("/api/v1/assistant", json=provider_payload())

        assert first.status_code == second.status_code == 200
        assert application.state.text_generation_provider is managed_provider is provider
        assert application.state.assistant_service is service
        assert service._provider is provider
        assert constructor_calls == ["fake"]
        assert len(provider.calls) == 2


async def test_missing_and_invalid_api_keys_are_rejected_before_assistant_validation(client):
    client.headers.pop("X-Service-API-Key")
    missing = await client.post("/api/v1/assistant", content=b"not-json")
    assert missing.status_code == 401
    assert missing.json()["error"]["code"] == "service_authentication_failed"

    client.headers["X-Service-API-Key"] = "synthetic-wrong-service-key"
    invalid = await client.post("/api/v1/assistant", json=summary_payload())
    assert invalid.status_code == 401
    assert invalid.json()["error"]["message"] == "Authentication failed."
    assert SERVICE_API_KEY not in invalid.text
    assert "synthetic-wrong-service-key" not in invalid.text


async def test_v2_plan_http_endpoint_returns_explicit_maximum_operation_plans():
    provider = FakeProvider()
    async with enabled_client(provider) as (application, client):
        this_month = await client.post("/api/v2/assistant/plan", json={
            "request_id": REQUEST_ID,
            "question": "ما أعلى قراءة سكر عندي خلال هذا الشهر؟",
            "context": {"timezone": "Asia/Aden", "as_of": "2026-11-30"},
        })
        last_seven_days = await client.post("/api/v2/assistant/plan", json={
            "request_id": REQUEST_ID,
            "question": "ما أعلى قراءة سكر سجلتها عندي خلال آخر 7 أيام؟",
            "context": {"timezone": "Asia/Aden", "as_of": "2026-11-30"},
        })
        pressure_minimum = await client.post("/api/v2/assistant/plan", json={
            "request_id": REQUEST_ID,
            "question": "ما أدنى قراءة ضغط الدم لدي خلال آخر 7 أيام؟",
            "context": {"timezone": "Asia/Aden", "as_of": "2026-11-30"},
        })
        pressure_maximum = await client.post("/api/v2/assistant/plan", json={
            "request_id": REQUEST_ID,
            "question": "ما أعلى قراءة ضغط الدم لدي خلال هذا الشهر؟",
            "context": {"timezone": "Asia/Aden", "as_of": "2026-11-30"},
        })

    assert this_month.status_code == last_seven_days.status_code == pressure_minimum.status_code == pressure_maximum.status_code == 200
    month_plan = this_month.json()
    assert month_plan["status"] == "planned"
    assert month_plan["plan_type"] == "analytics_operations"
    assert month_plan["periods"] == [{
        "period_id": "blood_glucose_requested_period",
        "start_date": "2026-11-01",
        "end_date": "2026-11-30",
    }]
    assert month_plan["operations"] == [{
        "operation_id": "blood_glucose_maximum_requested_period",
        "operation": "extrema",
        "metric": "blood_glucose",
        "period_id": "blood_glucose_requested_period",
    }]
    week_plan = last_seven_days.json()
    assert [(period["start_date"], period["end_date"]) for period in week_plan["periods"]] == [
        ("2026-11-24", "2026-11-30"),
    ]
    assert [(operation["operation"], operation["metric"]) for operation in week_plan["operations"]] == [
        ("extrema", "blood_glucose"),
    ]
    pressure_plan = pressure_minimum.json()
    assert [(operation["operation"], operation["metric"]) for operation in pressure_plan["operations"]] == [
        ("extrema", "blood_pressure"),
    ]
    assert [(operation["operation"], operation["metric"]) for operation in pressure_maximum.json()["operations"]] == [
        ("extrema", "blood_pressure"),
    ]
    assert "clarification_target" not in month_plan
    assert "clarification_target" not in week_plan
    assert provider.calls == []


async def test_v2_plan_http_endpoint_serializes_period_and_general_ambiguity_separately():
    provider = FakeProvider()
    async with enabled_client(provider) as (_, client):
        missing_period = await client.post("/api/v2/assistant/plan", json={
            "request_id": REQUEST_ID,
            "question": "كم أعلى قيمة لسكر الدم؟",
            "context": {"timezone": "Asia/Aden", "as_of": "2026-11-30"},
        })
        broad_health = await client.post("/api/v2/assistant/plan", json={
            "request_id": REQUEST_ID,
            "question": "هل تحسنت صحتي؟",
            "context": {"timezone": "Asia/Aden", "as_of": "2026-11-30"},
        })

    assert missing_period.status_code == broad_health.status_code == 200
    period_plan = missing_period.json()
    assert period_plan["status"] == "ambiguous"
    assert period_plan["clarification_target"] == "period"
    assert period_plan["plan_type"] is None
    assert period_plan["periods"] == [] and period_plan["operations"] == []

    broad_plan = broad_health.json()
    assert broad_plan["status"] == "ambiguous"
    assert broad_plan["plan_type"] is None
    assert "clarification_target" not in broad_plan
    assert broad_plan["periods"] == [] and broad_plan["operations"] == []
    assert provider.calls == []


async def test_v2_plan_http_endpoint_routes_explicit_count_to_legacy_statistics():
    provider = FakeProvider()
    async with enabled_client(provider) as (_, client):
        november = await client.post("/api/v2/assistant/plan", json={
            "request_id": REQUEST_ID,
            "question": "كم عدد قراءات سكر الدم التي سجلتها خلال شهر نوفمبر 2026؟",
            "context": {"timezone": "Asia/Aden", "as_of": "2026-11-30"},
        })
        last_seven_days = await client.post("/api/v2/assistant/plan", json={
            "request_id": REQUEST_ID,
            "question": "كم قراءة ضغط الدم لدي خلال آخر 7 أيام؟",
            "context": {"timezone": "Asia/Aden", "as_of": "2026-11-30"},
        })
        missing_period = await client.post("/api/v2/assistant/plan", json={
            "request_id": REQUEST_ID,
            "question": "كم عدد قراءات السكر؟",
            "context": {"timezone": "Asia/Aden", "as_of": "2026-11-30"},
        })

    assert november.status_code == last_seven_days.status_code == missing_period.status_code == 200
    month_plan = november.json()
    assert month_plan == {
        "status": "planned", "plan_type": "legacy",
        "query_type": "statistics", "metric": "blood_glucose",
        "start_date": "2026-11-01", "end_date": "2026-11-30",
        "periods": [], "operations": [],
    }
    week_plan = last_seven_days.json()
    assert week_plan["status"] == "planned" and week_plan["plan_type"] == "legacy"
    assert week_plan["query_type"] == "statistics" and week_plan["metric"] == "blood_pressure"
    assert (week_plan["start_date"], week_plan["end_date"]) == ("2026-11-24", "2026-11-30")
    assert week_plan["periods"] == [] and week_plan["operations"] == []
    clarification = missing_period.json()
    assert clarification["status"] == "ambiguous" and clarification["clarification_target"] == "period"
    assert clarification["periods"] == [] and clarification["operations"] == []
    assert provider.calls == []


async def test_v2_plan_http_endpoint_resolves_yearless_month_for_statistics_and_count():
    provider = FakeProvider()
    async with enabled_client(provider) as (_, client):
        glucose_max = await client.post("/api/v2/assistant/plan", json={
            "request_id": REQUEST_ID,
            "question": "ما أعلى قراءة سكر في شهر نوفمبر؟",
            "context": {"timezone": "Asia/Aden", "as_of": "2026-11-30"},
        })
        pressure_average = await client.post("/api/v2/assistant/plan", json={
            "request_id": REQUEST_ID,
            "question": "ما متوسط ضغط الدم في نوفمبر؟",
            "context": {"timezone": "Asia/Aden", "as_of": "2026-11-12"},
        })
        glucose_count = await client.post("/api/v2/assistant/plan", json={
            "request_id": REQUEST_ID,
            "question": "كم عدد قراءات السكر في نوفمبر؟",
            "context": {"timezone": "Asia/Aden", "as_of": "2026-11-30"},
        })
        pressure_count = await client.post("/api/v2/assistant/plan", json={
            "request_id": REQUEST_ID,
            "question": "كم عدد قراءات ضغط الدم في نوفمبر؟",
            "context": {"timezone": "Asia/Aden", "as_of": "2026-11-30"},
        })

    assert glucose_max.status_code == pressure_average.status_code == glucose_count.status_code == pressure_count.status_code == 200
    maximum = glucose_max.json()
    assert maximum["plan_type"] == "analytics_operations"
    assert [(item["operation"], item["metric"]) for item in maximum["operations"]] == [
        ("extrema", "blood_glucose"),
    ]
    assert [(item["start_date"], item["end_date"]) for item in maximum["periods"]] == [
        ("2026-11-01", "2026-11-30"),
    ]
    average = pressure_average.json()
    assert average["plan_type"] == "analytics_operations"
    assert [(item["operation"], item["metric"]) for item in average["operations"]] == [
        ("aggregate", "blood_pressure"),
    ]
    assert [(item["start_date"], item["end_date"]) for item in average["periods"]] == [
        ("2026-11-01", "2026-11-12"),
    ]
    count = glucose_count.json()
    assert count["plan_type"] == "legacy" and count["query_type"] == "statistics"
    assert count["metric"] == "blood_glucose"
    assert (count["start_date"], count["end_date"]) == ("2026-11-01", "2026-11-30")
    bp_count = pressure_count.json()
    assert bp_count["plan_type"] == "legacy" and bp_count["query_type"] == "statistics"
    assert bp_count["metric"] == "blood_pressure"
    assert (bp_count["start_date"], bp_count["end_date"]) == ("2026-11-01", "2026-11-30")
    assert provider.calls == []


async def test_missing_server_api_key_fails_closed_before_assistant_processing():
    application = create_app(settings=Settings(_env_file=None, ai_enabled=False))
    async with application.router.lifespan_context(application):
        async with AsyncClient(
            transport=ASGITransport(app=application, raise_app_exceptions=False),
            base_url="http://testserver",
            headers={"X-Service-API-Key": "synthetic-supplied-key"},
        ) as client:
            response = await client.post("/api/v1/assistant", content=b"not-json")

    assert response.status_code == 503
    assert response.json()["error"]["code"] == "service_authentication_unavailable"
    assert "synthetic-supplied-key" not in response.text


async def test_disabled_assistant_returns_safe_structured_error(client):
    response = await client.post("/api/v1/assistant", json=summary_payload())

    assert response.status_code == 200
    result = AssistantResponse.model_validate_json(response.text)
    assert result.status is AssistantStatus.ERROR
    assert result.error_category == "disabled"
    assert result.facts == []


async def test_unavailable_provider_returns_safe_structured_error():
    from app.assistant.service import AssistantService

    application = create_app(
        settings=Settings(_env_file=None, ai_enabled=False, service_api_key=SERVICE_API_KEY)
    )
    async with application.router.lifespan_context(application):
        application.state.assistant_service = AssistantService(None, enabled=True)
        async with AsyncClient(
            transport=ASGITransport(app=application, raise_app_exceptions=False),
            base_url="http://testserver",
            headers={"X-Service-API-Key": SERVICE_API_KEY},
        ) as client:
            response = await client.post("/api/v1/assistant", json=provider_payload())

    assert response.status_code == 200
    result = AssistantResponse.model_validate_json(response.text)
    assert result.status is AssistantStatus.ERROR
    assert result.error_category == "unavailable"
    assert result.facts == []


async def test_direct_query_with_validated_facts_uses_provider():
    provider = FakeProvider()
    payload = provider_payload(
        request_type="conversation", intent="direct_query", scope="medication_schedule",
        question="ما الأدوية المسجلة؟",
    )
    async with enabled_client(provider) as (_, client):
        response = await client.post("/api/v1/assistant", json=payload)

    assert response.status_code == 200, response.text
    result = AssistantResponse.model_validate_json(response.text)
    assert result.status is AssistantStatus.COMPLETED
    assert len(provider.calls) == 1


@pytest.mark.parametrize(
    ("fact_type", "scope", "value"),
    [
        (
            "medication_schedule", "medication_schedule",
            {"kind":"medication_schedule","medication_name":"دواء تجريبي","status":"ACTIVE","frequency_type":"daily","frequency_interval":None,"scheduled_times":["08:00"],"scheduled_days":[],"timezone":"Asia/Aden","medication_start_date":"2026-01-01","medication_end_date":None,"effective_start_date":"2026-01-01","effective_end_date":None},
        ),
        (
            "dose_occurrence", "dose_adherence",
            {"kind":"dose_occurrence","medication_name":"دواء تجريبي","scheduled_at":"2026-11-25T08:00:00Z","timezone":"Asia/Aden","status":"SCHEDULED","actual_intake_at":None,"taken_recorded_at":None,"skipped_at":None,"missed_at":None},
        ),
        (
            "medication_reminder", "medication_reminders",
            {"kind":"medication_reminder","reminder_type":"DOSE_DUE","reminder_status":"SENT","scheduled_for":"2026-11-25T08:00:00Z","sent_at":"2026-11-25T08:00:01Z","related_occurrence_status":"DUE"},
        ),
    ],
)
async def test_direct_medication_fact_reaches_provider_through_authenticated_endpoint(fact_type, scope, value):
    provider = FakeProvider()
    payload = summary_payload(
        request_type="conversation", intent="direct_query", scope=scope,
        question="ما المعلومات المتاحة؟",
        facts=[{"fact_id":"f_1234abcd","fact_type":fact_type,"value":value}],
    )
    async with enabled_client(provider) as (_, client):
        response = await client.post("/api/v1/assistant", json=payload)

    assert response.status_code == 200, response.text
    result = AssistantResponse.model_validate_json(response.text)
    assert result.status is AssistantStatus.COMPLETED
    assert len(provider.calls) == 1
    assert '"fact_type":"' + fact_type + '"' in provider.calls[0].task_input


async def test_authenticated_education_endpoint_accepts_fact_free_request_and_response():
    class EducationProvider:
        def __init__(self): self.calls = []
        async def generate(self, request):
            self.calls.append(request)
            return ProviderResult(content={"explanation": "مقاومة الإنسولين تعني أن خلايا الجسم تستجيب بدرجة أقل للإنسولين."}, provider="fake", model="test")

    provider = EducationProvider()
    async with enabled_client(provider) as (_, client):
        response = await client.post("/api/v1/assistant", json={
            "request_id": REQUEST_ID,
            "request_type": "education",
            "language": "ar",
            "question": "ما المقصود بمقاومة الإنسولين؟",
            "facts": [],
        })

    assert response.status_code == 200, response.text
    result = EducationResponse.model_validate_json(response.text)
    assert result.status is AssistantStatus.COMPLETED
    assert result.facts == [] and result.referenced_fact_ids == []
    assert len(provider.calls) == 1


async def test_endpoint_rejects_invalid_education_response_safely():
    async with enabled_client(FakeProvider()) as (application, client):
        class InvalidEducationService:
            async def respond(self, request):
                return {
                    "request_id": request.request_id,
                    "status": "completed",
                    "language": "ar",
                    "facts": [],
                    "explanation": "غير صالح",
                    "referenced_fact_ids": ["f_missing1"],
                    "error_category": None,
                }

        application.state.assistant_service = InvalidEducationService()
        response = await client.post("/api/v1/assistant", json={
            "request_id": REQUEST_ID,
            "request_type": "education",
            "language": "ar",
            "question": "ما هو ضغط الدم؟",
            "facts": [],
        })

    assert response.status_code == 500
    assert response.json() == {"error": {"code": "internal_error", "message": "An internal error occurred."}}
    assert "f_missing1" not in response.text


async def test_fact_grounded_endpoint_still_rejects_completed_output_without_fact_references():
    class MissingReferenceProvider:
        async def generate(self, request):
            return ProviderResult(content={"explanation": "إجابة بلا مرجع."}, provider="fake", model="test-model")

    async with enabled_client(MissingReferenceProvider()) as (_, client):
        response = await client.post("/api/v1/assistant", json=provider_payload())

    assert response.status_code == 200
    result = AssistantResponse.model_validate_json(response.text)
    assert result.status is AssistantStatus.ERROR
    assert result.error_category == "invalid_output"
    assert result.facts == [] and result.referenced_fact_ids == []


async def test_education_endpoint_rejects_patient_context_or_facts():
    async with enabled_client(FakeProvider()) as (_, client):
        response = await client.post("/api/v1/assistant", json={
            "request_id": REQUEST_ID,
            "request_type": "education",
            "language": "ar",
            "question": "ما هو ضغط الدم؟",
            "facts": [{
                "fact_id": "f_1234abcd",
                "fact_type": "reading_count",
                "value": {"kind": "count", "metric": "bp_reading_count", "value": 1},
            }],
        })

    assert response.status_code == 422


async def test_invalid_schema_rejects_free_text_question_safely(client):
    payload = summary_payload(question="synthetic private question")
    response = await client.post("/api/v1/assistant", json=payload)

    assert response.status_code == 422
    assert response.json()["error"]["code"] == "validation_error"
    assert "synthetic private question" not in response.text


async def test_provider_errors_are_mapped_without_exposing_exception_details(caplog):
    provider = FakeProvider(error=ProviderError(ProviderErrorCategory.UNAVAILABLE))
    async with enabled_client(provider) as (_, client):
        response = await client.post("/api/v1/assistant", json=provider_payload())

    assert response.status_code == 200
    result = AssistantResponse.model_validate_json(response.text)
    assert result.status is AssistantStatus.ERROR
    assert result.error_category == "unavailable"
    assert "provider_unavailable" not in response.text
    assert "synthetic-test-service-key" not in caplog.text


async def test_unexpected_provider_error_is_safe_and_not_logged(caplog):
    provider = FakeProvider(error=RuntimeError("synthetic sensitive provider detail"))
    async with enabled_client(provider) as (_, client):
        response = await client.post("/api/v1/assistant", json=provider_payload())

    assert response.status_code == 200
    assert response.json()["error_category"] == "unavailable"
    assert "synthetic sensitive provider detail" not in response.text
    assert "synthetic sensitive provider detail" not in caplog.text
