from types import SimpleNamespace
from hashlib import sha256

import pytest

from app.core.config import Settings
from app.assistant.planner import AssistantPlanner
from app.assistant.schemas import AssistantPlanRequest, AssistantTurnPlan
from app.assistant.understanding_bridge import (
    ArabicUnderstandingBridge, BridgeReason, BridgeStatus, Eligibility,
    ConservativeMappingValidator,
    privacy_eligibility,
)
from app.providers.base import ProviderError, ProviderErrorCategory, ProviderRequest
from app.providers.diagnostics import current_generation_context


MESSAGE = "ما الفرق بين مرض السكري من النوع الأول والنوع الثاني؟"
NORMALIZED = "ما الفرق بين السكري من النوع الأول والنوع الثاني؟"


class FakeProvider:
    def __init__(self, content=None, error=None):
        self.content, self.error, self.calls, self.contexts = content, error, [], []

    async def generate(self, request: ProviderRequest):
        self.calls.append(request)
        self.contexts.append(current_generation_context())
        if self.error:
            raise self.error
        return SimpleNamespace(content=self.content)


class SequenceProvider:
    """Return deterministic provider content while recording each request."""

    def __init__(self, contents):
        self.contents = list(contents)
        self.calls = []

    async def generate(self, request: ProviderRequest):
        self.calls.append(request)
        return SimpleNamespace(content=self.contents.pop(0))


class RecordingBridge(ArabicUnderstandingBridge):
    """Record outcomes while exercising the real Bridge implementation."""

    def __init__(self, provider, *, mapping_validator, enabled=True):
        super().__init__(provider, mapping_validator=mapping_validator, enabled=enabled)
        self.results = []

    async def understand(self, question):
        result = await super().understand(question)
        self.results.append(result)
        return result


class RecordingPlanner(AssistantPlanner):
    """Record planning inputs while retaining the real planner core."""

    def __init__(self, provider, *, enabled, understanding_bridge):
        super().__init__(provider, enabled=enabled, understanding_bridge=understanding_bridge)
        self.planned_questions = []

    async def _plan_turn_core(self, request):
        self.planned_questions.append(request.question)
        return await super()._plan_turn_core(request)


def _real_bridge_planner(provider):
    bridge = RecordingBridge(
        provider,
        mapping_validator=ConservativeMappingValidator({MESSAGE: NORMALIZED}),
    )
    planner = RecordingPlanner(provider, enabled=True, understanding_bridge=bridge)
    return bridge, planner


def _assert_bridge_provider_received_only_question(provider):
    assert len(provider.calls) == 1
    bridge_request = provider.calls[0]
    assert bridge_request.task_input == MESSAGE
    assert set(bridge_request.model_fields_set) == {
        "system_instruction", "task_input", "output_schema", "output_token_limit",
    }
    assert not hasattr(bridge_request, "request_id")
    assert not hasattr(bridge_request, "patient_id")


@pytest.mark.anyio
async def test_bridge_personal_message_never_calls_provider_and_preserves_original():
    provider = FakeProvider({"normalized_question": NORMALIZED})
    bridge = ArabicUnderstandingBridge(provider, mapping_validator=ConservativeMappingValidator({MESSAGE: NORMALIZED}))
    result = await bridge.understand("كم كان ضغطي أمس؟")
    assert result.status is BridgeStatus.INELIGIBLE
    assert result.original_question == "كم كان ضغطي أمس؟"
    assert result.normalized_question is None
    assert provider.calls == []


@pytest.mark.anyio
async def test_bridge_empty_registry_returns_unchanged_without_provider_call():
    provider = FakeProvider({"normalized_question": NORMALIZED})
    bridge = ArabicUnderstandingBridge(provider, mapping_validator=ConservativeMappingValidator())
    result = await bridge.understand(MESSAGE)
    assert result.status is BridgeStatus.UNCHANGED
    assert result.original_question == MESSAGE and result.normalized_question is None
    assert provider.calls == []


@pytest.mark.anyio
async def test_bridge_disabled_or_provider_unavailable_returns_original_without_call():
    provider = FakeProvider()
    validator = ConservativeMappingValidator({MESSAGE: NORMALIZED})
    disabled = await ArabicUnderstandingBridge(provider, mapping_validator=validator, enabled=False).understand(MESSAGE)
    missing = await ArabicUnderstandingBridge(None, mapping_validator=validator).understand(MESSAGE)
    assert disabled.status is missing.status is BridgeStatus.UNCHANGED
    assert disabled.original_question == missing.original_question == MESSAGE
    assert provider.calls == []


@pytest.mark.anyio
@pytest.mark.parametrize("error", [TimeoutError(), ProviderError(ProviderErrorCategory.UNAVAILABLE)])
async def test_bridge_provider_failures_return_original_without_exception_details(error):
    provider = FakeProvider(error=error)
    bridge = ArabicUnderstandingBridge(provider, mapping_validator=ConservativeMappingValidator({MESSAGE: NORMALIZED}))
    result = await bridge.understand(MESSAGE)
    assert result.status is BridgeStatus.FAILED
    assert result.original_question == MESSAGE and result.normalized_question is None
    assert result.reason in {BridgeReason.PROVIDER_TIMEOUT, BridgeReason.PROVIDER_FAILURE}


@pytest.mark.anyio
async def test_bridge_accepts_only_explicit_test_mapping_and_preserves_original():
    provider = FakeProvider({"normalized_question": NORMALIZED})
    bridge = ArabicUnderstandingBridge(provider, mapping_validator=ConservativeMappingValidator({MESSAGE: NORMALIZED}))
    result = await bridge.understand(MESSAGE)
    assert result.status is BridgeStatus.NORMALIZED
    assert result.original_question == MESSAGE
    assert result.normalized_question == NORMALIZED
    assert len(provider.calls) == 1


@pytest.mark.anyio
async def test_bridge_rejects_candidate_not_in_explicit_mapping():
    provider = FakeProvider({"normalized_question": "صياغة اعتباطية"})
    bridge = ArabicUnderstandingBridge(provider, mapping_validator=ConservativeMappingValidator({MESSAGE: NORMALIZED}))
    result = await bridge.understand(MESSAGE)
    assert result.status is BridgeStatus.FAILED
    assert result.reason is BridgeReason.MAPPING_UNSUPPORTED
    assert result.original_question == MESSAGE and result.normalized_question is None


def _request(question=MESSAGE):
    return AssistantPlanRequest.model_validate({
        "request_id": "123e4567-e89b-42d3-a456-426614174000", "question": question,
        "context": {"timezone": "Asia/Aden", "as_of": "2026-11-30"},
    })


@pytest.mark.anyio
async def test_planner_accepts_normalized_education_and_does_not_mutate_original_request():
    provider = FakeProvider()
    bridge = SimpleNamespace(understand=lambda question: _async_result(
        BridgeStatus.NORMALIZED, question, NORMALIZED,
    ))
    planner = AssistantPlanner(provider, enabled=True, understanding_bridge=bridge)
    request = _request()
    plan = await planner.plan_turn(request)
    assert plan.plan_type == "education"
    assert plan.normalized_question == NORMALIZED
    assert request.question == MESSAGE
    assert provider.calls == []


async def _async_result(status, original, normalized=None):
    from app.assistant.understanding_bridge import ArabicUnderstandingResult
    return ArabicUnderstandingResult(status=status, original_question=original, normalized_question=normalized)


@pytest.mark.anyio
async def test_normalized_non_education_plan_is_discarded_and_original_is_replanned(monkeypatch):
    provider = FakeProvider()
    bridge = SimpleNamespace(understand=lambda question: _async_result(
        BridgeStatus.NORMALIZED, question, NORMALIZED,
    ))
    planner = AssistantPlanner(provider, enabled=True, understanding_bridge=bridge)
    requests = []
    operation_plan = AssistantTurnPlan.model_validate({
        "status": "planned", "plan_type": "legacy", "query_type": "latest_reading",
        "metric": "blood_pressure", "start_date": None, "end_date": None,
        "periods": [], "operations": [],
    })

    async def controlled_core(request):
        requests.append(request)
        return operation_plan if len(requests) == 1 else AssistantTurnPlan.model_validate({
            "status": "planned", "plan_type": "education",
        })

    monkeypatch.setattr(planner, "_plan_turn_core", controlled_core)
    original = _request()
    result = await planner.plan_turn(original)
    assert [item.question for item in requests] == [NORMALIZED, MESSAGE]
    assert result.plan_type == "education"
    assert result.query_type is None and result.metric is None
    assert result.operations == [] and result.periods == []
    assert original.question == MESSAGE


@pytest.mark.anyio
async def test_real_bridge_and_plan_turn_accept_exact_normalized_education_mapping():
    provider = FakeProvider({"normalized_question": NORMALIZED})
    bridge, planner = _real_bridge_planner(provider)
    request = _request()

    assert privacy_eligibility(MESSAGE).decision is Eligibility.ELIGIBLE
    plan = await planner.plan_turn(request)

    assert bridge.results[0].status is BridgeStatus.NORMALIZED
    assert bridge.results[0].original_question == MESSAGE
    assert bridge.results[0].normalized_question == NORMALIZED
    assert planner.planned_questions == [NORMALIZED]
    assert plan.status == "planned" and plan.plan_type == "education"
    assert plan.normalized_question == NORMALIZED
    assert plan.query_type is None and plan.metric is None
    assert plan.periods == [] and plan.operations == []
    assert request.question == MESSAGE
    assert provider.contexts[0] == (
        "bridge_normalization", sha256(request.request_id.encode()).hexdigest()[:16],
    )
    _assert_bridge_provider_received_only_question(provider)


@pytest.mark.anyio
async def test_real_bridge_no_op_with_nonempty_registry_plans_exact_original_question():
    provider = FakeProvider({"normalized_question": MESSAGE})
    bridge = RecordingBridge(
        provider,
        mapping_validator=ConservativeMappingValidator({
            "ما العادات التي تساعد على المحافظة على ضغط دم صحي؟":
                "اشرح لي ما العادات التي تساعد على المحافظة على ضغط دم صحي؟",
        }),
    )
    planner = RecordingPlanner(provider, enabled=True, understanding_bridge=bridge)
    request = _request()

    plan = await planner.plan_turn(request)

    assert bridge.results[0].status is BridgeStatus.UNCHANGED
    assert bridge.results[0].original_question == MESSAGE
    assert bridge.results[0].normalized_question is None
    assert bridge.results[0].reason is None
    assert planner.planned_questions == [MESSAGE]
    assert plan.status == "planned" and plan.plan_type == "education"
    assert plan.normalized_question is None
    assert request.question == MESSAGE
    _assert_bridge_provider_received_only_question(provider)


@pytest.mark.anyio
async def test_real_bridge_discards_entire_normalized_non_education_plan_and_replans_original(monkeypatch):
    provider = FakeProvider({"normalized_question": NORMALIZED})
    bridge, planner = _real_bridge_planner(provider)
    request = _request()
    normalized_plan = AssistantTurnPlan.model_validate({
        "status": "planned", "plan_type": "analytics_operations",
        "query_type": None, "metric": None, "start_date": None, "end_date": None,
        "periods": [{"period_id": "p1", "start_date": "2026-11-01", "end_date": "2026-11-07"}],
        "operations": [{
            "operation_id": "op1", "operation": "aggregate",
            "metric": "blood_glucose", "period_id": "p1",
        }],
    })
    real_core = planner._plan_turn_core

    async def controlled_core(planning_request):
        if planning_request.question == NORMALIZED:
            planner.planned_questions.append(planning_request.question)
            return normalized_plan
        return await real_core(planning_request)

    monkeypatch.setattr(planner, "_plan_turn_core", controlled_core)

    assert privacy_eligibility(MESSAGE).decision is Eligibility.ELIGIBLE
    result = await planner.plan_turn(request)

    assert bridge.results[0].status is BridgeStatus.NORMALIZED
    assert planner.planned_questions == [NORMALIZED, MESSAGE]
    assert result.status == "planned" and result.plan_type == "education"
    assert result.model_dump(mode="json") == {"status": "planned", "plan_type": "education"}
    assert result.query_type is None and result.metric is None
    assert result.start_date is None and result.end_date is None
    assert result.periods == [] and result.operations == []
    assert result.normalized_question is None
    assert request.question == MESSAGE
    _assert_bridge_provider_received_only_question(provider)


@pytest.mark.anyio
async def test_real_bridge_rejects_invalid_candidate_and_plans_original_question():
    invalid_candidate = "ما الفرق بين السكري من النوع الأول والنوع الثالث؟"
    provider = FakeProvider({"normalized_question": invalid_candidate})
    bridge, planner = _real_bridge_planner(provider)
    request = _request()

    assert privacy_eligibility(MESSAGE).decision is Eligibility.ELIGIBLE
    plan = await planner.plan_turn(request)

    assert bridge.results[0].status is BridgeStatus.FAILED
    assert bridge.results[0].reason is BridgeReason.MAPPING_UNSUPPORTED
    assert bridge.results[0].normalized_question is None
    assert planner.planned_questions == [MESSAGE]
    assert plan.status == "planned" and plan.plan_type == "education"
    assert plan.normalized_question is None
    assert request.question == MESSAGE
    _assert_bridge_provider_received_only_question(provider)


@pytest.mark.anyio
async def test_real_bridge_provider_failure_falls_back_to_original_without_leaking_details():
    provider_error = RuntimeError("synthetic provider credential detail")
    provider = FakeProvider(error=provider_error)
    bridge, planner = _real_bridge_planner(provider)
    request = _request()

    assert privacy_eligibility(MESSAGE).decision is Eligibility.ELIGIBLE
    plan = await planner.plan_turn(request)

    assert bridge.results[0].status is BridgeStatus.FAILED
    assert bridge.results[0].reason is BridgeReason.PROVIDER_FAILURE
    assert bridge.results[0].normalized_question is None
    assert planner.planned_questions == [MESSAGE]
    assert plan.status == "planned" and plan.plan_type == "education"
    assert plan.normalized_question is None
    assert "credential detail" not in plan.model_dump_json()
    assert request.question == MESSAGE
    assert len(provider.calls) == 1
    assert provider.calls[0].task_input == MESSAGE


@pytest.mark.anyio
async def test_application_lifespan_keeps_production_mapping_registry_empty(monkeypatch):
    from app.main import create_app

    provider = FakeProvider()
    settings = Settings(_env_file=None, ai_enabled=True, ai_provider="fake")
    application = create_app(
        settings=settings,
        provider_factories={"fake": lambda _settings: provider},
    )

    async with application.router.lifespan_context(application):
        bridge = application.state.understanding_bridge
        planner = application.state.assistant_planner
        assert bridge.mapping_validator.mappings == {}
        assert application.state.text_generation_provider is provider
        assert bridge.provider is provider
        assert planner.provider is provider
        assert planner.understanding_bridge is bridge

        bridge_results = []
        real_understand = bridge.understand

        async def record_understand(question):
            result = await real_understand(question)
            bridge_results.append(result)
            return result

        monkeypatch.setattr(bridge, "understand", record_understand)
        planned_questions = []
        real_core = planner._plan_turn_core

        async def record_core(request):
            planned_questions.append(request.question)
            return await real_core(request)

        monkeypatch.setattr(planner, "_plan_turn_core", record_core)
        request = _request()
        plan = await planner.plan_turn(request)

        assert bridge_results[0].status is BridgeStatus.UNCHANGED
        assert bridge_results[0].original_question == MESSAGE
        assert bridge_results[0].normalized_question is None
        assert planned_questions == [MESSAGE]
        assert plan.status == "planned" and plan.plan_type == "education"
        assert plan.normalized_question is None
        assert request.question == MESSAGE
        assert provider.calls == []

    assert application.state.understanding_bridge is None


@pytest.mark.anyio
@pytest.mark.parametrize(
    ("provider_content", "case_name"),
    [
        pytest.param("{malformed provider detail", "malformed_json", id="malformed-json"),
        pytest.param({"provider_detail": "synthetic-secret"}, "missing_question", id="missing-normalized-question"),
        pytest.param({"normalized_question": 123}, "wrong_type", id="non-string-normalized-question"),
        pytest.param(
            {"normalized_question": NORMALIZED, "provider_detail": "synthetic-secret"},
            "extra_field", id="unexpected-additional-field",
        ),
    ],
)
async def test_real_bridge_invalid_provider_outputs_fall_back_to_original(
    provider_content, case_name,
):
    provider = SequenceProvider([provider_content])
    bridge = RecordingBridge(
        provider,
        mapping_validator=ConservativeMappingValidator({MESSAGE: NORMALIZED}),
    )
    planner = RecordingPlanner(provider, enabled=True, understanding_bridge=bridge)
    request = _request()

    plan = await planner.plan_turn(request)

    assert bridge.results[0].status is BridgeStatus.FAILED, case_name
    assert bridge.results[0].reason is BridgeReason.INVALID_OUTPUT, case_name
    assert bridge.results[0].original_question == MESSAGE
    assert bridge.results[0].normalized_question is None
    assert planner.planned_questions == [MESSAGE]
    assert plan.status == "planned" and plan.plan_type == "education"
    serialized = plan.model_dump_json()
    assert "normalized_question" not in serialized
    assert "synthetic-secret" not in serialized
    assert "malformed provider detail" not in serialized
    assert request.question == MESSAGE
    assert len(provider.calls) == 1
    assert provider.calls[0].task_input == MESSAGE


@pytest.mark.anyio
async def test_real_bridge_protected_content_mismatch_falls_back_to_original():
    unsafe_candidate = "الفرق بين مرض السكري من النوع الأول والنوع الثاني؟"
    provider = FakeProvider({"normalized_question": unsafe_candidate})
    bridge = RecordingBridge(
        provider,
        mapping_validator=ConservativeMappingValidator({MESSAGE: unsafe_candidate}),
    )
    planner = RecordingPlanner(provider, enabled=True, understanding_bridge=bridge)
    request = _request()

    plan = await planner.plan_turn(request)

    assert bridge.results[0].status is BridgeStatus.FAILED
    assert bridge.results[0].reason is BridgeReason.PROTECTED_CONTENT_MISMATCH
    assert bridge.results[0].normalized_question is None
    assert planner.planned_questions == [MESSAGE]
    assert plan.status == "planned" and plan.plan_type == "education"
    assert plan.normalized_question is None
    assert unsafe_candidate not in plan.model_dump_json()
    assert request.question == MESSAGE
    assert len(provider.calls) == 1
    assert provider.calls[0].task_input == MESSAGE


@pytest.mark.anyio
@pytest.mark.parametrize("bridge_mode", ["disabled", "missing_provider"])
async def test_disabled_bridge_or_missing_bridge_provider_falls_back_to_original(bridge_mode):
    planning_provider = FakeProvider()
    bridge_provider = FakeProvider({"normalized_question": NORMALIZED})
    validator = ConservativeMappingValidator({MESSAGE: NORMALIZED})
    if bridge_mode == "disabled":
        bridge = RecordingBridge(
            bridge_provider, mapping_validator=validator, enabled=False,
        )
    else:
        bridge = RecordingBridge(None, mapping_validator=validator)
    planner = RecordingPlanner(
        planning_provider, enabled=True, understanding_bridge=bridge,
    )
    request = _request()

    plan = await planner.plan_turn(request)

    assert planner.planned_questions == [MESSAGE]
    assert plan.status == "planned" and plan.plan_type == "education"
    assert plan.normalized_question is None
    assert request.question == MESSAGE
    assert bridge.results[0].status is BridgeStatus.UNCHANGED
    assert bridge_provider.calls == []
    assert planning_provider.calls == []


@pytest.mark.anyio
async def test_personal_latest_reading_question_bypasses_bridge_provider_and_uses_local_plan():
    question = "ما آخر قراءة لضغط الدم الخاصة بي، ومتى تم تسجيلها؟"

    class NeverProvider:
        def __init__(self):
            self.calls = []

        async def generate(self, request):
            self.calls.append(request)
            raise AssertionError("personal question must not invoke Bridge or planner generation")

    provider = NeverProvider()
    bridge = ArabicUnderstandingBridge(
        provider,
        mapping_validator=ConservativeMappingValidator(),
    )
    planner = AssistantPlanner(provider, enabled=True, understanding_bridge=bridge)
    request = AssistantPlanRequest.model_validate({
        "request_id": "123e4567-e89b-42d3-a456-426614174000",
        "question": question,
        "context": {"timezone": "Asia/Aden", "as_of": "2026-11-30"},
    })

    plan = await planner.plan_turn(request)

    assert privacy_eligibility(question).decision is Eligibility.INELIGIBLE
    assert plan.status == "planned" and plan.plan_type == "legacy"
    assert plan.query_type == "latest_reading" and plan.metric == "blood_pressure"
    assert request.question == question
    assert provider.calls == []
