from fastapi.testclient import TestClient
from fastapi import FastAPI, Request

from app.analytics import v2_service
from app.api.v2 import analytics as endpoint
from app.core.config import Settings
from app.main import create_app
from app.middleware.resource_limits import AnalyticsRequestResourceProtectionMiddleware, MAX_READINGS_PER_ARRAY
from test_analytics_v2 import valid_request


def _client() -> TestClient:
    application = create_app(
        settings=Settings(_env_file=None, ai_enabled=False, service_api_key="synthetic-test-service-key")
    )
    return TestClient(application)


def test_v2_http_route_is_registered_and_returns_v2_response(monkeypatch):
    monkeypatch.setattr(endpoint, "calculate_analytics_v2_with_timeout", v2_service.calculate_analytics_v2)
    response = _client().post(
        "/api/v2/analytics",
        json=valid_request(),
        headers={"X-Service-API-Key": "synthetic-test-service-key"},
    )
    assert response.status_code == 200, response.text
    body = response.json()
    assert body["contract_version"] == "2"
    assert body["request_id"] == valid_request()["request_id"]
    assert [result["operation_id"] for result in body["results"]] == [
        "op_ag", "op_ext", "op_daily", "op_missing"
    ]


def test_v2_http_authentication_rejects_missing_and_invalid_keys():
    client = _client()
    missing = client.post("/api/v2/analytics", json={})
    invalid = client.post(
        "/api/v2/analytics",
        json={},
        headers={"X-Service-API-Key": "wrong"},
    )
    assert missing.status_code == 401
    assert invalid.status_code == 401
    assert missing.json()["error"]["code"] == "service_authentication_failed"
    assert invalid.json()["error"]["code"] == "service_authentication_failed"


def test_v2_http_validation_and_timeout_errors_are_safe(monkeypatch):
    client = _client()
    invalid = client.post(
        "/api/v2/analytics",
        json={**valid_request(), "unknown": "rejected"},
        headers={"X-Service-API-Key": "synthetic-test-service-key"},
    )
    monkeypatch.setattr(endpoint, "calculate_analytics_v2_with_timeout", lambda request: (_ for _ in ()).throw(v2_service.AnalyticsComputationTimeout()))
    timeout = client.post(
        "/api/v2/analytics",
        json=valid_request(),
        headers={"X-Service-API-Key": "synthetic-test-service-key"},
    )
    assert invalid.status_code == 422
    assert invalid.json()["error"]["code"] == "validation_error"
    assert timeout.status_code == 504
    assert timeout.json()["error"]["code"] == "processing_timeout"


def test_v2_http_resource_middleware_rejects_over_limit_reading_set_array():
    application = FastAPI()
    application.add_middleware(AnalyticsRequestResourceProtectionMiddleware)

    @application.post("/api/v2/analytics")
    async def analytics_stub(request: Request):
        return {"size": len(await request.body())}

    payload = {
        "reading_sets": [{
            "blood_pressure_readings": [None] * (MAX_READINGS_PER_ARRAY + 1),
            "blood_glucose_readings": [],
        }],
    }
    response = TestClient(application).post("/api/v2/analytics", json=payload)
    assert response.status_code == 422
    assert response.json()["error"]["code"] == "analysis_limit_exceeded"
