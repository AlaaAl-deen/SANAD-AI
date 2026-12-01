"""Private subprocess entry point for bounded V2 analytics computation."""

import sys

from app.analytics.v2_service import calculate_analytics_v2
from app.schemas.analytics_v2_request import AnalyticsV2Request


def main() -> int:
    try:
        request = AnalyticsV2Request.model_validate_json(sys.stdin.buffer.read())
        response = calculate_analytics_v2(request)
        sys.stdout.write(response.model_dump_json())
        return 0
    except Exception:
        # Never emit exception text, request data, or a traceback.
        return 1


if __name__ == "__main__":
    raise SystemExit(main())
