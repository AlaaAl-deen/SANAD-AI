"""Privacy-bounded Arabic question normalization using the shared provider."""
from __future__ import annotations

import re
from typing import Literal

from pydantic import BaseModel, ConfigDict, Field, ValidationError

from app.providers.base import ProviderError, ProviderRequest, TextGenerationProvider


class NormalizationOutput(BaseModel):
    model_config = ConfigDict(extra="forbid", strict=True)
    status: Literal["normalized", "unchanged"]
    normalized_question: str = Field(min_length=1, max_length=2000)
    preserved_entities: list[str] = Field(default_factory=list, max_length=64)
    meaning_preserved: bool


_PERSONAL = re.compile(r"(?:عندي|لدي|ضغطي|سكري|السكر حقي|قراءتي|آخر قراءة|اخر قراءة|أستخدم|استخدم|جرعتي|دوائي|أبوي|ابي|والدي|أمي|امي|ابني|ابنتي|زوجي|زوجتي|عائلتي|أمس|امس|اليوم|الأسبوع الماضي|الاسبوع الماضي|كم كان)", re.I)
_EDUCATION = re.compile(r"(?:ما أسباب|ما اسباب|ما الفرق|ما العادات|ما أهمية|ما اهمية|كيف أحافظ|كيف احافظ|كيف أقدر أحافظ|كيف اقدر احافظ|كيف أخلي|كيف اخلي|إيش أسوي|ايش اسوي|ما هو|اشرح لي)", re.I)


def bridge_eligible(message: str) -> bool:
    """Conservative local allow rule; topic words alone never establish eligibility."""
    value = message.strip()
    return bool(value and _EDUCATION.search(value) and not _PERSONAL.search(value)
                and not re.search(r"\d|\b(?:mg|ml|mmhg|mmol)\b", value, re.I)
                and not re.search(r"(?:هل|طبيعي|مرتفع|منخفض|خطير|أحتاج|احتاج|أغير|اغير)", value))


def _protected_text(text: str) -> tuple[str, ...]:
    patterns = [r"\d+(?:[.,/]\d+)*", r"\b(?:mmHg|mmol/L|mg/dL|mg|ml|وحدة)\b",
                r"\b(?:اليوم|أمس|امس|غداً|غدا|الأسبوع الماضي|الاسبوع الماضي)\b",
                r"\b(?:لا|لم|لن|ليس|ما)\b", r"\b(?:عندي|لدي|حقي|أبي|ابي|أبوي|أمي|امي|والدي|والدتي)\b"]
    return tuple(re.findall("|".join(f"({p})" for p in patterns), text, flags=re.I))


class ArabicUnderstandingBridge:
    def __init__(self, provider: TextGenerationProvider, *, enabled: bool = True) -> None:
        self.provider, self.enabled = provider, enabled

    async def normalize(self, message: str) -> str:
        if not self.enabled or not bridge_eligible(message):
            return message
        schema = NormalizationOutput.model_json_schema()
        try:
            result = await self.provider.generate(ProviderRequest(
                system_instruction=("Normalize the user's Arabic question without answering or changing its meaning. "
                                    "Return JSON matching the schema. Preserve all facts, names, negation, and references."),
                task_input=message, output_schema=schema, output_token_limit=512,
            ))
            data = result.content
            if isinstance(data, str):
                import json
                data = json.loads(data)
            output = NormalizationOutput.model_validate(data)
            if not output.meaning_preserved or output.status == "unchanged":
                return message
            if _protected_text(message) != _protected_text(output.normalized_question):
                return message
            if not bridge_eligible(output.normalized_question):
                return message
            return output.normalized_question
        except Exception:
            return message
