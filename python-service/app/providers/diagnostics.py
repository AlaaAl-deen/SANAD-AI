"""Request-scoped, non-content metadata for provider diagnostics."""

from __future__ import annotations

from contextlib import contextmanager
from contextvars import ContextVar
import hashlib
import re
from collections.abc import Iterator


_SAFE_OPERATIONS = frozenset({
    "planning", "final_response_generation", "bridge_normalization",
})
_CONTEXT: ContextVar[tuple[str, str | None]] = ContextVar(
    "provider_generation_context", default=("unattributed", None),
)


def current_generation_context() -> tuple[str, str | None]:
    """Return an allowlisted operation and opaque correlation token."""
    return _CONTEXT.get()


@contextmanager
def generation_context(operation: str, request_id: str | None) -> Iterator[None]:
    """Attach safe call-site metadata without changing ProviderRequest."""
    safe_operation = operation if operation in _SAFE_OPERATIONS else "unattributed"
    correlation_id = None
    if isinstance(request_id, str) and re.fullmatch(r"[A-Za-z0-9._:-]{1,128}", request_id):
        correlation_id = hashlib.sha256(request_id.encode("utf-8")).hexdigest()[:16]
    token = _CONTEXT.set((safe_operation, correlation_id))
    try:
        yield
    finally:
        _CONTEXT.reset(token)
