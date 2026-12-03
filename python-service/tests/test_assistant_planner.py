import pytest
import asyncio
from types import SimpleNamespace
from pydantic import ValidationError
from httpx import ASGITransport, AsyncClient

from app.assistant.planner import AssistantPlanner
from app.assistant.schemas import AssistantPlanRequest, AssistantQueryPlan, AssistantRequest, AssistantTurnPlan
from app.providers.base import ProviderError, ProviderErrorCategory, ProviderRequest, ProviderResult
from app.core.config import Settings
from app.main import create_app
from app.api.v2.assistant_plan import assistant_turn_plan
from app.core.errors import ServiceError


class PlanProvider:
    def __init__(self, content=None, error=None): self.content, self.error, self.calls = content, error, []
    async def generate(self, request: ProviderRequest) -> ProviderResult:
        self.calls.append(request)
        if self.error: raise self.error
        return ProviderResult(content=self.content,provider="fake",model="test-model")


def test_planner_returns_allowlisted_plan_and_receives_only_question_and_context():
  async def scenario():
    provider=PlanProvider({"status":"planned","query_type":"latest_reading","metric":"blood_pressure","start_date":None,"end_date":None})
    request=AssistantPlanRequest(request_id="123e4567-e89b-42d3-a456-426614174000",question="ما آخر قراءة ضغط؟",context={"timezone":"Asia/Aden","as_of":"2026-11-27"})
    result=await AssistantPlanner(provider,enabled=True).plan(request)
    print("planner finished", flush=True)
    assert result.query_type == "latest_reading"
    assert "question" in provider.calls[0].task_input
    assert "patient" not in provider.calls[0].task_input.lower()
  asyncio.run(scenario())


def test_invalid_plan_output_and_provider_failure_fail_closed():
  async def scenario():
    request=AssistantPlanRequest(request_id="123e4567-e89b-42d3-a456-426614174000",question="سؤال",context={"timezone":"Asia/Aden"})
    with pytest.raises(RuntimeError):
        await AssistantPlanner(PlanProvider({"status":"planned","query_type":"drop_table","metric":"blood_pressure","start_date":None,"end_date":None}),enabled=True).plan(request)
    with pytest.raises(ProviderError):
        await AssistantPlanner(PlanProvider(error=ProviderError(ProviderErrorCategory.TIMEOUT)),enabled=True).plan(request)
  asyncio.run(scenario())


def test_query_plan_rejects_unrecognized_fields_and_unpaired_dates():
    with pytest.raises(ValidationError):
        AssistantQueryPlan.model_validate({"status":"planned","query_type":"statistics","metric":"blood_glucose","start_date":"2026-11-01","end_date":None,"sql":"select 1"})
    with pytest.raises(ValidationError):
        AssistantQueryPlan.model_validate({"status":"planned","query_type":"statistics","metric":"blood_glucose","start_date":"2026-11-01","end_date":None})


@pytest.mark.parametrize("query_type", ["medication_list", "medication_schedule", "dose_occurrence_history", "upcoming_occurrences", "medication_reminder_status"])
def test_medication_plans_allow_no_metric(query_type):
    plan = AssistantQueryPlan.model_validate({"status":"planned","query_type":query_type,"metric":None,"start_date":None,"end_date":None})
    assert plan.query_type == query_type and plan.metric is None


@pytest.mark.parametrize("query_type", ["latest_reading", "period_readings", "statistics"])
def test_health_plans_require_allowlisted_metric(query_type):
    with pytest.raises(ValidationError):
        AssistantQueryPlan.model_validate({"status":"planned","query_type":query_type,"metric":None,"start_date":None,"end_date":None})


def test_medication_plans_reject_metric_and_nonplanned_plans_reject_details():
    with pytest.raises(ValidationError):
        AssistantQueryPlan.model_validate({"status":"planned","query_type":"medication_list","metric":"blood_pressure","start_date":None,"end_date":None})
    with pytest.raises(ValidationError):
        AssistantQueryPlan.model_validate({"status":"ambiguous","query_type":"medication_list","metric":None,"start_date":None,"end_date":None})


def test_typed_reading_set_and_truncation_validate():
    from app.assistant.schemas import ReadingSetValue
    ReadingSetValue.model_validate({"kind":"reading_set","measurement":"blood_glucose","readings":[{"measurement":"blood_glucose","glucose_value":"5.200","unit":"mmol/L","measured_at":"2026-11-27T00:00:00Z"}],"total_count":11,"truncated":True})
    with pytest.raises(ValidationError):
        ReadingSetValue.model_validate({"kind":"reading_set","measurement":"blood_glucose","readings":[],"total_count":11,"truncated":False})


def test_medication_fact_contracts_are_strict_and_distinguish_reminder_from_intake():
    from app.assistant.schemas import AssistantFact
    common={"fact_id":"f_1234abcd"}
    schedule={"fact_type":"medication_schedule","value":{"kind":"medication_schedule","medication_name":"دواء تجريبي","status":"ACTIVE","frequency_type":"daily","frequency_interval":None,"scheduled_times":["08:30"],"scheduled_days":[],"timezone":"Asia/Aden","medication_start_date":"2026-01-01","medication_end_date":None,"effective_start_date":"2026-01-01","effective_end_date":None}}
    dose={"fact_type":"dose_occurrence","value":{"kind":"dose_occurrence","medication_name":None,"scheduled_at":"2026-01-01T05:30:00Z","timezone":"Asia/Riyadh","status":"TAKEN","actual_intake_at":None,"taken_recorded_at":None,"skipped_at":None,"missed_at":None}}
    reminder={"fact_type":"medication_reminder","value":{"kind":"medication_reminder","reminder_type":"DOSE_DUE","reminder_status":"SENT","scheduled_for":"2026-01-01T05:30:00Z","sent_at":"2026-01-01T05:31:00Z","related_occurrence_status":"DUE"}}
    for item in (schedule,dose,reminder): AssistantFact.model_validate({**common,**item})
    reminder["value"]["status"]="TAKEN"
    with pytest.raises(ValidationError): AssistantFact.model_validate({**common,**reminder})
    invalid={**common,**dose}; invalid["value"]={**dose["value"],"unknown":"private"}
    with pytest.raises(ValidationError): AssistantFact.model_validate(invalid)


def test_planner_endpoint_uses_existing_service_key_and_returns_strict_plan():
  async def scenario():
    provider=PlanProvider({"status":"planned","query_type":"statistics","metric":"blood_glucose","start_date":None,"end_date":None})
    app=create_app(settings=Settings(_env_file=None,ai_enabled=True,ai_provider="fake",service_api_key="synthetic-test-service-key"),provider_factories={"fake":lambda settings:provider})
    async with app.router.lifespan_context(app):
        async with AsyncClient(transport=ASGITransport(app=app),base_url="http://testserver",headers={"X-Service-API-Key":"synthetic-test-service-key"}) as client:
            response=await client.post("/api/v1/assistant/plan",json={"request_id":"123e4567-e89b-42d3-a456-426614174000","question":"ما متوسط السكر؟","context":{"timezone":"Asia/Aden","as_of":"2026-11-27"}})
    assert response.status_code==200
    assert response.json()["query_type"]=="statistics"
    assert len(provider.calls)==1
  asyncio.run(scenario())


@pytest.mark.parametrize(("provider_error", "content", "expected_status", "expected_code"), [
    (ProviderError(ProviderErrorCategory.TIMEOUT), None, 504, "provider_timeout"),
    (None, "not-json", 502, "planner_invalid_output"),
])
def test_v2_planner_provider_failures_are_errors_not_ambiguous_plans(
    provider_error, content, expected_status, expected_code,
):
    provider = PlanProvider(content=content, error=provider_error)
    http_request = SimpleNamespace(app=SimpleNamespace(state=SimpleNamespace(
        assistant_planner=AssistantPlanner(provider, enabled=True),
    )))
    request = AssistantPlanRequest.model_validate({
        "request_id":"123e4567-e89b-42d3-a456-426614174000", "question":"فسر هذا السؤال",
        "context":{"timezone":"Asia/Aden", "as_of":"2026-11-30"},
    })
    coroutine = assistant_turn_plan(request, http_request)
    with pytest.raises(ServiceError) as raised:
      coroutine.send(None)
    assert raised.value.status_code == expected_status
    assert raised.value.code == expected_code
    assert raised.value.code != "ambiguous"
    assert "api_key" not in raised.value.message.lower()


def test_v2_planner_unexpected_exception_returns_generic_safe_error():
    class BrokenProvider:
      async def generate(self, request):
        raise RuntimeError("synthetic internal detail")

    provider = BrokenProvider()
    http_request = SimpleNamespace(app=SimpleNamespace(state=SimpleNamespace(
        assistant_planner=AssistantPlanner(provider, enabled=True),
    )))
    request = AssistantPlanRequest.model_validate({
        "request_id":"123e4567-e89b-42d3-a456-426614174000", "question":"فسر هذا السؤال",
        "context":{"timezone":"Asia/Aden", "as_of":"2026-11-30"},
    })
    coroutine = assistant_turn_plan(request, http_request)
    with pytest.raises(ServiceError) as raised:
      coroutine.send(None)
    assert raised.value.status_code == 500
    assert raised.value.code == "planner_internal_error"
    assert "synthetic internal detail" not in raised.value.message


def test_v2_planner_missing_service_is_unavailable_not_ambiguous():
    request = AssistantPlanRequest.model_validate({
        "request_id":"123e4567-e89b-42d3-a456-426614174000", "question":"سؤال",
        "context":{"timezone":"Asia/Aden", "as_of":"2026-11-30"},
    })
    http_request = SimpleNamespace(app=SimpleNamespace(state=SimpleNamespace()))
    coroutine = assistant_turn_plan(request, http_request)
    with pytest.raises(ServiceError) as raised:
        coroutine.send(None)
    assert raised.value.status_code == 503
    assert raised.value.code == "planner_unavailable"


@pytest.mark.anyio
async def test_bridge_failure_then_original_planning_failure_returns_generic_safe_error():
    from app.assistant.understanding_bridge import (
        ArabicUnderstandingResult,
        BridgeReason,
        BridgeStatus,
    )

    class FailingProvider:
        def __init__(self):
            self.calls = []

        async def generate(self, request):
            self.calls.append(request)
            raise RuntimeError("synthetic internal credential detail")

    class FailedBridge:
        def __init__(self):
            self.questions = []

        async def understand(self, question):
            self.questions.append(question)
            return ArabicUnderstandingResult(
                status=BridgeStatus.FAILED,
                original_question=question,
                reason=BridgeReason.PROVIDER_FAILURE,
            )

    provider = FailingProvider()
    bridge = FailedBridge()
    service_key = "synthetic-test-service-key"
    original = "كيف أستخدم هذا التطبيق؟"
    application = create_app(
        settings=Settings(
            _env_file=None,
            ai_enabled=True,
            ai_provider="fake",
            service_api_key=service_key,
        ),
        provider_factories={"fake": lambda settings: provider},
    )

    async with application.router.lifespan_context(application):
        application.state.assistant_planner.understanding_bridge = bridge
        async with AsyncClient(
            transport=ASGITransport(app=application, raise_app_exceptions=False),
            base_url="http://testserver",
            headers={"X-Service-API-Key": service_key},
        ) as client:
            response = await client.post("/api/v2/assistant/plan", json={
                "request_id": "123e4567-e89b-42d3-a456-426614174000",
                "question": original,
                "context": {"timezone": "Asia/Aden", "as_of": "2026-11-30"},
            })

    assert response.status_code == 500
    assert response.json() == {
        "error": {
            "code": "planner_internal_error",
            "message": "Assistant planning failed.",
        },
    }
    assert "synthetic internal credential detail" not in response.text
    assert bridge.questions == [original]
    assert len(provider.calls) == 1
    assert original in provider.calls[0].task_input


@pytest.mark.anyio
async def test_unexpected_bridge_exception_falls_back_to_original_question(caplog, monkeypatch):
    original = "ما الفرق بين مرض السكري من النوع الأول والنوع الثاني؟"

    class UnexpectedBridge:
        async def understand(self, question):
            assert question == original
            raise RuntimeError("synthetic bridge internal detail")

    provider = PlanProvider()
    planner = AssistantPlanner(
        provider, enabled=True, understanding_bridge=UnexpectedBridge(),
    )
    planned_questions = []

    async def record_original_core(request):
        planned_questions.append(request.question)
        return AssistantTurnPlan.model_validate({
            "status": "planned", "plan_type": "education",
        })

    monkeypatch.setattr(planner, "_plan_turn_core", record_original_core)
    request = AssistantPlanRequest.model_validate({
        "request_id": "123e4567-e89b-42d3-a456-426614174000",
        "question": original,
        "context": {"timezone": "Asia/Aden", "as_of": "2026-11-30"},
    })

    result = await planner.plan_turn(request)

    assert planned_questions == [original]
    assert result.plan_type == "education"
    assert request.question == original
    assert "assistant.bridge.failure error_type=RuntimeError" in caplog.text
    assert "synthetic bridge internal detail" not in caplog.text
    assert provider.calls == []
