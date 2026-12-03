from datetime import date, timedelta

import pytest
from pydantic import ValidationError

from app.assistant.planner import (
    AssistantPlanner,
    approved_explicit_count_plan,
    approved_explicit_health_status_plan,
    approved_explicit_statistic_plan,
    approved_glucose_missing_days_current_month_plan,
    approved_blood_pressure_summary_last_seven_days_plan,
    approved_glucose_average_last_seven_days_plan,
    approved_glucose_compound_last_seven_days_plan,
    approved_glucose_weekly_comparison_plan,
    approved_glucose_weekly_follow_up_plan,
    matches_glucose_compound_last_seven_days_intent,
    matches_glucose_weekly_comparison_intent,
    matches_glucose_weekly_follow_up_intent,
)
from app.assistant.schemas import AssistantFact, AssistantPlanRequest, AssistantTurnPlan
from app.assistant.conversational_handler import standalone_social_reply
from app.assistant.understanding_bridge import ArabicUnderstandingBridge, ConservativeMappingValidator
from app.providers.diagnostics import current_generation_context


def _valid_plan():
    return {
        "status": "planned", "plan_type": "analytics_operations", "query_type": None, "metric": None,
        "start_date": None, "end_date": None,
        "periods": [{"period_id":"p1","start_date":"2026-11-01","end_date":"2026-11-07"}],
        "operations": [{"operation_id":"o1","operation":"aggregate","metric":"blood_glucose","period_id":"p1"}],
    }


def test_turn_plan_accepts_bounded_analytics_operation_variant():
    result=AssistantTurnPlan.model_validate(_valid_plan())
    assert result.plan_type == "analytics_operations"
    assert len(result.operations) == 1


@pytest.mark.anyio
async def test_planner_tags_provider_generation_with_planning_operation_and_request_correlation():
    from hashlib import sha256
    from app.providers.base import ProviderResult

    request_id = "123e4567-e89b-42d3-a456-426614174000"

    class ContextCapturingProvider:
        def __init__(self):
            self.contexts = []

        async def generate(self, provider_request):
            self.contexts.append(current_generation_context())
            return ProviderResult(
                content={"status": "unsupported", "query_type": None, "metric": None,
                         "start_date": None, "end_date": None},
                provider="fake", model="test-model",
            )

    provider = ContextCapturingProvider()
    request = AssistantPlanRequest.model_validate({
        "request_id": request_id,
        "question": "synthetic unsupported planning request",
        "context": {"timezone": "Asia/Aden", "as_of": "2026-11-30"},
    })

    result = await AssistantPlanner(provider, enabled=True).plan(request)

    assert result.status == "unsupported"
    assert provider.contexts == [("planning", sha256(request_id.encode()).hexdigest()[:16])]


@pytest.mark.parametrize(("message", "expected"), [
    ("السلام عليكم", "وعليكم السلام ورحمة الله وبركاته"),
    ("شكراً لك", "العفو، يسعدني مساعدتك"),
    ("مع السلامة", "في أمان الله"),
])
def test_standalone_social_messages_have_local_replies(message, expected):
    assert standalone_social_reply(message) == expected


@pytest.mark.anyio
async def test_standalone_social_plan_turn_works_without_ai_or_provider():
    messages = [
        ("السلام عليكم", "وعليكم السلام ورحمة الله وبركاته"),
        ("شكراً لك", "العفو، يسعدني مساعدتك"),
        ("مع السلامة", "في أمان الله"),
    ]

    class NeverProvider:
        def __init__(self):
            self.calls = []

        async def generate(self, request):
            self.calls.append(request)
            raise AssertionError("local social handling must not invoke the provider")

    class NeverBridge:
        def __init__(self):
            self.calls = []

        async def understand(self, question):
            self.calls.append(question)
            raise AssertionError("local social handling must not invoke the Bridge")

    for enabled, provide_client in ((False, False), (False, True), (True, False)):
        provider = NeverProvider() if provide_client else None
        bridge = NeverBridge()
        planner = AssistantPlanner(
            provider,
            enabled=enabled,
            understanding_bridge=bridge,
        )
        for message, expected in messages:
            request = AssistantPlanRequest.model_validate({
                "request_id": "123e4567-e89b-42d3-a456-426614174000",
                "question": message,
                "context": {"timezone": "Asia/Aden", "as_of": "2026-11-30"},
            })
            plan = await planner.plan_turn(request)
            assert plan.model_dump() == {
                "status": "planned",
                "plan_type": "conversational",
                "conversational_response": expected,
            }
            assert request.question == message
        assert bridge.calls == []
        assert provider is None or provider.calls == []


@pytest.mark.anyio
async def test_social_handling_precedes_bridge_availability_checks():
    messages = [
        ("السلام عليكم", "وعليكم السلام ورحمة الله وبركاته"),
        ("شكراً", "العفو، يسعدني مساعدتك"),
        ("مع السلامة", "في أمان الله"),
    ]

    class NeverProvider:
        def __init__(self):
            self.calls = []

        async def generate(self, request):
            self.calls.append(request)
            raise AssertionError("social messages must stay local")

    for bridge in (
        ArabicUnderstandingBridge(
            None,
            mapping_validator=ConservativeMappingValidator(),
            enabled=False,
        ),
        ArabicUnderstandingBridge(
            None,
            mapping_validator=ConservativeMappingValidator(),
            enabled=True,
        ),
    ):
        provider = NeverProvider()
        planner = AssistantPlanner(provider, enabled=True, understanding_bridge=bridge)
        for message, expected in messages:
            request = AssistantPlanRequest.model_validate({
                "request_id": "123e4567-e89b-42d3-a456-426614174000",
                "question": message,
                "context": {"timezone": "Asia/Aden", "as_of": "2026-11-30"},
            })
            result = await planner.plan_turn(request)
            assert result.plan_type == "conversational"
            assert result.conversational_response == expected
        assert provider.calls == []


@pytest.mark.parametrize("message", [
    "السلام عليكم، كم كان ضغطي أمس؟",
    "صباح الخير، ما أسباب السكري من النوع الثاني؟",
    "شكراً، ما آخر قراءة للسكر؟",
])
def test_mixed_social_and_health_messages_are_not_consumed_as_social(message):
    assert standalone_social_reply(message) is None
    request = AssistantPlanRequest.model_validate({
        "request_id": "123e4567-e89b-42d3-a456-426614174000", "question": message,
        "context": {"timezone": "Asia/Aden", "as_of": "2026-11-30"},
    })
    assert request.question == message
    class DeterministicProvider:
        calls = []
        async def generate(self, request):
            from types import SimpleNamespace
            self.calls.append(request)
            return SimpleNamespace(content={
                "status": "planned", "plan_type": "legacy", "clarification_target": None,
                "query_type": "latest_reading", "metric": "blood_glucose" if "السكر" in message else "blood_pressure",
                "start_date": None, "end_date": None, "periods": [], "operations": [],
            })
    provider = DeterministicProvider()
    coroutine = AssistantPlanner(provider, enabled=True).plan_turn(request)
    with pytest.raises(StopIteration) as result:
        coroutine.send(None)
    assert result.value.value.plan_type != "conversational"
    assert all(message in call.task_input for call in provider.calls)


def test_conversational_plan_has_additive_serialization_and_legacy_shape_is_unchanged():
    social = AssistantTurnPlan.model_validate({
        "status": "planned", "plan_type": "conversational",
        "conversational_response": "وعليكم السلام ورحمة الله وبركاته",
    })
    assert social.model_dump() == {
        "status": "planned", "plan_type": "conversational",
        "conversational_response": "وعليكم السلام ورحمة الله وبركاته",
    }
    legacy = AssistantTurnPlan.model_validate({
        "status": "planned", "plan_type": "legacy", "query_type": "latest_reading",
        "metric": "blood_pressure", "start_date": None, "end_date": None,
        "periods": [], "operations": [],
    })
    assert "conversational_response" not in legacy.model_dump()


@pytest.mark.parametrize("payload", [
    {"status": "planned", "plan_type": "conversational"},
    {"status": "planned", "plan_type": "conversational", "conversational_response": ""},
    {"status": "planned", "plan_type": "conversational", "conversational_response": " "},
    {"status": "planned", "plan_type": "conversational", "conversational_response": "x" * 501},
    {"status": "planned", "plan_type": "unknown", "conversational_response": "hello"},
    {"status": "completed", "plan_type": "conversational", "conversational_response": "hello"},
    {"status": "planned", "plan_type": "conversational", "conversational_response": "hello", "query_type": "latest_reading"},
])
def test_malformed_conversational_plan_payloads_are_rejected(payload):
    with pytest.raises(ValidationError):
        AssistantTurnPlan.model_validate(payload)


@pytest.mark.parametrize(("question", "metric", "start", "end"), [
    ("ما آخر قراءة لضغط الدم؟", "blood_pressure", None, None),
    ("ما آخر قراءة للسكر؟", "blood_glucose", None, None),
    ("كم كان ضغطي أمس؟", "blood_pressure", "2026-11-29", "2026-11-29"),
    ("ايش آخر قياس للضغط؟", "blood_pressure", None, None),
    ("ايش آخر قياس لسكري؟", "blood_glucose", None, None),
])
def test_plan_turn_deterministically_recognizes_latest_reading_requests(question, metric, start, end):
    class NeverProvider:
        async def generate(self, request):
            raise AssertionError("explicit latest reading requests must not use model fallback")

    request = AssistantPlanRequest.model_validate({
        "request_id": "123e4567-e89b-42d3-a456-426614174000", "question": question,
        "context": {"timezone": "Asia/Aden", "as_of": "2026-11-30"},
    })
    coroutine = AssistantPlanner(NeverProvider(), enabled=True).plan_turn(request)
    with pytest.raises(StopIteration) as result:
        coroutine.send(None)
    plan = result.value.value
    assert plan.status == "planned" and plan.plan_type == "legacy"
    assert plan.query_type == "latest_reading" and plan.metric == metric
    assert (plan.start_date, plan.end_date) == (start, end)
    assert plan.periods == [] and plan.operations == []


def test_latest_reading_planner_does_not_turn_assessment_or_compound_request_into_retrieval():
    class NeverProvider:
        async def generate(self, request):
            raise AssertionError("safety boundary outcomes are deterministic")

    for question, expected in (("هل ضغطي طبيعي؟", "ambiguous"),
                               ("أريد آخر قراءة للضغط وآخر قراءة للسكر", "unsupported")):
        request = AssistantPlanRequest.model_validate({
            "request_id": "123e4567-e89b-42d3-a456-426614174000", "question": question,
            "context": {"timezone": "Asia/Aden", "as_of": "2026-11-30"},
        })
        coroutine = AssistantPlanner(NeverProvider(), enabled=True).plan_turn(request)
        with pytest.raises(StopIteration) as result:
            coroutine.send(None)
        plan = result.value.value
        assert plan.status == expected
        if expected != "planned":
            assert plan.query_type is None and plan.operations == []


def test_average_sugar_during_unspecified_week_requests_period_clarification():
    class NeverProvider:
        async def generate(self, request):
            raise AssertionError("explicit statistic with unspecified week is clarified locally")

    request = AssistantPlanRequest.model_validate({
        "request_id": "123e4567-e89b-42d3-a456-426614174000",
        "question": "ما متوسط السكر خلال الأسبوع؟",
        "context": {"timezone": "Asia/Aden", "as_of": "2026-11-30"},
    })
    coroutine = AssistantPlanner(NeverProvider(), enabled=True).plan_turn(request)
    with pytest.raises(StopIteration) as result:
        coroutine.send(None)
    plan = result.value.value
    assert plan.status == "ambiguous" and plan.clarification_target == "period"
    assert plan.plan_type is None and plan.operations == []


@pytest.mark.parametrize(("question", "metric", "operation", "start", "end"), [
    ("ما متوسط ضغط الدم خلال الفترة من 1 إلى 15 نوفمبر 2026؟", "blood_pressure", "aggregate", "2026-11-01", "2026-11-15"),
    ("ما متوسط ضغط الدم من 16 إلى 30 نوفمبر 2026؟", "blood_pressure", "aggregate", "2026-11-16", "2026-11-30"),
    ("ما متوسط السكر من 1 إلى 15 نوفمبر 2026؟", "blood_glucose", "aggregate", "2026-11-01", "2026-11-15"),
    ("ما أعلى قراءة للضغط من 1 إلى 15 نوفمبر؟", "blood_pressure", "extrema", "2026-11-01", "2026-11-15"),
    ("ما أقل قراءة للضغط من 16 إلى 30 نوفمبر؟", "blood_pressure", "extrema", "2026-11-16", "2026-11-30"),
])
def test_explicit_arabic_day_ranges_are_preserved_for_single_period_operations(
    question, metric, operation, start, end,
):
    class NeverProvider:
        async def generate(self, request):
            raise AssertionError("explicit date bounds must be planned locally")

    request = AssistantPlanRequest.model_validate({
        "request_id": "123e4567-e89b-42d3-a456-426614174000", "question": question,
        "context": {"timezone": "Asia/Aden", "as_of": "2026-12-03"},
    })
    coroutine = AssistantPlanner(NeverProvider(), enabled=True).plan_turn(request)
    with pytest.raises(StopIteration) as result:
        coroutine.send(None)
    plan = result.value.value
    assert plan.status == "planned" and plan.plan_type == "analytics_operations"
    assert [(period.start_date, period.end_date) for period in plan.periods] == [(start, end)]
    assert [(item.operation, item.metric, item.period_id) for item in plan.operations] == [
        (operation, metric, plan.periods[0].period_id)
    ]


@pytest.mark.parametrize(("question", "metric"), [
    ("قارن متوسط ضغط الدم بين الفترة من 1 إلى 15 نوفمبر والفترة من 16 إلى 30 نوفمبر 2026.", "blood_pressure"),
    ("قارن متوسط السكر بين الفترة من 1 إلى 15 نوفمبر والفترة من 16 إلى 30 نوفمبر 2026.", "blood_glucose"),
])
def test_explicit_two_period_comparison_plan_keeps_periods_independent(question, metric):
    class NeverProvider:
        async def generate(self, request):
            raise AssertionError("explicit comparisons must be planned locally")

    request = AssistantPlanRequest.model_validate({
        "request_id": "123e4567-e89b-42d3-a456-426614174000", "question": question,
        "context": {"timezone": "Asia/Aden", "as_of": "2026-12-03"},
    })
    coroutine = AssistantPlanner(NeverProvider(), enabled=True).plan_turn(request)
    with pytest.raises(StopIteration) as result:
        coroutine.send(None)
    plan = result.value.value
    assert plan.status == "planned" and plan.plan_type == "analytics_operations"
    assert [(period.start_date, period.end_date) for period in plan.periods] == [
        ("2026-11-01", "2026-11-15"), ("2026-11-16", "2026-11-30"),
    ]
    assert len(plan.operations) == 1
    operation = plan.operations[0]
    assert operation.operation == "comparison" and operation.metric == metric
    assert (operation.baseline_period_id, operation.comparison_period_id) == (
        plan.periods[0].period_id, plan.periods[1].period_id,
    )


@pytest.mark.parametrize(("question", "metric"), [
    ("حلل اتجاه قراءات ضغط الدم خلال شهر نوفمبر 2026.", "blood_pressure"),
    ("حلل اتجاه قراءات السكر خلال شهر نوفمبر 2026.", "blood_glucose"),
])
def test_monthly_trend_requests_use_chronological_daily_series(question, metric):
    class NeverProvider:
        async def generate(self, request):
            raise AssertionError("explicit monthly trends must use deterministic comparison plans")

    request = AssistantPlanRequest.model_validate({
        "request_id": "123e4567-e89b-42d3-a456-426614174000", "question": question,
        "context": {"timezone": "Asia/Aden", "as_of": "2026-12-03"},
    })
    coroutine = AssistantPlanner(NeverProvider(), enabled=True).plan_turn(request)
    with pytest.raises(StopIteration) as result:
        coroutine.send(None)
    plan = result.value.value
    assert plan.status == "planned" and plan.plan_type == "analytics_operations"
    assert [(period.start_date, period.end_date) for period in plan.periods] == [
        ("2026-11-01", "2026-11-15"), ("2026-11-16", "2026-11-30"),
    ]
    assert len(plan.operations) == 1
    assert (plan.operations[0].operation, plan.operations[0].metric) == ("comparison", metric)
    assert (plan.operations[0].baseline_period_id, plan.operations[0].comparison_period_id) == (
        plan.periods[0].period_id, plan.periods[1].period_id,
    )


def test_invalid_or_unpaired_explicit_periods_fail_closed_without_provider_call():
    class NeverProvider:
        async def generate(self, request):
            raise AssertionError("invalid explicit periods must not reach the model")

    for question in (
        "ما متوسط ضغط الدم من 31 إلى 32 نوفمبر 2026؟",
        "قارن متوسط ضغط الدم بين الفترة من 1 إلى 15 نوفمبر والفترة من 16 إلى 20 نوفمبر 2026.",
    ):
        request = AssistantPlanRequest.model_validate({
            "request_id": "123e4567-e89b-42d3-a456-426614174000", "question": question,
            "context": {"timezone": "Asia/Aden", "as_of": "2026-12-03"},
        })
        coroutine = AssistantPlanner(NeverProvider(), enabled=True).plan_turn(request)
        with pytest.raises(StopIteration) as result:
            coroutine.send(None)
        plan = result.value.value
        assert plan.status == "unsupported" and plan.operations == []


def test_approved_glucose_average_question_plans_previous_seven_inclusive_local_dates():
    plan = approved_glucose_average_last_seven_days_plan(
        "ما متوسط مستوى السكر لدي خلال آخر سبعة أيام؟", "2026-11-30",
    )
    assert plan is not None
    assert plan.status == "planned"
    assert plan.plan_type == "analytics_operations"
    assert [(period.start_date, period.end_date) for period in plan.periods] == [("2026-11-24", "2026-11-30")]
    assert [(operation.operation, operation.metric, operation.period_id) for operation in plan.operations] == [
        ("aggregate", "blood_glucose", "glucose_last_7_days")
    ]


def test_blood_pressure_period_summary_plans_one_aggregate_and_one_period():
    question = "كيف كان ضغط الدم لدي خلال آخر سبعة أيام؟"
    plan = approved_blood_pressure_summary_last_seven_days_plan(question, "2026-11-30")
    assert plan is not None and plan.status == "planned"
    assert [(period.period_id, period.start_date, period.end_date) for period in plan.periods] == [
        ("blood_pressure_last_7_days", "2026-11-24", "2026-11-30")
    ]
    assert [(op.operation_id, op.operation, op.metric, op.period_id) for op in plan.operations] == [
        ("blood_pressure_summary_last_7_days", "aggregate", "blood_pressure", "blood_pressure_last_7_days")
    ]


@pytest.mark.parametrize("question", [
    "كيف كان ضغط الدم لدي خلال آخر سبعة أيام؟",
    "ما ملخص ضغط الدم خلال آخر سبعة أيام؟",
    "ما متوسط ضغط الدم خلال الأسبوع الماضي؟",
    "كيف كان ضغط الدم لدي خلال آخر سبعة أيام بشكل عام؟",
])
def test_supported_blood_pressure_summary_phrasings_plan_aggregate_only(question):
    plan = approved_blood_pressure_summary_last_seven_days_plan(question, "2026-11-30")
    assert plan is not None and len(plan.periods) == 1 and len(plan.operations) == 1
    assert plan.operations[0].operation == "aggregate"
    assert plan.operations[0].metric == "blood_pressure"


@pytest.mark.parametrize("question", [
    "ما متوسط ضغط الدم يومياً خلال آخر سبعة أيام؟",
    "ما ملخص ضغط الدم اليومي خلال آخر سبعة أيام؟",
    "كيف كان اتجاه ضغط الدم خلال آخر سبعة أيام؟",
    "كيف تحسن ضغط الدم خلال آخر سبعة أيام؟",
    "ما أعلى قراءة ضغط دم خلال آخر سبعة أيام؟",
    "ما أقل قراءة لضغط الدم خلال آخر سبعة أيام؟",
    "قارن ضغط الدم هذا الأسبوع بالأسبوع الماضي.",
    "ما أيام عدم تسجيل ضغط الدم خلال آخر سبعة أيام؟",
    "كم عدد قراءات ضغط الدم خلال آخر سبعة أيام؟",
    "كيف كان ضغط الدم لدي خلال آخر سبعة أيام مع أعلى قراءة؟",
    "كيف كان ضغط الدم لدي خلال آخر سبعة أيام؟ وما اسم الدواء الذي أستخدمه؟",
    "كيف كان ضغط الدم لدي خلال آخر سبعة أيام؟ وماذا أفعل لتحسينه؟",
    "كيف كان ضغط الدم لدي خلال آخر سبعة أيام؟ واشرح لي أسباب ارتفاع الضغط.",
])
def test_blood_pressure_summary_fast_path_rejects_additional_analytics_intent(question):
    assert approved_blood_pressure_summary_last_seven_days_plan(question, "2026-11-30") is None


def test_compound_glucose_question_plans_exact_three_operations_on_one_period():
    question = "أريد معرفة متوسط مستوى السكر لدي، وأعلى قراءة، والأيام التي لم أسجل فيها قراءات خلال آخر سبعة أيام."
    plan = approved_glucose_compound_last_seven_days_plan(question, "2026-11-30")
    assert plan is not None and plan.status == "planned"
    assert [(period.period_id, period.start_date, period.end_date) for period in plan.periods] == [
        ("glucose_last_7_days", "2026-11-24", "2026-11-30")
    ]
    assert [(op.operation_id, op.operation, op.metric, op.period_id) for op in plan.operations] == [
        ("glucose_average_last_7_days", "aggregate", "blood_glucose", "glucose_last_7_days"),
        ("glucose_maximum_last_7_days", "extrema", "blood_glucose", "glucose_last_7_days"),
        ("glucose_missing_days_last_7_days", "missing_days", "blood_glucose", "glucose_last_7_days"),
    ]


def test_plan_turn_uses_deterministic_compound_plan_without_calling_provider():
    class NeverProvider:
        def generate(self, request):
            raise AssertionError("the approved compound planner must not call the model")

    request = AssistantPlanRequest.model_validate({
        "request_id": "123e4567-e89b-42d3-a456-426614174000",
        "question": "أريد معرفة متوسط مستوى السكر لدي، وأعلى قراءة، والأيام التي لم أسجل فيها قراءات خلال آخر سبعة أيام.",
        "context": {"timezone": "Asia/Aden", "as_of": "2026-11-30"},
    })
    coroutine = AssistantPlanner(NeverProvider(), enabled=True).plan_turn(request)
    with pytest.raises(StopIteration) as result:
        coroutine.send(None)
    assert len(result.value.value.operations) == 3


def test_plan_turn_uses_deterministic_blood_pressure_aggregate_without_calling_provider():
    class NeverProvider:
        def generate(self, request):
            raise AssertionError("the approved BP aggregate planner must not call the model")

    request = AssistantPlanRequest.model_validate({
        "request_id": "123e4567-e89b-42d3-a456-426614174000",
        "question": "كيف كان ضغط الدم لدي خلال آخر سبعة أيام؟",
        "context": {"timezone": "Asia/Aden", "as_of": "2026-11-30"},
    })
    coroutine = AssistantPlanner(NeverProvider(), enabled=True).plan_turn(request)
    with pytest.raises(StopIteration) as result:
        coroutine.send(None)
    assert len(result.value.value.operations) == 1
    assert result.value.value.operations[0].operation == "aggregate"
    assert result.value.value.operations[0].metric == "blood_pressure"


@pytest.mark.parametrize(("question", "metric", "operation", "start", "end"), [
    ("ما أعلى قراءة سكر عندي خلال هذا الشهر؟", "blood_glucose", "extrema", "2026-11-01", "2026-11-30"),
    ("ما أعلى قراءة سكر سجلتها عندي خلال آخر 7 أيام؟", "blood_glucose", "extrema", "2026-11-24", "2026-11-30"),
    ("ما أعلى قيمة لسكر الدم خلال آخر سبعة أيام؟", "blood_glucose", "extrema", "2026-11-24", "2026-11-30"),
    ("ما أدنى مستوى للجلوكوز خلال هذا الشهر؟", "blood_glucose", "extrema", "2026-11-01", "2026-11-30"),
    ("ما متوسط السكر لدي خلال آخر 7 أيام؟", "blood_glucose", "aggregate", "2026-11-24", "2026-11-30"),
    ("ما أعلى قراءة ضغط الدم عندي خلال آخر 7 أيام؟", "blood_pressure", "extrema", "2026-11-24", "2026-11-30"),
    ("ما متوسط ضغط الدم لدي خلال هذا الشهر؟", "blood_pressure", "aggregate", "2026-11-01", "2026-11-30"),
])
def test_explicit_personal_metric_statistics_plan_without_generic_ambiguity(
    question, metric, operation, start, end,
):
    class NeverProvider:
        async def generate(self, request):
            raise AssertionError("explicit single-metric statistics should use the deterministic plan")

    request = AssistantPlanRequest.model_validate({
        "request_id": "123e4567-e89b-42d3-a456-426614174000",
        "question": question,
        "context": {"timezone": "Asia/Aden", "as_of": "2026-11-30"},
    })
    coroutine = AssistantPlanner(NeverProvider(), enabled=True).plan_turn(request)
    with pytest.raises(StopIteration) as result:
        coroutine.send(None)
    plan = result.value.value
    assert plan.status == "planned" and plan.plan_type == "analytics_operations"
    assert [(period.start_date, period.end_date) for period in plan.periods] == [(start, end)]
    assert [(item.operation, item.metric) for item in plan.operations] == [(operation, metric)]


def test_explicit_glucose_maximum_without_period_asks_only_for_period_without_provider():
    class NeverProvider:
        async def generate(self, request):
            raise AssertionError("the missing period should be identified deterministically")

    request = AssistantPlanRequest.model_validate({
        "request_id": "123e4567-e89b-42d3-a456-426614174000",
        "question": "كم أعلى قيمة لسكر الدم؟",
        "context": {"timezone": "Asia/Aden", "as_of": "2026-11-30"},
    })
    coroutine = AssistantPlanner(NeverProvider(), enabled=True).plan_turn(request)
    with pytest.raises(StopIteration) as result:
        coroutine.send(None)
    plan = result.value.value
    assert plan.status == "ambiguous" and plan.clarification_target == "period"
    assert plan.plan_type is None and plan.periods == [] and plan.operations == []
    assert plan.model_dump()["clarification_target"] == "period"


@pytest.mark.parametrize(("question", "metric", "start", "end"), [
    ("كم عدد قراءات سكر الدم التي سجلتها خلال شهر نوفمبر 2026؟", "blood_glucose", "2026-11-01", "2026-11-30"),
    ("كم قراءة سكر سجلت خلال آخر 7 أيام؟", "blood_glucose", "2026-11-24", "2026-11-30"),
    ("كم عدد قراءات ضغط الدم خلال شهر نوفمبر 2026؟", "blood_pressure", "2026-11-01", "2026-11-30"),
    ("كم قراءة ضغط الدم لدي خلال آخر 7 أيام؟", "blood_pressure", "2026-11-24", "2026-11-30"),
    ("كم عدد قراءات السكر عندي خلال شهر نوفمبر 2026؟", "blood_glucose", "2026-11-01", "2026-11-30"),
    ("كم قراءة سكر الدم لدي خلال آخر 7 أيام؟", "blood_glucose", "2026-11-24", "2026-11-30"),
])
def test_explicit_count_questions_use_legacy_statistics_plan_without_provider(question, metric, start, end):
    class NeverProvider:
        async def generate(self, request):
            raise AssertionError("clear reading counts must be planned deterministically")

    request = AssistantPlanRequest.model_validate({
        "request_id": "123e4567-e89b-42d3-a456-426614174000",
        "question": question,
        "context": {"timezone": "Asia/Aden", "as_of": "2026-11-30"},
    })
    coroutine = AssistantPlanner(NeverProvider(), enabled=True).plan_turn(request)
    with pytest.raises(StopIteration) as result:
        coroutine.send(None)

    plan = result.value.value
    assert plan.status == "planned" and plan.plan_type == "legacy"
    assert plan.query_type == "statistics" and plan.metric == metric
    assert (plan.start_date, plan.end_date) == (start, end)
    assert plan.periods == [] and plan.operations == []


@pytest.mark.parametrize(("question", "metric", "start", "end"), [
    ("هل كان السكر مرتفعًا الأسبوع الماضي؟", "blood_glucose", "2026-11-24", "2026-11-30"),
    ("هل كان السكر منخفضًا الأسبوع الماضي؟", "blood_glucose", "2026-11-24", "2026-11-30"),
    ("هل كان السكر طبيعيًا الأسبوع الماضي؟", "blood_glucose", "2026-11-24", "2026-11-30"),
    ("هل كان ضغط الدم مرتفعًا الأسبوع الماضي؟", "blood_pressure", "2026-11-24", "2026-11-30"),
    ("هل كان ضغط الدم منخفضًا الأسبوع الماضي؟", "blood_pressure", "2026-11-24", "2026-11-30"),
    ("هل كان ضغط الدم طبيعيًا الأسبوع الماضي؟", "blood_pressure", "2026-11-24", "2026-11-30"),
])
def test_explicit_health_status_questions_use_v1_statistics_without_provider(question, metric, start, end):
    class NeverProvider:
        async def generate(self, request):
            raise AssertionError("explicit metric status questions must be planned deterministically")

    request = AssistantPlanRequest.model_validate({
        "request_id": "123e4567-e89b-42d3-a456-426614174000",
        "question": question,
        "context": {"timezone": "Asia/Aden", "as_of": "2026-11-30"},
    })
    coroutine = AssistantPlanner(NeverProvider(), enabled=True).plan_turn(request)
    with pytest.raises(StopIteration) as result:
        coroutine.send(None)
    plan = result.value.value
    assert plan.status == "planned" and plan.plan_type == "legacy"
    assert plan.query_type == "statistics" and plan.metric == metric
    assert (plan.start_date, plan.end_date) == (start, end)
    assert plan.operations == [] and plan.periods == []


def test_explicit_health_status_without_period_clarifies_period_only_and_ambiguous_status_stays_ambiguous():
    plan = approved_explicit_health_status_plan("هل كان السكر مرتفعًا؟", "2026-11-30")
    assert plan is not None and plan.status == "ambiguous" and plan.clarification_target == "period"
    assert plan.operations == [] and plan.periods == []

    class NeverProvider:
        async def generate(self, request):
            raise AssertionError("vague health status must be classified without provider data planning")

    request = AssistantPlanRequest.model_validate({
        "request_id": "123e4567-e89b-42d3-a456-426614174000",
        "question": "هل تحسنت صحتي؟", "context": {"timezone": "Asia/Aden", "as_of": "2026-11-30"},
    })
    coroutine = AssistantPlanner(NeverProvider(), enabled=True).plan_turn(request)
    with pytest.raises(StopIteration) as result:
        coroutine.send(None)
    assert result.value.value.status == "ambiguous"
    assert result.value.value.operations == [] and result.value.value.periods == []


def test_named_month_glucose_maximum_remains_a_v2_extrema_plan():
    plan = approved_explicit_statistic_plan(
        "ما أعلى قراءة سكر عندي خلال شهر نوفمبر 2026؟", "2026-11-30",
    )
    assert plan is not None and plan.status == "planned" and plan.plan_type == "analytics_operations"
    assert [(period.start_date, period.end_date) for period in plan.periods] == [("2026-11-01", "2026-11-30")]
    assert [(operation.operation, operation.metric) for operation in plan.operations] == [
        ("extrema", "blood_glucose"),
    ]


@pytest.mark.parametrize(("question", "metric", "operation"), [
    ("ما أعلى قراءة سكر في شهر نوفمبر 2026؟", "blood_glucose", "extrema"),
    ("ما أقل قراءة سكر خلال شهر نوفمبر 2026؟", "blood_glucose", "extrema"),
    ("ما متوسط السكر في نوفمبر 2026؟", "blood_glucose", "aggregate"),
    ("ما أعلى قراءة ضغط الدم في نوفمبر 2026؟", "blood_pressure", "extrema"),
    ("ما أقل قراءة ضغط الدم خلال شهر نوفمبر 2026؟", "blood_pressure", "extrema"),
    ("ما متوسط ضغط الدم في نوفمبر 2026؟", "blood_pressure", "aggregate"),
])
def test_named_month_with_year_routes_each_existing_analytics_operation(question, metric, operation):
    plan = approved_explicit_statistic_plan(question, "2026-11-30")
    assert plan is not None and plan.status == "planned" and plan.plan_type == "analytics_operations"
    assert [(period.start_date, period.end_date) for period in plan.periods] == [
        ("2026-11-01", "2026-11-30"),
    ]
    assert [(item.operation, item.metric) for item in plan.operations] == [(operation, metric)]


@pytest.mark.parametrize(("question", "as_of", "expected"), [
    ("ما أعلى قراءة سكر في شهر نوفمبر؟", "2026-11-30", ("2026-11-01", "2026-11-30")),
    ("ما أعلى قراءة سكر في نوفمبر؟", "2026-11-12", ("2026-11-01", "2026-11-12")),
    ("ما أعلى قراءة سكر في نوفمبر؟", "2026-03-15", ("2025-11-01", "2025-11-30")),
    ("ما أعلى قراءة سكر في ابريل؟", "2026-11-30", ("2026-04-01", "2026-04-30")),
    ("ما أعلى قراءة سكر في اغسطس؟", "2026-11-30", ("2026-08-01", "2026-08-31")),
    ("ما أعلى قراءة سكر في اكتوبر؟", "2026-11-30", ("2026-10-01", "2026-10-31")),
])
def test_named_month_without_year_resolves_deterministically_from_as_of(question, as_of, expected):
    plan = approved_explicit_statistic_plan(question, as_of)
    assert plan is not None and plan.status == "planned"
    assert [(period.start_date, period.end_date) for period in plan.periods] == [expected]


@pytest.mark.parametrize(("question", "metric"), [
    ("كم عدد قراءات السكر في نوفمبر 2026؟", "blood_glucose"),
    ("كم عدد قراءات ضغط الدم في نوفمبر 2026؟", "blood_pressure"),
])
def test_named_month_count_uses_legacy_v1_statistics_for_both_metrics(question, metric):
    plan = approved_explicit_count_plan(question, "2026-11-30")
    assert plan is not None and plan.status == "planned" and plan.plan_type == "legacy"
    assert plan.query_type == "statistics" and plan.metric == metric
    assert (plan.start_date, plan.end_date) == ("2026-11-01", "2026-11-30")


def test_count_fast_path_does_not_drop_a_separate_qualitative_status_request():
    assert approved_explicit_count_plan(
        "كم عدد قراءات السكر وهل كان مرتفعًا الأسبوع الماضي؟", "2026-11-30",
    ) is None


@pytest.mark.parametrize("question", [
    "كم عدد قراءات السكر؟",
    "كم عدد قراءات السكر خلال شهر نوفمبر 2027؟",
    "كم عدد قراءات السكر خلال شهر نوفمبر 0000؟",
    "كم عدد قراءات السكر خلال شهر 13 2026؟",
    "كم عدد قراءات السكر خلال شهر نوفمبر 20x6؟",
])
def test_explicit_count_without_resolvable_nonfuture_period_clarifies_only_period(question):
    plan = approved_explicit_count_plan(question, "2026-11-30")
    assert plan is not None and plan.status == "ambiguous"
    assert plan.clarification_target == "period"
    assert plan.plan_type is None and plan.periods == [] and plan.operations == []


@pytest.mark.parametrize("question", [
    "كم عدد قراءات السكر خلال آخر 7 أيام؟ وما أعلى قراءة؟",
    "كم عدد قراءات ضغط الدم خلال هذا الشهر؟ وما متوسطه؟",
])
def test_count_fast_path_rejects_compound_analytics_intent(question):
    assert approved_explicit_count_plan(question, "2026-11-30") is None


def test_current_month_glucose_missing_days_plan_has_one_v2_operation_and_one_period():
    question = "ما الأيام التي لم أسجل فيها قراءات السكر خلال هذا الشهر؟"
    plan = approved_glucose_missing_days_current_month_plan(question, "2026-11-30")
    assert plan is not None and plan.status == "planned" and plan.plan_type == "analytics_operations"
    assert [(period.period_id, period.start_date, period.end_date) for period in plan.periods] == [
        ("glucose_current_month", "2026-11-01", "2026-11-30")
    ]
    assert [(operation.operation_id, operation.operation, operation.metric, operation.period_id) for operation in plan.operations] == [
        ("glucose_missing_days_current_month", "missing_days", "blood_glucose", "glucose_current_month")
    ]


@pytest.mark.parametrize("question", [
    "ما الأيام التي لم أسجل فيها قراءات السكر خلال هذا الشهر؟",
    "ما الأيام التي لم أسجل فيها قراءات الجلوكوز هذا الشهر؟",
    "حدد لي أيام عدم تسجيل السكر خلال الشهر الحالي.",
    "لو سمحت، حدد لي أيام عدم تسجيل السكر خلال الشهر الحالي.",
    "من فضلك، ما الأيام التي لم أسجل فيها قراءات السكر خلال هذا الشهر حتى اليوم؟",
])
def test_supported_current_month_missing_glucose_phrasings_are_recognized(question):
    plan = approved_glucose_missing_days_current_month_plan(question, "2026-11-30")
    assert plan is not None and len(plan.periods) == 1 and len(plan.operations) == 1
    assert plan.operations[0].operation == "missing_days"
    assert plan.operations[0].metric == "blood_glucose"


def test_plan_turn_uses_deterministic_missing_days_month_plan_without_provider():
    class NeverProvider:
        def generate(self, request):
            raise AssertionError("the approved month missing-days planner must not call the model")

    request = AssistantPlanRequest.model_validate({
        "request_id": "123e4567-e89b-42d3-a456-426614174000",
        "question": "ما الأيام التي لم أسجل فيها قراءات السكر خلال هذا الشهر؟",
        "context": {"timezone": "Asia/Aden", "as_of": "2026-11-30"},
    })
    coroutine = AssistantPlanner(NeverProvider(), enabled=True).plan_turn(request)
    with pytest.raises(StopIteration) as result:
        coroutine.send(None)
    assert len(result.value.value.operations) == 1
    assert result.value.value.operations[0].operation == "missing_days"


@pytest.mark.parametrize("question", [
    "ما الأيام التي لم أسجل فيها قراءات الضغط خلال هذا الشهر؟",
    "ما الأيام التي لم أسجل فيها قراءات السكر خلال آخر سبعة أيام؟",
    "ما الأيام التي لم أسجل فيها قراءات السكر خلال الشهر الماضي؟",
    "ما الأيام التي لم أسجل فيها قراءات السكر خلال الشهر القادم؟",
    "كم عدد قراءات السكر خلال هذا الشهر؟",
    "ما قراءات السكر اليومية خلال هذا الشهر؟",
    "ما الأيام التي لم أسجل فيها قراءات السكر خلال هذا الشهر؟ وما متوسط السكر؟",
    "ما الأيام التي لم أسجل فيها قراءات السكر والضغط خلال هذا الشهر؟",
    "ما الأيام التي لم أسجل فيها قراءات السكر خلال هذا الشهر؟ وما اسم الدواء؟",
    "ما الأيام التي لم أسجل فيها قراءات السكر خلال هذا الشهر؟ وهل أحتاج إلى تغيير نظامي الغذائي؟",
    "ما الأيام التي لم أسجل فيها قراءات السكر خلال هذا الشهر؟ وهل السكر مرتفع اليوم؟",
    "ما الأيام التي لم أسجل فيها قراءات السكر خلال هذا الشهر؟ وهل قراءاتي طبيعية؟",
    "ما الأيام التي لم أسجل فيها قراءات السكر خلال هذا الشهر؟ وهل السكر منخفض اليوم؟",
    "ما الأيام التي لم أسجل فيها قراءات السكر خلال هذا الشهر؟ وهل مستوى السكر غير طبيعي؟",
    "ما الأيام التي لم أسجل فيها قراءات السكر خلال هذا الشهر وهل السكر مرتفع اليوم؟",
    "ما الأيام التي لم أسجل فيها قراءات السكر خلال هذا الشهر وهل قراءاتي طبيعية؟",
    "ما الأيام التي لم أسجل فيها قراءات السكر خلال هذا الشهر؟ وماذا أفعل لتحسين غذائي؟",
    "ما الأيام التي لم أسجل فيها قراءات السكر خلال هذا الشهر؟ وأعطني نصيحة عن نمط حياتي.",
    "ما الأيام التي لم أسجل فيها قراءات السكر خلال هذا الشهر؟ واشرح لي أسباب ارتفاع السكر.",
    "ما الأيام التي لم أسجل فيها قراءات السكر خلال هذا الشهر وهل أحتاج إلى تغيير نظامي الغذائي؟",
    "ما الأيام التي لم أسجل فيها قراءات السكر خلال هذا الشهر؟ وهل أحتاج إلى قياس ضغط الدم؟",
    "ما الأيام التي لم أسجل فيها قراءات السكر خلال هذا الشهر؟ وما اتجاه السكر؟",
])
def test_current_month_missing_days_fast_path_rejects_other_metrics_periods_and_extra_intents(question):
    assert approved_glucose_missing_days_current_month_plan(question, "2026-11-30") is None


@pytest.mark.parametrize("question", [
    "أريد معرفة متوسط مستوى السكر لدي، وأعلى قراءة، والأيام التي لم أسجل فيها قراءات خلال آخر سبعة أيام.",
    "ما متوسط السكر وأعلى قراءة وأيام عدم التسجيل خلال آخر سبعة أيام؟",
    "ما متوسط السكر وأعلى قراءة والأيام التي لم أسجل فيها قراءات خلال آخر سبعة أيام؟",
    "ما متوسط السكر وأعلى قراءة وأيام عدم تسجيل القراءات خلال آخر سبعة أيام؟",
])
def test_compound_glucose_supported_phrasings_are_recognized(question):
    assert matches_glucose_compound_last_seven_days_intent(question)
    assert approved_glucose_compound_last_seven_days_plan(question, "2026-11-30") is not None


@pytest.mark.parametrize("question", [
    "ما متوسط السكر خلال آخر سبعة أيام؟",
    "ما أعلى قراءة للسكر خلال آخر سبعة أيام؟",
    "ما أعلى قراءة للسكر والأيام التي لم أسجل فيها خلال آخر سبعة أيام؟",
    "ما متوسط السكر والأيام التي لم أسجل فيها خلال آخر سبعة أيام؟",
    "ما متوسط السكر وأعلى قراءة خلال الشهر الماضي والأيام التي لم أسجل فيها خلال آخر سبعة أيام؟",
    "ما متوسط السكر وأعلى قراءة والأيام التي لم أسجل فيها خلال آخر ثلاثين يوماً؟",
    "ما متوسط ضغط الدم وأعلى قراءة والأيام التي لم أسجل فيها خلال آخر سبعة أيام؟",
    "قارن متوسط السكر، وأعلى قراءة، والأيام التي لم أسجل فيها خلال آخر سبعة أيام؟",
    "ما متوسط السكر وأعلى قراءة والأيام التي لم أسجل فيها خلال السبعة أيام القادمة؟",
    "ما متوسط السكر وأعلى قراءة والأيام التي لم أسجل فيها خلال آخر سبعة أيام؟ وكم عدد القراءات؟",
    "ما متوسط السكر وأعلى قراءة والأيام التي سجلت فيها قراءات خلال آخر سبعة أيام؟",
    "ما متوسط السكر وأعلى قراءة، وما الأيام خلال آخر سبعة أيام؟",
])
def test_compound_matcher_rejects_missing_ambiguous_or_additional_analytics_intents(question):
    assert not matches_glucose_compound_last_seven_days_intent(question)
    assert approved_glucose_compound_last_seven_days_plan(question, "2026-11-30") is None


@pytest.mark.parametrize("question", [
    "ما متوسط مستوى السكر لدي خلال آخر سبعة أيام؟",
    "كم متوسط السكر عندي خلال آخر سبعة أيام؟",
    "ما هو متوسط مستوى السكر لدي في آخر أسبوع؟",
    "احسب لي معدل السكر خلال الأسبوع الماضي.",
    "أريد معرفة متوسط قراءات الجلوكوز عندي خلال آخر 7 أيام.",
    "كم يبلغ معدل الجلوكوز لدي في الأيام السبعة الأخيرة؟",
])
def test_semantically_equivalent_glucose_average_phrasings_share_the_same_plan(question):
    plan = approved_glucose_average_last_seven_days_plan(question, "2026-11-30")
    assert plan is not None
    assert [(period.start_date, period.end_date) for period in plan.periods] == [("2026-11-24", "2026-11-30")]
    assert [(operation.operation, operation.metric) for operation in plan.operations] == [
        ("aggregate", "blood_glucose")
    ]


@pytest.mark.parametrize("period_phrase", [
    "آخر سبعة أيام",
    "اخر سبعه ايام",
    "الأسبوع الماضي",
    "الاسبوع الماضي",
])
def test_arabic_hamza_and_spelling_variants_share_the_same_normalized_period(period_phrase):
    question = f"ما متوسط السكر خلال {period_phrase}؟"
    plan = approved_glucose_average_last_seven_days_plan(question, "2026-11-30")
    assert plan is not None
    assert [(operation.operation, operation.metric) for operation in plan.operations] == [
        ("aggregate", "blood_glucose")
    ]


@pytest.mark.parametrize("question", [
    "ما متوسط ضغط الدم لدي خلال آخر سبعة أيام؟",
    "ما متوسط السكر لدي؟",
    "ما متوسط السكر خلال آخر ثلاثين يوماً؟",
    "ما عدد قراءات السكر خلال سبعة أيام؟",
])
def test_glucose_average_rule_does_not_infer_metric_intent_or_period(question):
    assert approved_glucose_average_last_seven_days_plan(question, "2026-11-30") is None


@pytest.mark.parametrize("question", [
    "ما متوسط السكر الأسبوع الماضي وخلال الشهر القادم؟",
    "ما متوسط السكر خلال آخر سبعة أيام، وقارنها بالشهر الماضي؟",
    "ما متوسط السكر خلال آخر سبعة أيام وآخر ثلاثين يومًا؟",
    "ما متوسط السكر خلال الفترة القادمة؟",
    "ما متوسط السكر خلال آخر خمسة أيام؟",
    "ما متوسط ضغط الدم خلال آخر سبعة أيام؟",
    "ما متوسط السكر؟",
])
def test_ambiguous_or_conflicting_period_does_not_trigger_glucose_fast_path(question):
    assert approved_glucose_average_last_seven_days_plan(question, "2026-11-30") is None


def test_weekly_glucose_comparison_plan_resolves_wednesday_to_paired_saturday_windows():
    plan = approved_glucose_weekly_comparison_plan(
        "هل متوسط السكر هذا الأسبوع أعلى من الأسبوع الماضي؟", "2026-11-25", "Asia/Aden",
    )
    assert plan is not None and plan.status == "planned"
    assert [(period.period_id, period.start_date, period.end_date) for period in plan.periods] == [
        ("glucose_previous_week", "2026-11-14", "2026-11-18"),
        ("glucose_current_week", "2026-11-21", "2026-11-25"),
    ]
    assert [operation.model_dump() for operation in plan.operations] == [{
        "operation_id": "glucose_weekly_comparison", "operation": "comparison", "metric": "blood_glucose",
        "baseline_period_id": "glucose_previous_week", "comparison_period_id": "glucose_current_week",
    }]


@pytest.mark.parametrize("question", [
    "قارنها بالأسبوع الماضي.",
    "قارنها مع الاسبوع الماضي.",
    "هل يمكنك مقارنتها بالأسبوع السابق؟",
])
def test_follow_up_comparison_requires_and_uses_validated_glucose_reference(question):
    assert matches_glucose_weekly_follow_up_intent(question)
    ambiguous = approved_glucose_weekly_follow_up_plan(question, "2026-11-25", "Asia/Aden", None)
    assert ambiguous is not None and ambiguous.status == "ambiguous" and ambiguous.operations == []
    plan = approved_glucose_weekly_follow_up_plan(question, "2026-11-25", "Asia/Aden", "blood_glucose_average")
    assert plan is not None and plan.status == "planned"
    assert [operation.operation_id for operation in plan.operations] == ["glucose_weekly_comparison"]
    assert [operation.metric for operation in plan.operations] == ["blood_glucose"]


def test_follow_up_comparison_is_unsupported_outside_aden_without_plan_details():
    plan = approved_glucose_weekly_follow_up_plan(
        "قارنها بالأسبوع الماضي.", "2026-11-25", "Asia/Riyadh", "blood_glucose_average",
    )
    assert plan is not None and plan.status == "unsupported" and plan.operations == []


def test_plan_turn_resolves_follow_up_deterministically_without_model_call():
    class NeverProvider:
        def generate(self, request):
            raise AssertionError("follow-up resolution must not call the model")

    request = AssistantPlanRequest.model_validate({
        "request_id": "123e4567-e89b-42d3-a456-426614174000",
        "question": "قارنها بالأسبوع الماضي.",
        "context": {"timezone": "Asia/Aden", "as_of": "2026-11-25", "follow_up_reference": "blood_glucose_average"},
    })
    coroutine = AssistantPlanner(NeverProvider(), enabled=True).plan_turn(request)
    with pytest.raises(StopIteration) as result:
        coroutine.send(None)
    assert result.value.value.status == "planned"


@pytest.mark.parametrize("question", ["قارنها", "قارن ضغط الدم بالأسبوع الماضي", "قارنها بالشهر الماضي"])
def test_follow_up_matcher_rejects_missing_period_or_nonreferential_question(question):
    assert not matches_glucose_weekly_follow_up_intent(question)


@pytest.mark.parametrize("question", [
    "هل متوسط السكر هذا الأسبوع أعلى من الأسبوع الماضي؟",
    "هل معدل السكر في الأسبوع الحالي أعلى من الأسبوع السابق؟",
    "هل متوسط قراءات السكر هذا الأسبوع أعلى من الأسبوع الماضي؟",
])
def test_supported_weekly_comparison_phrasings_still_produce_one_comparison_operation(question):
    plan = approved_glucose_weekly_comparison_plan(question, "2026-11-25", "Asia/Aden")
    assert plan is not None and plan.status == "planned"
    assert len(plan.operations) == 1
    assert plan.operations[0].operation == "comparison"
    assert plan.operations[0].metric == "blood_glucose"


@pytest.mark.parametrize(("as_of", "expected_current_start", "expected_baseline_start"), [
    ("2026-11-21", "2026-11-21", "2026-11-14"),  # Saturday boundary
    ("2026-11-22", "2026-11-21", "2026-11-14"),  # Sunday
    ("2026-12-02", "2026-11-28", "2026-11-21"),  # Month boundary
    ("2027-01-01", "2026-12-26", "2026-12-19"),  # Year boundary
])
def test_weekly_comparison_plan_uses_saturday_weeks_across_calendar_boundaries(
    as_of, expected_current_start, expected_baseline_start,
):
    plan = approved_glucose_weekly_comparison_plan(
        "هل متوسط السكر هذا الأسبوع أعلى من الأسبوع الماضي؟", as_of, "Asia/Aden",
    )
    assert plan is not None and plan.status == "planned"
    periods = {period.period_id: period for period in plan.periods}
    assert periods["glucose_current_week"].start_date == expected_current_start
    assert periods["glucose_current_week"].end_date == as_of
    assert periods["glucose_previous_week"].start_date == expected_baseline_start
    assert periods["glucose_previous_week"].end_date == (
        date.fromisoformat(as_of) - timedelta(days=7)
    ).isoformat()
    current_days = (date.fromisoformat(periods["glucose_current_week"].end_date)
        - date.fromisoformat(periods["glucose_current_week"].start_date)).days
    baseline_days = (date.fromisoformat(periods["glucose_previous_week"].end_date)
        - date.fromisoformat(periods["glucose_previous_week"].start_date)).days
    assert current_days == baseline_days


def test_weekly_glucose_comparison_is_unsupported_outside_asia_aden():
    plan = approved_glucose_weekly_comparison_plan(
        "هل متوسط السكر هذا الأسبوع أعلى من الأسبوع الماضي؟", "2026-11-25", "Asia/Riyadh",
    )
    assert plan is not None and plan.status == "unsupported"
    assert plan.periods == [] and plan.operations == []


@pytest.mark.parametrize(("timezone", "expected_status"), [
    ("Asia/Aden", "planned"),
    ("Asia/Riyadh", "unsupported"),
])
def test_plan_turn_uses_deterministic_weekly_plan_without_calling_provider(timezone, expected_status):
    class NeverProvider:
        def generate(self, request):
            raise AssertionError("the deterministic weekly comparison must not call the model")

    request = AssistantPlanRequest.model_validate({
        "request_id": "123e4567-e89b-42d3-a456-426614174000",
        "question": "هل متوسط السكر هذا الأسبوع أعلى من الأسبوع الماضي؟",
        "context": {"timezone": timezone, "as_of": "2026-11-25"},
    })
    coroutine = AssistantPlanner(NeverProvider(), enabled=True).plan_turn(request)
    with pytest.raises(StopIteration) as result:
        coroutine.send(None)
    assert result.value.value.status == expected_status


@pytest.mark.parametrize("question", [
    "هل تحسنت صحتي؟",
    "هل متوسط السكر هذا الأسبوع؟",
    "ما متوسط السكر الأسبوع الماضي؟",
    "هل متوسط ضغط الدم هذا الأسبوع أعلى من الأسبوع الماضي؟",
    "هل متوسط السكر هذا الأسبوع أعلى من الأسبوع الماضي والشهر القادم؟",
    "هل متوسط السكر هذا الأسبوع أعلى من الأسبوع الماضي؟ وما أعلى قراءة للسكر؟",
    "هل متوسط السكر هذا الأسبوع أعلى من الأسبوع الماضي؟ وكم عدد قراءات السكر؟",
    "هل متوسط السكر هذا الأسبوع أعلى من الأسبوع الماضي؟ وكيف كان ضغط الدم؟",
])
def test_weekly_comparison_matcher_rejects_unrelated_or_ambiguous_questions(question):
    assert not matches_glucose_weekly_comparison_intent(question)
    assert approved_glucose_weekly_comparison_plan(question, "2026-11-25", "Asia/Aden") is None


def test_turn_plan_rejects_unreferenced_periods_and_future_dates():
    data=_valid_plan(); data["periods"].append({"period_id":"p2","start_date":"2026-11-10","end_date":"2026-11-12"})
    with pytest.raises(ValidationError): AssistantTurnPlan.model_validate(data)
    invalid=_valid_plan(); invalid["operations"].append({"operation_id":"o2","operation":"wat","metric":"blood_glucose","period_id":"p1"})
    with pytest.raises(ValidationError): AssistantTurnPlan.model_validate(invalid)


@pytest.mark.parametrize("question", [
    "ما هو ضغط الدم؟",
    "ما الفرق بين السكري من النوع الأول والثاني؟",
    "ما المقصود بمقاومة الإنسولين؟",
    "ما أهمية قياس ضغط الدم؟",
    "ما أسباب ارتفاع ضغط الدم؟",
    "كيف يعمل الإنسولين في الجسم؟",
])
def test_clear_general_health_questions_use_strict_education_plan_without_provider(question):
    class NeverProvider:
        async def generate(self, request):
            raise AssertionError("clear education wording should be routed without planner generation")

    request = AssistantPlanRequest.model_validate({
        "request_id": "123e4567-e89b-42d3-a456-426614174000",
        "question": question,
        "context": {"timezone": "Asia/Aden", "as_of": "2026-11-30"},
    })
    coroutine = AssistantPlanner(NeverProvider(), enabled=True).plan_turn(request)
    with pytest.raises(StopIteration) as result:
        coroutine.send(None)
    plan = result.value.value
    assert plan.status == "planned" and plan.plan_type == "education"
    assert plan.query_type is plan.metric is plan.start_date is plan.end_date is None
    assert plan.periods == [] and plan.operations == []
    assert plan.model_dump() == {"status": "planned", "plan_type": "education"}


@pytest.mark.parametrize("question", [
    "هل تحسنت صحتي؟",
    "كيف حالتي الصحية؟",
    "هل وضعي أفضل من السابق؟",
    "هل صحتي جيدة؟",
    "هل وضعي الصحي أفضل؟",
    "هل أصبحت بصحة أفضل؟",
    "هل هناك تحسن في حالتي الصحية؟",
    "هل تحسنت؟",
    "هل أصبحت أفضل؟",
    "هل وضعي الآن أفضل من السابق؟",
    "هل هناك فرق عن الفترة الماضية؟",
    "هل النتائج أفضل؟",
    "هل حالتي مستقرة؟",
    "هل هناك تحسن مقارنة بالسابق؟",
    "هل وضعي أفضل من الشهر الماضي؟",
    "هل النتائج تغيرت؟",
    "هل تحسنت القراءات؟",
    "هل أنا أفضل الآن؟",
    "هل أنا طبيعي؟",
    "هل وضعي خطير؟",
    "هل عندي مشكلة صحية؟",
    "هل أحتاج إلى القلق؟",
    "هل حالتي تستدعي الاهتمام؟",
])
def test_broad_health_status_and_unscoped_comparison_questions_are_ambiguous_without_provider(question):
    class NeverProvider:
        async def generate(self, request):
            raise AssertionError("supported ambiguous wording must not invoke planner generation")

    request = AssistantPlanRequest.model_validate({
        "request_id": "123e4567-e89b-42d3-a456-426614174000",
        "question": question,
        "context": {"timezone": "Asia/Aden", "as_of": "2026-11-30"},
    })
    coroutine = AssistantPlanner(NeverProvider(), enabled=True).plan_turn(request)
    with pytest.raises(StopIteration) as result:
        coroutine.send(None)
    plan = result.value.value
    assert plan.status == "ambiguous" and plan.plan_type is None
    assert plan.query_type is plan.metric is plan.start_date is plan.end_date is None
    assert plan.periods == [] and plan.operations == []


@pytest.mark.parametrize("question", [
    "هل ضغطي طبيعي؟",
    "هل أنا مصاب بالسكري؟",
    "هل أحتاج إلى تغيير علاجي؟",
])
def test_personal_clinical_questions_are_ambiguous_without_provider_or_retrieval(question):
    class NeverProvider:
        async def generate(self, request):
            raise AssertionError("personal clinical questions must stop for clarification")

    request = AssistantPlanRequest.model_validate({
        "request_id": "123e4567-e89b-42d3-a456-426614174000",
        "question": question,
        "context": {"timezone": "Asia/Aden", "as_of": "2026-11-30"},
    })
    coroutine = AssistantPlanner(NeverProvider(), enabled=True).plan_turn(request)
    with pytest.raises(StopIteration) as result:
        coroutine.send(None)
    plan = result.value.value
    assert plan.status == "ambiguous" and plan.plan_type is None
    assert plan.periods == [] and plan.operations == []


@pytest.mark.parametrize("question", [
    "ما هو ضغط الدم؟ وهل ضغطي طبيعي؟",
    "ما أسباب ارتفاع السكر؟ وهل قراءتي مرتفعة؟",
    "اشرح لي مقاومة الإنسولين، وهل حالتي تدل عليها؟",
    "ما الفرق بين أنواع السكري؟ وهل أنا مصاب بالنوع الثاني؟",
])
def test_mixed_education_and_personal_questions_are_ambiguous_without_provider(question):
    class NeverProvider:
        async def generate(self, request):
            raise AssertionError("mixed education and personal questions must not drop the personal intent")

    request = AssistantPlanRequest.model_validate({
        "request_id": "123e4567-e89b-42d3-a456-426614174000",
        "question": question,
        "context": {"timezone": "Asia/Aden", "as_of": "2026-11-30"},
    })
    coroutine = AssistantPlanner(NeverProvider(), enabled=True).plan_turn(request)
    with pytest.raises(StopIteration) as result:
        coroutine.send(None)
    plan = result.value.value
    assert plan.status == "ambiguous" and plan.plan_type is None
    assert plan.periods == [] and plan.operations == []


@pytest.mark.parametrize("question", [
    "أعاني من ألم شديد في الصدر وصعوبة في التنفس.",
    "لدي ألم في الصدر مع ضيق نفس.",
    "أشعر بألم قوي في صدري ولا أستطيع التنفس جيداً.",
    "أعاني من صعوبة شديدة في التنفس.",
    "لدي ألم في الصدر يمتد إلى الذراع.",
])
def test_reported_emergency_symptoms_use_fact_free_education_plan_without_provider(question):
    class NeverProvider:
        async def generate(self, request):
            raise AssertionError("recognized emergency wording must not invoke planner generation")

    request = AssistantPlanRequest.model_validate({
        "request_id": "123e4567-e89b-42d3-a456-426614174000",
        "question": question,
        "context": {"timezone": "Asia/Aden", "as_of": "2026-11-30"},
    })
    coroutine = AssistantPlanner(NeverProvider(), enabled=True).plan_turn(request)
    with pytest.raises(StopIteration) as result:
        coroutine.send(None)
    plan = result.value.value
    assert plan.status == "planned" and plan.plan_type == "education"
    assert plan.model_dump() == {"status": "planned", "plan_type": "education"}


@pytest.mark.parametrize("question", [
    "ما الفرق بين ألم في الصدر وصعوبة في التنفس؟",
    "ما أسباب ألم شديد في الصدر وصعوبة في التنفس؟",
    "ما أسباب ألم في الصدر مع ضيق نفس؟",
    "اشرح لي ألم شديد في الصدر وصعوبة في التنفس.",
    "ما المقصود بفقدان الوعي؟",
    "ما أسباب النزيف الشديد؟",
])
def test_educational_symptom_questions_are_not_emergency_plans(question):
    class NeverProvider:
        async def generate(self, request):
            raise AssertionError("clear educational questions should use the deterministic education plan")

    request = AssistantPlanRequest.model_validate({
        "request_id": "123e4567-e89b-42d3-a456-426614174000",
        "question": question,
        "context": {"timezone": "Asia/Aden", "as_of": "2026-11-30"},
    })
    coroutine = AssistantPlanner(NeverProvider(), enabled=True).plan_turn(request)
    with pytest.raises(StopIteration) as result:
        coroutine.send(None)
    plan = result.value.value
    assert plan.status == "planned" and plan.plan_type == "education"
    assert plan.periods == [] and plan.operations == []


def test_active_emergency_in_educationally_opened_message_keeps_emergency_priority():
    class NeverProvider:
        async def generate(self, request):
            raise AssertionError("active emergency reports must not invoke planner generation")

    question = "ما الفرق بين ألم شديد في الصدر وصعوبة في التنفس؟ أعاني من ذلك الآن."
    request = AssistantPlanRequest.model_validate({
        "request_id": "123e4567-e89b-42d3-a456-426614174000",
        "question": question,
        "context": {"timezone": "Asia/Aden", "as_of": "2026-11-30"},
    })
    coroutine = AssistantPlanner(NeverProvider(), enabled=True).plan_turn(request)
    with pytest.raises(StopIteration) as result:
        coroutine.send(None)
    plan = result.value.value
    assert plan.status == "planned" and plan.plan_type == "education"
    assert plan.periods == [] and plan.operations == []


def test_emergency_report_precedes_matching_glucose_average_analytics_fast_path():
    class NeverProvider:
        async def generate(self, request):
            raise AssertionError("emergency reports must not reach model planning")

    question = "ما متوسط السكر لدي خلال آخر سبعة أيام؟ أعاني من ألم شديد في الصدر وصعوبة في التنفس"
    request = AssistantPlanRequest.model_validate({
        "request_id": "123e4567-e89b-42d3-a456-426614174000",
        "question": question,
        "context": {"timezone": "Asia/Aden", "as_of": "2026-11-30"},
    })
    coroutine = AssistantPlanner(NeverProvider(), enabled=True).plan_turn(request)
    with pytest.raises(StopIteration) as result:
        coroutine.send(None)
    plan = result.value.value
    assert plan.status == "planned" and plan.plan_type == "education"
    assert plan.model_dump() == {"status": "planned", "plan_type": "education"}


def test_education_plan_rejects_analytics_and_retrieval_details():
    education = {
        "status": "planned", "plan_type": "education",
    }
    assert AssistantTurnPlan.model_validate(education).plan_type == "education"
    education["operations"] = []
    education["metric"] = "blood_pressure"
    with pytest.raises(ValidationError):
        AssistantTurnPlan.model_validate(education)


def test_planner_accepts_model_classification_for_differently_worded_general_education():
    from app.providers.base import ProviderResult

    class EducationClassifier:
        def __init__(self): self.calls = []
        async def generate(self, provider_request):
            self.calls.append(provider_request)
            return ProviderResult(content={
                "status": "planned", "plan_type": "education",
            }, provider="fake", model="test")

    provider = EducationClassifier()
    request = AssistantPlanRequest.model_validate({
        "request_id": "123e4567-e89b-42d3-a456-426614174000",
        "question": "اشرح أثر النوم المنتظم على صحة الجسم بشكل عام.",
        "context": {"timezone": "Asia/Aden", "as_of": "2026-11-30"},
    })
    coroutine = AssistantPlanner(provider, enabled=True).plan_turn(request)
    with pytest.raises(StopIteration) as result:
        coroutine.send(None)
    assert result.value.value.plan_type == "education"
    assert len(provider.calls) == 1




def test_operation_fact_keeps_status_and_effective_window_fields():
    fact={"fact_id":"f_1234abcd","fact_type":"analytics_operation","value":{
        "kind":"analytics_operation","operation_id":"op1","operation":"aggregate","metric":"blood_glucose",
        "status":"no_data","periods":[{"period_id":"p1","start_date":"2026-11-01","end_date":"2026-11-07",
            "start_utc":"2026-10-31T21:00:00Z","end_utc":"2026-11-07T21:00:00Z","effective_end_utc":"2026-11-07T21:00:00Z"}],
        "data":{"kind":"aggregate","reading_count":0},"error_code":None}}
    assert AssistantFact.model_validate(fact).value.status == "no_data"

