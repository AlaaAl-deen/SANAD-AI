# SANAD AI — SP-002 Closure Preparation Record

**Status:** Prepared for Project Owner review; SP-002 is not closed.  
**Governing requirements:** `SANAD_AI_UNIFIED_MVP_REQUIREMENTS_SP002_REV1.1.md`  
**Engineering acceptance:** `A. ACCEPTED — No confirmed SP-002 implementation blocker remains.`

## Scope and implemented capabilities

SP-002 delivers the MVP Identity web path in the existing Laravel modular monolith: login/logout, verify-first registration, email verification, password setup/reset/change, Logout From All Devices, active-account eligibility checks, session/PAT revocation, security-event emission, and authentication email dispatch through Notifications. It does not implement UserManagement, AccessControl, clinical modules, public PAT issuance, or production deployment.

F-01 is remediated. Login rejects passwords longer than 72 UTF-8 bytes before password verification, preserves the generic failure response, and counts rejected attempts against the existing identity/IP rate limiter. Exactly 72 bytes remain eligible for verification. The tests cover 72-byte ASCII, 73-byte ASCII, multibyte over-limit input, generic errors, verification bypass, and lockout behavior.

## Verification evidence

The figures below are attributed to the supplied implementation/remediation reports; they were not rerun while preparing this record:

- Final F-01 focused tests: 11 tests, 70 assertions passed.
- Full PHPUnit suite: 356 tests, 2,267 assertions, 5 skipped, 0 failures.
- Isolated MySQL Identity/Notifications/boundary suite: 40 tests, 618 assertions passed; a focused MySQL schema/concurrency suite reported 5 tests and 14 assertions passed.
- Pint passed for the F-01 files and the reported implementation checks.
- The final independent engineering re-review accepted the implementation with no confirmed SP-002 implementation blocker.

These results do not establish production SMTP delivery, running workers/Scheduler, infrastructure log redaction, deployment backup/restore, or production timing equivalence.

## Deferrals, dependencies, and operational conditions

- **UserManagement dependency:** It owns status writes and must dispatch `AccountSuspended` after its transaction commits. Identity's synchronous listener revokes sessions and PATs. Per-request eligibility checks remain active. UserManagement is not implemented in SP-002.
- **AccessControl dependency:** Initial administrator provisioning remains deferred until AccessControl exposes its role-assignment mechanism. No public or temporary provisioning route is authorized.
- **Token logging:** Verification and reset tokens are in URL path segments. The operations guide requires redaction in application exception reporting and web-server/proxy/CDN/WAF/centralized logs; deployment redaction has not been verified.
- **Login timing (F-02):** The dummy bcrypt hash has cost 12, matching Laravel's source default. PHPUnit config uses cost 4. Production bcrypt cost is not verified; confirm it and compare randomized existing/nonexistent-account timing distributions in staging.
- **Operations:** Production SMTP, database queue workers, Scheduler, HTTPS/secure cookies, backup/restore, and deployment-collation behavior still require verification.
- **Other carried deferrals:** User PAT issuance without an approved consumer, MFA, persistent Remember Me, in-app notifications, non-security audit retention, and manual failed-job pruning remain deferred as documented.

## Current Git inventory

Inventory was taken on branch `main`. Before this closure record was added, Git status contained 55 paths: 14 tracked modifications and 41 untracked paths. This new record adds one untracked SP-002 documentation path, so the current expected status is 56 paths. No paths were staged; no commit or push was made.

### Proposed SP-002 closure commit scope

The following 52 paths are proposed for a future SP-002 commit, subject to owner approval. This includes the 51 implementation/test/runbook paths already present plus this closure record.

**Implementation and configuration (37 paths):**

- `.env.example`
- `app/Models/User.php`
- `app/Modules/Audit/Providers/AuditServiceProvider.php`
- `app/Modules/Audit/Services/HmacAttemptedIdentityHasher.php`
- `app/Providers/AppServiceProvider.php`
- `bootstrap/app.php`
- `bootstrap/providers.php`
- `config/audit.php`
- `config/auth.php`
- `routes/web.php`
- `app/Modules/Identity/Console/Commands/PurgeExpiredPendingRegistrations.php`
- `app/Modules/Identity/Events/AccountReactivated.php`
- `app/Modules/Identity/Events/AccountSuspended.php`
- `app/Modules/Identity/Http/Controllers/LoginController.php`
- `app/Modules/Identity/Http/Controllers/PasswordController.php`
- `app/Modules/Identity/Http/Controllers/RegistrationController.php`
- `app/Modules/Identity/Http/Middleware/EnsureActiveAccount.php`
- `app/Modules/Identity/Listeners/AuditAccountStatusChange.php`
- `app/Modules/Identity/Listeners/RevokeSuspendedAccountAccess.php`
- `app/Modules/Identity/Models/PendingRegistration.php`
- `app/Modules/Identity/Providers/ActivePasswordResetUserProvider.php`
- `app/Modules/Identity/Providers/IdentityServiceProvider.php`
- `app/Modules/Identity/Resources/views/auth/confirm-verification.blade.php`
- `app/Modules/Identity/Resources/views/auth/forgot-password.blade.php`
- `app/Modules/Identity/Resources/views/auth/login.blade.php`
- `app/Modules/Identity/Resources/views/auth/register.blade.php`
- `app/Modules/Identity/Resources/views/auth/reset-password.blade.php`
- `app/Modules/Identity/Resources/views/auth/set-password.blade.php`
- `app/Modules/Identity/Resources/views/auth/verification-notice.blade.php`
- `app/Modules/Identity/Resources/views/home.blade.php`
- `app/Modules/Identity/Rules/PasswordByteLength.php`
- `app/Modules/Identity/Services/IdentityAudit.php`
- `app/Modules/Identity/Services/LoginPasswordVerifier.php`
- `app/Modules/Identity/Services/RegistrationService.php`
- `database/migrations/2026_11_15_000001_make_user_name_nullable.php`
- `database/migrations/2026_11_15_000002_add_status_to_users_table.php`
- `database/migrations/2026_11_15_000003_create_pending_registrations_table.php`

The Audit, Notifications, User model, and shared bootstrap paths above are earlier foundation files with SP-002-specific changes; the proposed commit includes those SP-002 deltas.

**Tests and fixture (13 paths):**

- `tests/Feature/Integration/ContractBoundaryTest.php`
- `tests/Feature/Notifications/AuthenticationEmailDispatcherTest.php`
- `tests/Unit/Modules/Audit/AttemptedIdentityHasherTest.php`
- `tests/Feature/Identity/AuthenticationTest.php`
- `tests/Feature/Identity/MySqlIdentityIntegrationTest.php`
- `tests/Feature/Identity/PasswordLifecycleTest.php`
- `tests/Feature/Identity/PendingRegistrationScheduleTest.php`
- `tests/Feature/Identity/RegistrationFlowTest.php`
- `tests/Feature/Identity/ResendPolicyTest.php`
- `tests/Feature/Identity/SchemaSafetyTest.php`
- `tests/Fixtures/mysql_pending_registration_insert.php`
- `tests/Unit/Modules/Identity/LoginPasswordVerifierTest.php`
- `tests/Unit/Modules/Identity/PasswordByteLengthTest.php`

These include SP-002-specific additions to existing SP-001 Audit/Notifications/boundary test files.

**SP-002 documentation (2 paths):**

- `docs/SP-002_OPERATIONS.md`
- `docs/SP-002_CLOSURE_REPORT.md`

### Paths to keep outside the proposed SP-002 commit

**Owner-maintained context and planning files (4 paths):**

- `SANAD_PROJECT_CONTEXT.md` — tracked owner context change; preserve unchanged.
- `IDENTITY_MODULE_SRS.md` — owner requirements baseline.
- `docs/SANAD_AI_UNIFIED_MVP_REQUIREMENTS_SP002_REV1.1.md` — governing owner requirements baseline.
- `docs/SP-002_IMPLEMENTATION_PLAN.md` — historical planning artifact, marked superseded; do not add the entire untracked owner document without owner approval.

**Unrelated changes:** None identified among the current 55 pre-report paths. The owner-maintained context/planning paths are excluded for ownership and provenance, not treated as unrelated.

## Current pending migrations

Read-only `php artisan migrate:status` against `sanad_ai_dev` reports these five migrations pending:

- `2026_11_14_000001_create_audit_logs_table`
- `2026_11_14_000002_create_audit_retention_holds_table`
- `2026_11_15_000001_make_user_name_nullable`
- `2026_11_15_000002_add_status_to_users_table`
- `2026_11_15_000003_create_pending_registrations_table`

The three Laravel base migrations and the Sanctum personal-access-token migration report as ran. No migration was executed while preparing this closure record.

## Git scope notes and remaining concerns

The candidate scope is based on the current working-tree inventory; the working tree remains uncommitted and un-staged. `git diff --stat` covers tracked modifications only and omits untracked implementation files. Full-tree `git diff --check` reports the two existing trailing-whitespace lines in `SANAD_PROJECT_CONTEXT.md`; that owner file is excluded and must not be normalized here.

Formal SP-002 closure still requires the Project Owner's acceptance and authorization of any closure commit. Production deployment conditions listed above remain separate from implementation acceptance. SP-003 work has not started.
