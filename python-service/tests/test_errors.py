import logging

import pytest
from fastapi import FastAPI, HTTPException
from httpx import ASGITransport, AsyncClient

from app.core.errors import ServiceError, install_error_handlers
from app.core.logging import configure_logging

pytestmark = pytest.mark.anyio


@pytest.fixture
async def error_client():
    application = FastAPI()
    install_error_handlers(application)

    @application.get("/http-sensitive")
    async def http_sensitive():
        raise HTTPException(
            status_code=418,
            detail="credential=do-not-return-this",
            headers={"X-Error-Context": "preserved"},
        )

    @application.get("/validation")
    async def validation(value: int):
        return {"value": value}

    @application.get("/unexpected")
    async def unexpected():
        raise RuntimeError("database password=do-not-return-this")

    @application.get("/service-error")
    async def service_error():
        raise ServiceError(409, "conflict", "The request cannot be completed.")

    async with AsyncClient(
        transport=ASGITransport(app=application, raise_app_exceptions=False),
        base_url="http://testserver",
    ) as client:
        yield client


async def test_http_exception_hides_arbitrary_detail_and_preserves_status_and_headers(error_client):
    response = await error_client.get("/http-sensitive")

    assert response.status_code == 418
    assert response.headers["x-error-context"] == "preserved"
    assert response.json() == {
        "error": {"code": "http_error", "message": "Request failed."}
    }
    assert "do-not-return-this" not in response.text


async def test_validation_error_does_not_echo_rejected_input(error_client):
    response = await error_client.get("/validation", params={"value": "secret-input-value"})

    assert response.status_code == 422
    assert response.json()["error"]["code"] == "validation_error"
    assert response.json()["error"]["message"] == "Request validation failed."
    assert "secret-input-value" not in response.text


async def test_unexpected_exception_returns_generic_safe_response(error_client):
    response = await error_client.get("/unexpected")

    assert response.status_code == 500
    assert response.json() == {
        "error": {"code": "internal_error", "message": "An internal error occurred."}
    }
    assert "database password" not in response.text
    assert "do-not-return-this" not in response.text


async def test_service_error_preserves_public_structure_and_status(error_client):
    response = await error_client.get("/service-error")

    assert response.status_code == 409
    assert response.json() == {
        "error": {"code": "conflict", "message": "The request cannot be completed."}
    }


def test_environment_variables_override_configuration_defaults(monkeypatch):
    monkeypatch.setenv("APP_NAME", "Configured Service")
    monkeypatch.setenv("APP_VERSION", "0.2.0")
    monkeypatch.setenv("APP_ENV", "test")
    monkeypatch.setenv("DEBUG", "true")
    monkeypatch.setenv("HOST", "0.0.0.0")
    monkeypatch.setenv("PORT", "8123")
    monkeypatch.setenv("LOG_LEVEL", "DEBUG")

    from app.core.config import Settings

    settings = Settings(_env_file=None)

    assert settings.app_name == "Configured Service"
    assert settings.app_version == "0.2.0"
    assert settings.app_env == "test"
    assert settings.debug is True
    assert settings.host == "0.0.0.0"
    assert settings.port == 8123
    assert settings.log_level == "DEBUG"


def test_logging_preserves_existing_root_and_service_handlers(monkeypatch):
    root = logging.getLogger()
    original_root_handlers = root.handlers[:]
    original_root_level = root.level
    service_logger = logging.Logger("sanad_ai_test")
    existing_handler = logging.NullHandler()
    service_logger.addHandler(existing_handler)
    monkeypatch.setattr(logging, "getLogger", lambda name=None: service_logger)

    configure_logging("WARNING")

    assert root.handlers == original_root_handlers
    assert root.level == original_root_level
    assert service_logger.handlers == [existing_handler]
    assert service_logger.level == logging.WARNING
