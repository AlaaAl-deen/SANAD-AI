import pytest
from pydantic import ValidationError

from app.core.config import Settings
from app.providers.base import (
    ProviderError,
    ProviderErrorCategory,
    ProviderRequest,
    ProviderResult,
    TextGenerationProvider,
)
from app.providers.factory import create_provider


def settings_without_env(**values) -> Settings:
    return Settings(_env_file=None, **values)


def test_ai_settings_default_to_disabled_gemini_and_ten_second_timeout():
    settings = settings_without_env()

    assert settings.ai_enabled is False
    assert settings.ai_provider == "gemini"
    assert settings.ai_timeout_seconds == 10.0
    assert settings.gemini_api_key is None
    assert settings.gemini_model is None


def test_valid_gemini_settings_are_accepted():
    settings = settings_without_env(
        ai_enabled=True,
        ai_provider="gemini",
        gemini_api_key="placeholder-secret",
        gemini_model="approved-model",
    )

    assert settings.ai_enabled is True
    assert settings.gemini_model == "approved-model"


@pytest.mark.parametrize("timeout", [0, -1, 10.01, 120.1, "not-a-number"])
def test_invalid_timeout_values_are_rejected(timeout):
    with pytest.raises(ValidationError):
        settings_without_env(ai_timeout_seconds=timeout)


def test_boolean_timeout_is_rejected():
    with pytest.raises(ValidationError):
        settings_without_env(ai_timeout_seconds=True)


def test_ai_settings_load_uppercase_environment_names(monkeypatch):
    monkeypatch.setenv("AI_ENABLED", "true")
    monkeypatch.setenv("AI_PROVIDER", "gemini")
    monkeypatch.setenv("AI_TIMEOUT_SECONDS", "10")
    monkeypatch.setenv("GEMINI_API_KEY", "placeholder-secret")
    monkeypatch.setenv("GEMINI_MODEL", "approved-model")

    settings = Settings(_env_file=None)

    assert settings.ai_enabled is True
    assert settings.ai_provider == "gemini"
    assert settings.ai_timeout_seconds == 10
    assert settings.gemini_model == "approved-model"


def test_gemini_credentials_are_not_required_while_ai_is_disabled():
    settings = settings_without_env(ai_enabled=False, gemini_api_key=None)

    assert settings.gemini_api_key is None


def test_general_settings_load_with_incomplete_enabled_gemini_configuration():
    settings = settings_without_env(ai_enabled=True, ai_provider="gemini")

    assert settings.ai_enabled is True
    assert settings.gemini_api_key is None
    assert settings.gemini_model is None


@pytest.mark.parametrize(
    ("api_key", "model"),
    [
        (None, "approved-model"),
        ("placeholder-secret", None),
        ("placeholder-secret", "   "),
        ("placeholder-secret", "m" * 129),
    ],
    ids=["missing-key", "missing-model", "blank-model", "model-too-long"],
)
def test_explicit_gemini_configuration_validation_rejects_missing_or_invalid_values(api_key, model):
    settings = settings_without_env(
        ai_enabled=True,
        ai_provider="gemini",
        gemini_api_key=api_key,
        gemini_model=model,
    )

    with pytest.raises(ValueError):
        settings.validate_gemini_provider_configuration()


def test_secret_is_masked_in_representation_and_serialization():
    secret = "never-print-this-secret"
    settings = settings_without_env(gemini_api_key=secret)

    assert secret not in repr(settings)
    assert secret not in settings.model_dump_json()


def test_factory_returns_none_when_ai_is_disabled_without_constructing_provider():
    calls = []

    def constructor(settings):
        calls.append(settings)
        raise AssertionError("disabled factory must not construct")

    provider = create_provider(
        settings_without_env(),
        provider_factories={"gemini": constructor},
    )

    assert provider is None
    assert calls == []


def test_factory_selects_registered_fake_using_server_settings():
    class FakeProvider:
        async def generate(self, request: ProviderRequest) -> ProviderResult:
            return ProviderResult(content="fake", provider="fake", model="test")

    fake = FakeProvider()
    received = []

    def construct(settings):
        received.append(settings.ai_provider)
        return fake

    settings = settings_without_env(ai_enabled=True, ai_provider="fake")
    provider = create_provider(settings, provider_factories={"fake": construct})

    assert isinstance(provider, TextGenerationProvider)
    assert provider is fake
    assert received == ["fake"]


def test_factory_fails_safely_for_unregistered_provider_without_fallback():
    calls = []

    def gemini_constructor(settings):
        calls.append("gemini")
        return object()

    settings = settings_without_env(ai_enabled=True, ai_provider="unknown")

    with pytest.raises(ProviderError) as error:
        create_provider(settings, provider_factories={"gemini": gemini_constructor})

    assert error.value.category is ProviderErrorCategory.CONFIGURATION
    assert str(error.value) == "provider_configuration_error"
    assert calls == []


def test_factory_hides_provider_constructor_exception_message():
    sensitive_message = "credential=must-not-escape"

    def failing_constructor(settings):
        raise RuntimeError(sensitive_message)

    settings = settings_without_env(ai_enabled=True, ai_provider="fake")

    with pytest.raises(ProviderError) as error:
        create_provider(settings, provider_factories={"fake": failing_constructor})

    assert error.value.category is ProviderErrorCategory.CONFIGURATION
    assert str(error.value) == "provider_configuration_error"
    assert sensitive_message not in str(error.value)


def test_explicitly_empty_registry_does_not_construct_or_fallback():
    calls = []

    def fallback_constructor(settings):
        calls.append(settings.ai_provider)
        raise AssertionError("empty registry must not use a fallback")

    settings = settings_without_env(ai_enabled=True, ai_provider="fake")

    with pytest.raises(ProviderError) as error:
        create_provider(settings, provider_factories={})

    assert error.value.category is ProviderErrorCategory.CONFIGURATION
    assert calls == []


@pytest.mark.parametrize(
    ("api_key", "model"),
    [
        (None, "approved-model"),
        ("placeholder-secret", None),
        ("placeholder-secret", "   "),
        ("placeholder-secret", "m" * 129),
    ],
    ids=["missing-key", "missing-model", "blank-model", "model-too-long"],
)
def test_factory_rejects_invalid_gemini_configuration_without_constructing_provider(api_key, model):
    settings = settings_without_env(
        ai_enabled=True,
        ai_provider="gemini",
        gemini_api_key=api_key,
        gemini_model=model,
    )
    constructor_calls = []

    def constructor(_settings):
        constructor_calls.append(True)
        raise AssertionError("invalid configuration must be rejected before construction")

    with pytest.raises(ProviderError) as error:
        create_provider(settings, provider_factories={"gemini": constructor})

    assert error.value.category is ProviderErrorCategory.CONFIGURATION
    assert str(error.value) == "provider_configuration_error"
    assert constructor_calls == []


def test_gemini_model_whitespace_is_trimmed_when_provider_configuration_is_valid():
    settings = settings_without_env(
        ai_enabled=True,
        ai_provider="gemini",
        gemini_api_key="placeholder-secret",
        gemini_model="  approved-model  ",
    )

    settings.validate_gemini_provider_configuration()

    assert settings.gemini_model == "approved-model"



