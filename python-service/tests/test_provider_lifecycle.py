import os
import subprocess
import sys
from pathlib import Path

import pytest
from httpx import ASGITransport, AsyncClient

from app.core.config import Settings
from app.providers.base import ProviderError, ProviderRequest, ProviderResult
from app.providers.factory import create_provider


def enabled_settings(*, provider="gemini"):
    values = {
        "_env_file": None,
        "ai_enabled": True,
        "ai_provider": provider,
    }
    if provider == "gemini":
        values.update(
            gemini_api_key="synthetic-test-key",
            gemini_model="synthetic-test-model",
        )
    return Settings(**values)


class FakeProvider:
    def __init__(self):
        self.close_count = 0

    async def generate(self, request: ProviderRequest) -> ProviderResult:
        return ProviderResult(content="fake", provider="fake", model="test")

    async def aclose(self):
        self.close_count += 1


def test_importing_factory_does_not_import_gemini_sdk():
    repository_root = Path(__file__).resolve().parents[1]
    script = "\n".join(
        (
            "import importlib",
            "import sys",
            "factory_module = importlib.import_module('app.providers.factory')",
            "importlib.reload(factory_module)",
            "if any(name == 'google.genai' or name.startswith('google.genai.') for name in sys.modules):",
            "    raise SystemExit('factory import loaded the Gemini SDK')",
        )
    )
    result = subprocess.run(
        [sys.executable, "-c", script],
        cwd=repository_root,
        env=os.environ.copy(),
        capture_output=True,
        text=True,
        check=False,
    )

    assert result.returncode == 0, result.stderr


def test_factory_registers_gemini_without_constructing_sdk_client(monkeypatch):
    from app.providers import gemini_provider

    fake = FakeProvider()
    calls = []

    def construct(settings):
        calls.append(settings)
        return fake

    monkeypatch.setattr(gemini_provider, "GeminiProvider", construct)
    sdk_modules_before = {
        name
        for name in sys.modules
        if name == "google.genai" or name.startswith("google.genai.")
    }

    provider = create_provider(enabled_settings())

    assert provider is fake
    assert len(calls) == 1
    assert calls[0].ai_provider == "gemini"
    sdk_modules_after = {
        name
        for name in sys.modules
        if name == "google.genai" or name.startswith("google.genai.")
    }
    assert sdk_modules_after == sdk_modules_before


def test_factory_does_not_construct_gemini_when_disabled(monkeypatch):
    from app.providers import gemini_provider

    def fail_if_constructed(settings):
        raise AssertionError("disabled AI must not construct Gemini")

    monkeypatch.setattr(gemini_provider, "GeminiProvider", fail_if_constructed)
    settings = Settings(_env_file=None, ai_enabled=False, gemini_model=None)

    assert create_provider(settings) is None


def test_factory_unknown_provider_fails_safely_without_fallback():
    settings = enabled_settings(provider="unknown")

    with pytest.raises(ProviderError) as error:
        create_provider(settings)

    assert str(error.value) == "provider_configuration_error"


@pytest.mark.anyio
async def test_ai_disabled_lifespan_sets_state_none_without_initializing_provider():
    from app.main import create_app

    def fail_if_constructed(settings):
        raise AssertionError("disabled startup must not construct a provider")

    application = create_app(
        settings=Settings(_env_file=None, ai_enabled=False),
        provider_factories={"gemini": fail_if_constructed},
    )

    async with application.router.lifespan_context(application):
        assert application.state.text_generation_provider is None
        assert application.state.understanding_bridge.provider is None
        assert application.state.assistant_planner.understanding_bridge is application.state.understanding_bridge
    assert application.state.text_generation_provider is None


@pytest.mark.anyio
async def test_ai_enabled_lifespan_constructs_once_stores_and_closes_owned_provider(monkeypatch):
    from app.main import create_app
    from app.providers import gemini_provider

    provider = FakeProvider()
    calls = []

    def construct(settings):
        calls.append(settings)
        return provider

    monkeypatch.setattr(gemini_provider, "GeminiProvider", construct)
    application = create_app(settings=enabled_settings())

    async with application.router.lifespan_context(application):
        assert application.state.text_generation_provider is provider
        assert application.state.assistant_service._provider is provider
        assert application.state.assistant_planner.provider is provider
        assert application.state.understanding_bridge.provider is provider
        assert application.state.assistant_planner.understanding_bridge is application.state.understanding_bridge
        assert len(calls) == 1
        assert provider.close_count == 0

    assert len(calls) == 1
    assert provider.close_count == 1
    assert application.state.text_generation_provider is None
    assert application.state.understanding_bridge is None


@pytest.mark.anyio
async def test_provider_initialization_failure_does_not_prevent_app_startup(caplog):
    from app.main import create_app

    constructor_calls = []

    def fail_initialization(settings):
        constructor_calls.append(settings.ai_provider)
        raise RuntimeError("private credential initialization detail")

    application = create_app(
        settings=enabled_settings(),
        provider_factories={"gemini": fail_initialization},
    )

    async with application.router.lifespan_context(application):
        assert application.state.text_generation_provider is None
        assert application.state.ai_provider_available is False
        assert application.state.provider_initialization_error == "provider_configuration_error"
        assert application.state.assistant_service._provider is None
        assert application.state.assistant_planner.provider is None
        assert application.state.understanding_bridge.provider is None
        assert constructor_calls == ["gemini"]
        assert "private credential initialization detail" not in caplog.text

    assert application.state.text_generation_provider is None
    assert application.state.ai_provider_available is False
    assert application.state.provider_initialization_error is None


@pytest.mark.anyio
async def test_app_serves_standalone_social_request_after_provider_initialization_failure():
    from app.main import create_app

    service_key = "synthetic-test-service-key"
    constructor_calls = []

    def fail_initialization(settings):
        constructor_calls.append(settings.ai_provider)
        raise RuntimeError("synthetic initialization detail")

    application = create_app(
        settings=Settings(
            _env_file=None,
            ai_enabled=True,
            ai_provider="gemini",
            gemini_api_key="synthetic-test-key",
            gemini_model="synthetic-test-model",
            service_api_key=service_key,
        ),
        provider_factories={"gemini": fail_initialization},
    )

    async with application.router.lifespan_context(application):
        async with AsyncClient(
            transport=ASGITransport(app=application, raise_app_exceptions=False),
            base_url="http://testserver",
            headers={"X-Service-API-Key": service_key},
        ) as client:
            response = await client.post("/api/v2/assistant/plan", json={
                "request_id": "123e4567-e89b-42d3-a456-426614174000",
                "question": "السلام عليكم",
                "context": {"timezone": "Asia/Aden", "as_of": "2026-11-30"},
            })
            thanks = await client.post("/api/v2/assistant/plan", json={
                "request_id": "123e4567-e89b-42d3-a456-426614174001",
                "question": "شكراً لك",
                "context": {"timezone": "Asia/Aden", "as_of": "2026-11-30"},
            })

    assert response.status_code == 200
    assert response.json() == {
        "status": "planned",
        "plan_type": "conversational",
        "conversational_response": "وعليكم السلام ورحمة الله وبركاته",
    }
    assert thanks.status_code == 200
    assert thanks.json() == {
        "status": "planned",
        "plan_type": "conversational",
        "conversational_response": "العفو، يسعدني مساعدتك",
    }
    assert constructor_calls == ["gemini"]


@pytest.mark.anyio
async def test_non_social_request_returns_safe_unavailable_response_after_provider_initialization_failure():
    from app.main import create_app

    service_key = "synthetic-test-service-key"
    constructor_calls = []

    def fail_initialization(settings):
        constructor_calls.append(settings.ai_provider)
        raise RuntimeError("synthetic initialization detail")

    application = create_app(
        settings=Settings(
            _env_file=None,
            ai_enabled=True,
            ai_provider="gemini",
            gemini_api_key="synthetic-test-key",
            gemini_model="synthetic-test-model",
            service_api_key=service_key,
        ),
        provider_factories={"gemini": fail_initialization},
    )

    async with application.router.lifespan_context(application):
        async with AsyncClient(
            transport=ASGITransport(app=application, raise_app_exceptions=False),
            base_url="http://testserver",
            headers={"X-Service-API-Key": service_key},
        ) as client:
            response = await client.post("/api/v2/assistant/plan", json={
                "request_id": "123e4567-e89b-42d3-a456-426614174000",
                "question": "ما آخر قراءة لضغط الدم؟",
                "context": {"timezone": "Asia/Aden", "as_of": "2026-11-30"},
            })

    assert response.status_code == 503
    assert response.json() == {
        "error": {
            "code": "planner_unavailable",
            "message": "Assistant planning is temporarily unavailable.",
        },
    }
    assert "synthetic initialization detail" not in response.text
    assert constructor_calls == ["gemini"]


@pytest.mark.anyio
async def test_unrelated_application_initialization_failure_is_not_suppressed(monkeypatch):
    from app import main

    provider = FakeProvider()
    application = main.create_app(
        settings=enabled_settings(),
        provider_factories={"gemini": lambda _settings: provider},
    )

    def fail_service_initialization(_provider, *, enabled):
        raise RuntimeError("synthetic service initialization failure")

    monkeypatch.setattr(main, "AssistantService", fail_service_initialization)

    with pytest.raises(RuntimeError, match="synthetic service initialization failure"):
        async with application.router.lifespan_context(application):
            pytest.fail("unrelated initialization failure must propagate")

    assert provider.close_count == 0  # custom provider factories remain caller-owned
    assert application.state.text_generation_provider is None
    assert application.state.text_generation_provider is None


@pytest.mark.anyio
async def test_owned_provider_is_closed_when_application_body_raises(monkeypatch):
    from app.main import create_app
    from app.providers import gemini_provider

    provider = FakeProvider()
    monkeypatch.setattr(gemini_provider, "GeminiProvider", lambda settings: provider)
    application = create_app(settings=enabled_settings())

    with pytest.raises(RuntimeError, match="application failure"):
        async with application.router.lifespan_context(application):
            raise RuntimeError("application failure")

    assert provider.close_count == 1
    assert application.state.text_generation_provider is None


@pytest.mark.anyio
async def test_injected_provider_is_not_closed_by_application():
    from app.main import create_app

    provider = FakeProvider()
    application = create_app(
        settings=enabled_settings(provider="fake"),
        provider_factories={"fake": lambda settings: provider},
    )

    async with application.router.lifespan_context(application):
        assert application.state.text_generation_provider is provider

    assert provider.close_count == 0
