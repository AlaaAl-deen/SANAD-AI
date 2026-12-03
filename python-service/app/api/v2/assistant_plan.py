from fastapi import APIRouter, Request

from app.assistant.schemas import AssistantPlanRequest, AssistantTurnPlan
from app.assistant.conversational_handler import standalone_social_reply
from app.assistant.planner import PlannerOutputError, PlannerUnavailableError
from app.core.errors import ServiceError
from app.providers.base import ProviderError, ProviderErrorCategory

router = APIRouter(tags=["assistant"])


@router.post("/assistant/plan", response_model=AssistantTurnPlan)
async def assistant_turn_plan(request: AssistantPlanRequest, http_request: Request) -> AssistantTurnPlan:
    social_reply = standalone_social_reply(request.question)
    if social_reply is not None:
        return AssistantTurnPlan.model_validate({
            "status": "planned",
            "plan_type": "conversational",
            "conversational_response": social_reply,
        })

    service = getattr(http_request.app.state, "assistant_planner", None)
    if service is None:
        raise ServiceError(503, "planner_unavailable", "Assistant planning is temporarily unavailable.")
    try:
        return await service.plan_turn(request)
    except ProviderError as exc:
        status = {
            ProviderErrorCategory.TIMEOUT: 504,
            ProviderErrorCategory.CONFIGURATION: 503,
            ProviderErrorCategory.RATE_LIMITED: 503,
            ProviderErrorCategory.UNAVAILABLE: 503,
            ProviderErrorCategory.INVALID_RESPONSE: 502,
            ProviderErrorCategory.UNSUPPORTED_CAPABILITY: 502,
            ProviderErrorCategory.UNKNOWN: 502,
        }[exc.category]
        raise ServiceError(status, exc.code, "Assistant planning is temporarily unavailable.") from None
    except PlannerUnavailableError:
        raise ServiceError(503, "planner_unavailable", "Assistant planning is temporarily unavailable.") from None
    except PlannerOutputError:
        raise ServiceError(502, "planner_invalid_output", "Assistant planning returned an invalid result.") from None
    except Exception:
        # Return a fixed safe error; never echo exception details to the client.
        raise ServiceError(500, "planner_internal_error", "Assistant planning failed.") from None
