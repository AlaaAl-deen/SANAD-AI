from fastapi import APIRouter, Request

from app.assistant.schemas import AssistantPlanRequest, AssistantTurnPlan

router = APIRouter(tags=["assistant"])


@router.post("/assistant/plan", response_model=AssistantTurnPlan)
async def assistant_turn_plan(request: AssistantPlanRequest, http_request: Request) -> AssistantTurnPlan:
    service = getattr(http_request.app.state, "assistant_planner", None)
    if service is None:
        return AssistantTurnPlan(status="ambiguous", plan_type=None, query_type=None, metric=None,
            start_date=None, end_date=None, periods=[], operations=[])
    try:
        return await service.plan_turn(request)
    except Exception:
        return AssistantTurnPlan(status="ambiguous", plan_type=None, query_type=None, metric=None,
            start_date=None, end_date=None, periods=[], operations=[])
