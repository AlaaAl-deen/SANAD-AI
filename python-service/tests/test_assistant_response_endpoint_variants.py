"""Focused HTTP coverage for fact-grounded and fact-free response variants."""

import asyncio

from httpx import ASGITransport, AsyncClient

from app.assistant.schemas import AssistantResponse, AssistantStatus, EducationResponse
from app.core.config import Settings
from app.main import create_app
from app.providers.base import ProviderRequest, ProviderResult

SERVICE_API_KEY = "synthetic-test-service-key"
REQUEST_ID = "b645fbe5-093d-4aab-ae4b-d680035f12ac"


class FixedProvider:
    def __init__(self, content):
        self.content = content
        self.calls = []

    async def generate(self, request: ProviderRequest) -> ProviderResult:
        self.calls.append(request)
        return ProviderResult(content=self.content, provider="fake", model="test-model")


def _education_payload():
    return {
        "request_id": REQUEST_ID,
        "request_type": "education",
        "language": "ar",
        "question": "ما المقصود بمقاومة الإنسولين؟",
        "facts": [],
    }


def _grounded_payload():
    return {
        "request_id": REQUEST_ID,
        "request_type": "summary",
        "language": "ar",
        "context": {"period": "7d", "timezone": "Asia/Aden", "as_of": "2026-11-30"},
        "facts": [{
            "fact_id": "f_1234abcd",
            "fact_type": "reading_count",
            "value": {"kind": "count", "metric": "bp_reading_count", "value": 4},
        }],
    }


def _post(payload, provider_content=None, *, invalid_response=None):
    async def run():
        provider = FixedProvider(provider_content or {
            "explanation": "تتضمن الفترة أربعة قياسات.",
            "referenced_fact_ids": ["f_1234abcd"],
        })
        app = create_app(
            settings=Settings(
                _env_file=None,
                ai_enabled=True,
                ai_provider="fake",
                service_api_key=SERVICE_API_KEY,
            ),
            provider_factories={"fake": lambda settings: provider},
        )
        async with app.router.lifespan_context(app):
            if invalid_response is not None:
                class InvalidResponseService:
                    async def respond(self, request):
                        return invalid_response
                app.state.assistant_service = InvalidResponseService()
            async with AsyncClient(
                transport=ASGITransport(app=app, raise_app_exceptions=False),
                base_url="http://testserver",
                headers={"X-Service-API-Key": SERVICE_API_KEY},
            ) as client:
                response = await client.post("/api/v1/assistant", json=payload)
        return response, provider

    return asyncio.run(run())


def test_http_accepts_fact_free_education_response():
    response, provider = _post(
        _education_payload(),
        {"explanation": "مقاومة الإنسولين تعني أن استجابة الخلايا للإنسولين تقل."},
    )

    assert response.status_code == 200, response.text
    parsed = EducationResponse.model_validate_json(response.text)
    assert parsed.status is AssistantStatus.COMPLETED
    assert parsed.facts == [] and parsed.referenced_fact_ids == []
    assert len(provider.calls) == 1


def test_http_still_accepts_existing_fact_grounded_response():
    response, provider = _post(_grounded_payload())

    assert response.status_code == 200, response.text
    parsed = AssistantResponse.model_validate_json(response.text)
    assert parsed.status is AssistantStatus.COMPLETED
    assert parsed.referenced_fact_ids == ["f_1234abcd"]
    assert len(provider.calls) == 1


def test_http_rejects_invalid_education_response_safely():
    invalid = {
        "request_id": REQUEST_ID,
        "status": "completed",
        "language": "ar",
        "facts": [],
        "explanation": "إجابة غير صالحة.",
        "referenced_fact_ids": ["f_missing1"],
        "error_category": None,
    }
    response, _ = _post(_education_payload(), invalid_response=invalid)

    assert response.status_code == 500
    assert response.json() == {"error": {"code": "internal_error", "message": "An internal error occurred."}}
    assert "f_missing1" not in response.text


def test_http_rejects_fact_grounded_output_without_required_references():
    response, _ = _post(_grounded_payload(), {"explanation": "إجابة بلا مرجع."})

    assert response.status_code == 200, response.text
    parsed = AssistantResponse.model_validate_json(response.text)
    assert parsed.status is AssistantStatus.ERROR
    assert parsed.error_category == "invalid_output"
    assert parsed.facts == [] and parsed.referenced_fact_ids == []
