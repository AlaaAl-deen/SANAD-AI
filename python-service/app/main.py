from contextlib import asynccontextmanager

from fastapi import FastAPI

from app.api.v1.router import api_router
from app.core.config import get_settings
from app.core.errors import install_error_handlers
from app.core.logging import configure_logging
from app.middleware.resource_limits import AnalyticsRequestResourceProtectionMiddleware


@asynccontextmanager
async def lifespan(app: FastAPI):
    configure_logging(get_settings().log_level)
    yield


def create_app() -> FastAPI:
    settings = get_settings()
    application = FastAPI(
        title=settings.app_name,
        version=settings.app_version,
        debug=settings.debug,
        lifespan=lifespan,
    )
    application.add_middleware(AnalyticsRequestResourceProtectionMiddleware)
    application.include_router(api_router, prefix="/api/v1")
    install_error_handlers(application)

    @application.get("/", tags=["service"])
    def root() -> dict[str, str]:
        return {"service": settings.app_name, "version": settings.app_version}

    return application


app = create_app()
