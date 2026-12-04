# SANAD Care — سند للرعاية الصحية الأسرية

**Real Problems. Smart Solutions.**

SANAD Care is a family-centered health management web application for organizing patient profiles, tracking health readings, coordinating caregiver access, and providing analytics and AI-assisted health conversations. It is a hackathon project built as a Laravel modular monolith with a separate Python intelligence service.

> **بالعربية:** سند للرعاية الصحية الأسرية يساعد المرضى وأسرهم على تنظيم الملفات الصحية ومتابعة قراءات السكر وضغط الدم ومشاركة الرعاية مع مقدمي الرعاية المصرح لهم، مع تحليلات ومساعد صحي ذكي.

[![Laravel 13](https://img.shields.io/badge/Laravel-13-FF2D20?logo=laravel&logoColor=white)](https://laravel.com) [![Python 3.13](https://img.shields.io/badge/Python-3.13-3776AB?logo=python&logoColor=white)](https://python.org) [![FastAPI](https://img.shields.io/badge/FastAPI-0.165-009688?logo=fastapi&logoColor=white)](https://fastapi.tiangolo.com) [![License](https://img.shields.io/badge/license-not%20specified-lightgrey.svg)](#license)

## Overview

SANAD Care addresses the everyday work of managing health information across a family: patient profiles, glucose and blood-pressure readings, caregiver relationships, medication records, and adherence events. Patients and authorized caregivers can use patient workspaces to review relevant information and trends. The intended users are people managing chronic conditions and family caregivers supporting them, with workflows for diabetes and hypertension readings.

Analytics and assistant features are software aids, not diagnoses or replacements for professional medical care. The repository does not establish medical validation, certification, regulatory compliance, or production readiness.

## Features

### Implemented web features

- Personal, patient, and caregiver profiles with patient workspaces.
- Care network invitations, caregiver requests, relationship management, and profile-based access checks.
- Blood glucose and blood-pressure entry, history, detail, and correction.
- Analytics and reports based on selected health readings.
- AI-assisted conversational health support with server-built health context and medication facts.
- Medication records, schedules, status changes, change history, and adherence dose actions.
- In-app notifications for supported events and email-based registration verification and password reset.
- Telegram account linking, patient selection, reading entry, analytics, and assistant interactions through the Laravel-integrated bot.

### Scope and unavailable features

- Medication and adherence workflows are available on the web/API; Telegram medication management and reminders are not implemented.
- Smart Summary is part of the web patient workspace/analytics experience. There is no separate Telegram Smart Summary operation.
- Caregiver permissions are enforced in application flows, but the relationship page currently marks direct permission viewing and editing unavailable.
- AI generation requires an enabled, configured provider and a reachable intelligence service. The Python service can start without an AI provider, but generation is then unavailable.

## Architecture

Laravel owns identity, authorization, patient access, persistence, web workflows, APIs, and Telegram integration. It sends prepared analytics input and minimized assistant facts to FastAPI over authenticated HTTP. The Python service does not connect to Laravel's database. Telegram is integrated through Laravel, not implemented as a separate Python bot.

```mermaid
flowchart LR
    Browser[User browser] -->|HTTPS pages and API| Laravel[Laravel application]
    TGUser[Telegram user] <-->|Messages and callbacks| TGAPI[Telegram Bot API]
    TGAPI -->|Webhook update| Webhook[Laravel Telegram webhook]
    Webhook --> Laravel
    Laravel --> Auth[Identity, access checks, application services]
    Auth --> DB[(MySQL or configured Laravel database)]
    Auth -->|Authorized analytics input and minimized assistant facts| FastAPI[Python FastAPI service]
    FastAPI --> Intelligence[Analytics and assistant services]
    Intelligence --> Provider[Configured Gemini provider]
    Provider --> Intelligence
    Intelligence --> FastAPI
    FastAPI --> Laravel
    Laravel -->|Bot replies| TGAPI
```

| Component | Responsibility |
| --- | --- |
| Laravel | Server-rendered web app, versioned APIs, identity/access control, modular business logic, persistence, and Telegram API calls. |
| Laravel modules | Identity, UserManagement, CareNetwork, HealthData, Intelligence, Telegram, MedicationManagement, MedicationAdherence, Notifications, Audit, and AccessControl. |
| Database | Laravel migrations and application records. MySQL is recommended for the full setup and MySQL integration tests; Laravel configuration also supports SQLite and other database drivers. |
| Python FastAPI | Stateless analytics and assistant API, service-key middleware, and request resource protections. Receives prepared request data; has no database connection. |
| Gemini | Optional configured text-generation provider used by the Python service. |
| Telegram Bot API | Delivers updates to Laravel's webhook and receives Laravel responses. |
| Frontend | Blade views, Tailwind CSS, JavaScript, and Vite. Alpine.js is not declared in the frontend dependencies. |

## Technology stack

Declared version ranges are taken from manifests; ranges do not imply a particular installed patch version.

| Technology | Declared version / requirement | Purpose |
| --- | --- | --- |
| PHP | `^8.3` | Laravel runtime |
| Laravel Framework | `^13.0` | Web app and modular backend |
| Laravel Sanctum | `^4.0` | Token-authenticated APIs |
| Python | 3.13 (Python service guide) | Intelligence service runtime |
| FastAPI / Uvicorn | `0.165.0` / `0.54.0` | Python API / ASGI server |
| Pydantic Settings | `2.16.3` | Python environment settings |
| pandas / NumPy | `3.1.1` / `2.5.5` | Analytics processing |
| Google GenAI SDK | `2.34.0` | Optional Gemini provider |
| MySQL | Not pinned | Recommended relational database; SQLite is supported by Laravel config |
| Composer | Required, version not pinned | PHP dependencies |
| Node.js / npm | Required, versions not pinned | Frontend dependencies and build |
| Vite / Tailwind CSS | `^7.0.7` / `^4.0.0` | Frontend build / styling |
| PHPUnit / pytest | `^12.5.12` / `>=8.3,<10` | Laravel / Python tests |

## Repository structure

```text
SANAD-AI/
├── app/
│   ├── Application/          # Cross-module workflows and patient workspace
│   ├── Modules/              # Domain modules and their routes, services, views
│   ├── Providers/            # Laravel service providers
│   └── Shared/               # Shared application resources
├── bootstrap/                # Laravel bootstrap
├── config/                   # Laravel configuration
├── database/{factories,migrations,seeders}/
├── docs/                     # Design and technical documents
├── public/                   # Web entry point and static assets/icons
├── python-service/
│   ├── app/{analytics,api,assistant,core,middleware,providers}/
│   ├── tests/                 # pytest suite
│   └── requirements.txt
├── resources/{css,js,views}/ # Tailwind, frontend scripts, shared Blade views
├── routes/                   # Laravel web and API routes
├── tests/{Feature,Unit,MySql,js}/
├── composer.json
├── package.json
└── vite.config.js
```

Telegram controllers, application services, and webhook routes are under `app/Modules/Telegram`. Module-specific controllers, models, routes, migrations, and Blade views are grouped under `app/Modules/<Module>`.

## Requirements

### Laravel

- PHP 8.3 or newer within the Composer constraint, with extensions required by Laravel and the selected database driver.
- Composer and a running MySQL server/database for the recommended full setup. SQLite and other Laravel-supported drivers are also configured.

### Python

- Python 3.13 as stated in `python-service/README.md`, pip, and virtual-environment support.
- Packages listed in `python-service/requirements.txt`.

### Frontend

- Node.js and npm; exact versions are not pinned in the repository.

### Optional integrations and tools

- Telegram bot token, username, webhook secret, and a publicly reachable HTTPS Laravel URL.
- Gemini API key and model if AI generation is enabled.
- Mail transport for actual account verification and password-reset email delivery. The example config uses log mail locally.
- Git, PHPUnit, and pytest for development.

## Installation and setup

Commands below use PowerShell. Replace placeholders with your own local settings. Never commit real credentials.

### 1. Clone

```powershell
git clone https://github.com/AlaaAl-deen/SANAD-AI.git
cd SANAD-AI
```

### 2. Laravel

The repository includes `.env.example`.

```powershell
Copy-Item .env.example .env
composer install
php artisan key:generate
```

Edit local `.env` and set `DB_CONNECTION=mysql`, `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`, and `DB_PASSWORD` for a database you created. Ensure MySQL is running, then:

```powershell
php artisan migrate
npm install
npm run build
php artisan serve
```

The default Laravel development address is `http://127.0.0.1:8000`. No storage link is currently required by the app. The Composer script `composer run dev` starts Laravel, a queue listener, log tailing, and Vite, but not FastAPI.

For SQLite, Laravel's config defaults to `database/database.sqlite` when SQLite is selected; create the file if it is absent, then migrate.

### 3. Python intelligence service

In another terminal:

```powershell
cd python-service
python -m venv .venv
.\.venv\Scripts\Activate.ps1
pip install -r requirements.txt
Copy-Item .env.example .env
```

Run FastAPI from `python-service`:

```powershell
uvicorn app.main:app --host 127.0.0.1 --port 8001 --reload
```

Health endpoint: `http://127.0.0.1:8001/api/v1/health`; local API docs: `http://127.0.0.1:8001/docs`. Set Laravel `INTELLIGENCE_SERVICE_BASE_URL` to the service address and configure the same locally generated key in Laravel `INTELLIGENCE_SERVICE_API_KEY` and Python `SERVICE_API_KEY`. Keep both services running for intelligence features.

To enable Gemini generation, set `AI_ENABLED=true`, `AI_PROVIDER=gemini`, `GEMINI_API_KEY`, and `GEMINI_MODEL` in the Python environment. AI is disabled by default.

### 4. Optional Telegram integration

Configure Telegram variables in Laravel's local `.env`. Telegram needs a publicly reachable HTTPS endpoint; configure the bot webhook to `https://<your-public-host>/api/v1/telegram/webhook`. The endpoint requires the `X-Telegram-Bot-Api-Secret-Token` header. The repository does not provide a tunnel or webhook-registration command; configure Telegram separately.

### 5. Running all required services

- Terminal 1 — Laravel: `php artisan serve` (or `composer run dev` for Laravel, queue, logs, and Vite).
- Terminal 2 — Python: activate `python-service/.venv`, then run Uvicorn from `python-service` as shown above.
- Terminal 3 — optional frontend hot reload: run `npm run dev` at the repository root when Laravel is started separately. For compiled assets run `npm run build`.

## Environment configuration

Use the root `.env.example` for Laravel and `python-service/.env.example` for Python. They are templates; provide your own values. Do not publish local `.env` files or credentials.

### Laravel variables

| Variable(s) | Purpose | Requirement |
| --- | --- | --- |
| `APP_NAME`, `APP_ENV`, `APP_KEY`, `APP_DEBUG`, `APP_URL` | App identity, mode, encryption key, debug mode, base URL | Required; generate key locally |
| `DB_CONNECTION`, `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD` | Database driver and connection | Configure chosen database |
| `SESSION_DRIVER`, `SESSION_LIFETIME`, `SESSION_ENCRYPT`, `SESSION_PATH`, `SESSION_DOMAIN` | Session behavior | Optional; framework defaults apply |
| `QUEUE_CONNECTION`, `CACHE_STORE`, `FILESYSTEM_DISK` | Queue, cache, filesystem | Optional for local defaults |
| `MAIL_MAILER`, `MAIL_HOST`, `MAIL_PORT`, `MAIL_USERNAME`, `MAIL_PASSWORD`, `MAIL_FROM_ADDRESS`, `MAIL_FROM_NAME` | Authentication email transport | Configure for message delivery |
| `INTELLIGENCE_SERVICE_BASE_URL` | Python service base URL (default local port 8001) | Needed for Laravel intelligence requests |
| `INTELLIGENCE_SERVICE_API_KEY` | Shared service authentication key | Match Python `SERVICE_API_KEY` |
| `INTELLIGENCE_SERVICE_CONNECT_TIMEOUT`, `INTELLIGENCE_SERVICE_REQUEST_TIMEOUT` | HTTP timeouts (defaults 2 and 12 seconds) | Optional |
| `TELEGRAM_BOT_TOKEN` | Outbound Telegram Bot API credential | Telegram only |
| `TELEGRAM_WEBHOOK_SECRET` | Webhook request validation | Telegram only |
| `TELEGRAM_BOT_USERNAME` | Deep-link construction | Needed for deep links; OTP flow also exists |
| `TELEGRAM_CONNECT_TIMEOUT`, `TELEGRAM_REQUEST_TIMEOUT` | Telegram HTTP timeouts (defaults 2 and 8 seconds) | Optional |
| `AUDIT_IDENTITY_HMAC_KEY` | Audit identity hashing key | Set privately for the environment |
| `APP_LOCALE`, `APP_FALLBACK_LOCALE`, `APP_FAKER_LOCALE`, logging and maintenance variables | Localization and framework operations | Optional |
| `AWS_*`, `REDIS_*`, `MEMCACHED_HOST`, `BROADCAST_CONNECTION`, `VITE_APP_NAME` | Optional framework integrations and frontend label | Only when using those integrations |

Framework configuration also reads additional DB, session, queue, cache, and mail variables. See files in `config/`.

### Python variables

| Variable(s) | Purpose | Requirement |
| --- | --- | --- |
| `APP_NAME`, `APP_VERSION`, `APP_ENV`, `DEBUG`, `HOST`, `PORT`, `LOG_LEVEL` | Service metadata, runtime, bind address, and logging | Optional; defaults in `app/core/config.py` |
| `SERVICE_API_KEY` | Authenticates service requests | Configure to match Laravel |
| `AI_ENABLED` | Enables provider-backed generation | Optional; default false |
| `AI_PROVIDER` | Provider selection (Gemini implemented by default) | Optional unless enabling AI |
| `AI_TIMEOUT_SECONDS` | Provider timeout, validated to at most 10 seconds | Optional |
| `GEMINI_API_KEY`, `GEMINI_MODEL` | Gemini credentials and model | Required only for enabled Gemini generation |
| `PYTHONUNBUFFERED` | Python output behavior in the example template | Optional |

## API and integrations

Laravel web pages use session authentication. APIs use Sanctum and account/profile/access middleware as applicable. The Telegram webhook validates its secret header. FastAPI routes require the configured service key except for health.

### Laravel API

| Method | Route | Purpose | Access |
| --- | --- | --- | --- |
| GET | `/api/v1/health` | API liveness | Public |
| GET / PUT | `/api/v1/me/profile` | Read/update personal profile | Sanctum, active account, complete profile |
| GET / POST | `/api/v1/patient-profiles` | List/create own patient profiles | Sanctum, active account, complete profile |
| POST | `/api/v1/patient-profiles/others` | Create another patient profile | Same |
| GET / PUT | `/api/v1/patient-profiles/{patientProfile}` | Read/update patient profile | Same, with access checks |
| GET / POST | `/api/v1/patient-profiles/{patientProfile}/health-data...` | Read/write glucose or pressure data | Sanctum and patient access checks |
| POST | `/api/v1/patient-profiles/{patientProfile}/analytics` | Analytics | Sanctum and patient access; calls Python |
| POST | `/api/v1/patient-profiles/{patientProfile}/analytics/report` | Analytics report | Sanctum and patient access; calls Python |
| POST | `/api/v1/patient-profiles/{patientProfile}/assistant` | Assistant conversation | Sanctum, active account, profile and patient access; calls Python |
| POST | `/api/v1/telegram/webhook` | Telegram update receiver | Telegram secret header; no browser session |

Web routes also provide care network, medication, adherence, and notification pages. See `routes/web.php` and module route files for the full route set.

### Python API

| Method | Route | Purpose | Access |
| --- | --- | --- | --- |
| GET | `/api/v1/health` | Service liveness | Public |
| POST | `/api/v1/analytics` | Analytics processing | Service key |
| POST | `/api/v1/assistant` | Assistant response | Service key |
| POST | `/api/v1/assistant/plan` | Query planning | Service key |
| POST | `/api/v2/analytics` | Analytics v2 | Service key |
| POST | `/api/v2/assistant/plan` | Assistant turn planning | Service key |

The health endpoint does not test Gemini availability. FastAPI's local interactive documentation is at `/docs`.

## Telegram user journey

1. Create and verify a SANAD Care account and complete the profile.
2. Open the profile page and request Telegram linking.
3. Use the provided deep link or six-digit one-time code in the bot.
4. Start the bot and select an authorized patient profile.
5. Use available menu actions for glucose/pressure readings, analytics, and assistant interactions.
6. Use the web patient workspace for the broader record and medication features.

Link codes expire after 10 minutes, are consumed once, and OTP attempts are limited. Telegram does not provide medication management, adherence actions, notifications, or a separate Smart Summary.

## Security and privacy

Implemented protections include password-based account flows, email verification/reset routes, session authentication, Sanctum API authentication, account/profile middleware, patient access checks, and rate limits on selected identity and care-network operations.

Telegram link tokens and OTPs are stored as hashes, expire after 10 minutes, and are consumed once; OTP attempts are capped. The webhook uses a constant-time secret comparison, limits request body size, validates updates, and records receipts for duplicate/update processing. Laravel services enforce linked-account and patient access.

The Python service is separate from the database, uses service-key middleware and request resource protections, and receives prepared information from Laravel. Assistant facts are built in Laravel before transmission. When enabled, an external AI provider may process submitted facts. This documentation does not establish regulatory compliance or certification; operators must protect credentials, databases, and health information and assess their obligations.

## Testing

Run Laravel tests from the repository root:

```powershell
php artisan test
```

Run Python tests:

```powershell
cd python-service
pytest -q
```

The repository includes Laravel feature, unit, MySQL integration, and JavaScript tests, plus Python tests for analytics, assistant behavior, provider configuration, and API contracts. The package manifest defines Vite `build` and `dev` scripts, not a JavaScript test command. Tests were not run while writing this README. MySQL-specific integration tests require a configured MySQL test database.

## Current limitations

- Telegram medication management, adherence actions, and notification delivery are not implemented.
- Smart Summary is part of the web workspace/analytics presentation, not a separate Telegram capability.
- Caregiver permission selection is not editable through the current relationship page UI.
- Telegram requires an externally configured bot and reachable HTTPS webhook; no tunnel/webhook automation is included.
- AI generation depends on optional provider credentials. The service health endpoint reports process liveness, not model readiness.
- MySQL integration tests require a dedicated configured test database.

## Screenshots and demo

No application screenshots are currently included. Screenshots can be added after removing personal health information and credentials.

## Contributing

Submit a clear description of changes and focused tests for affected Laravel, Python, or frontend behavior. Keep local environment files and credentials out of commits. No project-specific contribution guide was found.

## License

There is no root `LICENSE` file, and licensing terms for SANAD Care have not been specified. The Laravel skeleton's Composer metadata does not establish this repository's license. Contact the maintainers before reusing or redistributing the project.

## Acknowledgment

SANAD Care is presented as a hackathon project for technical evaluation and continued development. No sponsors, awards, or external endorsements are claimed.
