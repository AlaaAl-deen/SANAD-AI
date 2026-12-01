"""HTTP endpoint for the independent Version 2 analytics contract."""

from fastapi import APIRouter

from app.analytics.service import AnalyticsComputationTimeout
from app.analytics.v2_service import calculate_analytics_v2_with_timeout
from app.core.errors import ServiceError
from app.schemas.analytics_v2_request import AnalyticsV2Request
from app.schemas.analytics_v2_response import AnalyticsV2Response

router = APIRouter(tags=["analytics-v2"])


@router.post("/analytics", response_model=AnalyticsV2Response)
def analytics_v2(request: AnalyticsV2Request) -> AnalyticsV2Response:
    """Validate and run independently isolated V2 operations."""
    try:
        return calculate_analytics_v2_with_timeout(request)
    except AnalyticsComputationTimeout:
        raise ServiceError(504, "processing_timeout", "The request could not be processed.") from None
