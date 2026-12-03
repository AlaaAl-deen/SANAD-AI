import pytest
from pydantic import ValidationError

from app.assistant.understanding_bridge import (
    ArabicUnderstandingBridge,
    ArabicUnderstandingResult,
    BridgeReason,
    BridgeStatus,
    ConservativeMappingValidator,
    Eligibility,
    privacy_eligibility,
)


@pytest.mark.parametrize("status", list(BridgeStatus))
def test_result_contract_accepts_each_valid_status(status):
    values = {
        BridgeStatus.NORMALIZED: {"normalized_question": "ما ضغط الدم؟"},
        BridgeStatus.UNCHANGED: {},
        BridgeStatus.INELIGIBLE: {"reason": BridgeReason.PRIVACY_INELIGIBLE},
        BridgeStatus.FAILED: {"reason": BridgeReason.INVALID_OUTPUT},
    }[status]
    result = ArabicUnderstandingResult(status=status, original_question="ما هو ضغط الدم؟", **values)
    assert result.original_question == "ما هو ضغط الدم؟"


@pytest.mark.parametrize("payload", [
    {"status": "normalized", "original_question": "سؤال", "reason": "invalid_output"},
    {"status": "normalized", "original_question": "سؤال", "normalized_question": "   "},
    {"status": "normalized", "original_question": "سؤال", "normalized_question": "سؤال"},
    {"status": "unchanged", "original_question": "سؤال", "normalized_question": "آخر"},
    {"status": "ineligible", "original_question": "سؤال"},
    {"status": "ineligible", "original_question": "سؤال", "reason": "provider_failure"},
    {"status": "failed", "original_question": "سؤال"},
    {"status": "failed", "original_question": "سؤال", "normalized_question": "نتيجة", "reason": "invalid_output"},
    {"status": "failed", "original_question": "سؤال", "reason": "secret provider details"},
])
def test_result_contract_rejects_invalid_status_reason_combinations(payload):
    with pytest.raises(ValidationError):
        ArabicUnderstandingResult.model_validate(payload)


@pytest.mark.parametrize("message", [
    "ما هو ضغط الدم؟",
    "ما أسباب الإصابة بمرض السكري من النوع الثاني؟",
    "ما العادات التي تساعد على المحافظة على ضغط دم صحي؟",
    "ايش معنى ضغط الدم؟",
])
def test_explicit_general_education_forms_are_eligible(message):
    assert privacy_eligibility(message).decision is Eligibility.ELIGIBLE


@pytest.mark.parametrize("message", [
    "كم كان ضغطي أمس؟", "هل ضغطي طبيعي؟", "السكر حقي اليوم 180", "أبوي ضغطه مرتفع",
    "ما أسباب السكري؟ وهل السكر عندي مرتفع؟", "ما هو الميتفورمين؟",
    "هل أزيد جرعة الميتفورمين الذي أستخدمه؟", "ما هو دواء زيرافين؟",
    "ما هو الميتفورمن؟", "الضغط مرتفع؟", "كم المفروض يكون الضغط؟",
    "إيش أسباب السكر؟", "كيف أخلي ضغطي مضبوط؟", "[تعبير يمني غير مدعوم]",
])
def test_personal_mixed_medication_and_uncertain_messages_fail_closed(message):
    assert privacy_eligibility(message).decision is not Eligibility.ELIGIBLE


def test_empty_mapping_registry_rejects_arbitrary_rewrites_and_returns_exact_original():
    validator = ConservativeMappingValidator()
    original = "ما هو ضغط الدم؟"
    candidate = "كيف يمكن الحفاظ على ضغط صحي؟"
    assert validator.mappings == {}
    assert not validator.accepts(original, candidate)
    assert validator.normalize_or_original(original, candidate) == original
    assert validator.normalize_or_original(original, original) == original


@pytest.mark.anyio
async def test_exact_provider_no_op_with_nonempty_registry_returns_unchanged():
    original = "ما هو ضغط الدم؟"

    class FakeProvider:
        def __init__(self):
            self.calls = []

        async def generate(self, request):
            self.calls.append(request)
            return type("Result", (), {"content": {"normalized_question": original}})()

    provider = FakeProvider()
    bridge = ArabicUnderstandingBridge(
        provider,
        mapping_validator=ConservativeMappingValidator({
            "ما الفرق بين مرض السكري من النوع الأول والنوع الثاني؟":
                "ما الفرق بين السكري من النوع الأول والنوع الثاني؟",
        }),
    )

    result = await bridge.understand(original)

    assert result.status is BridgeStatus.UNCHANGED
    assert result.original_question == original
    assert result.normalized_question is None
    assert result.reason is None
    assert len(provider.calls) == 1


@pytest.mark.parametrize(("original", "candidate"), [
    ("السكر 180", "السكر 181"),
    ("السكر 5 mg/dL", "السكر 5 mmol/L"),
    ("قراءة أمس", "قراءة اليوم"),
    ("لا أستخدم الدواء", "أستخدم الدواء"),
    ("هل ارتفع السكر؟", "هل انخفض السكر؟"),
    ("أمي ضغطها مرتفع", "ضغطي مرتفع"),
    ("ضغط 150/95", "ضغط 95/150"),
    ("ما معنى الضغط؟", "الضغط يسبب مضاعفات خطيرة ويحتاج علاجاً"),
])
def test_unreviewed_semantic_or_protected_content_changes_fall_back_exactly(original, candidate):
    validator = ConservativeMappingValidator({original: candidate})
    assert validator.normalize_or_original(original, candidate) == original


def test_exact_reviewed_mapping_accepts_only_the_configured_eligible_candidate():
    original = "ما الفرق بين مرض السكري من النوع الأول والنوع الثاني؟"
    candidate = "ما الفرق بين السكري من النوع الأول والنوع الثاني؟"
    assert privacy_eligibility(original).decision is Eligibility.ELIGIBLE
    assert privacy_eligibility(candidate).decision is Eligibility.ELIGIBLE

    validator = ConservativeMappingValidator({original: candidate})
    assert validator.accepts(original, candidate)
    assert validator.normalize_or_original(original, candidate) == candidate

    unconfigured = ConservativeMappingValidator()
    assert not unconfigured.accepts(original, candidate)
    unsupported_candidate = "ما الفرق بين السكري من النوع الأول والنوع الثالث؟"
    assert not validator.accepts(original, unsupported_candidate)
    assert validator.normalize_or_original(original, unsupported_candidate) == original
