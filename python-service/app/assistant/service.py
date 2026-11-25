"""Single-request assistant orchestration over the provider-neutral interface."""

from __future__ import annotations

import json

from pydantic import ValidationError

from app.assistant.prompts import build_provider_request
from app.assistant.schemas import (
    AssistantErrorCategory,
    AssistantRequest,
    AssistantResponse,
    AssistantStatus,
    ConversationIntent,
    ConversationRequest,
    GeneratedExplanation,
    GENERATION_FACT_TYPES,
)
from app.providers.base import (
    ProviderError,
    ProviderErrorCategory,
    ProviderResult,
    TextGenerationProvider,
)


class AssistantService:
    """Generate one grounded explanation without retaining request content."""

    def __init__(self, provider: TextGenerationProvider | None, *, enabled: bool) -> None:
        self._provider = provider
        self._enabled = enabled

    async def respond(self, request: AssistantRequest) -> AssistantResponse:
        if not self._enabled:
            return self._error(request, AssistantErrorCategory.DISABLED)
        if isinstance(request, ConversationRequest) and request.intent is ConversationIntent.DIRECT_QUERY:
            # Authorized direct retrieval and answers are owned by Laravel.
            return self._error(request, AssistantErrorCategory.UNSUPPORTED_INPUT)
        if any(fact.fact_type not in GENERATION_FACT_TYPES for fact in request.facts):
            return self._error(request, AssistantErrorCategory.UNSUPPORTED_INPUT)
        if not request.facts:
            return self._error(request, AssistantErrorCategory.INSUFFICIENT_DATA)
        if self._provider is None:
            return self._error(request, AssistantErrorCategory.UNAVAILABLE)

        try:
            provider_result = await self._provider.generate(build_provider_request(request))
        except ProviderError as exc:
            return self._error(request, self._map_provider_error(exc.category))
        except Exception:
            # Never propagate provider internals or request content to public callers.
            return self._error(request, AssistantErrorCategory.UNAVAILABLE)

        if not isinstance(provider_result, ProviderResult):
            return self._error(request, AssistantErrorCategory.INVALID_OUTPUT)

        try:
            generated = self._parse_generated(provider_result.content)
            allowed_fact_ids = {fact.fact_id for fact in request.facts}
            if any(fact_id not in allowed_fact_ids for fact_id in generated.referenced_fact_ids):
                return self._error(request, AssistantErrorCategory.INVALID_OUTPUT)
        except (ValueError, TypeError, ValidationError, json.JSONDecodeError):
            return self._error(request, AssistantErrorCategory.INVALID_OUTPUT)

        return AssistantResponse(
            request_id=request.request_id,
            status=AssistantStatus.COMPLETED,
            language=request.language,
            facts=request.facts,
            explanation=generated.explanation,
            referenced_fact_ids=generated.referenced_fact_ids,
        )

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
