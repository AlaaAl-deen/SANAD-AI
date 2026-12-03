"""Local, fail-closed foundation for Arabic question normalization.

This module makes no provider calls. Provider integration is a later phase.
"""
from __future__ import annotations

import re
import json
import unicodedata
from collections.abc import Mapping
from enum import StrEnum

from pydantic import BaseModel, ConfigDict, Field, model_validator
from pydantic import ValidationError
from app.providers.base import ProviderError, ProviderErrorCategory, ProviderRequest, TextGenerationProvider


class BridgeStatus(StrEnum):
    NORMALIZED = "normalized"
    UNCHANGED = "unchanged"
    INELIGIBLE = "ineligible"
    FAILED = "failed"


class BridgeReason(StrEnum):
    PRIVACY_INELIGIBLE = "privacy_ineligible"
    PRIVACY_UNCERTAIN = "privacy_uncertain"
    INVALID_OUTPUT = "invalid_output"
    MAPPING_UNSUPPORTED = "mapping_unsupported"
    PROTECTED_CONTENT_MISMATCH = "protected_content_mismatch"
    PROVIDER_FAILURE = "provider_failure"
    PROVIDER_TIMEOUT = "provider_timeout"


class ArabicUnderstandingResult(BaseModel):
    """Strict internal result; original input is present for every outcome."""

    model_config = ConfigDict(extra="forbid", strict=True)

    status: BridgeStatus
    original_question: str = Field(min_length=1, max_length=1000)
    normalized_question: str | None = Field(default=None, min_length=1, max_length=1000)
    reason: BridgeReason | None = None

    @model_validator(mode="after")
    def validate_outcome(self) -> "ArabicUnderstandingResult":
        if self.status is BridgeStatus.NORMALIZED:
            if (self.normalized_question is None or not self.normalized_question.strip()
                    or self.normalized_question == self.original_question or self.reason is not None):
                raise ValueError("normalized result requires changed text and no reason")
        elif self.normalized_question is not None:
            raise ValueError("only normalized result may contain normalized_question")
        if self.status is BridgeStatus.INELIGIBLE and self.reason not in {
            BridgeReason.PRIVACY_INELIGIBLE, BridgeReason.PRIVACY_UNCERTAIN,
        }:
            raise ValueError("ineligible result requires a privacy reason")
        if self.status is BridgeStatus.FAILED and self.reason not in {
            BridgeReason.INVALID_OUTPUT, BridgeReason.MAPPING_UNSUPPORTED,
            BridgeReason.PROTECTED_CONTENT_MISMATCH, BridgeReason.PROVIDER_FAILURE,
            BridgeReason.PROVIDER_TIMEOUT,
        }:
            raise ValueError("failed result requires a failure reason")
        if self.status is BridgeStatus.UNCHANGED and self.reason is not None:
            raise ValueError("unchanged result cannot contain a reason")
        return self


class Eligibility(StrEnum):
    ELIGIBLE = "eligible"
    INELIGIBLE = "ineligible"
    UNCERTAIN = "uncertain"


class EligibilityDecision(BaseModel):
    model_config = ConfigDict(extra="forbid", strict=True)
    decision: Eligibility
    reason: BridgeReason | None = None


def _fold(value: str) -> str:
    value = unicodedata.normalize("NFKC", value)
    value = re.sub(r"[ًٌٍَُِّْٰـ]", "", value)
    value = value.translate(str.maketrans({"أ": "ا", "إ": "ا", "آ": "ا"}))
    value = re.sub(r"\s+", " ", value).strip()
    return value


# Allowlisted subject phrases are deliberately finite. Medication topics are
# excluded entirely in V1 because no maintained local drug vocabulary exists.
_GENERAL_FORMS = tuple(re.compile(pattern) for pattern in (
    r"ما الفرق بين (?:مرض )?السكري من النوع الاول و(?:النوع )?الثاني(?:[؟?])?",
    r"ما اسباب الاصابة بمرض السكري من النوع الثاني(?:[؟?])?",
    r"ما العادات التي تساعد على المحافظة على ضغط دم صحي(?:[؟?])?",
    r"ما اهمية ممارسة الرياضة لمريض السكري(?:[؟?])?",
    r"كيف يعمل (?:قياس )?ضغط الدم(?:[؟?])?",
    r"اشرح لي ما العادات التي تساعد على المحافظة على ضغط دم صحي(?:[؟?])?",
    r"ما هو (?:ضغط الدم|مرض السكري|السكري)(?:[؟?])?",
    r"ايش معنى (?:ضغط الدم|السكري|مرض السكري)(?:[؟?])?",
))
_PERSONAL = re.compile(
    r"(?:عندي|لدي|حقي|ضغطي|قراءتي|استخدم|استخدمه|استخدمي|جرعتي|دوائي|حالتي|تاريخي الصحي|"
    r"ابوي|ابي|والدي|امي|والدتي|اخي|اختي|زوجي|زوجتي|ابني|ابنتي|مريضي|المريض|المريضة|"
    r"اخر قراءة|قراءة اليوم|قراءة امس|امس|اليوم|هذا الاسبوع)", re.I,
)
_MEDICATION = re.compile(r"(?:دواء|دوائي|ادوية|الأدوية|جرعة|جرعتي|ميتفورمين|metformin|insulin|دواءً)", re.I)
_HEALTH = re.compile(r"(?:ضغط|سكري|السكر|صحي|مرض|قراءة|دواء|جرعة|علاج)", re.I)


def privacy_eligibility(message: str) -> EligibilityDecision:
    """Allow only whole-message matches to the small reviewed education grammar."""
    folded = _fold(message)
    if not folded:
        return EligibilityDecision(decision=Eligibility.UNCERTAIN, reason=BridgeReason.PRIVACY_UNCERTAIN)
    if _MEDICATION.search(folded):
        return EligibilityDecision(decision=Eligibility.INELIGIBLE, reason=BridgeReason.PRIVACY_INELIGIBLE)
    if _PERSONAL.search(folded):
        return EligibilityDecision(decision=Eligibility.INELIGIBLE, reason=BridgeReason.PRIVACY_INELIGIBLE)
    if any(pattern.fullmatch(folded) for pattern in _GENERAL_FORMS):
        return EligibilityDecision(decision=Eligibility.ELIGIBLE)
    return EligibilityDecision(decision=Eligibility.UNCERTAIN, reason=BridgeReason.PRIVACY_UNCERTAIN)


_PROTECTED = (
    ("numbers", re.compile(r"(?<!\w)[+-]?\d+(?:[.,/]\d+)*(?!\w)")),
    ("units", re.compile(r"\b(?:mmhg|mmol/l|mg/dl|mg|ml|وحدة|وحدات)\b", re.I)),
    ("temporal", re.compile(r"(?:اليوم|امس|أمس|غدا|غداً|الاسبوع الماضي|الأسبوع الماضي|الشهر الماضي|غدا)", re.I)),
    ("negation", re.compile(r"(?:لا|لم|لن|ليس|ما)\b", re.I)),
    ("comparison", re.compile(r"(?:زاد|ارتفع|انخفض|قل|اقل|أقل|اكثر|أكثر|اعلى|أعلى|ادنى|أدنى|قبل|بعد)", re.I)),
    ("person", re.compile(r"(?:عندي|لدي|حقي|ضغطي|سكري|ابوي|أبوي|ابي|أبي|امي|أمي|والدي|والدتي|اخي|أخي|اختي|أختي|زوجي|زوجتي|ابني|ابنتي)", re.I)),
)


def _protected_signature(text: str) -> tuple[tuple[str, ...], ...]:
    folded = _fold(text)
    result: list[tuple[str, ...]] = []
    for name, pattern in _PROTECTED:
        tokens = tuple(_fold(match.group(0)).lower() for match in pattern.finditer(folded))
        if name == "numbers":
            # Preserve blood-pressure pair order as part of the exact number sequence.
            result.append(("bp_pair", *tokens) if re.search(r"\d+\s*/\s*\d+", folded) else tokens)
        else:
            result.append(tokens)
    return tuple(result)


class ConservativeMappingValidator:
    """Accept only exact, explicitly reviewed whole-question mappings."""

    def __init__(self, mappings: Mapping[str, str] | None = None) -> None:
        self._mappings = dict(mappings or {})

    @property
    def mappings(self) -> Mapping[str, str]:
        return dict(self._mappings)

    def normalize_or_original(self, original: str, candidate: str) -> str:
        """Return candidate only for an exact reviewed mapping with intact protected content."""
        if candidate == original:
            return original
        reviewed = self._mappings.get(original)
        if reviewed != candidate:
            return original
        if _protected_signature(original) != _protected_signature(candidate):
            return original
        return candidate

    def accepts(self, original: str, candidate: str) -> bool:
        return self.normalize_or_original(original, candidate) == candidate


class _NormalizationCandidate(BaseModel):
    model_config = ConfigDict(extra="forbid", strict=True)
    normalized_question: str = Field(min_length=1, max_length=1000)


class ArabicUnderstandingBridge:
    """Provider-backed candidate generation guarded by local eligibility and mappings."""

    def __init__(
        self,
        provider: TextGenerationProvider | None,
        *,
        mapping_validator: ConservativeMappingValidator,
        enabled: bool = True,
    ) -> None:
        self.provider = provider
        self.mapping_validator = mapping_validator
        self.enabled = enabled

    async def understand(self, question: str) -> ArabicUnderstandingResult:
        decision = privacy_eligibility(question)
        if decision.decision is not Eligibility.ELIGIBLE:
            reason = decision.reason or BridgeReason.PRIVACY_UNCERTAIN
            return ArabicUnderstandingResult(
                status=BridgeStatus.INELIGIBLE, original_question=question, reason=reason,
            )
        if (not self.enabled or self.provider is None
                or not self.mapping_validator.mappings):
            return ArabicUnderstandingResult(status=BridgeStatus.UNCHANGED, original_question=question)

        schema = _NormalizationCandidate.model_json_schema()
        try:
            result = await self.provider.generate(ProviderRequest(
                system_instruction=("Return a JSON object with normalized_question equal to the reviewed target "
                                    "for the exact input mapping, or equal to the input if no mapping applies. "
                                    "Allowed mappings: " + json.dumps(self.mapping_validator.mappings, ensure_ascii=False)
                                    + ". Do not answer, add claims, or infer intent."),
                task_input=question,
                output_schema=schema,
                output_token_limit=256,
            ))
            content = result.content
            if isinstance(content, str):
                content = json.loads(content)
            candidate = _NormalizationCandidate.model_validate(content).normalized_question
        except ProviderError as exc:
            return ArabicUnderstandingResult(
                status=BridgeStatus.FAILED, original_question=question,
                reason=(BridgeReason.PROVIDER_TIMEOUT
                        if exc.category is ProviderErrorCategory.TIMEOUT
                        else BridgeReason.PROVIDER_FAILURE),
            )
        except TimeoutError:
            return ArabicUnderstandingResult(
                status=BridgeStatus.FAILED, original_question=question,
                reason=BridgeReason.PROVIDER_TIMEOUT,
            )
        except (ValidationError, TypeError, ValueError, json.JSONDecodeError):
            return ArabicUnderstandingResult(
                status=BridgeStatus.FAILED, original_question=question,
                reason=BridgeReason.INVALID_OUTPUT,
            )
        except Exception:
            return ArabicUnderstandingResult(
                status=BridgeStatus.FAILED, original_question=question,
                reason=BridgeReason.PROVIDER_FAILURE,
            )

        if candidate == question:
            return ArabicUnderstandingResult(
                status=BridgeStatus.UNCHANGED, original_question=question,
            )

        accepted = self.mapping_validator.normalize_or_original(question, candidate)
        if accepted == question:
            if self.mapping_validator.mappings.get(question) != candidate:
                reason = BridgeReason.MAPPING_UNSUPPORTED
            else:
                reason = BridgeReason.PROTECTED_CONTENT_MISMATCH
            return ArabicUnderstandingResult(
                status=BridgeStatus.FAILED, original_question=question, reason=reason,
            )
        return ArabicUnderstandingResult(
            status=BridgeStatus.NORMALIZED, original_question=question,
            normalized_question=accepted,
        )
