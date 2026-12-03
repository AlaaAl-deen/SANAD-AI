from functools import lru_cache
from typing import Annotated, Literal

from pydantic import Field, SecretStr, StringConstraints, field_validator
from pydantic_settings import BaseSettings, SettingsConfigDict

ProviderName = Annotated[str, StringConstraints(pattern=r"^[a-z][a-z0-9_-]{0,31}$")]
class Settings(BaseSettings):
    model_config = SettingsConfigDict(
        env_file=".env",
        env_file_encoding="utf-8",
        extra="ignore",
        hide_input_in_errors=True,
    )

    app_name: str = "SANAD AI Intelligence Service"
    app_version: str = "0.1.0"
    app_env: str = "development"
    debug: bool = False
    host: str = "127.0.0.1"
    port: int = Field(default=8001, ge=1, le=65535)
    log_level: Literal["DEBUG", "INFO", "WARNING", "ERROR", "CRITICAL"] = "INFO"
    ai_enabled: bool = False
    ai_provider: ProviderName = "gemini"
    # Must stay below Laravel's 12-second per-request deadline.
    ai_timeout_seconds: float = Field(default=10.0, gt=0, le=10)
    service_api_key: SecretStr | None = Field(default=None, repr=False)
    gemini_api_key: SecretStr | None = Field(default=None, repr=False)
    # Provider-specific validity is checked by the provider factory so a
    # missing Gemini configuration cannot prevent local application startup.
    gemini_model: str | None = None

    @field_validator("ai_timeout_seconds", mode="before")
    @classmethod
    def reject_boolean_duration_values(cls, value: object) -> object:
        if isinstance(value, bool):
            raise ValueError("duration settings must be numeric values")
        return value

    def validate_gemini_provider_configuration(self) -> None:
        """Validate Gemini-only requirements at provider initialization time."""
        if self.ai_provider != "gemini":
            return
        if self.gemini_api_key is None or not self.gemini_api_key.get_secret_value().strip():
            raise ValueError("GEMINI_API_KEY is required when Gemini is enabled")
        if self.gemini_model is None or not self.gemini_model.strip():
            raise ValueError("GEMINI_MODEL is required when Gemini is enabled")
        model = self.gemini_model.strip()
        if len(model) > 128:
            raise ValueError("GEMINI_MODEL must contain at most 128 characters")
        # The previous constrained setting stripped surrounding whitespace.
        self.gemini_model = model


@lru_cache
def get_settings() -> Settings:
    return Settings()
