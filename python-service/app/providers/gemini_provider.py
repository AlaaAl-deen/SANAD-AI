"""Google Gemini implementation of the provider-neutral generation contract."""

from __future__ import annotations

import asyncio
import json
import math
import re
import time
from collections.abc import Mapping, Sequence
from typing import Any

from app.core.config import Settings
from app.providers.base import (
    OperationalMetadata,
    ProviderError,
    ProviderErrorCategory,
    ProviderRequest,
    ProviderResult,
    TextGenerationProvider,
    TokenUsage,
)

_SCHEMA_KEYWORDS = {
    "$schema",
    "title",
    "description",
    "type",
    "properties",
    "required",
    "additionalProperties",
    "items",
    "enum",
    "const",
    "minimum",
    "maximum",
    "exclusiveMinimum",
    "exclusiveMaximum",
    "minLength",
    "maxLength",
    "pattern",
    "minItems",
    "maxItems",
    "minProperties",
    "maxProperties",
    "allOf",
    "anyOf",
    "oneOf",
}
_TYPE_NAMES = {"object", "array", "string", "number", "integer", "boolean", "null"}


class GeminiProvider(TextGenerationProvider):
    """Generate text through the official asynchronous Google Gen AI client."""

    def __init__(self, settings: Settings, *, client: Any | None = None) -> None:
        self._settings = settings
        self._sdk_client: Any | None = None
        if client is not None:
            # Injection seam for tests; expected client exposes models.generate_content.
            self._client = client
            return

        if settings.gemini_api_key is None or not settings.gemini_model:
            raise ProviderError(ProviderErrorCategory.CONFIGURATION) from None

        try:
            from google import genai
            from google.genai import types

            self._sdk_client = genai.Client(
                api_key=settings.gemini_api_key.get_secret_value(),
                http_options=types.HttpOptions(
                    timeout=round(settings.ai_timeout_seconds * 1000),
                    retry_options=types.HttpRetryOptions(attempts=1),
                ),
            )
            self._client = self._sdk_client.aio
        except Exception:
            # SDK initialization errors may include authentication details.
            raise ProviderError(ProviderErrorCategory.CONFIGURATION) from None

    async def generate(self, request: ProviderRequest) -> ProviderResult:
        """Generate text or validated JSON; never log prompt or provider data."""
        if not self._settings.gemini_model:
            raise ProviderError(ProviderErrorCategory.CONFIGURATION) from None

        if request.output_schema is not None:
            _ensure_supported_schema(request.output_schema)

        config: dict[str, Any] = {"system_instruction": request.system_instruction}
        if request.output_token_limit is not None:
            config["max_output_tokens"] = request.output_token_limit
        if request.output_schema is not None:
            config["response_mime_type"] = "application/json"
            config["response_json_schema"] = request.output_schema

        started = time.perf_counter()
        try:
            async with asyncio.timeout(self._settings.ai_timeout_seconds):
                response = await self._client.models.generate_content(
                    model=self._settings.gemini_model,
                    contents=request.task_input,
                    config=config,
                )
        except TimeoutError:
            raise ProviderError(ProviderErrorCategory.TIMEOUT, retryable=True) from None
        except asyncio.CancelledError:
            # Let caller cancellation propagate; asyncio.timeout cancels and waits
            # for the in-flight SDK coroutine rather than detaching a task.
            raise
        except (TypeError, ValueError):
            if request.output_schema is not None:
                raise ProviderError(ProviderErrorCategory.UNSUPPORTED_CAPABILITY) from None
            raise ProviderError(ProviderErrorCategory.UNKNOWN) from None
        except Exception as exc:
            category, retryable = _normalize_sdk_error(exc, has_schema=request.output_schema is not None)
            raise ProviderError(category, retryable=retryable) from None

        try:
            text = getattr(response, "text", None)
        except Exception:
            raise ProviderError(ProviderErrorCategory.INVALID_RESPONSE) from None
        if not isinstance(text, str) or not text.strip():
            raise ProviderError(ProviderErrorCategory.INVALID_RESPONSE) from None

        content: str | dict[str, Any] = text
        if request.output_schema is not None:
            try:
                parsed = json.loads(
                    text,
                    parse_constant=_reject_non_json_constant,
                )
            except (TypeError, ValueError):
                raise ProviderError(ProviderErrorCategory.INVALID_RESPONSE) from None
            if _contains_non_finite_number(parsed):
                raise ProviderError(ProviderErrorCategory.INVALID_RESPONSE) from None
            if not isinstance(parsed, dict):
                raise ProviderError(ProviderErrorCategory.INVALID_RESPONSE) from None
            try:
                _validate_schema_value(parsed, request.output_schema)
            except (TypeError, ValueError, re.error):
                raise ProviderError(ProviderErrorCategory.INVALID_RESPONSE) from None
            content = parsed

        try:
            usage = _usage_metadata(getattr(response, "usage_metadata", None))
        except (TypeError, ValueError):
            raise ProviderError(ProviderErrorCategory.INVALID_RESPONSE) from None
        latency_ms = max(0, round((time.perf_counter() - started) * 1000))
        try:
            return ProviderResult(
                content=content,
                provider="gemini",
                model=self._settings.gemini_model,
                usage=usage,
                operational=OperationalMetadata(
                    latency_ms=latency_ms,
                    finish_reason=_finish_reason(response),
                ),
            )
        except (TypeError, ValueError):
            raise ProviderError(ProviderErrorCategory.INVALID_RESPONSE) from None

    async def aclose(self) -> None:
        """Close the SDK's asynchronous client when this adapter is retired."""
        if self._sdk_client is not None:
            await self._client.aclose()
            self._sdk_client = None


def _normalize_sdk_error(
    error: Exception, *, has_schema: bool
) -> tuple[ProviderErrorCategory, bool]:
    """Map documented SDK/transport error types and HTTP codes without details."""
    names = {cls.__name__ for cls in type(error).__mro__}
    name = type(error).__name__
    if name in {"UnknownApiResponseError", "APIResponseValidationError"}:
        return ProviderErrorCategory.INVALID_RESPONSE, False
    if isinstance(error, TimeoutError) or _is_sdk_transport_error(error, "timeout"):
        return ProviderErrorCategory.TIMEOUT, True

    if _is_sdk_api_error(error, names):
        status = getattr(error, "code", None)
        if not isinstance(status, int) or isinstance(status, bool):
            status = getattr(error, "status_code", None)
    else:
        status = None

    if isinstance(status, int) and not isinstance(status, bool):
        if status in {401, 403}:
            return ProviderErrorCategory.CONFIGURATION, False
        if status == 429:
            return ProviderErrorCategory.RATE_LIMITED, True
        if status in {408, 504}:
            return ProviderErrorCategory.TIMEOUT, True
        if status in {500, 502, 503}:
            return ProviderErrorCategory.UNAVAILABLE, True
        if status == 400 and has_schema:
            return ProviderErrorCategory.UNSUPPORTED_CAPABILITY, False
        if status == 400:
            return ProviderErrorCategory.CONFIGURATION, False

    if _is_sdk_transport_error(error, "unavailable"):
        return ProviderErrorCategory.UNAVAILABLE, True
    return ProviderErrorCategory.UNKNOWN, False


def _is_sdk_api_error(error: Exception, mro_names: set[str]) -> bool:
    """Recognize the pinned SDK APIError hierarchy, including its subclasses."""
    try:
        from google.genai.errors import APIError
    except ImportError:
        # Allows isolated tests to use SDK-shaped fake exceptions without the SDK.
        return bool(mro_names & {"APIError", "ClientError", "ServerError"})
    return isinstance(error, APIError) or bool(
        mro_names & {"APIError", "ClientError", "ServerError"}
    )


def _is_sdk_transport_error(error: Exception, kind: str) -> bool:
    """Recognize SDK-supported transport exception classes and their subclasses."""
    try:
        import httpx2
    except ImportError:
        httpx2 = None
    try:
        import httpx
    except ImportError:
        httpx = None
    try:
        import aiohttp
    except ImportError:
        aiohttp = None

    if kind == "timeout":
        classes = tuple(
            cls
            for cls in (
                getattr(httpx2, "TimeoutException", None),
                getattr(httpx, "TimeoutException", None),
            )
            if isinstance(cls, type)
        )
        return isinstance(error, classes) or any(
            cls.__name__ == "TimeoutException" for cls in type(error).__mro__
        )

    classes = tuple(
        cls
        for cls in (
            getattr(httpx2, "ConnectError", None),
            getattr(httpx, "ConnectError", None),
            getattr(aiohttp, "ClientConnectorError", None),
            getattr(aiohttp, "ClientOSError", None),
            getattr(aiohttp, "ServerDisconnectedError", None),
        )
        if isinstance(cls, type)
    )
    return isinstance(error, classes) or bool(
        {cls.__name__ for cls in type(error).__mro__}
        & {"ConnectError", "ClientConnectorError", "ClientOSError", "ServerDisconnectedError"}
    )


def _finish_reason(response: Any) -> str:
    candidates = getattr(response, "candidates", None)
    if not candidates:
        prompt_feedback = getattr(response, "prompt_feedback", None)
        if getattr(prompt_feedback, "block_reason", None) not in (None, 0, "BLOCK_REASON_UNSPECIFIED"):
            return "blocked"
        return "unknown"

    reason = getattr(candidates[0], "finish_reason", None)
    name = getattr(reason, "name", None) or str(reason).rsplit(".", 1)[-1]
    normalized = name.upper()
    if normalized in {"STOP", "FINISH_REASON.STOP"}:
        return "complete"
    if normalized in {"MAX_TOKENS", "FINISH_REASON.MAX_TOKENS"}:
        return "length"
    if normalized in {
        "SAFETY",
        "BLOCKLIST",
        "PROHIBITED_CONTENT",
        "SPII",
        "RECITATION",
        "IMAGE_SAFETY",
    }:
        return "blocked"
    return "unknown"


def _usage_metadata(metadata: Any) -> TokenUsage | None:
    if metadata is None:
        return None
    prompt = getattr(metadata, "prompt_token_count", None)
    candidates = getattr(metadata, "candidates_token_count", None)
    if prompt is None and candidates is None:
        return None
    return TokenUsage(input_tokens=prompt, output_tokens=candidates)


def _reject_non_json_constant(_constant: str) -> None:
    raise ValueError("non-standard JSON constant")


def _contains_non_finite_number(value: Any) -> bool:
    if isinstance(value, float):
        return not math.isfinite(value)
    if isinstance(value, dict):
        return any(_contains_non_finite_number(child) for child in value.values())
    if isinstance(value, list):
        return any(_contains_non_finite_number(child) for child in value)
    return False


def _ensure_supported_schema(schema: Mapping[str, Any], *, root: bool = True) -> None:
    """Reject unsupported JSON Schema features before sending the request."""
    unknown = set(schema) - _SCHEMA_KEYWORDS
    if unknown:
        raise ProviderError(ProviderErrorCategory.UNSUPPORTED_CAPABILITY) from None
    schema_type = schema.get("type")
    if schema_type is not None and (
        not isinstance(schema_type, str) or schema_type not in _TYPE_NAMES
    ):
        raise ProviderError(ProviderErrorCategory.UNSUPPORTED_CAPABILITY) from None
    if root and schema_type not in (None, "object"):
        raise ProviderError(ProviderErrorCategory.UNSUPPORTED_CAPABILITY) from None
    properties = schema.get("properties", {})
    if not isinstance(properties, Mapping):
        raise ProviderError(ProviderErrorCategory.UNSUPPORTED_CAPABILITY) from None
    for child in properties.values():
        if not isinstance(child, Mapping):
            raise ProviderError(ProviderErrorCategory.UNSUPPORTED_CAPABILITY) from None
        _ensure_supported_schema(child, root=False)
    items = schema.get("items")
    if items is not None:
        if not isinstance(items, Mapping):
            raise ProviderError(ProviderErrorCategory.UNSUPPORTED_CAPABILITY) from None
        _ensure_supported_schema(items, root=False)
    additional = schema.get("additionalProperties")
    if isinstance(additional, Mapping):
        _ensure_supported_schema(additional, root=False)
    elif additional is not None and not isinstance(additional, bool):
        raise ProviderError(ProviderErrorCategory.UNSUPPORTED_CAPABILITY) from None
    for keyword in ("allOf", "anyOf", "oneOf"):
        alternatives = schema.get(keyword)
        if alternatives is not None:
            if not isinstance(alternatives, Sequence) or isinstance(alternatives, (str, bytes)):
                raise ProviderError(ProviderErrorCategory.UNSUPPORTED_CAPABILITY) from None
            for child in alternatives:
                if not isinstance(child, Mapping):
                    raise ProviderError(ProviderErrorCategory.UNSUPPORTED_CAPABILITY) from None
                _ensure_supported_schema(child, root=False)
    if "required" in schema and (
        not isinstance(schema["required"], list)
        or any(not isinstance(key, str) for key in schema["required"])
    ):
        raise ProviderError(ProviderErrorCategory.UNSUPPORTED_CAPABILITY) from None
    if "enum" in schema and not isinstance(schema["enum"], list):
        raise ProviderError(ProviderErrorCategory.UNSUPPORTED_CAPABILITY) from None
    for keyword in (
        "minimum",
        "maximum",
        "exclusiveMinimum",
        "exclusiveMaximum",
    ):
        if keyword in schema and (
            not isinstance(schema[keyword], (int, float))
            or isinstance(schema[keyword], bool)
            or not math.isfinite(schema[keyword])
        ):
            raise ProviderError(ProviderErrorCategory.UNSUPPORTED_CAPABILITY) from None
    for keyword in ("minLength", "maxLength", "minItems", "maxItems", "minProperties", "maxProperties"):
        if keyword in schema and (
            not isinstance(schema[keyword], int)
            or isinstance(schema[keyword], bool)
            or schema[keyword] < 0
        ):
            raise ProviderError(ProviderErrorCategory.UNSUPPORTED_CAPABILITY) from None
    if "pattern" in schema:
        try:
            re.compile(schema["pattern"])
        except (TypeError, re.error):
            raise ProviderError(ProviderErrorCategory.UNSUPPORTED_CAPABILITY) from None


def _validate_schema_value(value: Any, schema: Mapping[str, Any]) -> None:
    """Validate the supported JSON Schema subset without returning provider data."""
    expected = schema.get("type")
    checks = {
        "object": lambda v: isinstance(v, dict),
        "array": lambda v: isinstance(v, list),
        "string": lambda v: isinstance(v, str),
        "number": lambda v: isinstance(v, (int, float)) and not isinstance(v, bool) and math.isfinite(v),
        "integer": lambda v: (
            isinstance(v, int) and not isinstance(v, bool)
        ) or (
            isinstance(v, float) and math.isfinite(v) and v.is_integer()
        ),
        "boolean": lambda v: isinstance(v, bool),
        "null": lambda v: v is None,
    }
    if expected is not None and not checks[expected](value):
        raise ValueError("value does not match schema")
    if "enum" in schema and value not in schema["enum"]:
        raise ValueError("value is not in schema enum")
    if "const" in schema and value != schema["const"]:
        raise ValueError("value does not match schema const")

    if isinstance(value, dict):
        required = schema.get("required", [])
        if not isinstance(required, list) or any(not isinstance(key, str) for key in required):
            raise ValueError("invalid required schema")
        if any(key not in value for key in required):
            raise ValueError("required value missing")
        properties = schema.get("properties", {})
        for key, child_value in value.items():
            if key in properties:
                _validate_schema_value(child_value, properties[key])
            elif schema.get("additionalProperties") is False:
                raise ValueError("unexpected property")
            elif isinstance(schema.get("additionalProperties"), Mapping):
                _validate_schema_value(child_value, schema["additionalProperties"])
        _check_range(len(value), schema, "minProperties", "maxProperties")
    elif isinstance(value, list):
        _check_range(len(value), schema, "minItems", "maxItems")
        if isinstance(schema.get("items"), Mapping):
            for item in value:
                _validate_schema_value(item, schema["items"])
    elif isinstance(value, str):
        _check_range(len(value), schema, "minLength", "maxLength")
        if "pattern" in schema and re.search(schema["pattern"], value) is None:
            raise ValueError("value does not match schema pattern")
    elif isinstance(value, (int, float)) and not isinstance(value, bool):
        for keyword, comparator in (
            ("minimum", lambda actual, limit: actual >= limit),
            ("maximum", lambda actual, limit: actual <= limit),
            ("exclusiveMinimum", lambda actual, limit: actual > limit),
            ("exclusiveMaximum", lambda actual, limit: actual < limit),
        ):
            if keyword in schema and not comparator(value, schema[keyword]):
                raise ValueError("number outside schema bounds")

    for keyword in ("allOf", "anyOf", "oneOf"):
        alternatives = schema.get(keyword)
        if alternatives is None:
            continue
        matched = 0
        for alternative in alternatives:
            try:
                _validate_schema_value(value, alternative)
            except (TypeError, ValueError, re.error):
                continue
            matched += 1
        if (keyword == "allOf" and matched != len(alternatives)) or (
            keyword == "anyOf" and matched == 0
        ) or (keyword == "oneOf" and matched != 1):
            raise ValueError("value does not match schema alternatives")


def _check_range(value: int, schema: Mapping[str, Any], minimum: str, maximum: str) -> None:
    if minimum in schema and value < schema[minimum]:
        raise ValueError("value below schema minimum")
    if maximum in schema and value > schema[maximum]:
        raise ValueError("value above schema maximum")

