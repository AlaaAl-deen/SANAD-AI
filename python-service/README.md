# SANAD AI Intelligence Service

FastAPI intelligence service for the SANAD Care monorepo. The service retains its technical name, SANAD AI Intelligence Service, and does not connect to Laravel's database. Laravel sends authorized analytics inputs and minimized assistant facts over authenticated HTTP requests.

## Requirements

- Python 3.13
- PowerShell on Windows with Python 3.13 available as `python`

## Create and activate a virtual environment

```powershell
cd python-service
python -m venv .venv
.\.venv\Scripts\Activate.ps1
```

## Install dependencies and configure

```powershell
pip install -r requirements.txt
Copy-Item .env.example .env
```

The service reads `APP_NAME`, `APP_VERSION`, `APP_ENV`, `DEBUG`, `HOST`, `PORT`, `LOG_LEVEL`, `SERVICE_API_KEY`, `AI_ENABLED`, `AI_PROVIDER`, `AI_TIMEOUT_SECONDS`, `GEMINI_API_KEY`, and `GEMINI_MODEL` from environment variables or the local `.env` file. Gemini settings are required only when AI is enabled. The Gemini timeout is 10 seconds; the SDK is configured for one attempt without automatic retries. Do not put production secrets in this file.

## Run the service

```powershell
uvicorn app.main:app --host 127.0.0.1 --port 8001 --reload
```

- Service: <http://127.0.0.1:8001>
- Health: <http://127.0.0.1:8001/api/v1/health>
- OpenAPI docs: <http://127.0.0.1:8001/docs>

`GET /api/v1/health` is a process liveness check. It reports service name, status, and version, keeps its existing response contract, and does not inspect external dependencies or determine Gemini readiness. It makes no Gemini calls and is exempt from the service API key. Treat AI readiness as a separate deployment configuration/monitoring concern.

In production, configure Laravel's `INTELLIGENCE_SERVICE_BASE_URL` to a reachable HTTPS URL for this service. Set the same private `INTELLIGENCE_SERVICE_API_KEY` in Laravel and `SERVICE_API_KEY` here. Bind Uvicorn to an interface reachable by Laravel; the documented `127.0.0.1` command is for local development. Laravel uses a 2-second connect timeout and 12-second per-request timeout. The assistant planner and answer calls each have their own request budget.

## Run tests

```powershell
pytest -q
```

Tests use HTTPX with an in-process ASGI transport and need no database, Laravel process, Gemini access, or external network connection.
