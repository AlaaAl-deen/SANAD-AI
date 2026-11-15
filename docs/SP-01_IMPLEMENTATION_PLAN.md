# SP-01 Implementation Plan

## Shared UI, Audit, Notifications, and Integration/Verification

| Item | Value |
|---|---|
| Document | `docs/SP-01_IMPLEMENTATION_PLAN.md` |
| Version | 1.1 |
| Status | Draft, revision 2, for Project Owner review. Not approved. No implementation is authorized by this document. |
| Date | 15 November 2026 |
| Sprint | SP-01 |
| Primary sources | `SANAD_PROJECT_CONTEXT.md` v1.2 and `IDENTITY_MODULE_SRS.md` v3.0 |
| Verified repository baseline | `main` at `e0ccf68`; 38 tests, 318 assertions passing |
| Target development environment | Windows 11 with WampServer (PHP 8.4, MySQL); Docker availability is not established |
| Author | Engineering planning analysis prepared for Project Owner review |

> This is an engineering plan, not an SRS. It does not change the master document version, the Identity SRS version, any approved decision, or any requirement. It does not authorize code, schema, configuration, environment, dependency, database, Git, staging, commit, or push actions. Implementation begins only after explicit Project Owner approval of this plan and the unresolved items identified in Section 4.4.

> Revision 1.1 corrects the implementation order to Shared UI, Audit, Notifications, Integration; resolves the attempted-identity HMAC contract boundary; presents retention-hold history as an explicit Owner choice; strengthens action-URL host validation; adds failed-job privacy requirements; makes Mailpit setup Windows-native; and classifies every unresolved item. Decisions D-01–D-20, OPEN-01–OPEN-13, C-01–C-10, and N-01–N-14 are unchanged.

---

# 1. Document Control

## 1.1 Purpose

This document defines an implementation-ready plan for SP-01:

- Shared UI at `app/Shared/UI`.
- Audit storage, retention, retention holds, fail-open persistence, and internal retrieval.
- Email-only Notifications infrastructure for authentication-related messages.
- Integration and verification across MySQL, the database queue, the Laravel Scheduler, Mailpit, automated tests, and security/privacy controls.

It is written for a single developer working sequentially, with explicit dependencies, expected files, tests, and Definition of Done for each task.

## 1.2 Authority and Source Documents

The authoritative requirement sources are:

- `SANAD_PROJECT_CONTEXT.md`, Version 1.2, including Sections 6.1.1, 6.11, 6.13, 7.2-7.6, 9.1, 10.1, 14, 15.6, 16.2-16.5, 17, 18, 19, 20, 22, 23, and 24.
- `IDENTITY_MODULE_SRS.md`, Version 3.0, including Sections 10.1-10.5, 11, 12.5, 13-15, 19, 20, 21, 22, and 23.
- Approved decisions D-01 through D-20, OPEN-01 through OPEN-13, C-01 through C-10, and N-01 through N-14.

Where this plan and an approved decision differ, the approved decision wins. Where this plan proposes a value that is implementation-delegated, the proposal is a recommendation requiring approval, not an approved value.

## 1.3 Planning Constraints Observed

This planning task:

- Did not create or modify application code, Blade views, JavaScript, CSS, migrations, models, controllers, services, jobs, events, listeners, commands, seeders, routes, `.env`, configuration, dependencies, or the database.
- Did not stage, commit, push, or alter Git history.
- Created only this Markdown document under `docs/`.
- Did not start SP-01 implementation.

## 1.4 Terminology

| Term | Meaning in this plan |
|---|---|
| Audit event | A record emitted by a module and stored by Audit through the Audit recording contract |
| Audit recorder | The Audit-owned contract used by emitting modules to record an audit event |
| Fail-open | Audit persistence failure must not block the primary business operation (N-01) |
| Retention hold | A record that prevents automatic deletion of one audit record during an investigation (N-06) |
| Correlation ID | An application-generated identifier used to connect related internal operations (N-12) |
| Authentication email | Verification or password-reset email triggered by Identity policy |
| Technical retry | A delivery retry by Notifications, distinct from a user-initiated resend (N-08, D-17) |

## 1.5 Revision History

| Version | Date | Change | Author |
|---|---|---|---|
| 1.0 | 14-15 November 2026 | Initial planning draft. | Engineering planning analysis |
| 1.1 | 15 November 2026 | Corrected phase order to Shared UI → Audit → Notifications → Integration; renumbered tasks and repaired dependencies; moved the attempted-identity HMAC hasher behind a public Audit contract; presented retention-hold history as Option A/Option B with a recommendation (U-38); added trusted-origin validation for email action URLs (U-39); added failed-job and exception privacy requirements; replaced the Docker-only Mailpit procedure with a Windows-native procedure; made the HMAC rotation limitation and non-security retention explicit; validated each Shared UI asset against a real MVP consumer; classified all unresolved items. No approved decision was modified. | Engineering planning analysis |

---

# 2. Executive Summary

## 2.1 What SP-01 Delivers

The sequence is Shared UI, Audit, Notifications, then Integration. Numbering below follows that order.

1. **Shared UI foundation**
   - Guest layout at `app/Shared/UI` for the unauthenticated authentication pages.
   - `form-input` and `alert` components with direct MVP consumers.
   - Application layout and `page-header` as conditional deliverables pending U-29.
   - Tailwind 4 source registration and Vite build verification.
   - No Alpine.js, chart library, speculative design system, or styleguide.

2. **Audit foundation**
   - `audit_logs` append-only storage.
   - `audit_retention_holds` for investigation exceptions. The history model is Option A (one current row per audit log, recommended) or Option B (per-placement records), pending U-38.
   - A fail-open Audit recorder using a decorator, with sanitized operational logging.
   - A public `Audit\Contracts\AttemptedIdentityHasher` contract with an internal HMAC-SHA-256 implementation.
   - Application-generated correlation IDs.
   - 60-day automatic deletion of account security events, respecting active holds.
   - Internal read-only retrieval. No Audit UI.

3. **Notifications foundation**
   - Email-only authentication notification infrastructure.
   - A contract Identity will call; Notifications does not implement Identity policy.
   - A queued delivery job with exactly four total attempts and 30/120/300-second retry delays.
   - Reuse of the original message and link; no new token generation.
   - An expiry guard that prevents an expired link from being delivered as usable.
   - Encrypted serialized queue commands and after-commit dispatch.
   - Trusted-origin validation of every action URL before dispatch.
   - Sanitized failure reporting so `failed_jobs` does not retain recipient addresses, action URLs, or tokens in exception text.
   - Final-failure operational logging. No `notification_deliveries` table.

4. **Integration and verification**
   - MySQL-backed schema verification in addition to SQLite tests.
   - Queue payload, retry, expiry, and encryption verification.
   - Scheduler and retention-hold verification.
   - Security/privacy review of logs, metadata, HMAC, action URLs, exception text, and email payloads.
   - Full regression, Pint, build, and closure evidence.

## 2.2 What SP-01 Does Not Deliver

- Identity, UserManagement, AccessControl, PatientManagement, CareNetwork, Consent, HealthMonitoring, Medication, Alerts, Analytics, or AI module code.
- Login, registration, password reset, email verification, logout, or account-status workflows.
- `users` table changes, including the unresolved `users.name` nullable migration strategy.
- In-app notifications, a `notifications` table, read/unread state, or `notification_deliveries`.
- An Audit dashboard, Audit routes, Audit controllers, Audit policies, or Audit exports.
- Medical, consent, caregiver, measurement, medication, alert, or AI audit emitters.
- A medical or general audit retention policy.
- HMAC key rotation, dual-key windows, or historical re-hashing.
- URL shortening, redirectors, tracking domains, or a second action-URL generation mechanism.
- An automated failed-job pruning schedule unless U-37 is approved.
- New Composer or npm packages, Redis, Horizon, Pulse, Telescope, or an external monitoring platform.
- Production deployment automation, CI/CD, backups, or infrastructure changes.
- Email localization, bounce processing, unsubscribe handling, open tracking, or marketing email.
- Git commits, pushes, staging, or history changes.

## 2.3 Key Design Choices

| Area | Choice | Status |
|---|---|---|
| Implementation order | Shared UI → Audit → Notifications → Integration | Corrected in v1.1 |
| Audit schema | Two tables: `audit_logs`, `audit_retention_holds` | Recommendation |
| Audit writes | Synchronous, fail-open decorator | Approved behavior (N-01); implementation recommendation |
| Attempted-identity HMAC | Public `Audit\Contracts\AttemptedIdentityHasher`; implementation stays internal to Audit; dedicated `attempted_identity_hmac` column | Technical recommendation (U-22) |
| HMAC rotation | None in MVP; limitation documented; historical matching is lost on key change | Accepted limitation recommendation (U-23) |
| Retention | `retain_until`; security category = 60 days; other categories indefinite | N-03 approved; non-security policy unresolved (U-28) |
| Holds | One row per audit log; re-holding updates the row; full hold/release history is **not** preserved | N-06 approved the table only; Option A recommended, history requires U-38 approval |
| Correlation | Application-generated UUIDv7; client values ignored | N-12 approved; format recommendation |
| Notifications | Custom queued job, not `Illuminate\Notifications` | Recommendation (U-31) |
| Retries | 4 total attempts; 30/120/300 seconds | Approved (N-08) |
| Queue job command | Encrypted; after-commit dispatch | Recommendation |
| Action URL trust | Absolute `http`/`https` URL whose scheme, host, and port match `APP_URL` (or an Owner-approved host) | Security requirement; extra hosts are U-39 |
| Failure records | Exception text sanitized before it can reach `failed_jobs`; access restricted; pruning documented | Security requirement; pruning schedule is U-37 |
| Shared UI | Mandatory: guest layout, `form-input`, `alert`. Conditional: application layout, `page-header` | N-14 approved; inventory is U-29 |
| Frontend dependencies | No Alpine.js, no chart library in SP-01 | N-14 aligned recommendation (U-30) |

## 2.4 Approval Required

SP-01 implementation is blocked until the Project Owner:

1. Approves this plan.
2. Resolves the blocking unresolved items identified in Section 4.4. The minimum blocking set is U-20, U-21, U-22, U-24, U-25, U-26, U-29, U-31, U-36, and U-38, plus U-39 only if additional action-URL hosts are required.
3. Confirms that no Identity or UserManagement event classes may be created in SP-01 (N-07).
4. Confirms that no in-app notification or delivery-persistence work is included (N-04, N-05).
5. Confirms whether the application layout and `page-header` are included or deferred under U-29.
6. Confirms whether retention-hold history is required (Option B) or the current-state model (Option A) is accepted (U-38).

---

# 3. Baseline and Scope

## 3.1 Verified Repository Baseline

| Item | Verified state |
|---|---|
| Branch / commit | `main` at `e0ccf68` (`feat(api): complete SP-00 API and Sanctum foundation`) |
| Framework | Laravel 13.42.0 |
| PHP | 8.4.14 CLI |
| Test suite | `php artisan test --compact`: 38 passed, 318 assertions |
| Migrations | Four migrations present: users, cache, jobs, personal access tokens |
| `app/Modules` | Does not exist |
| `app/Shared` | Does not exist |
| `app/Console` | Does not exist |
| `docs/` | Did not exist before this document |
| Audit schema | Does not exist |
| Notifications infrastructure | Does not exist |
| Scheduler tasks | Only the `inspire` closure in `routes/console.php` |
| Queue | Database driver, `retry_after` 90, `after_commit` false |
| Mail | Local `.env` uses `MAIL_MAILER=log`; Mailpit is the approved local tool (N-09) but is not installed at planning time |
| Local environment | Windows 11 with WampServer; PHP 8.4.14 CLI verified; Docker availability is not established |
| Database target | MySQL; `.env.example` and `phpunit.xml` use SQLite |
| Sanctum | Installed and verified in SP-00; no token issuance endpoints |
| AccessControl | `spatie/laravel-permission` is not installed |
| Frontend | Blade, Tailwind 4, Vite 7, axios; no Alpine.js, no chart library |
| Working tree before this document | `M SANAD_PROJECT_CONTEXT.md`, `?? IDENTITY_MODULE_SRS.md` (pre-existing) |

## 3.2 In Scope

- Shared UI at `app/Shared/UI`: the mandatory guest layout, `form-input`, and `alert`; the application layout and `page-header` only if U-29 approves them.
- Audit module foundation at `app/Modules/Audit`.
- Notifications module foundation at `app/Modules/Notifications`.
- A small cross-cutting observability primitive for correlation IDs.
- Audit and retention-hold migrations.
- Audit recording, retention, hold, and read contracts.
- Audit purge command and scheduler registration.
- Authentication email dispatch contract, queued job, mailables, and templates.
- Trusted-origin action-URL validation and sanitized delivery-failure handling.
- Delivery failure and expiry-suppression operational logging.
- Tailwind source updates and Vite build verification.
- Automated tests under the existing `tests/Feature` and `tests/Unit` suites.
- MySQL verification configuration and commands.
- Operations, security, and acceptance documentation in this plan.

## 3.3 Out of Scope

The exclusions in Section 2.2 apply. In addition:

- No custom email normalization. C-02 and D-15 remain in force.
- No change to the 24-hour pending-registration lifetime, 10-minute verification link, 60-minute reset link, session lifetime, or resend cooldowns.
- No change to `users.status`, status values, or status ownership.
- No change to Sanctum configuration, token lifetime, or API response conventions.
- No `users.name` migration change. The pre-existing `U-03` item remains open and is not resolved by SP-01.
- No medical or general audit retention deletion.
- No automatic deletion of `audit_logs` rows outside the security retention rule.
- No email delivery tracking table, webhook, bounce handling, or provider-specific integration.
- No production secret values in repository files.

## 3.4 Assumptions

| ID | Assumption |
|---|---|
| A-01 | MySQL 8.0 or later, InnoDB, `utf8mb4`, `utf8mb4_unicode_ci`, matching the existing project database conventions. |
| A-02 | The MVP runs one application instance, one queue worker, and one scheduler. Multi-server uniqueness is not required. |
| A-03 | Mailpit runs locally at `127.0.0.1:1025` (SMTP) and `127.0.0.1:8025` (UI). A native Windows binary is the primary option; Docker is optional and is not assumed. |
| A-04 | `APP_KEY` and `AUDIT_IDENTITY_HMAC_KEY` are set in every non-testing environment. |
| A-05 | Identity will consume the public Audit and Notifications contracts in a later sprint without requiring changes to them. Any contract change requires review. |
| A-06 | No external consumer will read Audit data in the MVP. |
| A-07 | SP-01 does not modify the `users` table or any existing migration. |
| A-08 | No new Composer or npm package is required. |
| A-09 | The verified framework behavior at `e0ccf68` remains the implementation baseline. |
| A-10 | Production runs `php artisan schedule:run` every minute and a supervised queue worker. |
| A-11 | A separate MySQL database named `sanad_ai_test` can be created for verification. |
| A-12 | Authentication email copy is English and is reviewed by the Project Owner; localization is out of scope. |
| A-13 | The only trusted browser-facing origin for authentication action URLs in SP-01 is `APP_URL`. Additional hosts require U-39 approval. |
| A-14 | `failed_jobs` is readable only by the application and operations identities; no external reader exists in the MVP. |
| A-15 | Local development uses WampServer's MySQL; Docker-based infrastructure is optional and must not become a project prerequisite. |

## 3.5 Documents Not Available in the Repository

At `e0ccf68`, the non-vendor Markdown documents present are `README.md`, `SANAD_PROJECT_CONTEXT.md`, and `IDENTITY_MODULE_SRS.md`. No separate SP-01 engineering analysis, Audit specification, Notifications specification, Shared UI specification, data-retention policy, Mailpit runbook, operations manual, deployment guide, or test plan exists in the repository. This plan therefore derives requirements only from the two authoritative documents, the approved decision registers, and direct inspection of the repository.

Any document referenced by the master context or the Identity SRS that is not present in the repository is treated as unavailable. It is not reconstructed, assumed, or invented here. Where the absence of a document leaves a decision unresolved, the matter is listed in Section 4.4 rather than silently decided.

---

# 4. Decision and Compliance Framework

## 4.1 Approved Decisions Preserved

The following registers remain in force and are not modified by this plan:

- D-01 through D-20 in `IDENTITY_MODULE_SRS.md` Section 22.1.
- OPEN-01 through OPEN-13 in `IDENTITY_MODULE_SRS.md` Section 22.2.
- C-01 through C-10 in `IDENTITY_MODULE_SRS.md` Section 22.3.
- N-01 through N-14 in `SANAD_PROJECT_CONTEXT.md` Section 23.2.

The compliance matrix in Section 4.5 records how SP-01 respects each item. Where an item is not implemented in SP-01, the matrix states that it is preserved and unaffected.

## 4.2 Technical Recommendations

These are recommendations. They become implementation requirements only after Project Owner approval of this plan.

| ID | Recommendation | Rationale | Approval needed |
|---|---|---|---|
| R-01 | Place SP-01 migrations in `database/migrations` rather than module-local migration directories. | Matches the existing repository and avoids introducing a module migration convention before a project-wide decision. | U-20 |
| R-02 | Place the correlation primitive in `app/Support/Observability` and the HTTP middleware in `app/Http/Middleware`. | Keeps Audit and Notifications independent of each other. | U-21 |
| R-03 | Expose `Audit\Contracts\AttemptedIdentityHasher` as a public contract and keep the HMAC implementation in `Audit\Services`; Identity may depend on the contract only. | Audit owns the storage representation; Identity must not depend on Audit internals. | U-22 |
| R-04 | Store the failed-login HMAC in a dedicated indexed column, not in JSON metadata. | Supports investigation queries and keeps the raw email out of Audit. | U-22 |
| R-05 | Use a flat, scalar-only metadata allowlist with an always-on sensitive-key denylist. | N-10 requires allowlisting and forbids credentials. | U-26 |
| R-06 | Implement fail-open as a decorator around the database recorder, logging to a dedicated `operations` channel. | Keeps the contract testable and prevents recursive Audit writes. | U-32 |
| R-07 | Schedule `audit:purge` daily at 02:30 UTC, chunked, with `withoutOverlapping`. | Satisfies OPEN-08 without a long-running transaction. | U-28 |
| R-08 | Manage retention holds through internal Artisan commands and a service; one hold row per audit log (Option A). | N-11 permits authorized internal mechanisms only. | U-25, U-38 |
| R-09 | Provide a minimal internal `AuditReader`; no routes, controllers, or UI. | C-05 assigns retrieval to Audit; N-11 forbids a UI. | U-27 |
| R-10 | Deliver authentication email through a custom queued job, not `Illuminate\Notifications` or `Mail::queue`. | Makes retry count, expiry checks, encryption, and final-failure logging explicit. | U-31 |
| R-11 | Keep the default queue for MVP mail delivery; do not add a second worker topology. | Simpler operations; C-10 requires a queue worker, not a dedicated queue. | U-31 |
| R-12 | Use one mail layout plus verification and password-reset HTML and text views. | Minimal, testable, and provider-agnostic. | U-34 |
| R-13 | Implement the guest layout, `form-input`, and `alert` as mandatory; implement the application layout and `page-header` only if U-29 confirms them. | N-14 limits Shared UI to components with a real consumer. | U-29 |
| R-14 | Make app-layout navigation a parameterized array; do not invent route names. | Prevents broken links before modules exist. | U-29 |
| R-15 | Add Tailwind `@source` entries for Shared UI and future module views. | Tailwind 4 must scan the actual Blade locations. | U-29 |
| R-16 | Add `phpunit.mysql.xml` targeting a separate `sanad_ai_test` database. | SQLite cannot verify MySQL JSON, index, and collation behavior. | U-36 |
| R-17 | Generate correlation IDs as UUIDv7, ignore client-supplied values, and return `X-Correlation-ID`. | N-12 requires internal generation; UUIDv7 is time-ordered. | U-21 |
| R-18 | Validate event types by naming pattern; do not define Identity event constants in SP-01. | Preserves N-07 and Identity ownership of event types. | U-26 |
| R-19 | Use HMAC-SHA-256, lowercase hexadecimal, 64 characters, over the submitted email bytes without normalization. | Satisfies N-02, C-02, and a fixed storage representation. | U-22 |
| R-20 | Log operational failures with dot-named messages and no recipient address, action URL, token, or metadata values. | Satisfies N-01, N-13, and privacy constraints. | U-32 |
| R-21 | Use `ShouldBeEncrypted` and `ShouldQueueAfterCommit` on the queued email job. | Protects tokens in `jobs`/`failed_jobs` payloads and prevents mail for rolled-back transactions. | U-31 |
| R-22 | Do not add a `notifications` queue in SP-01; document a default-queue worker. | Avoids an unmonitored queue and extra deployment complexity. | U-31 |
| R-23 | Recommend Option A for retention holds: current state only, one row per audit log, no history. | Simplest model that satisfies N-06; full history is an Owner decision, not an approved requirement. | U-38 |
| R-24 | Require action URLs to match the `APP_URL` origin (scheme, host, port); reject userinfo, CR/LF, non-HTTP(S), and any other host. | Scheme-only validation still permits attacker-controlled hosts and open redirects. | U-39 |
| R-25 | Wrap mail transport failures and rethrow a fixed, data-free exception so `failed_jobs.exception` never contains a recipient, URL, or token. | `failed_jobs.exception` is plaintext stringified throwable and can echo SMTP recipient data. | U-37 |
| R-26 | Provide a native Windows Mailpit procedure as the primary local option; keep Docker optional. | The verified environment is Windows 11 + WampServer; Docker is not established. | U-33 |
| R-27 | Document that HMAC key changes destroy comparability with prior digests; no re-hashing is possible. | Raw emails are not retained, so rotation permanently breaks historical matching. | U-23 |
| R-28 | Leave `retain_until` null for medical, operational, and general events in SP-01. | N-03 fixes 60 days only for security events; other retention is undecided. | U-28 |

## 4.3 Assumptions Register

The assumptions in Section 3.4 are not approved decisions. If an assumption is false, the affected task must return to the decision gate.

## 4.4 Unresolved Matters Requiring Owner Approval

`U-03` is retained from the earlier analysis for the pre-existing `users.name` nullable migration question. It is not changed or resolved by SP-01. New unresolved items use U-20 onward to avoid identifier collision; `U-38` and `U-39` were added in revision 1.1.

Classification key:

- **Blocking** — must be resolved before the task or phase that depends on it may start.
- **Non-blocking** — may proceed under the stated default without compromising architecture or security.
- **Technical delegation** — engineering may decide within the approved architecture, subject to Owner review of the resulting configuration.
- **Owner decision** — requires explicit Project Owner approval; engineering must not decide it.

No item below changes an approved decision. Where an item appears to touch one, the plan states how the approved decision is preserved.

| ID | Classification | Unresolved matter | Why it matters | Recommendation | Blocks | Changes an approved decision? |
|---|---|---|---|---|---|---|
| U-03 | Owner decision (Identity sprint) | `users.name` is NOT NULL while D-02 requires nullable; migration strategy is unresolved. | Affects Identity implementation, not SP-01. | Leave unchanged in SP-01; resolve in the Identity sprint. | Nothing in SP-01 | No. D-02 is preserved and untouched. |
| U-20 | Owner decision — Blocking | Should migrations live in `database/migrations` or module-local migration directories? | Establishes a convention for every future module. | Root `database/migrations` for SP-01. | Phase 2 | No. |
| U-21 | Owner decision — Blocking | Should correlation infrastructure live in `app/Support/Observability`? | Creates a shared location not explicitly named in C-07. | Yes; `app/Shared/UI` remains UI-only. | Phase 2 | No. Clarifies C-07; does not expand Shared UI. |
| U-22 | Owner decision — Blocking | Who owns and computes the failed-login HMAC; is the hasher a public contract; which column stores it? | N-02 assigns semantics to Identity and storage to Audit. Placing the hasher in `Support` would force Identity to depend on Audit internals. | Public `Audit\Contracts\AttemptedIdentityHasher`; implementation internal to Audit; dedicated `attempted_identity_hmac` column. | Phase 2 | No. Implements N-02 without changing it. |
| U-23 | Owner decision — Non-blocking | What HMAC rotation procedure, if any, is approved? | Changing the key breaks matching of prior failed-login hashes; raw emails are not retained, so no re-hash is possible. | No rotation in MVP; document the limitation; any dual-key window requires separate approval. | Documentation before Phase 4 closure | No. |
| U-24 | Owner decision — Blocking for Phase 4 | Is application-level append-only protection sufficient, or is a dedicated purge connection/database grants required? | True append-only enforcement is a database privilege concern. | Application guards plus documented least-privilege production grants; dedicated purge connection deferred. | Application guards: Phase 2. Grants evidence: Phase 4 | No. |
| U-25 | Owner decision — Blocking | Are Artisan commands the authorized mechanism for placing/releasing holds, and who may run them? | N-11 permits internal mechanisms; no RBAC exists in SP-01. | Two internal commands plus a service; shell access is the authorization boundary; explicit release. | Phase 2 | No. N-06 established the table only; it did not define operations. |
| U-26 | Technical delegation with Owner review — Blocking | What is the initial metadata allowlist, and is flat-only metadata acceptable? | N-10 requires allowlisting; future modules may need nested context. | Flat scalar keys listed in Section 7.5; extend by reviewed config change. | Phase 2 | No. Implements N-10. |
| U-27 | Owner decision — Non-blocking | Is a minimal internal `AuditReader` in SP-01, or is retrieval deferred? | C-05 assigns retrieval to Audit; no UI is allowed. | Include a small read-only service; no routes. Deferring removes SP01-18 without affecting storage. | Nothing; optional Phase 2 task | No. |
| U-28 | Owner decision — Non-blocking | What is the retention policy for medical, operational, and general audit records? | N-03 sets 60 days only for security events; other retention is undefined. | No deletion in SP-01 (`retain_until` null); return for a future approved policy. | Nothing; revisit before Phase 4 closure | No. |
| U-29 | Owner decision — Blocking | Is the proposed Shared UI inventory final, and are the application layout and `page-header` included? | N-14 forbids speculative components; the illustrative Section 7.4 list is not a build order. | Mandatory: guest layout, `form-input`, `alert`. Conditional: application layout, `page-header`. | Phase 1 | No. Implements N-14 conservatively. |
| U-30 | Owner decision — Non-blocking | Should Alpine.js be introduced in SP-01? | N-14 permits it only for a concrete interface requirement. | No Alpine in SP-01; use CSS-only responsive navigation. | Nothing; default is exclusion | No. |
| U-31 | Owner decision — Blocking | Should mail use the default queue or a dedicated `notifications` queue, and is a custom job approved? | Affects worker topology and operational monitoring. | Default queue for MVP; custom queued job; document the worker command. | Phase 3 | No. Consistent with N-08 and C-10. |
| U-32 | Technical delegation — Non-blocking | What operations log channel and retention apply to N-01/N-13 failures? | Section 23.5 delegates the format and retention. | One `operations` daily channel; 30 days recommended. | Nothing; default documented | No. |
| U-33 | Technical delegation — Non-blocking | What Mailpit port/from address should `.env.example` use, and how is Mailpit run on Windows? | The repository uses port 2525 and `hello@example.com`; Mailpit commonly uses 1025. Docker is not established. | `127.0.0.1:1025` and `no-reply@sanad.local`; native Windows binary; Docker optional. | Nothing; default documented | No. |
| U-34 | Owner decision — Non-blocking | Is the authentication email copy and branding approved? | Identity determines payload; Notifications owns delivery templates. | Neutral copy in this plan; Owner review before Phase 4 closure. | Phase 4 sign-off | No. |
| U-35 | Technical delegation — Non-blocking | Should the composer `dev` script be changed from `--tries=1` to the approved retry policy? | It may confuse local verification even though job properties override worker defaults. | Align the script for clarity; keep job properties authoritative. | Nothing | No. |
| U-36 | Owner decision (provisioning) — Blocking for Phase 4 | Can a separate `sanad_ai_test` MySQL database be provisioned? | MySQL verification requires a disposable database. | Yes; never run destructive commands against `sanad_ai_dev`. | Phase 4 | No. |
| U-37 | Owner decision — Non-blocking for Phase 3 | Should failed queue jobs be pruned automatically, and what retention applies? | `failed_jobs` may contain exception text and encrypted payloads. | Manual/weekly pruning in MVP; no new scheduled task without approval. Exception text is sanitized regardless. | Phase 4 operational decision | No. Privacy controls do not depend on it. |
| U-38 | Owner decision — Blocking | Should retention holds preserve full history (Option B) or only current state (Option A)? | Re-holding an audit log after release would overwrite the prior reason and operator in Option A. | Option A: one row per audit log; re-holding updates it; no history. | Phase 2 | No. N-06 approved a separate table, not a historical event system. |
| U-39 | Owner decision — Blocking only if extra hosts are required | May authentication action URLs point to hosts other than the `APP_URL` origin? | Multi-domain or split-frontend deployments may need additional trusted hosts; arbitrary hosts enable open redirect and phishing. | `APP_URL` origin only in MVP; any additional host requires an explicit allowlist decision. | Phase 3 if extra hosts required; otherwise nothing | No. Adds a security control; does not weaken D-07 or D-14. |

## 4.5 Compliance Matrix

### 4.5.1 Identity Decisions D-01 through D-20

| ID | Requirement summary | SP-01 treatment |
|---|---|---|
| D-01 | Public Verify-First registration; no admin approval | Not implemented. Notifications provides the email delivery contract only. Preserved. |
| D-02 | `users.name` nullable; profile owned by UserManagement; migration strategy open | No `users` change. U-03 remains open. Preserved. |
| D-03 | AccessControl owns RBAC and `spatie/laravel-permission` | No roles, permissions, or AccessControl code. Preserved. |
| D-04 | Statuses `active`, `inactive`, `suspended`; UserManagement sole writer | No status writes or UI. Preserved. |
| D-05 | Password policy | No password handling in SP-01. Preserved. |
| D-06 | Blade session auth; Sanctum PATs when needed | Shared UI layouts only; no auth mechanism change. Preserved. |
| D-07 | SMTP approved; Identity decides/triggers; Notifications delivers | Notifications implements SMTP-compatible delivery; no provider hardcoding. Preserved. |
| D-08 | Pending registration lifetime 24 hours | Notifications never extends it and creates no pending registration. Preserved. |
| D-09 | Web session lifetime 120 minutes | No session change. Preserved. |
| D-10 | Password-reset link lifetime 60 minutes | The reset email receives an expiry from the caller and suppresses expired links. No lifetime change. Preserved. |
| D-11 | Identity defines/emits authentication events and metadata | Audit provides a storage contract only. No Identity event classes or event types are created. Preserved. |
| D-12 | Notifications owns delivery; Identity owns decisions | Notifications module and dispatcher contract implement the delivery side only. Preserved. |
| D-13 | Shared UI at `app/Shared/UI`; Identity owns auth views; UserManagement owns profile views | Shared UI implements layouts/components only. No Identity or profile views. Preserved. |
| D-14 | Verification token secure, single-use, hashed, 10-minute expiry, explicit confirmation | Notifications never generates, validates, or stores tokens. It only transports a caller-provided URL. Preserved. |
| D-15 | No custom email normalization | The HMAC hashes the submitted bytes without a normalization layer. No normalization code is introduced. Preserved. |
| D-16 | Initial administrator provisioning | Not in SP-01. Preserved. |
| D-17 | Technical retries distinct from user resends | The queued job reuses the original payload; it has no resend counter or token generation. Preserved. |
| D-18 | Remember Me excluded; `remember_token` retained | No change. Preserved. |
| D-19 | Password reset only for active accounts; generic responses | Notifications does not decide eligibility or query account existence. Preserved. |
| D-20 | Suspension/reactivation events after commit; Identity revokes; Audit records | No UserManagement or Identity events are created. The Notifications job uses after-commit for its own dispatch. No event bus. Preserved. |

### 4.5.2 Open Decisions OPEN-01 through OPEN-13

| ID | Requirement summary | SP-01 treatment |
|---|---|---|
| OPEN-01 | Progressive resend policy | No resend logic. Notifications technical retries do not touch resend counters. Preserved. |
| OPEN-02 | Sanctum PATs expire after 30 days | No change. Preserved. |
| OPEN-03 | Password change/reset session and token revocation | No auth workflow changes. Preserved. |
| OPEN-04 | Suspension revokes sessions and PATs | No status workflow changes. Preserved. |
| OPEN-05 | Every authenticated request checks status | No middleware or auth change. Preserved. |
| OPEN-06 | Post-registration profile completion | No profile UI. Preserved. |
| OPEN-07 | MFA deferred | No MFA. Preserved. |
| OPEN-08 | Authentication events stored through Audit and deleted after 60 days by a scheduled task | Implemented by the Audit retention purge and `retain_until`. |
| OPEN-09 | Login rate limiting | No login code. Preserved. |
| OPEN-10 | Email changes excluded | No email-change code. Preserved. |
| OPEN-11 | Self-service deletion deferred | No deletion UI. Preserved. |
| OPEN-12 | Current password required for sensitive operations | No such operations in SP-01. Preserved. |
| OPEN-13 | No account enumeration; duplicates prevented | Notifications does not query users or reveal account existence; Identity remains responsible. Preserved. |

### 4.5.3 Architecture Decisions C-01 through C-10

| ID | Requirement summary | SP-01 treatment |
|---|---|---|
| C-01 | Documentation versions remain 1.2 and 3.0; no increment without approval | This plan does not change either document or their versions. |
| C-02 | No custom email normalization layer | The HMAC uses submitted bytes; no lowercase/whitespace rule is added. |
| C-03 | Pending registration 24 hours; link 10 minutes; resend schedule unchanged | No lifetime or resend change. Technical retries preserve the original payload. |
| C-04 | Logout From All Devices option | Not implemented; app layout does not invent it. Preserved. |
| C-05 | Identity owns event semantics; Audit owns storage/retrieval; no parallel storage | Audit contract and storage only; no Identity events or parallel storage. |
| C-06 | `users.status` ownership and per-request enforcement | No status write or auth middleware change. Preserved. |
| C-07 | Shared UI location `app/Shared/UI`; Shared is not a business module | Shared UI provider and views are at the approved location. |
| C-08 | Identity decides email; Notifications owns delivery, failures, retries | Dispatcher contract, job, and failure logging implement delivery only. |
| C-09 | AccessControl owns RBAC | No roles or permissions. Preserved. |
| C-10 | Laravel Scheduler and database queue approved; scheduler/worker must run in production | Audit purge is scheduled; email delivery is queued; operations section documents both. |

### 4.5.4 SP-01 Decisions N-01 through N-14

| ID | Approved decision | SP-01 treatment |
|---|---|---|
| N-01 | Audit persistence failure is fail-open | `FailOpenAuditRecorder` catches `Throwable`, logs sanitized context, and never rethrows. Tests prove the primary operation continues. |
| N-02 | Failed-login identity is HMAC; raw email never stored | `Audit\Contracts\AttemptedIdentityHasher` defines the public contract and an internal implementation uses HMAC-SHA-256; a dedicated column stores the hex digest; no raw email is accepted by Audit metadata. |
| N-03 | Account security events retained 60 days | `category = security` sets `retain_until = occurred_at + 60 days`; a scheduled purge deletes eligible rows. Other categories are not deleted. |
| N-04 | No `notification_deliveries` table | No table, model, migration, or delivery-tracking persistence is planned. Delivery evidence is operational logging and framework jobs/failed jobs. |
| N-05 | In-app notifications deferred | No `notifications` table, no read/unread state, no in-app routes/views/controllers, no notification bell. Email only. |
| N-06 | `audit_retention_holds`; original audit records append-only | Holds are a separate table with a foreign key. Recommended Option A (one row per audit log, current state only) or Option B (per-placement records), pending U-38. Creating or releasing a hold never updates or deletes `audit_logs`. Purge excludes active holds. |
| N-07 | No future Identity/UserManagement event classes | No domain event classes are created. Audit defines its own `AuditEvent` DTO and recorder contract; no module event/listener scaffolding. |
| N-08 | Four total delivery attempts; 30/120/300 seconds | Job properties: `tries = 4`, `backoff = [30, 120, 300]`. Payload tests verify the serialized values. The original message/link is reused. |
| N-09 | Mailpit locally; provider-agnostic SMTP in production | Local runbook uses a native Windows Mailpit binary (Docker optional); production uses environment-driven SMTP; no provider is hardcoded. |
| N-10 | Audit metadata plaintext, allowlisted, no credentials | JSON metadata is plaintext; a sanitizer enforces an allowlist and sensitive-key denylist; no field-level encryption. |
| N-11 | No Audit UI | No Audit routes, controllers, policies, dashboard, or export. Only internal services and Artisan commands. |
| N-12 | Internally generated correlation ID | Middleware generates UUIDv7, ignores client values, stores it in log context and audit rows, and returns `X-Correlation-ID`. |
| N-13 | Final delivery failure is operational logging, not Audit | The job's `failed()` method logs a sanitized `notification.email.failed` message; it does not call Audit. |
| N-14 | Minimal Shared UI | Mandatory: guest layout, `form-input`, `alert`. Conditional: application layout and `page-header` (U-29). No Alpine.js, chart library, design system, styleguide, or speculative components. |

---

# 5. Architecture and Module Boundaries

## 5.1 Module Map

```text
app/
├── Http/
│   └── Middleware/
│       └── AssignCorrelationId.php          Shared HTTP primitive
├── Modules/
│   ├── Audit/
│   │   ├── Console/Commands/
│   │   ├── Contracts/                       AuditRecorder, AuditReader, AttemptedIdentityHasher
│   │   ├── Data/
│   │   ├── Models/
│   │   ├── Providers/
│   │   └── Services/                        Recorder, reader, retention, sanitizer, HMAC implementation
│   └── Notifications/
│       ├── Contracts/
│       ├── Data/
│       ├── Jobs/
│       ├── Mail/
│       ├── Providers/
│       ├── Resources/views/mail/
│       └── Services/
├── Shared/
│   └── UI/
│       ├── Providers/
│       └── Resources/views/
└── Support/
    └── Observability/
```

## 5.2 Dependency Rules

| Component | May depend on | Must not depend on |
|---|---|---|
| Shared UI | Laravel Blade, Tailwind, Vite | Audit, Notifications, Identity, UserManagement, database models, business services |
| Audit | Laravel database, logging, scheduler, `app/Support/Observability` | Identity, UserManagement, Notifications, `App\Models\User`, `Illuminate\Notifications` |
| Notifications | Laravel mail, queue, logging, `app/Support/Observability` | Identity, UserManagement, Audit, `Illuminate\Notifications`, `notifications` table |
| Future Identity | Audit public contracts (`AuditRecorder`, `AuditReader`, `AttemptedIdentityHasher`), Notifications contract, Shared UI views | Audit internals, Notifications internals, Audit database tables |
| Future UserManagement | Audit public contracts, Shared UI views | Notifications, Audit internals |
| Integration tests | All of the above through public contracts | Direct mutation of Audit internals except purge/hold tests |

Rules:

1. Audit never imports Identity or Notifications code. Emitting modules depend on Audit's public contracts, not the reverse.
2. Notifications never writes `audit_logs`. Email delivery failures are operational logs only (N-13).
3. Notifications never generates, validates, stores, or replaces verification or reset tokens (D-14, D-17).
4. Shared UI contains no business logic, authorization checks, database access, or module imports.
5. No module reads another module's Eloquent models. Contracts and DTOs are the boundary. "Internals" includes `Services`, `Models`, `Data` helpers not exposed as contracts, and console commands.
6. No event bus, generic dispatcher, or speculative domain-event framework is introduced (D-20, N-07).

The attempted-identity hasher is the only Audit capability that future Identity calls directly besides the recorder. It is therefore published as `App\Modules\Audit\Contracts\AttemptedIdentityHasher`. Its implementation lives in `App\Modules\Audit\Services` and is bound by the Audit provider. Identity must type-hint the contract and must not import the implementation class.

## 5.3 Cross-Cutting Primitives

The only cross-cutting primitive added by SP-01 is correlation:

- `App\Support\Observability\CorrelationContext`
- `App\Http\Middleware\AssignCorrelationId`

It is framework infrastructure, not a business module. It is intentionally outside Audit and Notifications so neither module depends on the other. See U-21.

## 5.4 Directory and File Structure

### 5.4.1 Audit

```text
app/Modules/Audit/
├── Console/Commands/
│   ├── PlaceAuditRetentionHold.php
│   ├── PurgeExpiredAuditLogs.php
│   └── ReleaseAuditRetentionHold.php
├── Contracts/
│   ├── AttemptedIdentityHasher.php      Public contract for Identity
│   ├── AuditReader.php
│   └── AuditRecorder.php
├── Data/
│   ├── AuditCategory.php
│   ├── AuditEvent.php
│   └── AuditPurgeResult.php
├── Models/
│   ├── AuditLog.php
│   └── AuditRetentionHold.php
├── Providers/
│   └── AuditServiceProvider.php
└── Services/
    ├── AuditRetentionHoldService.php
    ├── AuditRetentionService.php
    ├── DatabaseAuditReader.php
    ├── DatabaseAuditRecorder.php
    ├── FailOpenAuditRecorder.php
    ├── HmacAttemptedIdentityHasher.php  Internal implementation
    └── MetadataSanitizer.php
```

### 5.4.2 Notifications

```text
app/Modules/Notifications/
├── Contracts/
│   └── AuthenticationEmailDispatcher.php
├── Data/
│   ├── AuthenticationEmailMessage.php
│   └── AuthenticationEmailType.php
├── Exceptions/
│   └── AuthenticationEmailDeliveryException.php
├── Jobs/
│   └── SendAuthenticationEmail.php
├── Mail/
│   ├── AuthenticationMail.php
│   ├── PasswordResetEmail.php
│   └── VerificationEmail.php
├── Providers/
│   └── NotificationsServiceProvider.php
├── Resources/views/mail/
│   ├── layout.blade.php
│   ├── password-reset.blade.php
│   ├── verification.blade.php
│   └── text/
│       ├── password-reset.blade.php
│       └── verification.blade.php
└── Services/
    └── QueuedAuthenticationEmailDispatcher.php
```

### 5.4.3 Shared UI

```text
app/Shared/UI/
├── Providers/
│   └── SharedUiServiceProvider.php
└── Resources/views/
    ├── components/
    │   ├── alert.blade.php            Mandatory (UI-04)
    │   ├── form-input.blade.php       Mandatory (UI-03)
    │   └── page-header.blade.php      Conditional, U-29 (UI-05)
    └── layouts/
        ├── app.blade.php              Conditional, U-29 (UI-02)
        └── guest.blade.php            Mandatory (UI-01)
```

### 5.4.4 Shared Support

```text
app/Support/Observability/
└── CorrelationContext.php

app/Http/Middleware/
└── AssignCorrelationId.php
```

### 5.4.5 Migrations, Config, and Tests

```text
database/migrations/
├── 2026_11_14_000001_create_audit_logs_table.php
└── 2026_11_14_000002_create_audit_retention_holds_table.php

config/
├── audit.php                 New
└── logging.php               Updated: operations channel

phpunit.mysql.xml             New verification configuration
resources/css/app.css         Updated: @source entries

tests/Unit/
├── Modules/Audit/...
├── Modules/Notifications/...
└── Support/Observability/...

tests/Feature/
├── Audit/...
├── Notifications/...
├── SharedUi/...
└── Integration/...
```

### 5.4.6 Expected Registrations

- `bootstrap/providers.php`: register `AuditServiceProvider`, `NotificationsServiceProvider`, and `SharedUiServiceProvider`.
- `bootstrap/app.php`: append `AssignCorrelationId` to the global middleware stack.
- `routes/console.php`: no change required if the Audit provider registers the schedule; otherwise add a single `Schedule::command('audit:purge')` entry. The recommended location is the Audit provider so the module owns its schedule.
- `resources/css/app.css`: add `@source` entries for Shared UI and module views.
- `composer.json`: no dependency change; U-35 may update the `dev` script.

## 5.5 Laravel Mechanisms

| Need | Mechanism |
|---|---|
| Module registration | Service providers in `bootstrap/providers.php` |
| Audit schema | Standard Laravel migrations in `database/migrations` |
| Audit model reads | Eloquent models with guarded mass assignment and append-only guards |
| Audit writes | Query builder insert inside `DatabaseAuditRecorder` |
| Audit reads | `DatabaseAuditReader` with bounded queries |
| Fail-open | Decorator implementing the same contract |
| Scheduled retention | `Schedule::command('audit:purge')` via `callAfterResolving(Schedule::class)` |
| Attempted-identity HMAC | `AttemptedIdentityHasher` contract bound to `HmacAttemptedIdentityHasher` |
| Manual hold operations | Artisan commands registered by the Audit provider |
| Correlation | Singleton context, global middleware, log context, response header |
| Email delivery | Custom queued job implementing `ShouldQueueAfterCommit` and `ShouldBeEncrypted` |
| Retry policy | Public `$tries`, `$backoff`, `$timeout` properties on the job |
| Email rendering | `Mailable` with `Envelope` and `Content`; Blade HTML and text views |
| Action URL trust | Parse and compare scheme, host, and port against the `APP_URL` origin before dispatch |
| Shared views | `loadViewsFrom(..., 'shared')` for includes |
| Shared components | One `Blade::anonymousComponentPath($views, 'shared')` registration; `components/` is addressed as `<x-shared::components.*>` |
| Styling | Tailwind 4 `@source` plus existing Vite entry points |
| Tests | PHPUnit 12 through `php artisan test`; `RefreshDatabase`; mail/queue/log fakes |

## 5.6 Packages and Versions

No new package is required.

| Existing | Use |
|---|---|
| `laravel/framework` 13.42.0 | Core, mail, queue, scheduler, Blade, testing |
| `laravel/sanctum` 4.4.0 | Unchanged; not used by SP-01 |
| PHPUnit 12.5 | Tests |
| Laravel Pint | Style verification |
| Tailwind CSS 4 + Vite 7 | Shared UI assets |

Explicitly not used:

- `Illuminate\Notifications` (to avoid implying in-app/database notifications).
- `spatie/laravel-permission` (AccessControl is not in SP-01).
- Redis, Horizon, Pulse, Telescope, Sentry, or an external monitoring SDK.
- Alpine.js and charting libraries.

## 5.7 Attempted-Identity HMAC Contract Boundary

The proposed v1.0 location `App\Modules\Audit\Support\AttemptedIdentityHasher` would have forced future Identity code to import an Audit implementation class. That violates the dependency rule in Section 5.2. Revision 1.1 replaces it with an explicit public contract and an internal implementation.

Public contract:

```php
namespace App\Modules\Audit\Contracts;

interface AttemptedIdentityHasher
{
    public function hash(string $submittedIdentity): string;

    public function matches(string $submittedIdentity, string $storedHmac): bool;
}
```

Internal implementation: `App\Modules\Audit\Services\HmacAttemptedIdentityHasher`, bound in `AuditServiceProvider`.

Rules:

1. Identity type-hints `AttemptedIdentityHasher` only. It must not import `HmacAttemptedIdentityHasher`, `AuditEvent` internals, models, or the key configuration directly.
2. `hash()` accepts the submitted identity bytes, applies HMAC-SHA-256 with `AUDIT_IDENTITY_HMAC_KEY`, and returns 64 lowercase hexadecimal characters. It adds no normalization (C-02, D-15).
3. `matches()` compares with `hash_equals` and never throws on a malformed stored value; it returns `false`.
4. The raw identity is never passed to `AuditRecorder`. Identity hashes first and supplies `attemptedIdentityHmac` on the `AuditEvent`.
5. No contract method exposes, returns, or logs the key.
6. Missing or short keys fail closed when either method is used.
7. The contract is create-only in SP-01. Changing it later requires review (A-05).
8. No Identity class, interface, event, or listener is created in SP-01 (N-07).

This contract does not change N-02. N-02 fixes the representation and forbids raw email storage; U-22 is the Owner decision that approves the boundary shape.

---

# 6. Database Design

## 6.1 Conventions

- Engine: InnoDB.
- Character set: `utf8mb4`.
- Collation: `utf8mb4_unicode_ci`, matching the existing project database.
- Timestamps are stored in UTC. `config/app.php` timezone is `UTC`.
- Primary keys are unsigned `BIGINT` auto-increment.
- No soft deletes on Audit tables.
- No `updated_at` on `audit_logs`.
- No foreign key from Audit rows to `users`; audit history must survive user changes.
- Migration files are in `database/migrations` under R-01/U-20.

## 6.2 Table: `audit_logs`

| Column | Type | Null | Default | Notes |
|---|---|---|---|---|
| `id` | BIGINT UNSIGNED | No | Auto-increment | Primary key |
| `event_type` | VARCHAR(100) | No | None | Dot-separated event type; validated by pattern |
| `category` | VARCHAR(32) | No | None | `security`, `medical`, `operational`, or `general` |
| `actor_type` | VARCHAR(32) | No | None | `user`, `system`, or `guest` |
| `actor_id` | BIGINT UNSIGNED | Yes | NULL | No foreign key; user may be deleted later |
| `subject_type` | VARCHAR(191) | Yes | NULL | Polymorphic subject type |
| `subject_id` | VARCHAR(191) | Yes | NULL | Polymorphic subject identifier |
| `attempted_identity_hmac` | CHAR(64) | Yes | NULL | HMAC-SHA-256 hex digest; never a raw email |
| `correlation_id` | CHAR(36) | No | None | Internal UUIDv7 |
| `ip_address` | VARCHAR(45) | Yes | NULL | IPv4 or IPv6 |
| `user_agent` | VARCHAR(512) | Yes | NULL | Truncated by the recorder |
| `metadata` | JSON | Yes | NULL | Plaintext, allowlisted, flat scalar data (N-10) |
| `occurred_at` | TIMESTAMP | No | None | Semantic event time in UTC |
| `retain_until` | TIMESTAMP | Yes | NULL | Security events: occurred_at + 60 days; others NULL |
| `created_at` | TIMESTAMP | No | CURRENT_TIMESTAMP | Database insertion time |

Constraints and indexes:

| Name | Type | Columns | Purpose |
|---|---|---|---|
| `primary` | Primary key | `id` | Row identity |
| `audit_logs_event_type_occurred_at_index` | Index | `event_type`, `occurred_at` | Event-type queries |
| `audit_logs_category_occurred_at_index` | Index | `category`, `occurred_at` | Retention and category queries |
| `audit_logs_actor_index` | Index | `actor_type`, `actor_id`, `occurred_at` | Actor investigation |
| `audit_logs_subject_index` | Index | `subject_type`, `subject_id`, `occurred_at` | Subject investigation |
| `audit_logs_attempted_identity_hmac_index` | Index | `attempted_identity_hmac` | Failed-login matching |
| `audit_logs_correlation_id_index` | Index | `correlation_id` | Request/operation tracing |
| `audit_logs_retain_until_index` | Index | `retain_until` | Retention purge |

There are no unique constraints on `audit_logs`. Multiple events may share a correlation ID, actor, subject, or event type. Duplicate event rows are possible if a caller records the same event twice; SP-01 does not implement event-level deduplication.

No foreign keys are defined on `audit_logs`. This is intentional: deleting or changing a user must not mutate or delete audit history.

## 6.3 Table: `audit_retention_holds`

N-06 approved a separate retention-holds table and append-only `audit_logs`. It did **not** approve a historical hold-event system. Two designs satisfy N-06; the choice is U-38.

### 6.3.1 Option A — Current state only (recommended)

One row per audit log. Re-holding after release overwrites the previous reason, operator, and timestamps. History is not preserved.

| Column | Type | Null | Default | Notes |
|---|---|---|---|---|
| `id` | BIGINT UNSIGNED | No | Auto-increment | Primary key |
| `audit_log_id` | BIGINT UNSIGNED | No | None | One hold row per audit log |
| `reason` | TEXT | No | None | Required investigation reason; service limit 2,000 characters |
| `placed_by_user_id` | BIGINT UNSIGNED | Yes | NULL | No foreign key; operator identity |
| `placed_at` | TIMESTAMP | No | CURRENT_TIMESTAMP | When the hold was placed |
| `released_by_user_id` | BIGINT UNSIGNED | Yes | NULL | No foreign key |
| `released_at` | TIMESTAMP | Yes | NULL | NULL means the hold is active |

Constraints and indexes:

| Name | Type | Columns | Purpose |
|---|---|---|---|
| `primary` | Primary key | `id` | Row identity |
| `audit_retention_holds_audit_log_id_unique` | Unique | `audit_log_id` | One hold record per audit log |
| `audit_retention_holds_released_at_index` | Index | `released_at` | Active/released filtering |
| `audit_retention_holds_audit_log_id_foreign` | Foreign key | `audit_log_id` → `audit_logs.id` | Referential integrity; `ON DELETE RESTRICT` |

Lifecycle:

- Active: `released_at IS NULL`.
- Released: `released_at` is set, with optional operator ID.
- Re-holding an audit log updates the existing row (new reason, new `placed_at`, cleared release fields). Previous hold/release history is lost.
- Creating, updating, or releasing a hold never modifies `audit_logs`.

### 6.3.2 Option B — Historical placement records

One row per hold placement. Re-holding creates a new row instead of overwriting the released one. This preserves every place/release cycle without introducing a separate event table.

| Difference from Option A | Option B behavior |
|---|---|
| `audit_log_id` unique constraint | Removed; replaced by index `(audit_log_id, released_at)` |
| Re-hold | Inserts a new row; the released row is immutable thereafter |
| Active hold | At most one row with `released_at IS NULL` per audit log, enforced by the service |
| Purge | Skips logs with any active hold; deletes every released hold row when the log is deleted |
| History | Full placement and release history is preserved |
| Audit rows | Still never modified |

A third variant — a separate immutable hold-event log with `placed`/`released` rows — is functionally equivalent to Option B with more tables and queries. It is not recommended for the MVP.

### 6.3.3 Comparison and recommendation

| Criterion | Option A | Option B |
|---|---|---|
| Complexity | Lowest: one row, one service path | Moderate: insert-only re-hold, active-hold invariant |
| Satisfies N-06 | Yes | Yes |
| Investigation history | No; prior reason/operator is overwritten | Yes |
| Schema change | None beyond v1.0 | Unique constraint removed, index added |
| Task impact | Current SP01-09 and SP01-16 | SP01-09, SP01-16, purge, tests, and AC-04/AC-11 change |
| Risk | A released-then-reheld record loses the earlier justification | Slightly higher service complexity and invariant testing |

Recommendation: **Option A**. The MVP needs protection from automatic deletion and an auditable reason for the *current* hold; it does not need a complete hold audit trail, because the retention-hold lifecycle is itself logged to the `operations` channel (`audit.hold.placed`, `audit.hold.released`) with IDs only. If the Owner requires durable per-hold reasons and operator history inside the database, select Option B and record it under U-38 before SP01-09 starts.

The `ON DELETE RESTRICT` foreign key is deliberate. The purge command must delete released hold rows before deleting their expired audit log. An active hold is excluded from purge selection and cannot be deleted through the normal path.

## 6.4 Retention Model

| Category | Retention field | Behavior |
|---|---|---|
| `security` | `occurred_at + 60 days` | Deleted by `audit:purge` when eligible and not held (N-03, OPEN-08) |
| `medical` | `NULL` | Never auto-deleted in SP-01; policy unresolved (U-28) |
| `operational` | `NULL` | Never auto-deleted in SP-01 |
| `general` | `NULL` | Never auto-deleted in SP-01 |

Rules:

1. `retain_until` is computed only by Audit from the category. Callers cannot set an arbitrary retention date.
2. An active retention hold prevents deletion regardless of `retain_until`.
3. Releasing a hold does not change `retain_until`. The next purge deletes the record if it is already expired.
4. Holds require a non-empty reason, an explicit release, and an authorized operator. SP-01's authorization boundary is production shell access (U-25).
5. `security` is the only category that receives a non-null `retain_until`. Medical, operational, and general events remain `NULL` and are never selected by the purge.
6. Non-security retention is **not** assumed to be 60 days or indefinite-by-policy. `NULL` means "no automatic deletion in SP-01", not an approved retention period (U-28).
7. No soft deletes, archival table, or cascading deletion of audit records.

## 6.5 Migration Strategy

Proposed files:

- `database/migrations/2026_11_14_000001_create_audit_logs_table.php`
- `database/migrations/2026_11_14_000002_create_audit_retention_holds_table.php`

Requirements:

- Use `Schema::create` with explicit index names.
- Set `$table->engine = 'InnoDB'` only if the project convention requires it; MySQL uses InnoDB by default.
- Use `json('metadata')->nullable()`.
- Use `timestamp('occurred_at')`, `timestamp('retain_until')->nullable()`, and `timestamp('created_at')->useCurrent()`.
- Create `audit_logs` before `audit_retention_holds`.
- `down()` drops the holds table first, then the logs table.
- Do not modify existing migrations.
- Verify on both SQLite and MySQL before closure.

## 6.6 MySQL and SQLite Considerations

| Concern | SQLite | MySQL | Verification |
|---|---|---|---|
| JSON | Stored as text with JSON cast | Native JSON | MySQL integration test |
| Timestamps | Text-like semantics | Timezone/session conversion | Store UTC; test MySQL |
| Foreign keys | Enabled by Laravel test configuration | Enforced by InnoDB | Hold restrict test on MySQL |
| Index length | Not enforced the same way | `utf8mb4` byte limits | Run migrations on MySQL |
| Collation | Different default | `utf8mb4_unicode_ci` | Inspect `SHOW CREATE TABLE` |
| `CHAR` padding | Different behavior | Padded on retrieval | Trim/compare hex string in tests |

Automated tests use in-memory SQLite for speed. Phase 4 must repeat schema, retention, hold, and append-only tests on MySQL using a separate `sanad_ai_test` database. SQLite-only evidence is not sufficient for closure.

---

# 7. Audit Design

## 7.1 Objectives and Ownership

Audit owns:

- General audit storage.
- Storage and retrieval mechanisms.
- Audit record querying.
- Retention execution and retention-hold storage.

Audit does not own:

- Authentication event semantics, occurrence, emission, or context (Identity, D-11/C-05).
- Account status decisions (UserManagement, C-06).
- Email delivery (Notifications, C-08).
- Authorization policy for business resources.

SP-01 creates the contract and infrastructure only. It does not create Identity or UserManagement events (N-07).

## 7.2 Recording Contract

```php
namespace App\Modules\Audit\Contracts;

use App\Modules\Audit\Data\AuditEvent;

interface AuditRecorder
{
    public function record(AuditEvent $event): void;
}
```

The recorder returns `void`. Callers must not branch business behavior on whether an audit write succeeded. Fail-open behavior is described in Section 7.9.

`AuditEvent` is Audit's own data-transfer object, not a domain event. It contains no business logic and is not dispatched through Laravel events.

### 7.2.1 Attempted-identity contract

```php
namespace App\Modules\Audit\Contracts;

interface AttemptedIdentityHasher
{
    public function hash(string $submittedIdentity): string;

    public function matches(string $submittedIdentity, string $storedHmac): bool;
}
```

The binding is `App\Modules\Audit\Services\HmacAttemptedIdentityHasher`. The contract is public to future Identity code; the implementation is not. See Section 5.7 for the boundary rules and Section 7.6 for the algorithm.

## 7.3 Event Data

`AuditEvent` fields:

| Field | Type | Required | Validation |
|---|---|---|---|
| `eventType` | string | Yes | Lowercase dot-separated; max 100; regex `^[a-z][a-z0-9]*(\.[a-z0-9_]+){1,5}$` |
| `category` | `AuditCategory` | Yes | Enum: `security`, `medical`, `operational`, `general` |
| `actorType` | string | Yes | `user`, `system`, or `guest` |
| `actorId` | int/null | Conditional | Required for `user`; must be null for `system` and `guest` |
| `subjectType` | string/null | Optional | Max 191; both subject fields set or both null |
| `subjectId` | string/int/null | Optional | Max 191 as string; both subject fields set or both null |
| `occurredAt` | `DateTimeImmutable` | Yes | Converted to UTC |
| `ipAddress` | string/null | Optional | Max 45; validated as IP when present |
| `userAgent` | string/null | Optional | Truncated to 512 characters |
| `metadata` | array | Optional | Flat scalar allowlist; see Section 7.5 |
| `correlationId` | string/null | Optional | UUID; defaults to the current context |
| `attemptedIdentityHmac` | string/null | Optional | Exactly 64 lowercase hex characters; failed-login events only |

The Audit recorder must not infer the actor from `Auth::id()`. The emitting module supplies actor and context. This preserves Identity's ownership of authentication event context.

## 7.4 Event Types and Categories

Audit validates event type format but does not define a production catalog of Identity event names. Examples used only in tests:

- `system.audit.recorded`
- `system.audit.fail_open_test`

Future examples that Identity may define later (not created in SP-01):

- `identity.auth.login.succeeded`
- `identity.auth.login.failed`
- `identity.auth.logout`
- `identity.auth.password_reset.requested`

No enum, class, constant file, or listener for these future names is created in SP-01 (N-07).

Category rules:

- Authentication and account security events use `security`.
- Medical events use `medical`.
- Operational/system events use `operational`.
- Other events use `general`.

`security` is the only category with automatic 60-day deletion.

## 7.5 Metadata Allowlist

Metadata is plaintext JSON (N-10). It must never contain:

- Plaintext passwords or password hashes.
- Verification, reset, access, or session tokens.
- Authorization headers, cookies, or session identifiers.
- Email addresses, phone numbers, or other direct identifiers.
- Secret keys, API keys, or credentials.
- Clinical values or free-text patient information.

Initial allowed keys:

```text
component
reason_code
status_from
status_to
auth_method
template
delivery_attempt
error_class
duration_ms
request_method
request_path
queue
hold_id
retention_days
```

Rules:

1. Unknown keys are dropped.
2. Any key matching the sensitive-key denylist is dropped even if allowlisted. Denylist pattern: `password`, `passwd`, `secret`, `token`, `authorization`, `cookie`, `session`, `email`, `otp`, `code`, `hash`, `key`, or `credential` (case-insensitive).
3. Values must be `string`, `int`, `float`, `bool`, or `null`. Arrays and objects are dropped.
4. String values are limited to 500 characters. Longer values are dropped.
5. Metadata is limited to 20 keys and 8 KB after encoding. Oversized metadata is dropped.
6. Dropped keys are logged by name only, never by value, at debug level.
7. Adding a new key requires a reviewed `config/audit.php` change (U-26).

The `metadata` column remains plaintext subject to database access controls. No field-level encryption is added.

## 7.6 Failed-Login Identity HMAC

`AttemptedIdentityHasher` (public contract) / `HmacAttemptedIdentityHasher` (internal implementation):

- Algorithm: HMAC-SHA-256.
- Input: the attempted email bytes as submitted to the application, after the framework's normal request handling. No lowercase, whitespace, trimming, or Unicode normalization is added by Audit (C-02, D-15).
- Key: `config('audit.identity_hmac_key')`, sourced from `AUDIT_IDENTITY_HMAC_KEY`.
- Output: 64 lowercase hexadecimal characters.
- Storage: `audit_logs.attempted_identity_hmac`.
- Raw email: never passed to Audit and never stored. Identity calls `hash()` and passes only the digest to `AuditRecorder`.
- `matches()`: constant-time comparison; returns `false` for a malformed stored digest and never exposes the key.

Key requirements:

- Must be distinct from `APP_KEY`, database credentials, SMTP credentials, and every other secret.
- Minimum length: 32 characters. Production should use at least 32 random bytes encoded safely.
- Missing or short key: the hasher throws `RuntimeException` when used. SP-01 has no live failed-login caller, so the application can still boot; Identity must not emit failed-login events without a configured key.
- The key is never logged, returned, or included in an event payload.

Rotation — accepted MVP limitation (U-23):

- Changing the key changes every HMAC for the same email and makes previously stored digests incomparable with newly generated ones.
- Raw emails are not retained, and must not be retained, so no automatic historical re-hashing is possible.
- Key rotation therefore permanently affects correlation and analysis of historical attempted identities. The affected period boundary must be documented in the operations record when a rotation happens.
- No rotation, dual-key window, versioned key, or migration tool is implemented in SP-01. Recovering historical matching would require an approved source of the original identities, which does not exist by design.
- This limitation must be accepted explicitly by the Project Owner before closure.

Matching limitation:

- Because no normalization is allowed, `User@Example.com` and `user@example.com` produce different HMACs if submitted differently. This is an accepted consequence of C-02 and must be documented for investigators.

## 7.7 Correlation IDs

- Format: UUIDv7 generated with `Str::uuid7()`.
- Generation: `CorrelationContext` creates one lazily if none is set.
- HTTP: `AssignCorrelationId` always generates a new ID and ignores any client-supplied `X-Correlation-ID`.
- Response: `X-Correlation-ID` is returned for support.
- Logging: `Log::withContext(['correlation_id' => $id])`.
- Queue: the email job carries the ID and restores it with `CorrelationContext::run()` while handling.
- Audit: `AuditEvent::correlationId` defaults to the current context; the recorder stores it.
- Console: each command sets a context ID for its run.

No client-provided correlation ID is trusted or propagated in SP-01 (N-12). A future Laravel-to-FastAPI integration must generate and send its own ID from the Laravel side.

## 7.8 Append-Only Behavior

Application-level protection:

- `AuditLog` has no `updated_at`.
- `AuditLog` is guarded against mass assignment.
- `AuditLog::updating` and `AuditLog::deleting` model events throw `LogicException`.
- The recorder uses a direct query-builder insert, not `AuditLog::create()`.
- The purge command uses a query-builder delete after explicit eligibility checks.
- No controller, route, or public service exposes update/delete.

Limitations:

- Eloquent/query-builder bulk operations can bypass model events.
- Application-level guards are not a substitute for database privileges.
- Production least-privilege grants are recommended: the web application user should have `SELECT` and `INSERT` on `audit_logs`; deletion should be limited to the controlled purge mechanism. A dedicated purge connection is deferred to U-24.

Verification:

- Attempting `AuditLog::first()->update()` throws.
- Attempting `AuditLog::first()->delete()` throws.
- Creating and releasing a hold leaves every `audit_logs` column unchanged.
- Purge deletes only eligible, unheld rows.

## 7.9 Fail-Open Persistence (N-01)

Decorator chain:

```text
Caller
  -> AuditRecorder (contract)
     -> FailOpenAuditRecorder
        -> DatabaseAuditRecorder
```

`FailOpenAuditRecorder::record()`:

1. Calls the inner recorder.
2. Catches `Throwable`.
3. Writes a sanitized `audit.persist.failed` operational log.
4. Returns without rethrowing.

Log context:

- `correlation_id`
- `event_type`
- `category`
- `actor_type`
- `exception_class`
- `error_code` (if available)

Never logged:

- Raw exception message if it may contain data or SQL.
- Metadata values.
- Email addresses, tokens, URLs, or request bodies.

Logging itself is wrapped in a nested `try/catch` so a logging failure cannot create a recursive failure. Fail-open applies only to Audit persistence; it does not weaken authentication, authorization, session/token revocation, or account-status checks.

## 7.10 Retention Purge

Command: `audit:purge {--dry-run} {--chunk=500}`.

Algorithm:

1. Set a correlation ID for the command run.
2. Select `audit_logs` where `retain_until IS NOT NULL` and `retain_until <= now()`, ordered by `id`, in chunks.
3. Exclude rows with an active hold (`released_at IS NULL`). Under Option B, exclude any log that has at least one active hold row.
4. In a transaction per chunk:
   - Re-check active holds with a row lock.
   - Delete released hold rows for the selected logs (all released rows under Option B).
   - Delete the selected logs.
5. Report counts: logs deleted, holds deleted, held rows skipped.
6. `--dry-run` performs the same selection and count without deleting.

Scheduling:

- Registered by `AuditServiceProvider` through `callAfterResolving(Schedule::class, ...)`.
- `dailyAt('02:30')` UTC.
- `withoutOverlapping()`.
- No `onOneServer()` requirement for the single-server MVP; it may be enabled later if the cache lock table is available.
- The scheduler must be running in production (C-10). Defining the schedule is not enough.

Safety:

- Do not run `migrate:fresh`, `db:wipe`, or destructive commands against `sanad_ai_dev`.
- Purge is limited to `retain_until` rows. Medical and general records are never selected.
- A hold placed during a purge is protected by the re-check and the `ON DELETE RESTRICT` foreign key.

## 7.11 Retention Holds (N-06)

Service: `AuditRetentionHoldService`.

Methods (Option A):

- `place(int $auditLogId, string $reason, ?int $operatorUserId): AuditRetentionHold`
- `release(int $holdId, ?int $operatorUserId): AuditRetentionHold`
- `activeFor(int $auditLogId): ?AuditRetentionHold`

Rules:

- Reason is required, must be non-blank after trimming, and is limited to 2,000 characters.
- Placing a hold on an audit log with an active hold updates the reason and placement metadata; it does not create a second row (Option A).
- Releasing sets `released_at` and the optional operator ID. Release is always an explicit action; nothing releases a hold automatically.
- Releasing an already released hold is a defined idempotent no-op that returns the existing record and writes no second release log. Tests pin this behavior.
- A released hold may be re-placed. Under Option A the previous reason and operator are overwritten and are not recoverable from the table; this is the accepted trade-off of U-38.
- Hold operations never modify `audit_logs`.
- Hold operations write an operational log (`audit.hold.placed`, `audit.hold.released`) with the audit log ID, hold ID, and operator ID only. They do not create Audit events, avoiding recursive Audit writes.
- No HTTP route, controller, or policy is created (N-11).
- If U-38 selects Option B, `place()` inserts a new row and the service enforces at most one active row per audit log.

Commands:

- `audit:hold {auditLogId} {--reason=} {--actor=}`
- `audit:release {holdId} {--actor=}`

Authorization: production shell access is the boundary in SP-01. `--actor` is attribution only; it is not authenticated and must not be treated as proof of identity. AccessControl and RBAC are not available yet. This is U-25.

Purge interaction: an active hold makes the audit row ineligible. Once released, the row becomes eligible on the next purge if `retain_until` has passed. This is intentional; releasing a hold does not extend retention.

## 7.12 Internal Retrieval

`AuditReader` contract:

```php
public function byCorrelationId(string $correlationId, int $limit = 200): Collection;
public function forSubject(string $subjectType, string|int $subjectId, int $limit = 200): Collection;
public function forActor(string $actorType, string|int $actorId, int $limit = 200): Collection;
```

Rules:

- Limits are capped at 500.
- Results are ordered by `occurred_at` descending, then `id` descending.
- Returned models are read-only by convention and guarded.
- No query builder is exposed to callers.
- No routes, controllers, policies, exports, or dashboard (N-11).

If the Owner prefers to defer retrieval until a consumer exists, U-27 can remove this task without affecting storage or retention.

## 7.13 Audit Questions and Answers

| Question | Answer |
|---|---|
| What is recorded? | Event type, category, actor, subject, occurred time, IP, user agent, allowlisted metadata, correlation ID, and failed-login HMAC when applicable. |
| Who writes? | Any module through `AuditRecorder`; SP-01 itself creates no production events. |
| Who reads? | Internal application services through `AuditReader`; no UI or route. |
| Can rows be changed? | No application path updates `audit_logs`. Holds are separate. Bulk DB access is restricted operationally. |
| How is a failed login identified? | HMAC-SHA-256 in `attempted_identity_hmac`; no raw email. Identity uses the public hasher contract. |
| How are events distinguished? | `category` plus `event_type`. |
| How long are security events kept? | 60 days from `occurred_at`, unless an active hold exists. |
| How long are other events kept? | No automatic deletion in SP-01 because `retain_until` is null. This is not an approved retention period (U-28). |
| Is hold history preserved? | Not under Option A: one row per audit log, and re-holding overwrites it. Option B preserves history (U-38). |
| What if Audit is down? | Fail-open: the business operation continues and a sanitized operational log is written. |
| How are related events found? | `correlation_id`, actor index, subject index, or event-type index. |
| Are duplicate events prevented? | No. Callers must record once per business action. |
| Is there an Audit UI? | No. N-11 forbids it. |
| Are email delivery failures audited? | No. N-13 requires operational logging only. |
| Is metadata encrypted? | No. Plaintext JSON with allowlisting and database access controls (N-10). |

---

# 8. Notifications Design

## 8.1 Objectives and Ownership

Notifications owns:

- Email delivery infrastructure.
- Delivery processing.
- Delivery-failure handling.
- Technical delivery retries.

Identity owns:

- When an authentication email is required.
- Its purpose, type, payload, and eligibility decision.
- Verification-token lifecycle and user-initiated resend policy.

Notifications never performs these actions:

- Create, validate, replace, or store verification or reset tokens.
- Decide whether an account exists or is eligible.
- Query `users` or any Identity table.
- Write Audit records for delivery attempts or failures.
- Create a `notification_deliveries` table (N-04).
- Implement in-app notifications (N-05).

## 8.2 Email-Only Scope

In scope:

- Verification email delivery.
- Password-reset email delivery.
- Technical retries and final-failure logging.

Out of scope:

- Medication reminders.
- Alert notifications.
- Marketing or general product email.
- SMS, push, WebSocket, or in-app channels.
- Bounce processing, complaint handling, open tracking, or link tracking.
- Unsubscribe management for transactional authentication email.

## 8.3 Contract with Identity

```php
namespace App\Modules\Notifications\Contracts;

use App\Modules\Notifications\Data\AuthenticationEmailMessage;

interface AuthenticationEmailDispatcher
{
    public function send(AuthenticationEmailMessage $message): void;
}
```

`AuthenticationEmailMessage`:

| Field | Type | Required | Notes |
|---|---|---|---|
| `type` | `AuthenticationEmailType` | Yes | `verification` or `password_reset` |
| `recipient` | string | Yes | Valid email address; no CR/LF |
| `actionUrl` | string | Yes | Absolute `http`/`https` URL whose scheme, host, and port match the trusted `APP_URL` origin (or an Owner-approved host); no userinfo; no CR/LF |
| `expiresAt` | `DateTimeImmutable` | Yes | Link expiry supplied by Identity |
| `correlationId` | string | Yes | Internal correlation ID |

The dispatcher validates input and queues the job. It does not send synchronously. A successful dispatch means "accepted by the queue", not "delivered".

Caller obligations (documented for Identity):

- Do not create a permanent account or mark an email verified based on dispatch alone.
- Preserve the pending registration on delivery failure (C-08, D-12).
- Do not count technical retries as user resends or change the resend counter.
- Do not extend the pending-registration lifetime.

### 8.3.1 Action URL trust

Allowing only `http` and `https` is insufficient: an attacker-controlled host with a valid scheme is still an open redirect and a phishing vector inside a trusted email. SP-01 therefore validates the URL origin, not just the scheme.

Rules:

1. The URL must be absolute and parseable. Protocol-relative URLs (`//host/path`) and relative paths are rejected.
2. Scheme must be `http` or `https`. In production, `https` is required.
3. A host is mandatory. The host is compared case-insensitively with the host of `config('app.url')` (`APP_URL`).
4. The effective port must match the `APP_URL` port. Default ports are normalized: `http` → 80, `https` → 443.
5. The scheme must match the `APP_URL` scheme in production. A downgrade from `https` to `http` is rejected.
6. Userinfo is rejected: any `@` in the authority component fails validation.
7. CR, LF, NUL, and other ASCII control characters are rejected anywhere in the URL, as are backslashes and whitespace inside the authority.
8. Fragments are permitted but ignored for trust decisions.
9. No redirect following, URL shortener, redirector domain, or second action-URL builder is introduced.
10. Additional trusted hosts are **not** accepted silently. They require U-39 approval and an explicit configuration entry; until then, `APP_URL` is the only trusted origin.
11. Validation failures are rejected before dispatch with a generic error. The rejected URL and recipient are not logged.
12. Identity must generate the URL with Laravel's trusted URL generation (`route()`, `URL::temporarySignedRoute()`, or `url()`), never by concatenating request input.

Verification:

- Accepts the configured local origin and the configured production origin.
- Accepts an uppercase host that matches the configured host case-insensitively.
- Rejects a different host, an unconfigured subdomain, a scheme mismatch, a port mismatch, userinfo, CR/LF, a protocol-relative URL, and a relative path.
- Rejects a host that merely contains the trusted host as a substring (for example `app.example.test.evil.test`).

## 8.4 Queue Mechanics

Job: `App\Modules\Notifications\Jobs\SendAuthenticationEmail`.

Properties:

```php
public int $tries = 4;
public array $backoff = [30, 120, 300];
public int $timeout = 30;
```

Interfaces:

- `ShouldQueue` (through `ShouldQueueAfterCommit`).
- `ShouldQueueAfterCommit`.
- `ShouldBeEncrypted`.

Behavior:

1. Dispatch occurs only after the active database transaction commits.
2. Laravel encrypts the serialized job command inside the database queue payload.
3. `handle()` restores the correlation context.
4. Before rendering or sending, it checks `expiresAt`.
5. If expired, it logs `notification.email.expired` and returns. The job is deleted without sending.
6. Otherwise it builds the appropriate non-queued mailable and calls `Mail::to($recipient)->sendNow($mailable)`.
7. The send is wrapped in `try/catch`. On `Throwable`, the job writes the sanitized `notification.email.failed_attempt` operation and throws `AuthenticationEmailDeliveryException` with a fixed message and **no previous exception**.
8. The sanitized exception propagates so the queue retries under the approved policy. Attempt counting is unaffected by replacing the exception.
9. After the fourth failed attempt, `failed()` logs `notification.email.failed` and returns.

Why a custom job instead of `Mail::queue()`:

- Explicit control over the expiry check.
- Explicit retry policy in one place.
- No double-queue risk from a mailable that implements `ShouldQueue`.
- Clear final-failure hook for N-13.
- The serialized job command is encrypted, so the recipient, URL, and token are not readable in the payload.
- The failure boundary can be sanitized before the framework records the job as failed.

The mailable classes do not implement `ShouldQueue`. The job calls `sendNow()` to force synchronous rendering and sending inside the queued job.

Failure-record privacy:

- `jobs.payload` is encrypted because the job implements `ShouldBeEncrypted`.
- `failed_jobs.payload` is the same encrypted payload, but `failed_jobs.exception` is a **plaintext stringified throwable** written by the framework.
- SMTP and transport exceptions can include the recipient address (`RCPT TO:<...>`), the server response, or request context. Allowing the original exception to reach the worker would persist that data.
- Throwing a new fixed-message exception without `previous` intentionally discards diagnostic text. Diagnostics come from the sanitized operations log (`exception_class`, `error_code`, `delivery_attempt`) and the SMTP server's own logs.
- The job must never log, rethrow, or serialize the recipient, action URL, token, subject, or body.

## 8.5 Retry Policy (N-08)

| Delivery attempt | When | Retry delay after failure |
|---|---|---|
| Initial | On dispatch | 30 seconds |
| First retry | After 30 seconds | 120 seconds |
| Second retry | After 120 seconds | 300 seconds |
| Third retry | After 300 seconds | None |
| After fourth total attempt | — | Final failure logged; no further automatic retry |

The job properties implement this exactly. Laravel's database queue payload stores `maxTries = 4` and `backoff = "30,120,300"`. The worker uses `attempts() - 1` to select the delay, so the first failure releases for 30 seconds, the second for 120, and the third for 300.

Rules:

- The job payload is immutable across retries.
- The same `actionUrl`, including the same token, is reused.
- No new token is generated.
- No resend counter is read or written.
- No pending-registration lifetime is changed.
- The expiry guard prevents an expired link from being delivered by a late retry.
- The job does not use `retryUntil()`, because a late attempt should be suppressed and logged rather than reported as a transport failure.

Worker requirements:

- `retry_after` must exceed the job timeout. Existing `retry_after` is 90 seconds; job timeout is 30 seconds.
- Production runs a queue worker with the database connection.
- Local verification must run a worker; `QUEUE_CONNECTION=sync` in PHPUnit bypasses real queue behavior, so payload tests use the database queue explicitly.

## 8.6 Expiry Guard

At dispatch:

- If `expiresAt` is not in the future, the dispatcher logs `notification.email.expired` and does not queue a job.
- This is a caller-contract violation, not a delivery failure.

At send time:

- If `now() >= expiresAt`, the job logs `notification.email.expired`, returns, and does not render or send.
- The log includes `correlation_id`, `template`, and `delivery_attempt`; it excludes the recipient, URL, token, and email body.

This guard is the final protection against delivering an expired verification or reset link as usable. It does not extend or shorten the link lifetime.

## 8.7 Mailables and Templates

Classes:

- `AuthenticationMail` (abstract base): subject, view selection, shared data, and safety helpers.
- `VerificationEmail`: verification subject and view.
- `PasswordResetEmail`: reset subject and view.

Rendering:

- `Envelope`: subject and from address from `config('mail.from')`.
- `Content`: HTML view plus text view.
- Views:
  - `notifications::mail.layout`
  - `notifications::mail.verification`
  - `notifications::mail.password-reset`
  - `notifications::mail.text.verification`
  - `notifications::mail.text.password-reset`

Content rules:

- Inline CSS or simple HTML; no external images, tracking pixels, or remote fonts.
- A clear action button and a plain fallback URL.
- Expiry statement supplied by the caller or by the template type.
- No password, token value in text outside the URL, or account-existence statement.
- No patient or clinical data.
- English copy, subject to Owner review (U-34).

## 8.8 Delivery Failure Logging (N-13)

Messages:

- `notification.email.failed` — final transport failure after four attempts.
- `notification.email.expired` — suppressed because the link expired.
- `notification.email.invalid` — dispatch rejected invalid input (if logged).

Allowed context:

- `correlation_id`
- `template`
- `delivery_attempt`
- `exception_class`
- `error_code`
- `queue`

Forbidden context:

- Recipient email address.
- Action URL or token.
- Email subject/body.
- SMTP username/password/host credentials.
- Raw exception message if it may include recipient/server data.

No Audit event is created for an email delivery failure (N-13). Final failures are not duplicated in general Audit history.

## 8.9 No Delivery Table and No In-App Notifications

SP-01 creates:

- No `notification_deliveries` table.
- No `notifications` table.
- No notification model.
- No read/unread state.
- No notification bell, dropdown, route, controller, or view.
- No `Illuminate\Notifications` channel or `Notifiable` trait usage.

Operational evidence:

- Laravel `jobs` table for pending work.
- Laravel `failed_jobs` table for exhausted jobs.
- `operations` log for final failures, sanitized attempts, and expiry suppression.

Failed-job privacy requirements:

1. The job command is encrypted in both `jobs` and `failed_jobs` payloads.
2. Exception text is sanitized by the job before the framework records the failure (Section 8.4). `failed_jobs.exception` must not contain a recipient address, action URL, token, subject, body, or SMTP credential.
3. A test forces a transport exception whose message contains the recipient and asserts that neither the recipient nor the token appears in `failed_jobs.exception` or in the raw payload.
4. Access to `failed_jobs` is restricted to the application and operations identities. It is never exposed through a route, UI, export, or support transcript.
5. Failed jobs are pruned operationally. The baseline is a manual weekly `queue:prune-failed --hours=168`; automatic scheduling requires U-37 approval.
6. Pruning is documented in the runbook (Section 14.8) together with the privacy rationale.
7. No failed-job payload or exception text is copied into tickets, chat, monitoring, or the `operations` log.
8. Framework-generated failed records from other jobs are out of SP-01 scope but are covered by the same database access restriction.

## 8.10 Mail Configuration

Local (N-09) — native Windows Mailpit is the primary option:

```dotenv
MAIL_MAILER=smtp
MAIL_HOST=127.0.0.1
MAIL_PORT=1025
MAIL_USERNAME=null
MAIL_PASSWORD=null
MAIL_SCHEME=null
MAIL_FROM_ADDRESS="no-reply@sanad.local"
MAIL_FROM_NAME="${APP_NAME}"
```

- Run Mailpit as a native Windows binary on Windows 11. Docker is an optional alternative only where it is already available.
- Ports are configurable by environment. `127.0.0.1:1025` (SMTP) and `8025` (UI) are defaults, not hardcoded values in application code.
- Mailpit requires no TLS locally. `MAIL_SCHEME=null` is correct for local plaintext SMTP on loopback.
- The Mailpit binary and its data directory live outside the repository and are never committed.

Production:

- `MAIL_MAILER=smtp`.
- Host, port, username, password, and scheme are environment-driven.
- No provider is hardcoded.
- TLS is configured through `MAIL_SCHEME` and the provider's port.
- `MAIL_FROM_ADDRESS` must be a monitored, provider-approved sender.
- Secrets are stored in the environment, never in Git.

Local risk:

- The current local `.env` uses `MAIL_MAILER=log`, which writes full authentication emails, including links and tokens, to `storage/logs/laravel.log`. This is a high-severity local risk.
- SP-01 implementation must switch local verification to Mailpit/SMTP and must not use the log mailer for authentication email testing.
- The log mailer is acceptable only for non-sensitive local debugging, not for token-bearing messages.

## 8.11 Notifications Questions and Answers

| Question | Answer |
|---|---|
| Which channel? | Email only. |
| Which emails? | Authentication verification and password reset. |
| Who triggers? | Identity through `AuthenticationEmailDispatcher`. |
| How is the action URL trusted? | It must be generated by Laravel URL helpers and must match the `APP_URL` scheme, host, and port. Other hosts are rejected unless U-39 approves them. |
| Is delivery synchronous? | No; a database-queued job sends it. |
| How many attempts? | Four total: initial plus three retries. |
| What delays? | 30, 120, and 300 seconds. |
| Is a new token created on retry? | No. The original payload and URL are reused. |
| Does a retry affect resend limits? | No. |
| What if the link expired? | The job suppresses delivery and logs it; it never sends an expired link as usable. |
| Is delivery tracked in a table? | No (N-04). Framework jobs, failed jobs, and operational logs only. |
| Is a delivery failure audited? | No (N-13). |
| Are in-app notifications included? | No (N-05). |
| Is the payload encrypted? | Yes, through `ShouldBeEncrypted`. |
| Can exception text leak the recipient? | No. The job replaces the transport exception with a fixed, data-free exception before the framework records the failure. |
| When is the job queued? | After the surrounding database transaction commits. |
| What if the queue is down? | Dispatch fails or remains pending; no delivery. Identity must preserve the pending registration. |
| What if the worker is down? | Jobs remain in the `jobs` table until a worker runs. |
| Are bounces processed? | No. |
| Is open/click tracking used? | No. |
| Is email localized? | Not in SP-01. |

# 9. Shared UI Design

## 9.1 Objectives

Shared UI provides the common HTML shell and a small set of reusable presentation components so that Identity, UserManagement, and later modules render consistent pages without duplicating layouts.

SP-01 Shared UI must:

1. Provide the unauthenticated page shell required by Identity authentication views (mandatory).
2. Provide the authenticated application shell only if the Owner confirms a Phase 4 or later consumer that needs it (conditional, U-29). It is not built speculatively.
3. Provide only components with a real, identified MVP consumer.
4. Remain free of business logic, authorization decisions, database access, module imports, and audit/notification behaviour.
5. Be consumable through a stable Blade namespace.
6. Build cleanly with the existing Tailwind 4 and Vite 7 setup.
7. Avoid speculative design-system work, Alpine.js, chart libraries, and styleguides (N-14).

MVP-consumer rule: an asset is mandatory only when a named SP-01 consumer cannot be built without it. Assets whose only consumers are future modules are conditional and are built only after the Owner confirms the consumer (U-29).

## 9.2 Ownership and Boundaries

| Concern | Owner | SP-01 treatment |
|---|---|---|
| Common layouts, header, footer, reusable presentation components | Shared UI (C-07, D-13) | Implemented at `app/Shared/UI` |
| Login, registration, verification, forgot-password, reset-password views | Identity | Not implemented in SP-01; Identity will consume the guest layout later |
| Profile pages and profile forms | UserManagement | Not implemented in SP-01; will consume the app layout later |
| Business module pages | Each owning module | Not implemented in SP-01 |
| Authorization and access checks | Business modules and AccessControl | Never implemented in Shared UI |
| CSS entry point and Tailwind source registration | Application shell | Updated for Shared UI and future module views |
| Audit UI | Nobody in the MVP (N-11) | Not implemented |
| Notification UI, bell, inbox, read state | Deferred (N-05) | Not implemented |

Hard boundaries:

- Shared UI must not import `App\Modules\*`.
- Shared UI must not use `Auth`, policies, gates, database models, or HTTP clients.
- Shared UI must not read or display user, patient, clinical, audit, or notification data on its own.
- Consumers pass display data into layouts and components explicitly.
- Shared UI must not define routes, controllers, middleware, or service providers beyond view registration.

## 9.3 Shared UI Inventory (N-14)

| ID | Asset | Type | Path | Purpose | Expected consumers | Why Shared UI | MVP need | SP-01 |
|---|---|---|---|---|---|---|---|---|
| UI-01 | Guest layout | Layout component | `app/Shared/UI/Resources/views/layouts/guest.blade.php` | Unauthenticated HTML shell: skip link, product header, `<main>`, footer | Identity login, registration, verification notice, forgot-password, reset-password views | Every unauthenticated page in the approved MVP uses the same shell; duplicating it per module would fork markup and accessibility behaviour | Yes. Identity is the next approved module and cannot render its five approved screens without a shared unauthenticated shell | **Mandatory** |
| UI-02 | Application layout | Layout component | `app/Shared/UI/Resources/views/layouts/app.blade.php` | Authenticated HTML shell with navigation slot | Authenticated pages from Identity (post-login landing), UserManagement, and later modules | Authenticated pages share header, navigation, and landmark structure | Not established. No authenticated page is specified in SP-01, and Identity post-login routing is not yet planned. Building it now is speculative | **Conditional pending U-29** |
| UI-03 | Form input | Anonymous component | `app/Shared/UI/Resources/views/components/form-input.blade.php` | Labelled input with hint, error text, and ARIA wiring | Identity login, registration, forgot-password, reset-password forms | The same accessible field pattern repeats across at least four Identity forms; hand-rolling it per form invites inconsistent labelling and error wiring | Yes. Identity forms are the approved MVP consumer | **Mandatory** |
| UI-04 | Alert | Anonymous component | `app/Shared/UI/Resources/views/components/alert.blade.php` | Status, success, warning, and error message block | Validation summaries and flash messages on the same Identity forms | Error and status presentation must be consistent and correctly announced; a per-module copy would drift | Yes. Identity forms need a validation summary and status messages | **Mandatory** |
| UI-05 | Page header | Anonymous component | `app/Shared/UI/Resources/views/components/page-header.blade.php` | Page `<h1>`, description, optional breadcrumbs and actions slot | Authenticated pages with titles, descriptions, and page-level actions | Consistent heading hierarchy and page-action placement across modules | Not established. Its only consumers are authenticated pages that do not exist yet | **Conditional pending U-29** |

Mandatory set for SP-01: UI-01, UI-03, UI-04. Conditional set: UI-02, UI-05, built only if U-29 confirms a Phase 4 or later consumer during Phase 0.

If U-29 is not resolved in Phase 0, Phase 1 delivers only the mandatory set. UI-02 and UI-05 then move to the phase that introduces their first real consumer. A conditional asset is never implemented ahead of its consumer.

Explicitly deferred under N-14:

| Deferred asset | Reason |
|---|---|
| Separate `auth.blade.php` layout | The guest layout is the unauthenticated shell. A separate auth layout has no distinct consumer yet. If the Owner requires the exact illustrative structure in master Section 7.4, add a thin wrapper over the guest layout rather than a second design. See U-29. |
| `sidebar.blade.php` | No approved navigation set or authenticated page exists in SP-01. The application layout accepts a consumer-supplied navigation array; a sidebar component should be added only when a real page needs it. |
| `navbar.blade.php` as a separate component | Header navigation is rendered by the application layout from the supplied navigation array. A separate component adds indirection without a second consumer. |
| `footer.blade.php` as a separate component | Footer markup is small and lives inline in the layouts. |
| Modal, dropdown, tooltip, toast, tabs | No consumer and likely to require JavaScript. |
| Table, pagination, badge, card, empty-state | No SP-01 consumer; module-specific tables must be designed with their data. |
| Chart wrapper | No chart library is approved or installed in SP-01. |
| Notification bell, inbox, dropdown | In-app notifications are deferred (N-05). |
| Styleguide, component gallery, design tokens page | Not an MVP requirement (N-14). |

The structure in master Section 7.4 is illustrative. It is not a build order. SP-01 implements only the mandatory inventory above, plus the conditional assets if U-29 approves them. Any addition requires an approved consumer and Project Owner approval under N-14 (U-29).

## 9.4 Registration and Namespaces

`SharedUiServiceProvider` registers the view namespace used by `@include`/`view()` and a single anonymous component path. Layouts live under `layouts/` and components under `components/`, both reachable through the same `shared` component prefix.

```php
namespace App\Shared\UI\Providers;

use Illuminate\Support\Facades\Blade;
use Illuminate\Support\ServiceProvider;

class SharedUiServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $views = __DIR__.'/../Resources/views';

        $this->loadViewsFrom($views, 'shared');

        // One anonymous-component path only.
        // Allows <x-shared::layouts.guest>, <x-shared::components.form-input>, and so on.
        Blade::anonymousComponentPath($views, 'shared');
    }
}
```

Why a single path is mandatory: `Blade::anonymousComponentPath()` derives its internal view-finder namespace from a hash of the prefix alone, then calls `Factory::addNamespace()`. Registering a second path with the same `shared` prefix overwrites the first namespace binding, so only the last-registered directory resolves. Two registrations (`$views` and `$views.'/components'`) would silently break either the layouts or the components. SP-01 therefore registers exactly one path and uses the `components.` segment in the component name.

Registration:

- Add `App\Shared\UI\Providers\SharedUiServiceProvider` to `bootstrap/providers.php`.
- No configuration file is required.
- No routes, middleware, policies, or commands are registered.
- No second `anonymousComponentPath` call with the `shared` prefix may be added later. New component directories are addressed as nested folders under `Resources/views`.

Consumer usage (mandatory assets):

```blade
<x-shared::layouts.guest title="Sign in">
    <x-shared::components.alert type="error" title="Check the form">
        {{ $errors->first() }}
    </x-shared::components.alert>

    <form method="POST" action="{{ route('login') }}">
        @csrf
        <x-shared::components.form-input
            name="email"
            type="email"
            label="Email address"
            autocomplete="email"
            required
        />
    </form>
</x-shared::layouts.guest>
```

Consumer usage (conditional assets, only if U-29 approves them):

```blade
<x-shared::layouts.app
    title="Dashboard"
    :navigation="$navigation"
    :user-name="$userName"
>
    <x-shared::components.page-header title="Dashboard" description="Overview of your patients.">
        <x-slot:actions>
            {{-- Consumer-owned actions --}}
        </x-slot:actions>
    </x-shared::components.page-header>

    {{-- Page content --}}
</x-shared::layouts.app>
```

The `shared` prefix is the only public Shared UI namespace. Layouts are addressed as `<x-shared::layouts.*>` and components as `<x-shared::components.*>`. Module views remain in their own namespaces, for example `identity::auth.login`, and are not registered by Shared UI.

## 9.5 Layout Contracts

### 9.5.1 Guest layout

| Contract | Value |
|---|---|
| Component | `<x-shared::layouts.guest>` |
| Props | `title` (string, nullable) |
| Slot | Default content |
| Required assets | `@vite(['resources/css/app.css', 'resources/js/app.js'])` |
| Structure | Skip link, header with product name, `<main>` landmark, footer, default slot |
| Forbidden | Authentication checks, user lookup, module imports, database access, audit or notification calls |

The guest layout must render acceptably with no data other than a title and slot.

### 9.5.2 Application layout (conditional pending U-29)

| Contract | Value |
|---|---|
| Component | `<x-shared::layouts.app>` |
| Props | `title` (string, nullable), `navigation` (array, default `[]`), `userName` (string, nullable) |
| Slot | Default page content |
| Structure | Skip link, header, current-user label, responsive navigation, `<main>` landmark, footer, default slot |
| Forbidden | `Auth::user()`, `auth()->user()`, role checks, route-model access, database access |

Navigation item shape:

| Key | Type | Required | Meaning |
|---|---|---|---|
| `label` | string | Yes | Visible label |
| `url` | string | Yes | Fully built URL; consumers must use `route()` or `url()` |
| `active` | bool | No | Current-page state; defaults to `false` |

Rules:

1. Shared UI does not invent route names. A consumer supplies a safe URL string.
2. URLs are escaped with `{{ }}`.
3. `active` drives `aria-current="page"` and a visual state.
4. No authorization filtering occurs in the layout. Consumers must pass only links the current user may see.
5. Mobile navigation uses the native `<details>`/`<summary>` disclosure element. No JavaScript and no Alpine.js are required.
6. `userName` is display-only. It is never used for authorization.

### 9.5.3 Shared layout rules

Rules marked "both layouts" apply to whichever layouts are in scope. If U-29 leaves UI-02 conditional, only the guest layout is built in Phase 1.

- Both layouts include `lang="{{ str_replace('_', '-', app()->getLocale()) }}"`.
- Both include a visible-on-focus skip link to `#main-content`.
- Both use `<main id="main-content">`.
- Both include `<meta name="csrf-token" content="{{ csrf_token() }}">` only if a consumer needs it; SP-01 adds no JavaScript forms.
- `@vite` is called once per page by the layout.
- No inline scripts, tracking snippets, external fonts, or remote images.
- No `{!! !!}` rendering of consumer data.

## 9.6 Component Contracts

### 9.6.1 `form-input`

| Prop | Type | Default | Behaviour |
|---|---|---|---|
| `name` | string | required | Input name and error key |
| `id` | string/null | derived | Derived from `name` when omitted |
| `label` | string/null | null | Renders a `<label for>` when present |
| `type` | string | `text` | Standard HTML input type; no hidden type |
| `value` | string/null | null | Used with `old($name, $value)` |
| `required` | bool | false | Sets `required` and a visual marker |
| `disabled` | bool | false | Sets `disabled` |
| `readonly` | bool | false | Sets `readonly` |
| `autocomplete` | string/null | null | Passed through as an escaped attribute |
| `hint` | string/null | null | Rendered below the input |
| `error` | string/null | null | Falls back to `$errors->first($name)` |

Behaviour:

- Renders label, input, hint, and error text.
- Sets `aria-invalid="true"` when an error exists.
- Sets `aria-describedby` to the hint ID and error ID when present.
- Uses `old()` only to repopulate a value; it performs no validation.
- Never renders a password value back into the input.
- Never accepts raw HTML.

### 9.6.2 `alert`

| Prop | Type | Default | Behaviour |
|---|---|---|---|
| `type` | string | `info` | One of `info`, `success`, `warning`, `error` |
| `title` | string/null | null | Optional heading |
| `slot` | string | none | Message body |

Behaviour:

- Maps `type` to a fixed set of Tailwind classes; unknown values fall back to `info`.
- Uses `role="alert"` for `error` and `warning`; otherwise uses `aria-live="polite"`.
- Contains no dismiss button because dismissing requires JavaScript.
- Escapes all content; the slot is normal Blade output, not raw HTML.

### 9.6.3 `page-header` (conditional pending U-29)

| Prop | Type | Default | Behaviour |
|---|---|---|---|
| `title` | string | required | Page heading |
| `description` | string/null | null | Optional supporting text |
| `breadcrumbs` | array | `[]` | Optional list of `label` and `url` entries |

Behaviour:

- Renders an `<h1>`.
- Renders breadcrumbs only when supplied; each URL is escaped.
- Provides an `actions` slot for consumer-owned buttons or links.
- Performs no authorization filtering.

## 9.7 Styling and Assets

Tailwind 4 scans source files explicitly. `resources/css/app.css` already includes `../**/*.blade.php` and `../**/*.js`, which cover `resources/`. It does not cover `app/`. SP-01 adds:

```css
@source '../../app/Shared/**/*.blade.php';
@source '../../app/Modules/**/*.blade.php';
```

Rules:

- Keep all existing `@source` entries.
- Do not add a CSS framework, component library, icon package, font package, Alpine.js, or chart library.
- Use Tailwind utility classes in layouts and components.
- Inline styles are not used in Shared UI except where an email template requires them; email templates belong to Notifications, not Shared UI.
- `npm run build` must succeed with the existing Vite configuration.
- No new entry point is added. `resources/css/app.css` and `resources/js/app.js` remain the only Vite entries.
- Build output handling follows the existing repository convention. SP-01 does not change `.gitignore`.

## 9.8 Accessibility and Responsive Behaviour

Target: WCAG 2.1 AA for the surfaces delivered in SP-01.

| Requirement | Implementation |
|---|---|
| Keyboard operability | Native elements only; no custom widgets |
| Visible focus | Tailwind `focus-visible` ring on all interactive elements |
| Landmarks | `header`, `nav`, `main`, `footer` |
| Skip navigation | First focusable element links to `#main-content` |
| Form labels | Explicit `<label for>`; hints and errors linked with `aria-describedby` |
| Error announcement | `aria-invalid` plus `role="alert"` on error alerts |
| Current navigation item | `aria-current="page"` |
| Colour contrast | Tailwind palette pairs checked manually; no colour-only status |
| Zoom and reflow | Layout uses responsive utilities and avoids fixed heights |
| Motion | No animation beyond Tailwind transitions; no autoplay media |
| Language | `lang` attribute from application locale |

Responsive behaviour:

- Guest layout centres a single content column with a maximum width.
- If the application layout is built, its navigation collapses into a native disclosure below the `md` breakpoint.
- No layout requires horizontal scrolling at 320 CSS pixels, except future data tables, which are out of SP-01 scope.

## 9.9 Duplication and Consumption Rules

1. Identity and UserManagement must extend or wrap the Shared UI layouts; they must not copy them.
2. Module-specific views live under the owning module and use that module's view namespace.
3. A shared component is added only after a consumer and its required states are identified and approved.
4. Module-specific presentation belongs in the module, not in Shared UI.
5. Shared UI does not become a general utility library, helper namespace, or business service location.
6. If a module needs a layout variation, it composes the shared layout with slots rather than forking it.

## 9.10 Shared UI Questions and Answers

| Question | Answer |
|---|---|
| Where does Shared UI live? | `app/Shared/UI`, as approved by C-07 and D-13. |
| Is Shared a business module? | No. It is a shared application area. It has no domain model, routes, or business services. |
| Which assets are mandatory? | The guest layout, `form-input`, and `alert`. Each has a named Identity consumer that cannot be built without it. |
| Which assets are conditional? | The application layout and `page-header`. Both serve authenticated pages that SP-01 does not define. They are built only if U-29 confirms a Phase 4 or later consumer during Phase 0. |
| How many layouts are delivered? | One mandatory (guest) plus one conditional (application). |
| Why is there no separate auth layout? | The guest layout serves every unauthenticated authentication page. A separate auth layout has no distinct consumer. See U-29. |
| Why is there no sidebar? | No approved navigation or authenticated page exists in SP-01. The app layout accepts navigation data; a sidebar is added only when needed. |
| How are components discovered? | One anonymous component path with the `shared` prefix. Usage is `<x-shared::layouts.*>` and `<x-shared::components.*>`. |
| Why only one component path? | `anonymousComponentPath()` keys its internal namespace on the prefix alone. A second registration with the same prefix overwrites the first, silently breaking one directory. See Section 9.4. |
| How are layouts used? | As anonymous layout components: `<x-shared::layouts.guest>` and, if approved, `<x-shared::layouts.app>`. |
| Who supplies navigation? | The consuming page, using `route()` or `url()`. Shared UI never invents route names. |
| Does the layout check permissions? | No. Consumers pass only permitted links. Authorization belongs to the owning module. |
| Is Alpine.js used? | No. N-14 permits it only for a concrete interface requirement; SP-01 has none. U-30 records this. |
| Is a chart library used? | No. Charting is a later dashboard concern. |
| How is styling verified? | Tailwind `@source` entries plus `npm run build`, plus rendering tests. |
| How is accessibility verified? | Semantic markup tests, manual keyboard review, and manual contrast review. No browser automation is added. |
| Can Identity add a shared component? | Only with an identified consumer and Owner approval under N-14. |
| Does Shared UI access Audit or Notifications? | No. It has no dependency on either module. |

## 9.11 Verification

Automated:

- Provider registration and view namespace resolution.
- A regression test proving that a single `shared` component path resolves both `layouts.*` and `components.*` (guards against a duplicate-prefix registration).
- Rendering of every in-scope layout with and without optional data.
- Rendering of every in-scope component, including error and hint states.
- Escaping of untrusted values.
- Navigation `active` state and `aria-current` (only when the application layout is in scope).
- Absence of `Auth` and module imports in Shared UI files (static check by test or review).
- `npm run build` succeeds with the mandatory set, and again with the conditional set if built.

Manual:

- Keyboard tab order and skip link.
- Mobile navigation disclosure at narrow width (only when the application layout is in scope).
- Colour contrast spot check.
- No console errors in the browser.
- Layouts render with `withoutVite()` in tests and with built assets in the browser.

If U-29 is unresolved at Phase 1, the conditional assets are excluded from the test matrix and recorded as deferred rather than failing the gate.

---

# 10. Security and Privacy

## 10.1 Security Objectives

SP-01 must ensure that:

1. Audit records are accurate, append-only in application behaviour, and unavailable through any web route.
2. Raw email addresses from failed logins are never stored in Audit (N-02).
3. Authentication email tokens and action URLs do not leak through logs, queue payloads, failed jobs, or test output.
4. Audit persistence failure cannot block authentication or other primary business operations, and cannot cause recursive Audit writes (N-01).
5. Correlation IDs are generated internally and cannot be spoofed by clients (N-12).
6. Audit metadata is minimized, allowlisted, plaintext, and free of credentials or direct identifiers (N-10).
7. Shared UI does not introduce XSS, CSRF, or authorization bypass.
8. Operational logs contain enough signal to diagnose failures without containing sensitive values (N-13).
9. Secrets remain environment-only and are never committed or logged.
10. No new attack surface is created through routes, controllers, or public APIs.
11. Action URLs are generated by trusted Laravel mechanisms and are constrained to the application's own origin, so a compromised or mistaken caller cannot turn an authentication email into an open redirect or a phishing vector.
12. Failed-job records cannot become a secondary plaintext store of recipients, action URLs, tokens, or raw transport exceptions.

## 10.2 Data Classification

| Class | Examples in SP-01 | Handling |
|---|---|---|
| Restricted | `APP_KEY`, `AUDIT_IDENTITY_HMAC_KEY`, database password, SMTP password | Environment only; never logged, returned, committed, or placed in queue payloads; access limited to operations |
| Confidential | Authentication email recipient, verification/reset action URL, token, raw attempted email | Not stored in a delivery table or in plaintext; encrypted in the queue job command; excluded from logs and failed-job exception text; transient in memory |
| Internal | Correlation ID, audit event type, category, actor type, subject type, IP address, user agent, allowlisted metadata | Access limited to application and operations; displayed only through internal tooling |
| Internal (infrastructure) | `jobs.payload`, `failed_jobs.payload`, `failed_jobs.exception` | Encrypted payload or framework-generated text; database and shell access restricted; pruned on a defined schedule; never copied into tickets or logs |
| Non-sensitive | Shared UI labels, layout markup, static copy | Normal application content |
| Prohibited in SP-01 | Clinical values, patient free text, passwords, password hashes, session IDs, authorization headers, cookies | Must be rejected or excluded by design |

The HMAC digest is internal. It is pseudonymous, not anonymous, because a party with the key and a candidate email can compute it. It must be treated as sensitive internal data.

`failed_jobs.exception` is a plaintext column written by the framework from the stringified throwable. It is not covered by job-payload encryption. SP-01 therefore treats it as an infrastructure data store that can contain confidential data unless the job deliberately writes a sanitized throwable. Section 8.4 and Section 8.9 impose that requirement.

## 10.3 Threat and Control Matrix

| ID | Threat | Affected area | Control | Verification |
|---|---|---|---|---|
| T-01 | Raw attempted email stored in Audit | Audit | Dedicated HMAC column; sanitizer rejects email-like keys; no raw email field | Unit and feature tests; schema review |
| T-02 | Verification or reset token written to logs | Notifications | No log mailer for token email; redacted operational logs; Mailpit locally | Log inspection; configuration test |
| T-03 | Token exposed in queue payload or `failed_jobs` | Notifications | `ShouldBeEncrypted` for the command; the job catches `Throwable` and throws a fixed, data-free exception so `failed_jobs.exception` cannot contain the recipient, URL, or token; restricted database access; operational pruning | Payload test; failed-job row inspection |
| T-04 | SQL injection through audit queries | Audit | Query-builder bindings; validated integer limits; no raw SQL with user input | Code review; reader tests |
| T-05 | XSS through Shared UI | Shared UI | Escaped output; no `{!! !!}`; no inline event handlers | Rendering tests; code review |
| T-06 | Audit tampering through application code | Audit | Append-only model guards; no update/delete routes; query-builder purge only | Append-only tests; route list review |
| T-07 | Audit tampering through database credentials | Audit | Least-privilege grants recommended; separate purge mechanism deferred (U-24) | Operations review; grant documentation |
| T-08 | Client spoofs correlation ID | Correlation | Middleware always generates a new UUIDv7 and ignores the request header | Middleware test |
| T-09 | Metadata carries credentials or identifiers | Audit | Allowlist, sensitive-key denylist, scalar-only, size limits | Sanitizer tests |
| T-10 | Secret committed or logged | All | Environment-only secrets; no secret in config defaults; log review | Git review; log inspection |
| T-11 | Email header injection | Notifications | Reject CR/LF in recipient and URL; validate email and URL | DTO validation tests |
| T-12 | Open redirect or unsafe action URL | Notifications | Absolute `http`/`https` only; scheme, host, and port must match the `APP_URL` origin; no userinfo, no protocol-relative URL, no substring host match; CR/LF rejected; production requires `https` | DTO validation tests covering foreign hosts, lookalike hosts, scheme and port changes |
| T-13 | Audit failure blocks login or business action | Audit | Fail-open decorator; no rethrow; nested logging guard | Fail-open tests |
| T-14 | Fail-open hides a systemic outage | Audit | Operational error log and monitoring signal; no silent discard | Log assertion; operations runbook |
| T-15 | Retry storm or mail bombing | Notifications | Exactly four attempts; fixed delays; no user resend counter involvement | Job property and payload tests |
| T-16 | Account enumeration through email behaviour | Notifications | No user lookup; generic copy; dispatch only for caller-approved recipients | Scope review; code review |
| T-17 | Metadata or log denial of service | Audit | 20-key, 8 KB, 500-character limits; user agent truncation | Sanitizer tests |
| T-18 | Shared UI used for authorization decisions | Shared UI | No Auth, policy, or model access; consumers filter links | Code review; static test |
| T-19 | CSRF on future forms | Shared UI | Forms must use `@csrf`; SP-01 adds no state-changing routes | Review; acceptance checklist |
| T-20 | Sensitive data in test fixtures or test output | All | Synthetic data only; no real email addresses or tokens | Test review |
| T-21 | Phishing or open redirect through an action URL pointing at an untrusted host | Notifications | Trusted-origin rule in Section 8.3.1; URLs built only by Laravel URL helpers; additional hosts require U-39 approval | DTO tests for foreign hosts, lookalike prefixes and suffixes, embedded userinfo, and scheme or port mismatch |
| T-22 | Failed-job record becomes a plaintext store of recipient, URL, token, or transport detail | Notifications | Sanitized replacement exception with a fixed message and no previous exception; recipient and URL never interpolated into exception text; access restricted; pruning scheduled | Feature test asserting the persisted `exception` and `payload` contain no recipient, URL, or token |
| T-23 | Local Mailpit exposes captured tokens beyond the developer machine | Notifications | Mailpit bound to loopback only; never used in production; captured messages cleared after manual verification; Mailpit data kept outside the repository | Runbook check; configuration review |

## 10.4 Secret Management

| Secret | Purpose | Required | Storage | Rotation impact |
|---|---|---|---|---|
| `APP_KEY` | Laravel encryption, including encrypted serialized queue job commands and sessions | Yes | `.env` / environment | Invalidates encrypted jobs, sessions, and previously encrypted job commands. Rotate only with a planned drain of the queue. |
| `AUDIT_IDENTITY_HMAC_KEY` | HMAC-SHA-256 of attempted login identity | Yes in non-testing environments where failed-login Audit is emitted | `.env` / environment | Changes every HMAC; previously stored digests no longer match. No rotation procedure is approved in SP-01 (U-23). |
| `DB_PASSWORD` | Database authentication | Yes in production | Environment / secret manager | Requires coordinated application and database change. |
| `MAIL_PASSWORD` | SMTP authentication | Per provider | Environment / secret manager | Requires coordinated mail configuration change. |
| `MAIL_USERNAME` | SMTP identity | Per provider | Environment | Low impact; not a secret by itself, but treated as configuration. |

Rules:

1. No secret has a default value in tracked configuration.
2. `.env.example` contains key names with empty or placeholder values only.
3. `AUDIT_IDENTITY_HMAC_KEY` must be at least 32 characters; 32 random bytes encoded as 64 hexadecimal characters is recommended.
4. `AUDIT_IDENTITY_HMAC_KEY` must be distinct from `APP_KEY`, database credentials, SMTP credentials, and every other secret.
5. Secrets must not be logged, returned in responses, placed in queue payloads, or written to Audit metadata.
6. `config:cache` stores resolved configuration, including secrets, in `bootstrap/cache/config.php`. File permissions and deployment access must protect it.
7. Production must run with `APP_DEBUG=false`.
8. Local development must not use real production credentials.
9. If a secret is exposed, rotate it, invalidate affected sessions or queued jobs as appropriate, and record the incident outside this plan.

## 10.5 Audit Confidentiality and Integrity

Confidentiality:

- Audit has no HTTP routes, controllers, policies, dashboard, or export (N-11).
- Reads occur through `AuditReader` inside the application or through restricted database access.
- Metadata is plaintext JSON protected by database access controls (N-10).
- IP address and user agent are internal investigation data and must not be exposed in public responses.
- Backups inherit the sensitivity of the database and must be encrypted and access-controlled by operations.

Integrity:

- `AuditLog` rejects Eloquent updates and deletes through model events.
- The recorder inserts through the query builder.
- The purge command is the only application deletion path and only selects rows with an expired `retain_until`.
- Holds are stored separately and never mutate audit rows (N-06).
- There is no hash chain or cryptographic tamper-evidence in SP-01. This is a documented limitation. A future integrity mechanism requires separate approval.
- Database-level append-only enforcement is recommended through least-privilege grants: `SELECT` and `INSERT` for the web application user; deletion restricted to the controlled purge mechanism. A dedicated purge connection or database user is deferred to U-24.

Application-level guards are not a security boundary against a compromised database account. They prevent accidental and ordinary application misuse.

## 10.6 Email and Token Protection

| Control | Requirement |
|---|---|
| Transport | SMTP with TLS in production; Mailpit over localhost in development (N-09) |
| Local mailer | Do not use `MAIL_MAILER=log` for authentication email. The log mailer writes the full message, including links and tokens, to `storage/logs/laravel.log`. |
| Queue payload | Encrypted through `ShouldBeEncrypted`; the token is inside the encrypted job command |
| Action URL origin | Generated by Laravel URL helpers from named routes and constrained to the `APP_URL` origin (Section 8.3.1). Foreign hosts are rejected before dispatch. |
| Failed jobs | Payload is encrypted, but `exception` is plaintext framework text. The job must throw a sanitized exception with a fixed message and no previous exception. Database access is restricted and pruning is scheduled (U-37). |
| Retry | Reuse the same message and token; never generate a new token (D-17, N-08) |
| Expiry | Suppress delivery when the link has expired; do not deliver an expired link as usable |
| Logs | No recipient, URL, token, subject, body, or raw exception message |
| Tracking | No pixels, link rewriting, open tracking, or click tracking |
| Headers | Reject CR/LF in recipient and URL; never interpolate untrusted values into headers |
| Content | No passwords, clinical data, or account-existence statements |
| Recipient decision | Identity decides; Notifications does not query users (C-08, D-12) |

SMTP provider credentials are production secrets. SP-01 does not hardcode a provider, endpoint, or sender.

## 10.7 Logging and Operational Privacy

The `operations` channel receives N-01, N-13, expiry, and hold lifecycle messages.

Allowed fields:

- `correlation_id`
- `event_type`
- `category`
- `actor_type`
- `template`
- `delivery_attempt`
- `exception_class`
- `error_code`
- `queue`
- `audit_log_id`
- `hold_id`
- `retention_days`

Forbidden fields:

- Recipient email address.
- Raw attempted email address.
- Action URL, token, or email body.
- Password, hash, API key, or secret.
- Session ID, cookie, or authorization header.
- Patient or clinical data.
- Raw exception message unless it is known to be free of sensitive data. The default is to log the class and code only.

Log handling:

- `operations` is a daily channel, recommended 30-day retention (U-32).
- Log files are application-internal and must not be web-accessible.
- Access is limited to operations and engineering.
- Logs must not be shipped to a third-party service in SP-01.
- Correlation IDs may be shared with a user for support, but they must not encode personal data.

Failed-job record handling:

- `jobs` and `failed_jobs` are internal infrastructure tables, not delivery records. They exist because the queue driver is `database`, not because SP-01 tracks notifications (N-04).
- `failed_jobs.payload` holds the encrypted command. `failed_jobs.exception` holds plaintext framework text.
- The Sanad job must never let a transport exception, recipient address, action URL, or token reach `failed_jobs.exception`. It catches `Throwable` and rethrows a fixed-message `AuthenticationEmailDeliveryException` with no previous exception, so the framework has nothing sensitive to serialize.
- `failed_jobs` must not be exposed through any route, admin panel, or reporting query. Access is restricted to application and operations database identities.
- Pruning uses the framework `queue:prune-failed` command on a documented schedule (U-37). The suggested retention is 14 days; the Owner must confirm the value.
- Support and incident handling must never paste rows from `jobs` or `failed_jobs` into tickets, chat, or monitoring. A correlation ID is the only shareable reference.

## 10.8 Shared UI Security

- All dynamic output uses escaped `{{ }}`.
- Components do not accept raw HTML props.
- No inline event handlers or inline scripts.
- No secrets, tokens, or internal URLs are rendered.
- No authorization logic exists in Shared UI. A hidden link is not an access control.
- Future forms must use `@csrf` and server-side validation. SP-01 introduces no state-changing web route.
- Layouts must not display data they were not explicitly given.
- HTML comments must not contain internal notes or secrets.

## 10.9 Authorization and Access

SP-01 adds no public HTTP endpoint. Therefore:

- No new route-level authorization is required.
- No policy, gate, or middleware is added.
- Audit holds are managed through Artisan commands; production shell access is the authorization boundary in the absence of AccessControl/RBAC (U-25).
- Database access to `audit_logs`, `audit_retention_holds`, `jobs`, and `failed_jobs` is restricted to application and operations identities.
- AccessControl and `spatie/laravel-permission` are not installed or introduced in SP-01.
- If a future Audit or Notifications route is proposed, it requires authentication, authorization, CSRF protection, rate limiting, and a separate approved design.

## 10.10 Privacy Impact

| Principle | SP-01 position |
|---|---|
| Lawful basis and consent | Out of scope for this infrastructure sprint; owned by the product and clinical governance |
| Data minimization | Audit stores only event context and allowlisted metadata; no raw email, no clinical data |
| Purpose limitation | Audit supports security investigation and accountability; Notifications supports authentication email delivery |
| Storage limitation | Security audit events are deleted after 60 days unless held; other retention is unresolved (U-28) |
| Accuracy | The emitting module supplies event context; Audit does not infer identity or authorization |
| Transparency | Authentication emails are transactional; no marketing or tracking |
| Individual rights | No Audit UI or export in SP-01; any subject-access process must go through an approved operational procedure |
| Pseudonymization | Failed-login identity uses keyed HMAC; it is pseudonymous, not anonymous |
| Cross-border transfer | No third-party analytics or tracking; SMTP provider selection is an operational decision |
| Children and clinical data | No clinical or patient data is stored by SP-01 infrastructure |

HMAC limitations:

- The same email submitted with different casing or whitespace produces different digests because no normalization is permitted (C-02, D-15).
- An investigator with the key and a candidate email can confirm a match. The key must therefore be protected as a secret.
- Changing the key destroys matching capability for prior records.

## 10.11 Security and Privacy Verification Checklist

| Check | Method |
|---|---|
| No raw email field or value in `audit_logs` | Schema inspection and feature test |
| HMAC output is 64 lowercase hex characters | Unit test and known vector |
| Missing or short HMAC key fails closed for HMAC use | Unit test |
| Metadata allowlist and denylist work | Unit test with credential-like and nested values |
| Fail-open does not rethrow and logs sanitized context | Feature test with a failing inner recorder |
| Correlation ID ignores client input | Middleware test |
| Audit has no routes | `php artisan route:list` review |
| Append-only guards reject update and delete | Model test |
| Purge skips active holds and deletes only expired rows | Feature test on SQLite and MySQL |
| Queue payload does not contain recipient or token in plaintext | Database queue payload test |
| Action URL with a foreign host, lookalike host, userinfo, or scheme/port mismatch is rejected | DTO unit tests |
| Action URL built from an approved route resolves and passes validation in production-like configuration | Feature test with `APP_URL` set |
| Failed-job row contains no recipient, action URL, or token after a transport failure | Feature test with a failing transport, asserting the persisted `payload` and `exception` |
| Expired link is not sent | Job test |
| Final failure logs without recipient or URL | Log assertion |
| No token-bearing email uses the log mailer | Configuration review and runbook check |
| `failed_jobs` pruning is scheduled and documented | Scheduler review and runbook check |
| Shared UI escapes untrusted values | Rendering test |
| Shared UI has no Auth or module imports | Static review/test |
| Secrets are absent from tracked files | Git and grep review |

## 10.12 Residual Risks

| Risk | Residual position |
|---|---|
| Database administrator can alter or delete audit rows | Accepted for MVP; least-privilege grants recommended; dedicated purge identity deferred (U-24) |
| No cryptographic tamper-evidence | Accepted; documented limitation |
| HMAC key rotation is unavailable | Accepted; documented limitation (U-23). Rotating the key makes existing digests incomparable with new ones, and no re-hash is possible because the original email is not retained. |
| Failed jobs may retain encrypted payloads and sanitized exception text until pruned | Accepted with operational pruning (U-37) |
| A future caller could attempt an untrusted action URL | Mitigated by the trusted-origin rule; additional hosts require U-39 approval. The check defends against mistakes and compromised callers, not against a compromised application server, which can rewrite its own URLs. |
| SMTP provider deliverability depends on external configuration | Operations responsibility; SPF/DKIM/DMARC are outside SP-01 code |
| No automated accessibility certification | Manual review only; no browser automation is added |
| Medical and general audit retention is undefined | Records are retained indefinitely in SP-01 (U-28) |
| Conditional Shared UI assets may be deferred past Phase 1 | Accepted. Only mandatory assets block the Phase 1 gate; UI-02 and UI-05 wait for U-29 and their first real consumer. |
| Hold history is limited to current state under Option A | Accepted for MVP unless the Owner chooses Option B (U-38). Under Option A, a release followed by a re-apply overwrites the earlier hold dates; the audit log's own retention metadata is unaffected. |

---

# 11. Testing Strategy

## 11.1 Objectives and Quality Gates

SP-01 is complete only when:

1. The existing baseline remains green. Baseline at planning time: 38 passed, 318 assertions.
2. Every new unit and feature test passes on the default SQLite test configuration.
3. Audit schema, retention, hold, and append-only tests also pass on MySQL.
4. Queue payload, retry, encryption, and after-commit behaviour are verified with the database queue, not only with `Queue::fake()`.
5. Every acceptance criterion in Section 13 has automated or documented manual evidence.
6. `vendor/bin/pint --test` passes.
7. `npm run build` passes.
8. No test writes real email, tokens, or secrets to logs or fixtures.
9. No test depends on `MAIL_MAILER=log` for token-bearing mail.

A coverage percentage is not the primary gate. Critical paths and decision compliance are.

## 11.2 Test Levels

| Level | Scope | Tools |
|---|---|---|
| Unit | DTO validation, HMAC hashing, metadata sanitization, correlation context, model guards, reader limit clamping | PHPUnit, no database where possible |
| Feature | Migrations, recorder, fail-open, holds, purge, reader, dispatcher, job, mailables, templates, Shared UI, middleware | `RefreshDatabase`, fakes |
| Integration | MySQL schema and retention parity, database queue payload and encryption, cross-module correlation, operations log channel | MySQL test database, database queue, log assertions |
| Manual/operational | Mailpit delivery, queue worker, scheduler, purge dry-run, hold commands, accessibility, build | Browser, CLI, Mailpit UI |

## 11.3 Test Environment

| Setting | Default `phpunit.xml` | MySQL verification |
|---|---|---|
| Database | SQLite in-memory | MySQL `sanad_ai_test` |
| Queue | `sync` | `database` for queue-specific tests |
| Mail | `array` | `array` or `log` with a non-token test message only |
| Cache | `array` | `array` |
| Session | `array` | `array` |
| HMAC key | Fixed non-secret test value | Same fixed test value |
| Vite | Disabled with `withoutVite()` | Disabled |

Rules:

- The default suite must never require MySQL.
- MySQL tests must never point at `sanad_ai_dev` or a production database.
- Queue-specific tests override `config(['queue.default' => 'database'])` inside the test and restore it afterward.
- Log tests must assert channel and message without writing sensitive values.
- `Carbon::setTestNow()` is used for expiry and retention boundaries and reset in teardown.
- `Mail::fake()` is used to assert mailables; `render()` is used to inspect content.
- `Queue::fake()` is used to assert dispatch; the real database queue is used to assert payload shape and encryption.
- `withoutVite()` is used for Shared UI rendering tests.
- Test fixtures use reserved example domains such as `example.test`; no real addresses.

## 11.4 Test Matrix

### 11.4.1 Audit

| Area | Cases | Level | Key assertions |
|---|---|---|---|
| Configuration | Default retention is 60 days; allowlist is present; HMAC key is read from config | Unit | No secret default; values match Section 7.5 |
| Schema | Both tables exist; columns, nullability, defaults, indexes, unique constraint, foreign key | Feature | `Schema::getColumns`, `getIndexes`, `getForeignKeys` |
| Append-only | Model update throws; model delete throws; hold operations do not change `audit_logs` | Feature | `LogicException`; row checksum unchanged |
| AuditEvent | Valid event accepted; invalid event type rejected; actor rules enforced; subject pair enforced; IP and HMAC validated | Unit | `InvalidArgumentException` |
| Metadata | Allowed keys retained; unknown dropped; sensitive names dropped; arrays dropped; long values dropped; size caps enforced | Unit | Exact sanitized output |
| HMAC | Known vector; 64 lowercase hex; case and whitespace sensitivity; missing or short key throws | Unit | Deterministic output |
| Correlation | UUIDv7 generated; client header ignored; response header set; log context contains ID; queue/command restore | Unit, Feature | Header and context values |
| Recorder | Row inserted; retention computed; metadata sanitized; correlation stored; no raw email | Feature | Database row |
| Fail-open | Inner recorder throws; caller continues; sanitized log written; no rethrow; logging failure is contained | Feature | No exception; log assertion |
| Holds | Place with reason; hold blocks purge; release is explicit; release without an active hold is defined and rejected; reason length enforced; hold does not mutate `audit_logs`; re-apply behaviour matches the approved option (Option A updates the single row; Option B appends a new record) | Feature | Row counts and fields; `audit_logs` unchanged |
| Purge | Expired security row deleted; unexpired kept; non-security with null retained; active hold kept; released hold deleted with row; dry-run does not delete; chunking; counts | Feature | Row counts and result DTO |
| Reader | Query by correlation, subject, actor; limit capped at 500; ordering | Feature | Collection contents |
| Schedule | `audit:purge` is registered daily at 02:30 with overlap protection | Feature | `Schedule::events()` inspection |

### 11.4.2 Notifications

| Area | Cases | Level | Key assertions |
|---|---|---|---|
| DTO | Valid verification and reset messages; invalid email; CR/LF; non-http URL; expired allowed at construction but rejected at dispatch | Unit | Validation exceptions |
| Action URL trust | Absolute `http`/`https` only; foreign host rejected; lookalike host rejected (`app.example.test.evil.test`, `evil-app.example.test`); userinfo rejected (`https://user@app.example.test`); protocol-relative rejected; scheme and port mismatch rejected; production requires `https`; approved extra host accepted only when U-39 config supplies it | Unit | Validation exception per rejected case; no false rejection of the approved origin |
| Dispatcher | Valid message pushes job; expired message logs and does not push; no recipient in log; dispatch failure propagates | Feature | `Queue::assertPushed`; log assertion |
| Job properties | `tries = 4`; `backoff = [30, 120, 300]`; `timeout = 30`; interfaces | Unit | Reflection and payload |
| Payload | Database queue payload has `maxTries = 4`, `backoff = "30,120,300"`, encrypted command; plaintext does not contain recipient or token | Integration | Raw `jobs.payload` inspection |
| After commit | Job is not queued before commit; queued after commit | Integration | `jobs` row count |
| Expiry | Expired at handling does not send; logs `notification.email.expired`; not treated as failure | Feature | `Mail::assertNothingSent`; log assertion |
| Send | Valid message sends the correct mailable to the recipient via `sendNow` | Feature | `Mail::assertSent` |
| Transport failure | Transport exception is replaced by a fixed-message `AuthenticationEmailDeliveryException` with no previous exception and is rethrown so the queue retries | Feature | Exception class, message, and empty `getPrevious()` |
| Failed-job privacy | After the final attempt, the persisted `failed_jobs` row contains no recipient, action URL, token, subject, or transport message in `payload` or `exception` | Feature | Direct database row scan |
| Final failure | `failed()` logs `notification.email.failed` with class and attempt; no recipient or URL | Feature | Log assertion |
| Mailables | Correct subject and views; no `ShouldQueue`; from address from config | Unit | Mailable inspection |
| Templates | HTML and text render; action URL present and escaped; expiry shown; no token outside URL; no external assets | Feature | Rendered string assertions |
| Configuration | Local example uses SMTP/Mailpit; production is environment-driven; no hardcoded provider | Feature | Config assertions |
| No delivery table | `notification_deliveries` and `notifications` tables do not exist | Feature | `Schema::hasTable` false |
| No in-app routes | No notification route or controller | Feature | `route:list` review |

### 11.4.3 Shared UI

| Area | Cases | Level | Key assertions |
|---|---|---|---|
| Registration | View namespace resolves; a single `shared` component path resolves both `layouts.*` and `components.*`; no duplicate-prefix registration exists | Feature | `view()->exists`; component render |
| Guest layout | Renders title and slot; skip link; main landmark; no auth access | Feature | HTML assertions |
| App layout (conditional) | If built: renders navigation, active state, `aria-current`, user name, slot | Feature | HTML assertions |
| Form input | Label, input, old value, hint, error, `aria-describedby`, `aria-invalid`, password not repopulated | Feature | HTML assertions |
| Alert | Type mapping, role, title, slot, escaping | Feature | HTML assertions |
| Page header (conditional) | If built: title, description, breadcrumbs, actions slot | Feature | HTML assertions |
| Security | Untrusted values escaped; no raw HTML prop; no module imports | Feature, review | Escaped output |
| Build | `npm run build` succeeds and sources are included | Manual | Exit code |

Conditional assets are excluded from the Phase 1 gate if U-29 is unresolved. Their tests are added in the phase that builds them and must not be written as failing or skipped placeholders in Phase 1.

### 11.4.4 Integration and Security

| Area | Cases | Level | Key assertions |
|---|---|---|---|
| MySQL schema | Same tables, columns, indexes, foreign key, JSON behaviour | Integration | `SHOW CREATE TABLE` and schema API |
| MySQL retention | Purge and holds behave identically | Integration | Row counts |
| Cross-module | Correlation ID flows from HTTP context to Audit row and queued email job | Integration | Equal IDs |
| Contract boundary | A test double implements only `Audit\Contracts\AttemptedIdentityHasher`; Audit internals are not referenced outside the module | Integration | Container binding; static review |
| Fail-open | Audit failure does not prevent a simulated primary operation | Integration | Operation result |
| Log hygiene | Operations log contains no recipient, URL, token, or raw email | Integration | Log content scan |
| Failed-job hygiene | `failed_jobs` contains no recipient, action URL, token, or raw transport message | Integration | Row scan |
| Audit invisibility | No Audit route | Integration | `route:list` |
| Queue encryption | `jobs.payload` does not contain plaintext token or recipient | Integration | Raw payload scan |
| No in-app/delivery | No `notifications` or `notification_deliveries` table | Integration | Schema inspection |

## 11.5 Decision-to-Test Mapping

| Decision | Required evidence |
|---|---|
| N-01 | Fail-open feature test proves no exception escapes and the primary operation result is unchanged |
| N-02 | HMAC unit test plus schema test proving no raw email column; feature test proving metadata rejects email keys |
| N-03 | Purge test proving security rows expire at 60 days and other categories do not |
| N-04 | Schema test proving `notification_deliveries` does not exist |
| N-05 | Schema and route tests proving no in-app notification storage or route exists |
| N-06 | Hold tests proving holds are separate and audit rows remain unchanged |
| N-07 | Static review/test proving no `app/Modules/Identity` or `app/Modules/UserManagement` event classes exist |
| N-08 | Job property test and database payload test proving four attempts and 30/120/300 seconds |
| N-09 | Configuration test and runbook review proving Mailpit locally and environment-driven SMTP |
| N-10 | Sanitizer tests proving plaintext allowlisted metadata and credential rejection |
| N-11 | Route and file review proving no Audit UI or controller |
| N-12 | Middleware test proving internal generation and client header rejection |
| N-13 | Job failure test proving operational logging only, no Audit write |
| N-14 | Shared UI inventory test/review proving only the approved assets exist |

## 11.6 Test Data and Factories

- No new production model factories are required.
- Audit tests insert rows through `DatabaseAuditRecorder` or a small test helper that uses the query builder.
- Notification tests construct `AuthenticationEmailMessage` directly with synthetic values.
- Users are not created for SP-01 tests because no workflow depends on them.
- Fixed timestamps are supplied with `Carbon::setTestNow()` for retention and expiry boundaries.
- Test HMAC key: a fixed 64-character non-secret value set in `phpunit.xml`; never a real key.
- Test recipient: `user@example.test`.
- Test token: an opaque synthetic string such as `test-token-not-real`.
- Test URLs: `https://example.test/verify?token=test-token-not-real`.
- No fixture may contain real personal data.

## 11.7 MySQL Verification

Add `phpunit.mysql.xml` with:

```xml
<env name="DB_CONNECTION" value="mysql"/>
<env name="DB_DATABASE" value="sanad_ai_test"/>
<env name="DB_USERNAME" value="sanad_ai_test"/>
<env name="DB_PASSWORD" value=""/>
<env name="DB_URL" value=""/>
```

Run:

```bash
php artisan test --configuration=phpunit.mysql.xml
```

Rules:

- The database name must be `sanad_ai_test`.
- Never run `migrate:fresh`, `db:wipe`, or `RefreshDatabase` against `sanad_ai_dev` or production.
- Confirm the connection target before running destructive test commands.
- The MySQL suite may run only the Audit, queue, and integration test groups initially, then the full suite.
- Record server version, collation, and index output as closure evidence.
- If the MySQL database cannot be provisioned, Phase 4 is blocked; U-36 must be resolved.

## 11.8 Manual and Operational Tests

| Test | Procedure | Pass condition |
|---|---|---|
| Mailpit delivery | Install Mailpit as a native Windows binary, configure SMTP to `127.0.0.1:1025`, dispatch a synthetic verification message, open the Mailpit UI on `127.0.0.1:8025` | Message arrives; link works; no token in application log; Mailpit data directory outside the repository |
| Mailpit isolation | Check the Mailpit listener binding and clear captured messages after the test | Only loopback binds; no captured authentication mail retained after verification |
| Queue worker | Run `php artisan queue:work database --queue=default` and dispatch a job | Job processed; `jobs` row removed |
| Retry delay | Use a mailer that fails, observe `jobs.available_at` after each attempt | Delays approximate 30, 120, 300 seconds |
| Expiry suppression | Dispatch a message with a past expiry | No email; `notification.email.expired` logged |
| Final failure | Force four failures, then inspect the `failed_jobs` row | `failed_jobs` entry exists; `exception` contains only the fixed message; `notification.email.failed` logged; no Audit row |
| Purge dry-run | Create synthetic expired security rows, run `audit:purge --dry-run` | Counts reported; no rows deleted |
| Hold | Place a hold with a reason, run purge | Row retained; hold active |
| Hold re-apply | Release, then re-apply a hold under the approved option | Option A: one row, updated dates. Option B: a new row per placement, history preserved |
| Release | Release the hold, run purge | Row deleted if expired |
| Scheduler | Inspect `php artisan schedule:list` | `audit:purge` listed daily at 02:30; failed-job pruning listed |
| Build | `npm run build` | Exit code 0; assets produced |
| Accessibility | Keyboard and narrow-width review | Skip link, focus, labels, disclosure work |

## 11.9 Test File Inventory

```text
tests/Unit/Modules/Audit/
├── AuditConfigTest.php
├── AuditEventTest.php
├── AttemptedIdentityHasherTest.php
├── MetadataSanitizerTest.php
└── AuditLogModelTest.php

tests/Unit/Modules/Notifications/
├── AuthenticationEmailMessageTest.php
├── ActionUrlTrustTest.php
├── AuthenticationMailTest.php
└── SendAuthenticationEmailTest.php

tests/Unit/Support/Observability/
└── CorrelationContextTest.php

tests/Feature/Observability/
└── CorrelationIdTest.php

tests/Feature/Audit/
├── AuditSchemaTest.php
├── AuditRecorderTest.php
├── AuditFailOpenTest.php
├── AuditAppendOnlyTest.php
├── AuditRetentionHoldTest.php
├── AuditPurgeTest.php
├── AuditReaderTest.php
└── AuditScheduleTest.php

tests/Feature/Notifications/
├── NotificationsContainerTest.php
├── AuthenticationEmailDispatcherTest.php
├── AuthenticationEmailJobTest.php
├── AuthenticationEmailPayloadTest.php
├── AuthenticationMailRenderingTest.php
├── AuthenticationEmailFailureTest.php
├── FailedJobPrivacyTest.php
└── MailConfigurationTest.php

tests/Feature/SharedUi/
├── SharedUiRegistrationTest.php
├── GuestLayoutTest.php
├── AppLayoutTest.php
├── FormInputComponentTest.php
├── AlertComponentTest.php
└── PageHeaderComponentTest.php

tests/Feature/Integration/
├── AuditCorrelationIntegrationTest.php
├── AuditMysqlParityTest.php
└── SecurityPrivacyIntegrationTest.php
```

File names are recommendations under the existing `tests/Unit` and `tests/Feature` suites. `phpunit.xml` includes only those two directories; module tests must remain inside them.

## 11.10 Evidence and Closure

Closure evidence must include:

1. Default test run output with counts.
2. MySQL test run output with counts.
3. Pint output.
4. Build output.
5. `php artisan route:list` showing no Audit or notification routes.
6. Schema output for both Audit tables on MySQL.
7. A sample sanitized operations log entry with no sensitive values.
8. A queue payload inspection showing encryption and retry metadata.
9. A `failed_jobs` row inspection after a forced failure, showing only the fixed exception message and an encrypted payload.
10. A completed acceptance-criteria table with pass/fail and evidence reference.
11. A statement of files changed.

Evidence must not contain real tokens, real email addresses, secrets, or production data.

## 11.11 Testing Limitations

- SQLite cannot prove MySQL JSON, collation, index-length, or foreign-key behaviour. MySQL verification is mandatory.
- `Queue::fake()` cannot prove serialization, encryption, or after-commit behaviour. Database queue tests are mandatory.
- `Mail::fake()` cannot prove SMTP deliverability. Mailpit and production SMTP checks are operational.
- No browser automation framework is added. Accessibility and responsive behaviour are manually verified.
- No CI pipeline exists at planning time. The quality gate is a documented local run, not an automated pipeline.
- The single-developer model increases the risk of self-review blind spots. The Phase 4 security sweep is a separate, explicit pass.

# 12. Phased Task Breakdown

## 12.1 Execution Model

- The plan assumes one developer working sequentially.
- A task begins only when every dependency is complete and its phase gate is satisfied.
- A task is complete only when its Definition of Done is met, including tests and documentation of evidence.
- Complexity is an engineering estimate, not a calendar estimate.
- No task may expand into Identity, UserManagement, AccessControl, patient, clinical, analytics, or AI scope.
- Any need for a new package, a new table, a new route, a new UI surface, or a change to an approved decision stops the task and returns to the Project Owner.

## 12.2 Phase Overview

| Phase | Name | Tasks | Depends on | Primary outcome |
|---|---|---|---|---|
| Phase 0 | Decision gate | SP01-00 | Project Owner review of this plan | Written approval and resolved blocking items |
| Phase 1 | Shared UI foundation | SP01-01 to SP01-05 | Phase 0 | Mandatory guest layout, `form-input`, `alert`, single-path registration, Tailwind sources, build |
| Phase 2 | Audit foundation | SP01-06 to SP01-18 | Phase 1 | Audit schema, recorder, fail-open, retention, holds, purge, reader |
| Phase 3 | Notifications foundation | SP01-19 to SP01-26 | Phase 2; SP01-07 and SP01-14 for correlation and operations logging | Email-only queued delivery with approved retries |
| Phase 4 | Integration and verification | SP01-27 to SP01-32 | Phases 1, 2, and 3 | MySQL parity, security sweep, operations validation, closure |

Ordering rationale:

- Shared UI runs first because the guest layout, `form-input`, and `alert` are the prerequisites every Identity authentication screen needs, and Identity is the next approved module. Front-loading them removes a later blocking dependency and keeps presentation infrastructure out of the Audit and Notifications work.
- Audit runs second because Notifications reuses the correlation context (SP01-07) and the `operations` channel (SP01-14), both delivered by Audit. Running Audit first avoids building Notifications against a missing contract.
- Notifications runs third on top of both foundations.
- Integration and verification runs last and depends on all three.

The phase sequence is mandatory. Only the conditional Shared UI assets (UI-02, UI-05) may be deferred, and only under U-29. Phases 2 and 3 cannot be reordered without a new Owner decision because Phase 3 has a hard dependency on SP01-07 and SP01-14.

Critical path:

```text
SP01-00
  -> SP01-01 -> SP01-02 -> SP01-05
  -> SP01-06 -> SP01-07 -> SP01-08 -> SP01-09 -> SP01-10 -> SP01-11 -> SP01-12
  -> SP01-13 -> SP01-14 -> SP01-15 -> SP01-16 -> SP01-17 -> SP01-18
  -> SP01-19 -> SP01-22 -> SP01-23 -> SP01-24 -> SP01-25
  -> SP01-27 -> SP01-28 -> SP01-29 -> SP01-30 -> SP01-31 -> SP01-32
```

SP01-03 and SP01-04 depend on SP01-01. SP01-04 is on the critical path for the mandatory components; SP01-03 is conditional. All Shared UI tasks complete before SP01-06 begins.

## 12.3 Phase 0 — Decision Gate

### SP01-00 — Resolve blocking decisions and confirm scope

| Field | Detail |
|---|---|
| Description | Review this plan, resolve or explicitly defer the blocking unresolved items, and record the approved implementation scope in writing. Confirm that N-01 through N-14 remain unchanged and that no Identity or UserManagement event classes, in-app notifications, or delivery-persistence tables are authorized. Confirm the phase order Shared UI → Audit → Notifications → Integration remains in force. |
| Expected files | None. This is a written decision, not a code change. The decision is recorded in the approval block in Section 16.9 or in an Owner-issued instruction. |
| Dependencies | Project Owner review of this plan. |
| Tests | Document review only. Confirm that U-03 and U-20 through U-39 are each marked resolved, deferred with a named owner, or explicitly accepted as a risk, and that each carries the classification in Section 4.4. |
| Definition of Done | The Owner approves the plan and the scope; blocking items are resolved; the approval is dated; no implementation begins before approval. |
| Complexity | Low |

Minimum blocking items for Phase 0:

- U-20 migration location.
- U-21 correlation location.
- U-22 HMAC ownership and column.
- U-24 append-only enforcement level.
- U-25 hold operating mechanism.
- U-26 metadata allowlist.
- U-27 whether `AuditReader` is included.
- U-28 non-security retention.
- U-29 Shared UI inventory (resolves whether UI-02 and UI-05 are built in Phase 1).
- U-30 Alpine.js exclusion.
- U-31 queue topology and custom job.
- U-32 operations log channel and retention.
- U-33 Mailpit configuration.
- U-34 email copy.
- U-36 MySQL test database.
- U-37 failed-job pruning.
- U-38 hold-history model (Option A or Option B). Blocks SP01-09.

U-38 blocks Phase 2 only, not Phase 1. If the Owner does not decide in Phase 0, Shared UI may proceed and Phase 2 remains blocked until the decision is recorded.

U-39 (additional trusted action-URL hosts) blocks Phase 3 only if the Owner requires a host other than the `APP_URL` origin. The default single-origin allowlist needs no decision.

Items U-23 (HMAC rotation) and U-35 (composer script) may be resolved or explicitly deferred without blocking the first task, provided the limitation is documented.

## 12.4 Phase 1 — Shared UI Foundation

### SP01-01 — Register Shared UI and Tailwind sources

| Field | Detail |
|---|---|
| Description | Create `SharedUiServiceProvider`, register the `shared` view namespace and exactly one anonymous component path at `app/Shared/UI/Resources/views`, add the provider to `bootstrap/providers.php`, and add Tailwind `@source` entries for Shared UI and module views. Do not register a second component path with the `shared` prefix. |
| Expected files | `app/Shared/UI/Providers/SharedUiServiceProvider.php`; `bootstrap/providers.php`; `resources/css/app.css`; `tests/Feature/SharedUi/SharedUiRegistrationTest.php` |
| Dependencies | SP01-00 |
| Tests | View namespace resolves; `<x-shared::layouts.guest>` and `<x-shared::components.form-input>` both resolve; exactly one anonymous component path carries the `shared` prefix; existing source entries remain; no new Vite entry. |
| Definition of Done | Shared UI is discoverable without a module dependency; a single-path registration is proven by test; Tailwind scans the new paths; tests pass. |
| Complexity | Low |

### SP01-02 — Implement the guest layout (mandatory)

| Field | Detail |
|---|---|
| Description | Implement the guest layout with title, slot, skip link, header, main landmark, footer, responsive single-column content, and Vite assets. It must not use authentication or module data. |
| Expected files | `app/Shared/UI/Resources/views/layouts/guest.blade.php`; `tests/Feature/SharedUi/GuestLayoutTest.php` |
| Dependencies | SP01-01 |
| Tests | Renders with title and slot; skip link; landmarks; escaped title; no Auth or module references; `withoutVite()` rendering works; built assets render in the browser. |
| Definition of Done | Identity can later render all unauthenticated auth pages inside this layout without copying it; tests pass. |
| Complexity | Medium |

### SP01-03 — Implement the application layout (conditional pending U-29)

| Field | Detail |
|---|---|
| Description | Only if U-29 confirms a real consumer. Implement the authenticated application layout with title, navigation array, user name, slot, skip link, header, native mobile disclosure, main landmark, and footer. It must not call `Auth` or invent route names. |
| Expected files | `app/Shared/UI/Resources/views/layouts/app.blade.php`; `tests/Feature/SharedUi/AppLayoutTest.php` |
| Dependencies | SP01-01; U-29 confirmed by the Owner before work starts |
| Tests | Renders navigation; active state; `aria-current`; user name; empty navigation; slot; escaped URLs and labels; no Auth access; no module imports. |
| Definition of Done | Consumers can supply navigation without editing the layout; unauthorized links are the consumer's responsibility; tests pass. If U-29 is not confirmed, the task is deferred and no file is created. |
| Complexity | Medium |

### SP01-04 — Implement shared components (`form-input`, `alert`, conditional `page-header`)

| Field | Detail |
|---|---|
| Description | Implement `form-input` and `alert` with the contracts in Section 9.6. Implement `page-header` only if U-29 confirms a consumer. Include label, hint, error, ARIA, and type mapping. No JavaScript, raw HTML, or business logic. |
| Expected files | `app/Shared/UI/Resources/views/components/form-input.blade.php`; `app/Shared/UI/Resources/views/components/alert.blade.php`; `tests/Feature/SharedUi/FormInputComponentTest.php`; `tests/Feature/SharedUi/AlertComponentTest.php`; `page-header.blade.php` and `PageHeaderComponentTest.php` only if U-29 approves |
| Dependencies | SP01-01 |
| Tests | All props and defaults; old value; error and hint; `aria-describedby`; `aria-invalid`; password not repopulated; alert roles; escaping. Breadcrumbs and actions slot only if `page-header` is built. |
| Definition of Done | Every built component renders safely and accessibly; no deferred component is created; tests pass. |
| Complexity | Medium |

### SP01-05 — Verify Shared UI behaviour and build

| Field | Detail |
|---|---|
| Description | Complete rendering, escaping, accessibility-markup, and boundary tests for every in-scope asset. Run the Vite build. Perform a manual keyboard, responsive, and contrast review. |
| Expected files | Shared UI test files from SP01-02 to SP01-04; no new runtime files |
| Dependencies | SP01-02, SP01-04; SP01-03 only if U-29 approved it |
| Tests | Full in-scope Shared UI suite; single-prefix regression test; static check for `Auth`, `App\Modules`, and database access; `npm run build`; manual accessibility checklist. |
| Definition of Done | Build passes; no forbidden dependency or speculative component exists; conditional assets are either built and tested or formally deferred; manual review is recorded; N-14 and U-29 are satisfied. |
| Complexity | Low |

### Phase 1 Gate

Phase 2 may begin only when:

1. UI-01, UI-03, and UI-04 exist and pass their tests.
2. UI-02 and UI-05 exist and pass their tests, or are formally deferred under U-29 with the deferral recorded.
3. Exactly one anonymous component path carries the `shared` prefix.
4. No Alpine.js, chart library, styleguide, sidebar, or speculative component exists.
5. Every in-scope layout renders with and without optional data.
6. `npm run build` passes.
7. Manual accessibility review is complete for every in-scope surface.

## 12.5 Phase 2 — Audit Foundation

### SP01-06 — Add Audit configuration and secret scaffolding

| Field | Detail |
|---|---|
| Description | Add `config/audit.php` with the HMAC key reference, fixed 60-day security retention, purge chunk and schedule time, metadata allowlist and limits, and operations channel name. Add the HMAC key name to `.env.example` with an empty value. Add a fixed non-secret test key to `phpunit.xml`. Do not commit a real key. |
| Expected files | `config/audit.php`; `.env.example`; `phpunit.xml`; `tests/Unit/Modules/Audit/AuditConfigTest.php` |
| Dependencies | SP01-05 (Phase 1 gate) |
| Tests | Configuration defaults; 60-day security retention; allowlist contains exactly the approved keys; limits are 20 keys, 8 KB, 500 characters; missing HMAC key is represented as `null`; no secret default exists in tracked configuration. |
| Definition of Done | Configuration loads without a real secret; `.env.example` contains only the key name; the test key is clearly non-production; all tests pass; no other configuration is changed. |
| Complexity | Low |

### SP01-07 — Add correlation context and HTTP middleware

| Field | Detail |
|---|---|
| Description | Implement `CorrelationContext` as a singleton that generates UUIDv7 identifiers, stores the current ID, runs a callback with a supplied ID, and clears the context. Implement `AssignCorrelationId` as global middleware that always generates a new ID, ignores any client-supplied header, adds the ID to log context, and returns `X-Correlation-ID`. Bind the singleton in `AppServiceProvider` and register the middleware in `bootstrap/app.php`. |
| Expected files | `app/Support/Observability/CorrelationContext.php`; `app/Http/Middleware/AssignCorrelationId.php`; `app/Providers/AppServiceProvider.php`; `bootstrap/app.php`; `tests/Unit/Support/Observability/CorrelationContextTest.php`; `tests/Feature/Observability/CorrelationIdTest.php` |
| Dependencies | SP01-06 |
| Tests | UUIDv7 format; uniqueness; client header ignored; response header equals the generated ID; log context contains the ID; `run()` restores and clears; context is cleared after the request; console and queue use is supported. |
| Definition of Done | No client value is trusted; the header is present on web and API responses; the context is available to Audit and Notifications; the existing API tests remain green; no routes are added. |
| Complexity | Medium |

### SP01-08 — Create the `audit_logs` migration

| Field | Detail |
|---|---|
| Description | Create the table defined in Section 6.2 with exact column types, nullability, defaults, primary key, and indexes. Add no foreign key to `users`. Do not add `updated_at` or soft deletes. |
| Expected files | `database/migrations/2026_11_14_000001_create_audit_logs_table.php`; `tests/Feature/Audit/AuditSchemaTest.php` |
| Dependencies | SP01-05 (Phase 1 gate) |
| Tests | Table exists; every column exists with the expected type and nullability; eight indexes exist; no unique constraint; no foreign key; `metadata` is JSON; `created_at` has a current-timestamp default; migration rolls back cleanly. |
| Definition of Done | Migration runs on SQLite; schema test passes; rollback succeeds; no existing migration is modified; MySQL confirmation is scheduled for SP01-27. |
| Complexity | Medium |

### SP01-09 — Create the `audit_retention_holds` migration (blocked by U-38)

| Field | Detail |
|---|---|
| Description | Create the holds table using the Owner-approved model from Section 6.3. Option A: one row per audit log with a unique `audit_log_id`, active-hold index, and `ON DELETE RESTRICT` foreign key. Option B: append-only placement records with no unique constraint on `audit_log_id`, plus `placed_at` and `released_at`, and an index for the active-hold query. Do not implement the service in this task. |
| Expected files | `database/migrations/2026_11_14_000002_create_audit_retention_holds_table.php`; `tests/Feature/Audit/AuditSchemaTest.php` |
| Dependencies | SP01-08; U-38 resolved by the Owner |
| Tests | Table exists; columns and indexes match the approved option; foreign key to `audit_logs.id` with restrict; required reason; rollback drops holds before logs. Under Option A, the unique constraint on `audit_log_id` is asserted. Under Option B, the absence of that constraint and the presence of per-placement rows are asserted. |
| Definition of Done | Migration runs after `audit_logs`; rollback order is correct; schema test passes; SQLite foreign-key behaviour is verified; MySQL confirmation is scheduled for SP01-27. |
| Complexity | Low |

### SP01-10 — Implement Audit models and append-only guards

| Field | Detail |
|---|---|
| Description | Implement `AuditLog` and `AuditRetentionHold` models with correct table names, timestamps, casts, guarded attributes, and the hold relation. `AuditLog` rejects model-level update and delete with `LogicException`. It has `created_at` only and no `updated_at`. |
| Expected files | `app/Modules/Audit/Models/AuditLog.php`; `app/Modules/Audit/Models/AuditRetentionHold.php`; `tests/Unit/Modules/Audit/AuditLogModelTest.php`; `tests/Feature/Audit/AuditAppendOnlyTest.php` |
| Dependencies | SP01-08, SP01-09 |
| Tests | Update throws; delete throws; mass assignment is guarded; metadata and timestamps cast correctly; hold relation resolves; hold model can be created and updated by the service; audit row remains unchanged when a hold changes. |
| Definition of Done | Application paths cannot update or delete audit rows through the model; the reader can still hydrate them; tests pass. |
| Complexity | Medium |

### SP01-11 — Implement `AuditEvent`, `AuditCategory`, and validation

| Field | Detail |
|---|---|
| Description | Implement the Audit-owned DTO and category enum defined in Section 7.3. Validate event type format, category, actor type and ID consistency, subject pair consistency, IP address, user-agent length, metadata shape, correlation ID, and HMAC format. The DTO is not a domain event and is not dispatched. |
| Expected files | `app/Modules/Audit/Data/AuditCategory.php`; `app/Modules/Audit/Data/AuditEvent.php`; `tests/Unit/Modules/Audit/AuditEventTest.php` |
| Dependencies | SP01-06 |
| Tests | Valid events; invalid event type; invalid category; `user` requires actor ID; `system` and `guest` reject actor ID; subject fields must both be set or both null; invalid IP; overlong user agent is truncated or rejected; invalid correlation ID; invalid HMAC; UTC conversion. |
| Definition of Done | Invalid events fail before persistence; no Identity event names or constants are defined; tests pass. |
| Complexity | Medium |

### SP01-12 — Implement metadata sanitization

| Field | Detail |
|---|---|
| Description | Implement `MetadataSanitizer` using the Section 7.5 allowlist and sensitive-key denylist. Accept only scalar values, enforce length and size limits, drop arrays and objects, log dropped key names only at debug level, and never log values. |
| Expected files | `app/Modules/Audit/Services/MetadataSanitizer.php`; `tests/Unit/Modules/Audit/MetadataSanitizerTest.php` |
| Dependencies | SP01-06 |
| Tests | Allowed keys retained; unknown keys dropped; case-insensitive denylist; nested arrays dropped; objects dropped; long strings dropped; 20-key cap; 8 KB cap; dropped key names logged without values; empty metadata returns an empty array. |
| Definition of Done | No credential, email, token, or nested value can reach the `metadata` column through the sanitizer; tests pass. |
| Complexity | Medium |

### SP01-13 — Implement the attempted-identity HMAC contract and implementation

| Field | Detail |
|---|---|
| Description | Define the public contract `App\Modules\Audit\Contracts\AttemptedIdentityHasher` with `hash(string $identity): string` and `matches(string $identity, string $digest): bool`. Implement it internally as `App\Modules\Audit\Services\HmacAttemptedIdentityHasher` using HMAC-SHA-256, submitted bytes as input, no normalization, lowercase hexadecimal output, a dedicated key, and constant-time comparison in `matches()`. Missing or short keys fail closed when hashing. No other class may be referenced across the module boundary. |
| Expected files | `app/Modules/Audit/Contracts/AttemptedIdentityHasher.php`; `app/Modules/Audit/Services/HmacAttemptedIdentityHasher.php`; `tests/Unit/Modules/Audit/AttemptedIdentityHasherTest.php` |
| Dependencies | SP01-06 |
| Tests | Contract resolves to the implementation; known vector against `hash_hmac`; 64 lowercase hex characters; case-sensitive; whitespace-sensitive; `matches()` true and false; missing key throws; short key throws; key is never included in the exception message; a test double implementing only the contract is accepted wherever the contract is injected. |
| Definition of Done | N-02 representation is deterministic and C-02/D-15 normalization is untouched; Identity can depend on the contract without importing Audit internals; tests pass. |
| Complexity | Low |

### SP01-14 — Implement the database recorder, fail-open decorator, and operations channel

| Field | Detail |
|---|---|
| Description | Implement `DatabaseAuditRecorder` with a query-builder insert, metadata sanitization, retention computation, correlation defaulting, user-agent truncation, and UTC timestamps. Implement `FailOpenAuditRecorder` as a decorator that catches `Throwable`, writes a sanitized `audit.persist.failed` message to the `operations` channel, and never rethrows. Add the `operations` daily log channel with 30-day retention. |
| Expected files | `app/Modules/Audit/Services/DatabaseAuditRecorder.php`; `app/Modules/Audit/Services/FailOpenAuditRecorder.php`; `config/logging.php`; `tests/Feature/Audit/AuditRecorderTest.php`; `tests/Feature/Audit/AuditFailOpenTest.php` |
| Dependencies | SP01-07, SP01-10, SP01-11, SP01-12, SP01-13 |
| Tests | Row inserted with expected values; security retention is `occurred_at + 60 days`; other categories have `retain_until` null; metadata is sanitized; correlation defaults to context; user agent is truncated; inner failure does not escape; sanitized log is written; logging failure is contained; no raw email is stored. |
| Definition of Done | N-01 and N-03 behaviour is proven; no recursive Audit write; operations log contains no sensitive values; tests pass. |
| Complexity | Medium |

### SP01-15 — Register the Audit provider and bindings

| Field | Detail |
|---|---|
| Description | Create `AuditServiceProvider`, bind `AuditRecorder` to the fail-open decorator around the database recorder, register the module commands, register the provider in `bootstrap/providers.php`, and prepare the schedule registration point for SP01-17. |
| Expected files | `app/Modules/Audit/Providers/AuditServiceProvider.php`; `bootstrap/providers.php`; `tests/Feature/Audit/AuditContainerTest.php` |
| Dependencies | SP01-14 |
| Tests | Contract resolves; decorator wraps the database recorder; commands are registered; provider is loaded; no routes are registered. |
| Definition of Done | The application resolves the contract without manual wiring; commands appear in `artisan list`; no duplicate binding; tests pass. |
| Complexity | Low |

### SP01-16 — Implement retention-hold service and commands

| Field | Detail |
|---|---|
| Description | Implement `AuditRetentionHoldService` and the `audit:hold` and `audit:release` commands. Placing a hold requires a reason limited to 2,000 characters. Release is explicit and must name the hold; releasing a hold that is not active fails with a clear message. Hold operations never modify `audit_logs`; operations are logged with IDs only. Under Option A, placement creates or updates the single row and release sets `released_at`; re-applying after release overwrites the earlier dates. Under Option B, each placement appends a record and release closes the active record, preserving history. |
| Expected files | `app/Modules/Audit/Services/AuditRetentionHoldService.php`; `app/Modules/Audit/Console/Commands/PlaceAuditRetentionHold.php`; `app/Modules/Audit/Console/Commands/ReleaseAuditRetentionHold.php`; `tests/Feature/Audit/AuditRetentionHoldTest.php` |
| Dependencies | SP01-10, SP01-15; U-38 resolved by the Owner |
| Tests | Place; re-place follows the approved option's row behaviour; explicit release; release of a non-active hold is rejected; reason required and limited; unknown audit log fails; operator ID optional; audit row unchanged; operational log contains IDs only. |
| Definition of Done | N-06 and N-11 hold workflow is proven under the approved model; no route or policy is created; the authorization boundary (shell access) is documented; tests pass. |
| Complexity | Medium |

### SP01-17 — Implement retention purge and scheduling

| Field | Detail |
|---|---|
| Description | Implement `AuditPurgeResult`, `AuditRetentionService`, and the `audit:purge` command with `--dry-run` and `--chunk`. Select only expired `retain_until` rows, exclude active holds, re-check with a row lock, delete released holds before logs, and report counts. Register the command daily at 02:30 UTC with `withoutOverlapping()`. |
| Expected files | `app/Modules/Audit/Data/AuditPurgeResult.php`; `app/Modules/Audit/Services/AuditRetentionService.php`; `app/Modules/Audit/Console/Commands/PurgeExpiredAuditLogs.php`; `app/Modules/Audit/Providers/AuditServiceProvider.php`; `tests/Feature/Audit/AuditPurgeTest.php`; `tests/Feature/Audit/AuditScheduleTest.php` |
| Dependencies | SP01-10, SP01-15, SP01-16 |
| Tests | Expired security row deleted; unexpired kept; non-security retained; active hold kept; released hold deleted with the row; dry-run deletes nothing; chunking works; counts are correct; schedule is daily at 02:30 with overlap protection; no medical/general deletion. |
| Definition of Done | N-03 and OPEN-08 are satisfied; `ON DELETE RESTRICT` is respected; purge is safe and idempotent; tests pass; MySQL confirmation is scheduled for SP01-27. |
| Complexity | High |

### SP01-18 — Implement internal audit retrieval

| Field | Detail |
|---|---|
| Description | Implement the `AuditReader` contract and `DatabaseAuditReader` with query by correlation ID, subject, and actor. Cap limits at 500, order by `occurred_at` then `id` descending, and expose no query builder. Bind it in the provider. |
| Expected files | `app/Modules/Audit/Contracts/AuditReader.php`; `app/Modules/Audit/Services/DatabaseAuditReader.php`; `app/Modules/Audit/Providers/AuditServiceProvider.php`; `tests/Feature/Audit/AuditReaderTest.php` |
| Dependencies | SP01-10, SP01-15 |
| Tests | Each query returns expected rows; ordering; limit cap; zero or negative limit is clamped or rejected; no route exists; returns read-only models by convention. |
| Definition of Done | C-05 retrieval capability exists without a UI; N-11 is preserved; tests pass. If U-27 is deferred, this task is removed without affecting storage or purge. |
| Complexity | Low |

### Phase 2 Gate

Phase 3 may begin only when:

1. SP01-06 through SP01-18 are complete, except SP01-18 if U-27 defers retrieval.
2. Audit tests pass on the default suite.
3. No raw email can reach Audit.
4. Fail-open and append-only behaviour are proven.
5. Purge and hold tests pass under the Owner-approved hold model (U-38).
6. The operations channel is configured.
7. No Audit route or UI exists.

## 12.6 Phase 3 — Notifications Foundation

### SP01-19 — Implement Notifications DTOs and dispatcher contract

| Field | Detail |
|---|---|
| Description | Implement `AuthenticationEmailType`, `AuthenticationEmailMessage`, and `AuthenticationEmailDispatcher`. Validate recipient, absolute `http`/`https` scheme, trusted origin against `APP_URL` (Section 8.3.1), CR/LF, expiry, and correlation ID. Keep the contract email-only. |
| Expected files | `app/Modules/Notifications/Data/AuthenticationEmailType.php`; `app/Modules/Notifications/Data/AuthenticationEmailMessage.php`; `app/Modules/Notifications/Contracts/AuthenticationEmailDispatcher.php`; `tests/Unit/Modules/Notifications/AuthenticationEmailMessageTest.php`; `tests/Unit/Modules/Notifications/ActionUrlTrustTest.php` |
| Dependencies | SP01-18 (Phase 2 gate) |
| Tests | Valid verification and reset messages; invalid email; CR/LF in recipient; non-http URL; CR/LF in URL; foreign host rejected; lookalike host rejected; userinfo rejected; protocol-relative rejected; scheme and port mismatch rejected; production requires `https`; missing expiry; invalid correlation ID; enum values. |
| Definition of Done | The contract cannot represent in-app, SMS, or delivery-tracking concepts; validation rejects unsafe input; tests pass. |
| Complexity | Low |

### SP01-20 — Register the Notifications provider and view namespace

| Field | Detail |
|---|---|
| Description | Create `NotificationsServiceProvider`, register the `notifications` view namespace, and add the provider to `bootstrap/providers.php`. Do not bind the dispatcher until SP01-24. |
| Expected files | `app/Modules/Notifications/Providers/NotificationsServiceProvider.php`; `bootstrap/providers.php`; `tests/Feature/Notifications/NotificationsContainerTest.php` |
| Dependencies | SP01-19 |
| Tests | Provider loads; view namespace resolves; no routes; no unexpected bindings. |
| Definition of Done | Mail views resolve as `notifications::mail.*`; provider registration is clean; tests pass. |
| Complexity | Low |

### SP01-21 — Implement authentication email templates

| Field | Detail |
|---|---|
| Description | Implement the shared mail layout, verification HTML and text templates, and password-reset HTML and text templates. Use inline CSS, no external assets, a clear action link, escaped URL, and an explicit expiry statement. |
| Expected files | `app/Modules/Notifications/Resources/views/mail/layout.blade.php`; `app/Modules/Notifications/Resources/views/mail/verification.blade.php`; `app/Modules/Notifications/Resources/views/mail/password-reset.blade.php`; `app/Modules/Notifications/Resources/views/mail/text/verification.blade.php`; `app/Modules/Notifications/Resources/views/mail/text/password-reset.blade.php`; `tests/Feature/Notifications/AuthenticationMailRenderingTest.php` |
| Dependencies | SP01-20 |
| Tests | HTML and text render; action URL present and escaped; expiry shown; no token outside the URL; no external image, font, or tracking pixel; no clinical or account-existence copy. |
| Definition of Done | Templates are provider-agnostic and safe; owner review item U-34 remains open until copy approval; tests pass. |
| Complexity | Medium |

### SP01-22 — Implement mailables

| Field | Detail |
|---|---|
| Description | Implement `AuthenticationMail` as an abstract base plus `VerificationEmail` and `PasswordResetEmail`. Configure envelope subject and from address, HTML and text content, and shared view data. Mailables must not implement `ShouldQueue`. |
| Expected files | `app/Modules/Notifications/Mail/AuthenticationMail.php`; `app/Modules/Notifications/Mail/VerificationEmail.php`; `app/Modules/Notifications/Mail/PasswordResetEmail.php`; `tests/Unit/Modules/Notifications/AuthenticationMailTest.php` |
| Dependencies | SP01-19, SP01-21 |
| Tests | Correct subject and views; from address from config; no queue interface; view data contains URL and expiry; no recipient data beyond the envelope address. |
| Definition of Done | Mailables render synchronously and do not enqueue themselves; tests pass. |
| Complexity | Medium |

### SP01-23 — Implement the queued email job

| Field | Detail |
|---|---|
| Description | Implement `SendAuthenticationEmail` with `tries = 4`, `backoff = [30, 120, 300]`, `timeout = 30`, `ShouldQueueAfterCommit`, and `ShouldBeEncrypted`. Restore correlation context, check expiry before sending, use `sendNow()`, and reuse the original message and token on every attempt. Catch `Throwable` and throw `AuthenticationEmailDeliveryException` with a fixed, data-free message and no previous exception, so `failed_jobs.exception` cannot contain the recipient, URL, token, or transport text. Log final failure in `failed()` without recipient or URL. |
| Expected files | `app/Modules/Notifications/Jobs/SendAuthenticationEmail.php`; `app/Modules/Notifications/Exceptions/AuthenticationEmailDeliveryException.php`; `tests/Feature/Notifications/AuthenticationEmailJobTest.php` |
| Dependencies | SP01-07, SP01-14, SP01-19, SP01-22 |
| Tests | Interfaces; properties; valid send; expired suppression; correlation restored; sanitized exception type, message, and empty previous; retry reuses the same payload and token; no new token; no expiry extension; `failed()` logs sanitized context; no Audit write. |
| Definition of Done | N-08, N-12, N-13, D-17, and the expiry guard are proven; sensitive data cannot reach `failed_jobs`; the job never sends an expired link as usable; tests pass. |
| Complexity | High |

### SP01-24 — Implement the queued dispatcher

| Field | Detail |
|---|---|
| Description | Implement `QueuedAuthenticationEmailDispatcher` to validate the message, reject an already-expired link with `notification.email.expired`, dispatch the job, and let queue-dispatch failures propagate to the caller. Bind the contract in the Notifications provider. |
| Expected files | `app/Modules/Notifications/Services/QueuedAuthenticationEmailDispatcher.php`; `app/Modules/Notifications/Providers/NotificationsServiceProvider.php`; `tests/Feature/Notifications/AuthenticationEmailDispatcherTest.php` |
| Dependencies | SP01-19, SP01-20, SP01-23 |
| Tests | Valid message pushes one job; expired message pushes none and logs; dispatch failure propagates; no recipient in log; no Audit write; no user lookup. |
| Definition of Done | Identity can call one contract to request delivery; no delivery decision is made by Notifications; tests pass. |
| Complexity | Medium |

### SP01-25 — Verify queue payload, encryption, retries, and after-commit behaviour

| Field | Detail |
|---|---|
| Description | Add integration tests using the database queue. Inspect the `jobs` table payload, prove the command is encrypted, prove `maxTries`, `backoff`, and `timeout`, prove the job is not queued before commit and is queued after commit, and prove a forced failure leaves no sensitive data in `failed_jobs`. |
| Expected files | `tests/Feature/Notifications/AuthenticationEmailPayloadTest.php`; `tests/Feature/Notifications/AuthenticationEmailAfterCommitTest.php`; `tests/Feature/Notifications/FailedJobPrivacyTest.php` |
| Dependencies | SP01-23, SP01-24 |
| Tests | Raw payload contains `maxTries = 4`; backoff string `30,120,300`; timeout 30; `data.command` is not a plain serialized job; recipient and token absent from raw payload; no job before commit; one job after commit; `failed_jobs.payload` and `failed_jobs.exception` contain no recipient, action URL, token, subject, or transport message. |
| Definition of Done | N-08 and the encryption, after-commit, and failed-job privacy requirements are verified with the real queue, not a fake; tests pass. If nested test transactions make the after-commit assertion unreliable, the test must document the limitation and Phase 4 must verify it operationally. |
| Complexity | Medium |

### SP01-26 — Configure mail and document Mailpit

| Field | Detail |
|---|---|
| Description | Update `.env.example` for the approved local SMTP settings and ensure no provider is hardcoded. Add a configuration test. Document the native Windows Mailpit procedure in Section 14.5, with Docker as an optional alternative. Evaluate U-35 for the composer `dev` script. |
| Expected files | `.env.example`; `tests/Feature/Notifications/MailConfigurationTest.php`; `composer.json` only if U-35 approves the script change |
| Dependencies | SP01-24 |
| Tests | Local example uses SMTP and Mailpit port; production values remain environment-driven; from address is configurable; no secret default; no hardcoded provider; the documented procedure does not require Docker. |
| Definition of Done | Local instructions do not use the log mailer for token-bearing email; SMTP configuration is environment-driven; Windows-native setup is documented; tests pass. |
| Complexity | Low |

### Phase 3 Gate

Phase 4 may begin only when:

1. SP01-19 through SP01-26 are complete.
2. The dispatch contract is bound and tested.
3. Action-URL validation rejects every untrusted host, lookalike host, userinfo form, and scheme or port mismatch, and accepts the approved application origin.
4. Four attempts with 30/120/300 seconds are proven in the payload.
5. Expiry suppression and final-failure logging are proven.
6. Encryption of the serialized job command is proven.
7. A forced failure leaves no recipient, URL, or token in `failed_jobs`.
8. No `notification_deliveries`, `notifications`, in-app route, or `Illuminate\Notifications` usage exists.
9. Mailpit delivery is manually confirmed on Windows and no token appears in application logs.

## 12.7 Phase 4 — Integration and Verification

### SP01-27 — Establish MySQL verification

| Field | Detail |
|---|---|
| Description | Add `phpunit.mysql.xml` targeting `sanad_ai_test`. Confirm the database target, run the Audit, queue, and integration suites, and record server version, collation, index definitions, and foreign-key behaviour. |
| Expected files | `phpunit.mysql.xml`; test evidence in the final implementation report |
| Dependencies | SP01-08, SP01-09, SP01-17, SP01-23, SP01-25 |
| Tests | Full relevant suite on MySQL; schema inspection; retention and hold parity; JSON metadata; index creation; restrict foreign key. |
| Definition of Done | MySQL results match SQLite behaviour where behaviour is intended to match; destructive commands were never run against the development database; evidence is recorded. |
| Complexity | Medium |

### SP01-28 — Add cross-module integration tests

| Field | Detail |
|---|---|
| Description | Test the public contracts together: correlation ID from HTTP context flows into an Audit row and a queued email job; Audit fail-open does not affect the caller; Notifications does not write Audit; no Identity or UserManagement code is involved. |
| Expected files | `tests/Feature/Integration/AuditCorrelationIntegrationTest.php`; `tests/Feature/Integration/ContractBoundaryTest.php` |
| Dependencies | SP01-26 (Phase 3 gate) |
| Tests | Equal correlation IDs; no cross-module model access; contract-only dependency for the HMAC hasher; fail-open continuation; no Audit row from email failure; no notification table; no Identity event class. |
| Definition of Done | Public boundaries work together without hidden coupling; tests pass. |
| Complexity | Medium |

### SP01-29 — Perform the security and privacy sweep

| Field | Detail |
|---|---|
| Description | Execute the Section 10 checklist: scan for raw email, tokens, and secrets; inspect logs and queue payloads; review routes and Shared UI escaping; verify append-only guards; review database grants; confirm no in-app or delivery storage. |
| Expected files | `tests/Feature/Integration/SecurityPrivacyIntegrationTest.php`; evidence in the final implementation report |
| Dependencies | SP01-27, SP01-28 |
| Tests | Automated assertions plus manual log, route, schema, and static review. |
| Definition of Done | Every Section 10.11 check has evidence; any failure blocks closure; residual risks are documented. |
| Complexity | High |

### SP01-30 — Validate operations

| Field | Detail |
|---|---|
| Description | Validate the Section 14 runbook: scheduler, queue worker, Mailpit, purge dry-run and live run on synthetic data, hold placement and release, failed-job inspection and pruning, log rotation, and monitoring signals. |
| Expected files | Runbook in Section 14; evidence in the final implementation report |
| Dependencies | SP01-17, SP01-23, SP01-26, SP01-27 |
| Tests | Manual operational procedures with recorded outcomes. |
| Definition of Done | Every runbook step is executable as written; no step uses destructive commands on development data; operational risks are documented. |
| Complexity | High |

### SP01-31 — Run full regression, style, and build verification

| Field | Detail |
|---|---|
| Description | Run the complete default suite, the complete MySQL suite, Pint, and the Vite build. Verify routes, schema, and that only authorized files changed. |
| Expected files | No new runtime files; evidence in the final implementation report |
| Dependencies | SP01-27, SP01-28, SP01-29, SP01-30 |
| Tests | Default suite; MySQL suite; `vendor/bin/pint --test`; `npm run build`; `php artisan route:list`; schema output. |
| Definition of Done | All gates pass; baseline tests remain green; evidence is complete; no unauthorized file or dependency change exists. |
| Complexity | Medium |

### SP01-32 — Produce closure report and request sign-off

| Field | Detail |
|---|---|
| Description | Prepare the implementation completion report, map each acceptance criterion to evidence, list residual risks and unresolved items, and request Project Owner sign-off. Do not implement new functionality in this task. |
| Expected files | Final implementation report (separate document; requires Owner authorization if not already approved) |
| Dependencies | SP01-31 |
| Tests | Review only. |
| Definition of Done | Acceptance table is complete; evidence is attached or referenced; Owner sign-off is recorded; no open blocking defect remains. |
| Complexity | Low |

## 12.8 Task Summary

| Complexity | Count | Task IDs |
|---|---|---|
| Low | 12 | SP01-00, 01, 05, 06, 09, 13, 15, 18, 19, 20, 26, 32 |
| Medium | 17 | SP01-02, 03, 04, 07, 08, 10, 11, 12, 14, 16, 21, 22, 24, 25, 27, 28, 31 |
| High | 4 | SP01-17, 23, 29, 30 |
| Total | 33 | — |

Task count by phase: Phase 0 = 1 (SP01-00); Phase 1 = 5 (SP01-01 to SP01-05); Phase 2 = 13 (SP01-06 to SP01-18); Phase 3 = 8 (SP01-19 to SP01-26); Phase 4 = 6 (SP01-27 to SP01-32). Total = 33.

SP01-03 and the `page-header` portion of SP01-04 are in the Phase 1 count but are conditional. If U-29 leaves them deferred, the phase delivers three assets against the same task IDs.

## 12.9 Scope Guardrails

A task must stop and return to the Project Owner if it requires any of the following:

- A new Composer or npm dependency.
- A new table beyond `audit_logs` and `audit_retention_holds`.
- A notification delivery table, in-app notification storage, or read/unread state.
- An Audit route, controller, policy, dashboard, or export.
- An Identity or UserManagement event class, listener, controller, view, or model.
- A change to `users`, `users.name`, `users.status`, or any existing migration.
- A change to session lifetime, token lifetime, resend policy, pending-registration lifetime, or password policy.
- A new queue, Redis, Horizon, Pulse, Telescope, or external monitoring service.
- A change to any approved decision D-01–D-20, OPEN-01–OPEN-13, C-01–C-10, or N-01–N-14.
- A change to the master document version or Identity SRS version.

# 13. Acceptance Criteria

## 13.1 Planning Acceptance

| ID | Criterion | Evidence |
|---|---|---|
| PA-01 | The only file created or updated by the planning step is `docs/SP-01_IMPLEMENTATION_PLAN.md`. | `git status --short`; `Get-ChildItem docs` |
| PA-02 | No application code, Blade view, JavaScript, CSS, migration, model, controller, service, job, event, listener, command, seeder, route, `.env`, configuration, dependency, database, Git history, staging, commit, or push was created or changed. | `git status`; directory inspection; no migration files; no Composer or npm changes |
| PA-03 | `SANAD_PROJECT_CONTEXT.md` remains Version 1.2 and `IDENTITY_MODULE_SRS.md` remains Version 3.0. | Document control sections |
| PA-04 | D-01 through D-20, OPEN-01 through OPEN-13, C-01 through C-10, and N-01 through N-14 are preserved without modification. | Section 4.5; source comparison |
| PA-05 | N-05 is reconciled across both documents and no in-app notification requirement remains active for the MVP. | Section 16.3 |
| PA-06 | Audit, Notifications, Shared UI, Identity, and UserManagement ownership boundaries are preserved. | Section 5.2; Section 16.4 |
| PA-07 | No in-app notification, `notifications` table, read/unread state, `notification_deliveries` table, or `Illuminate\Notifications` implementation is planned. | Section 2.2; Section 8.9; Section 16.6 |
| PA-08 | Documents referenced but absent from the repository are reported as unavailable and are not invented. | Section 3.5 |
| PA-09 | Approved decisions, technical recommendations, assumptions, and unresolved matters are clearly distinguished. | Sections 3.4, 4.1, 4.2, and 4.4 |
| PA-10 | Planning stops after this document and the final report. No SP-01 implementation is started. | Final report and approval block |

## 13.2 Implementation Acceptance

| ID | Criterion | Verification | Decision reference |
|---|---|---|---|
| AC-01 | The Project Owner has approved this plan and resolved or explicitly deferred every blocking unresolved item. | Signed approval block; decision-gate record | N-01–N-14; Section 4.4 |
| AC-02 | The pre-existing baseline remains green at or above 38 passed and 318 assertions, with all new tests added. | Default test run output | C-01; Section 11.1 |
| AC-03 | `audit_logs` exists on SQLite and MySQL with the exact columns, nullability, defaults, primary key, and eight indexes in Section 6.2. | Schema API and `SHOW CREATE TABLE` | N-03, N-10 |
| AC-04 | `audit_retention_holds` exists with the schema of the Owner-approved hold model (U-38), including the releases index and `ON DELETE RESTRICT` foreign key; under Option A the unique `audit_log_id` is present. | Schema API; foreign-key test | N-06; U-38 |
| AC-05 | Application code cannot update or delete an Audit row through the model; no Audit update/delete route exists. | Append-only tests; `route:list` | N-06, N-11 |
| AC-06 | The recorder stores all required fields, sets `retain_until` to 60 days for security events, and leaves it null for other categories. | Recorder tests; database inspection | N-03, N-10 |
| AC-07 | An Audit persistence failure does not prevent the caller from completing its primary operation and does not create a recursive Audit write. | Fail-open test with a throwing inner recorder | N-01 |
| AC-08 | The failed-login identity is represented by a 64-character lowercase HMAC-SHA-256 digest; no raw email column or value exists. | HMAC unit test; schema and metadata tests | N-02, C-02, D-15 |
| AC-09 | Audit metadata is plaintext JSON, flat, scalar-only, allowlisted, size-limited, and free of credential- or identifier-like keys. | Sanitizer tests | N-10 |
| AC-10 | Every request receives an internally generated UUIDv7 correlation ID; client-supplied values are ignored; the response header and log context contain the ID. | Middleware test; log assertion | N-12 |
| AC-11 | Holds can be placed with a reason and released explicitly without modifying `audit_logs`; hold history behaves exactly as the approved model requires (Option A: one current row per audit log; Option B: one record per placement). | Hold service and command tests | N-06, N-11; U-38 |
| AC-12 | `audit:purge` deletes only expired security rows without active holds, respects the restrict foreign key, supports dry-run and chunking, and does not delete medical or general rows. | Purge tests on SQLite and MySQL; dry-run evidence | N-03, OPEN-08 |
| AC-13 | `AuditReader` queries by correlation, subject, and actor, caps limits at 500, and exposes no query builder or route. | Reader tests; `route:list` | C-05, N-11 |
| AC-14 | No Audit UI, route, controller, policy, dashboard, or export exists. | `route:list`; file review | N-11 |
| AC-15 | Notifications exposes an email-only contract for verification and password-reset delivery and performs no user lookup or eligibility decision. | DTO, contract, and dispatcher tests | C-08, D-12, N-05 |
| AC-16 | The delivery job has exactly four total attempts and 30/120/300-second delays, verified in job properties and the database payload. | Job property and payload tests | N-08 |
| AC-17 | The job is dispatched after commit and its serialized command is encrypted; the raw `jobs` payload contains no plaintext recipient or token. | Database queue integration tests | N-08; Section 8.4 |
| AC-18 | An expired link is never sent as usable; dispatch and handling both suppress it and log the suppression without sensitive values. | Expiry tests | N-08, D-10, D-14 |
| AC-19 | A final delivery failure is recorded in operational logging only, with no Audit event and no recipient or URL. | `failed()` test; log inspection | N-13 |
| AC-20 | No `notification_deliveries` table, `notifications` table, read/unread state, in-app route, view, controller, bell, or `Illuminate\Notifications` usage exists. | Schema and route tests; static review | N-04, N-05 |
| AC-21 | Verification and password-reset HTML and text templates render safely, use escaped URLs, show expiry, and load no external assets or tracking. | Render tests; template review | D-10, D-14; Section 8.7 |
| AC-22 | Local mail uses Mailpit/SMTP and production mail is environment-driven; no provider is hardcoded and no token-bearing email uses the log mailer. | Configuration test; runbook review; log inspection | N-09 |
| AC-23 | Shared UI contains the mandatory guest layout, `form-input`, and `alert`, plus the application layout and `page-header` only if U-29 approved them; no other shared asset exists. | Inventory review; file listing | N-14, C-07, D-13; U-29 |
| AC-24 | Every in-scope layout and component renders with expected data, escapes untrusted values, exposes accessible labels and states, and contains no business logic or module imports. | Rendering and escaping tests; manual accessibility review | N-14, C-07 |
| AC-25 | Tailwind scans Shared UI and module views, and `npm run build` succeeds without new frontend dependencies. | `npm run build`; source review | N-14 |
| AC-26 | Audit schema, retention, holds, purge, queue payload, and encryption pass on MySQL as well as SQLite. | `phpunit.mysql.xml` run; schema evidence | Section 6.6; U-36 |
| AC-27 | The security and privacy checklist in Section 10.11 has evidence for every item, with no unresolved high-severity finding. | Security sweep results | Section 10 |
| AC-28 | The operations runbook is executable as written for scheduler, worker, Mailpit, purge, holds, failed jobs, logs, and monitoring. | Operations validation results | C-10; Section 14 |
| AC-29 | The full default suite, full MySQL suite, Pint, and the Vite build all pass, and the baseline remains green. | Command output | Section 11.1 |
| AC-30 | No Identity or UserManagement event class, listener, controller, view, model, or migration is created; module boundaries remain intact. | File and namespace review | N-07, D-11, C-05 |
| AC-31 | `SANAD_PROJECT_CONTEXT.md` remains 1.2 and `IDENTITY_MODULE_SRS.md` remains 3.0. | Document control | C-01 |
| AC-32 | A completion report maps every acceptance criterion to evidence, lists residual risks, and receives Owner sign-off. | Signed report | Section 16.9 |
| AC-33 | Every action URL is an absolute `http`/`https` URL whose scheme, host, and port match the `APP_URL` origin; foreign hosts, lookalike hosts, userinfo, protocol-relative URLs, and CR/LF are rejected. | DTO validation tests; production-like configuration test | Section 8.3.1; Section 10.3 T-21 |
| AC-34 | After a forced delivery failure, `failed_jobs.payload` and `failed_jobs.exception` contain no recipient, action URL, token, subject, or transport message; the persisted exception is the fixed, data-free type. | Failed-job privacy test; row inspection | Section 8.4; Section 8.9; N-13 |
| AC-35 | `AttemptedIdentityHasher` is exposed only as `App\Modules\Audit\Contracts\AttemptedIdentityHasher`; the HMAC implementation is internal; no Identity-facing code references Audit internals. | Container test; static review | C-05; Section 5.7 |
| AC-36 | The implementation follows the approved phase order Shared UI → Audit → Notifications → Integration, and no phase begins before its predecessor's gate is satisfied. | Phase-gate evidence in the completion report | Section 12 |

## 13.3 Phase Completion Definition

A phase is complete only when:

1. Every task in the phase meets its Definition of Done.
2. Every phase-gate item in Section 12 is satisfied.
3. New tests pass and the pre-existing baseline remains green.
4. No scope guardrail in Section 12.9 is violated.
5. Evidence is recorded in the completion report or runbook.
6. The developer has not started the next phase while a blocking gate item is open.

## 13.4 SP-01 Completion Definition

SP-01 is complete when all of the following are true:

- AC-01 through AC-36 pass.
- Audit storage, fail-open recording, HMAC identity, retention, holds, purge, and internal retrieval are verified.
- Email-only delivery, retry policy, encryption, expiry suppression, action-URL trust, failed-job privacy, and final-failure logging are verified.
- Shared UI is minimal, rendered, accessible by manual review, and built by Vite, with conditional assets built only where U-29 approved them.
- MySQL parity is proven.
- The security and privacy sweep has no unresolved high-severity finding.
- The operations runbook is validated.
- No in-app notification, delivery table, Identity event class, or unauthorized feature exists.
- The Project Owner signs the completion report.

---

# 14. Operations Runbook

## 14.1 Environment Variables

| Variable | Required | Local | Production | Notes |
|---|---|---|---|---|
| `APP_ENV` | Yes | `local` | `production` | Controls framework behaviour |
| `APP_DEBUG` | Yes | `true` | `false` | Production must never expose stack traces |
| `APP_KEY` | Yes | Generated | Secret manager | Encrypts sessions and serialized queue job commands |
| `APP_URL` | Yes | `http://localhost` | HTTPS URL | Used for URL generation |
| `DB_CONNECTION` | Yes | `mysql` | `mysql` | SQLite is test-only |
| `DB_HOST` | Yes | Local | Managed host | Database endpoint |
| `DB_PORT` | Yes | `3306` | Provider port | |
| `DB_DATABASE` | Yes | `sanad_ai_dev` | Production database | Never use the test database |
| `DB_USERNAME` | Yes | Local | Least-privilege user | Application user |
| `DB_PASSWORD` | Yes | Local | Secret manager | Never commit |
| `QUEUE_CONNECTION` | Yes | `database` | `database` | C-10 approved driver |
| `DB_QUEUE_RETRY_AFTER` | Yes | `90` | `90` | Must exceed the 30-second job timeout |
| `CACHE_STORE` | Yes | `database` | `database` | Used for scheduler overlap locks |
| `SESSION_DRIVER` | Yes | `database` | `database` | Existing application convention |
| `MAIL_MAILER` | Yes | `smtp` | `smtp` | Never `log` for authentication email |
| `MAIL_HOST` | Yes | `127.0.0.1` | Provider host | |
| `MAIL_PORT` | Yes | `1025` | Provider port | Mailpit default is 1025 |
| `MAIL_USERNAME` | Per provider | `null` | Provider value | Mailpit accepts empty |
| `MAIL_PASSWORD` | Per provider | `null` | Secret manager | Never commit |
| `MAIL_SCHEME` | Per provider | `null` | Provider value | Use the provider-required SMTP scheme |
| `MAIL_FROM_ADDRESS` | Yes | `no-reply@sanad.local` | Monitored sender | Must be provider-approved |
| `MAIL_FROM_NAME` | Yes | `${APP_NAME}` | Product name | |
| `AUDIT_IDENTITY_HMAC_KEY` | Yes when failed-login Audit is emitted | Test value | Secret manager | At least 32 characters; distinct from `APP_KEY` |
| `AUDIT_OPERATIONS_LOG_CHANNEL` | No | `operations` | `operations` | Defaults to `operations` |
| `LOG_CHANNEL` | Yes | `stack` | `stack` | Application log routing |
| `LOG_LEVEL` | Yes | `debug` | `warning` or `error` | Production noise control |

Rules:

- The 60-day security retention is fixed in `config/audit.php` by N-03. It is not an environment toggle. Changing it requires an approved decision change.
- `AUDIT_IDENTITY_HMAC_KEY` has no default. A missing key causes HMAC use to fail closed; it does not prevent the application from booting.
- `.env` files are never committed. `.env.example` contains names and safe placeholders only.
- `php artisan config:cache` writes resolved secrets to `bootstrap/cache/config.php`; protect that file.

Generate a local HMAC key:

```bash
php -r "echo bin2hex(random_bytes(32)), PHP_EOL;"
```

This produces 64 hexadecimal characters suitable for HMAC-SHA-256. Do not use the same value for any other secret.

## 14.2 Production Prerequisites

1. PHP 8.4 with the extensions required by Laravel and MySQL.
2. MySQL 8.0 or later, InnoDB, `utf8mb4`, and `utf8mb4_unicode_ci`.
3. A least-privilege application database user.
4. A supervised queue worker.
5. A scheduler entry running every minute.
6. An SMTP account with TLS and an approved sender identity.
7. Writable `storage/` and `bootstrap/cache/`.
8. Log rotation and restricted log access.
9. Database and file backups.
10. HTTPS at the edge.
11. Accurate server time synchronization.
12. A single application instance for the MVP, consistent with A-02.

The scheduler and queue worker must actually run in production. Defining them in code is not sufficient (C-10).

## 14.3 Scheduler

Production cron:

```cron
* * * * * cd /var/www/sanad && php artisan schedule:run >> /dev/null 2>&1
```

Verification:

```bash
php artisan schedule:list
php artisan schedule:test --name="audit:purge"
```

Expected schedule entry:

```text
audit:purge ........................ 02:30 daily
```

Operational rules:

- The application timezone is UTC. The purge time is 02:30 UTC.
- `withoutOverlapping()` uses the cache lock. The database cache store must be available.
- `schedule:work` may be used for a simple single-server deployment, but cron plus `schedule:run` is the documented production mechanism.
- If the scheduler stops, expired security records remain past 60 days. This is a compliance and storage issue, not an authentication failure.
- Monitor for a missing purge log entry each day.
- Never place a second scheduler entry for the same command.

## 14.4 Queue Worker

Production worker command:

```bash
php artisan queue:work database \
  --queue=default \
  --sleep=3 \
  --tries=4 \
  --backoff=30,120,300 \
  --timeout=30 \
  --max-time=3600
```

Rules:

- The job's own `$tries`, `$backoff`, and `$timeout` properties are authoritative. The worker options are aligned for clarity.
- `DB_QUEUE_RETRY_AFTER` is 90 seconds, greater than the 30-second job timeout. Do not reduce it below the timeout.
- Run at least one worker continuously in production.
- Use Supervisor, systemd, or an equivalent process supervisor to restart the worker.
- Use `php artisan queue:restart` after deployment so workers reload code.
- Do not run the worker with `--tries=1` in production.
- The default queue is used for MVP mail delivery. No dedicated `notifications` queue is added (U-31).

Supervisor example:

```ini
[program:sanad-worker]
process_name=%(program_name)s_%(process_num)02d
command=php /var/www/sanad/artisan queue:work database --queue=default --sleep=3 --tries=4 --backoff=30,120,300 --timeout=30 --max-time=3600
autostart=true
autorestart=true
stopasgroup=true
killasgroup=true
numprocs=1
redirect_stderr=true
stdout_logfile=/var/log/sanad-worker.log
stopwaitsecs=3600
```

Queue checks:

```bash
php artisan queue:monitor database:default --max=100
php artisan queue:failed
php artisan queue:failed --queue=default
```

## 14.5 Mailpit for Local Development

Mailpit is the approved local email tool (N-09). Native Windows is the primary option because the development environment is Windows 11 with WampServer and Docker availability is not established.

### 14.5.1 Native Windows (primary)

1. Download the current Windows release archive from the Mailpit project releases page.
2. Extract it outside the repository, for example `C:\Tools\mailpit`.
3. Start it from a terminal:

```powershell
C:\Tools\mailpit\mailpit.exe --smtp 127.0.0.1:1025 --listen 127.0.0.1:8025
```

4. Open the Mailpit UI at `http://127.0.0.1:8025`.
5. Keep the Mailpit data directory outside the repository. Never commit captured messages or the binary.

Notes:

- Both listeners are bound to loopback so captured authentication mail is not reachable from the network.
- Ports are defaults. If another process uses them, choose different local ports and update `.env` accordingly.
- No installation is performed by SP-01. The binary is a developer-machine tool, not a project dependency, and nothing is added to `composer.json`, `package.json`, or the repository.

### 14.5.2 Docker (optional)

Use Docker only if it is already installed and working on the developer machine:

```bash
docker run --rm -p 127.0.0.1:1025:1025 -p 127.0.0.1:8025:8025 axllent/mailpit
```

Docker is not a project prerequisite. If it is unavailable, the native Windows option is sufficient.

Local configuration (environment-driven in both cases):

```dotenv
MAIL_MAILER=smtp
MAIL_HOST=127.0.0.1
MAIL_PORT=1025
MAIL_USERNAME=null
MAIL_PASSWORD=null
MAIL_SCHEME=null
MAIL_FROM_ADDRESS="no-reply@sanad.local"
MAIL_FROM_NAME="${APP_NAME}"
```

Local verification:

1. Start Mailpit natively, or with Docker if available.
2. Start a queue worker on the database connection.
3. Dispatch a synthetic verification message through the Notifications contract.
4. Confirm the message appears in Mailpit.
5. Confirm the application log contains no token or recipient.
6. Confirm the link is well formed and points at the configured `APP_URL` origin.
7. Clear the captured messages after verification.

Never use `MAIL_MAILER=log` for token-bearing authentication email. The log mailer writes the full message, including the link and token, to `storage/logs/laravel.log`.

## 14.6 Audit Retention Operations

Dry run:

```bash
php artisan audit:purge --dry-run
```

Live run:

```bash
php artisan audit:purge
```

Custom chunk:

```bash
php artisan audit:purge --chunk=250
```

Expected output reports:

- Rows scanned.
- Rows deleted.
- Hold rows deleted.
- Held rows skipped.
- Dry-run status.

Safety rules:

- The command selects only rows where `retain_until IS NOT NULL` and `retain_until <= now()`.
- Active holds are excluded.
- A released hold is deleted before its audit row to satisfy `ON DELETE RESTRICT`.
- Medical and general rows with `retain_until = NULL` are never selected.
- Do not run `migrate:fresh`, `db:wipe`, or a manual truncate on `audit_logs`.
- Confirm the database target before every manual run.
- Run the first live purge against synthetic or approved data in a controlled environment.
- Record the output for the completion report.

If the purge fails on the foreign key, inspect for a released hold that was not deleted. Do not disable foreign-key checks.

## 14.7 Retention Holds

Place a hold:

```bash
php artisan audit:hold 123 --reason="Investigation INC-001" --actor=1
```

Release a hold:

```bash
php artisan audit:release 45 --actor=1
```

Rules:

- The reason is required and limited to 2,000 characters.
- The reason must state the investigation reference; it is internal investigation data and may be reviewed.
- `--actor` is an optional internal user ID. It is not authenticated or authorized in SP-01.
- Shell access is the authorization boundary until AccessControl/RBAC exists (U-25).
- Release must be explicit. A hold is never released implicitly by expiry, by running purge, or by re-placing it.
- Releasing a hold that is not active fails with a clear message. The operator must not be able to believe a hold was released when it was not.
- Hold operations log `audit.hold.placed` or `audit.hold.released` with IDs only.
- Hold operations never modify `audit_logs`.
- Re-placing a hold follows the Owner-approved model (U-38). Option A updates the existing row and overwrites the earlier placement dates. Option B appends a new placement record and preserves the earlier one.
- Investigators must record the hold reason accurately.
- Do not place holds through direct database writes.

Operational check:

```bash
php artisan audit:hold 123 --reason="Investigation INC-001"
php artisan audit:purge --dry-run
php artisan audit:release 45
php artisan audit:purge --dry-run
```

The held row must be skipped in the first dry-run and eligible in the second only if its `retain_until` has already passed and the hold is released.

## 14.8 Failed Jobs and Queue Hygiene

Inspect:

```bash
php artisan queue:failed
```

Retry one job:

```bash
php artisan queue:retry <uuid>
```

Forget one job:

```bash
php artisan queue:forget <uuid>
```

Prune stale failed jobs:

```bash
php artisan queue:prune-failed --hours=336
```

Rules:

- `failed_jobs.payload` is an encrypted command, but `failed_jobs.exception` is plaintext framework text. Treat the whole table as sensitive.
- The Sanad delivery job replaces transport exceptions with a fixed, data-free exception, so `failed_jobs.exception` must never contain a recipient, action URL, token, or provider message. If a row does, that is a defect, not an operational fact.
- Restrict database access to the application and operations identities.
- Prefer retrying after the root cause is fixed.
- `queue:flush` deletes all failed jobs and requires explicit approval.
- Pruning runs weekly with 14-day retention (`--hours=336`). Automating it requires Owner approval (U-37). The value is a recommendation until confirmed.
- Do not log or copy failed-job payloads or exception text to tickets or chat. Share the correlation ID only.
- Final delivery failures are already captured in the `operations` log.

## 14.9 Logging and Monitoring

Channels:

- `operations`: daily, recommended 30-day retention, receives N-01 and N-13 messages and hold lifecycle events.
- Default application log: framework and application errors.
- No external log shipping in SP-01.

Access:

- Log files are application-internal.
- They must not be web-accessible.
- Access is limited to operations and engineering.
- Logs must not contain recipient addresses, tokens, action URLs, or secrets.

Signals:

| Signal | Threshold | Meaning | Action |
|---|---|---|---|
| `audit.persist.failed` | Any occurrence | Audit insert failed | Investigate database health, permissions, and schema; confirm fail-open did not hide an outage |
| `notification.email.failed` | Any occurrence | Four delivery attempts exhausted | Check SMTP, recipient validity, and provider status; retry only after correction |
| `notification.email.expired` | Sudden increase | Expired link reached delivery | Check Identity timing and queue delay; do not extend link lifetime |
| `jobs` backlog | Oldest available job > 5 minutes | Worker missing or stuck | Check supervisor, worker logs, and queue monitor |
| `failed_jobs` count | Greater than zero | Jobs exhausted | Triage and prune under U-37 |
| Missing daily `audit:purge` output | One day | Scheduler not running | Check cron, `schedule:list`, and cache lock |
| Database disk usage | Greater than 80% | Capacity risk | Expand storage; review retention |
| SMTP errors | Any sustained rate | Delivery outage | Check provider status, credentials, and TLS |
| Application 5xx rate | Sustained increase | Application fault | Inspect sanitized application logs |

There is no external alerting integration in SP-01. The signals above must be checked manually or through existing infrastructure.

## 14.10 Deployment Procedure

1. Confirm the approved release and that no unresolved blocking item remains.
2. Back up the database.
3. Put the application in maintenance mode if the deployment requires it.
4. Deploy the code.
5. Run `composer install --no-dev --optimize-autoloader` only if dependencies changed. SP-01 adds none.
6. Run `npm ci` and `npm run build`.
7. Set or verify environment secrets, including `AUDIT_IDENTITY_HMAC_KEY`.
8. Run `php artisan config:cache`.
9. Run `php artisan route:cache` and `php artisan view:cache` if the existing deployment uses them.
10. Run `php artisan migrate --force`.
11. Run `php artisan queue:restart`.
12. Confirm the scheduler entry and worker supervisor are active.
13. Run `php artisan audit:purge --dry-run` and record the output.
14. Verify `GET /up` returns healthy.
15. Verify a test email through Mailpit in a non-production environment or through the approved production smoke procedure.
16. Exit maintenance mode.
17. Monitor the signals in Section 14.9 for at least one queue cycle.

Rules:

- Do not run `migrate:fresh`, `db:wipe`, or `RefreshDatabase` in production.
- Do not change `APP_KEY` during a routine deployment; doing so invalidates encrypted queue payloads and sessions.
- Do not deploy with `APP_DEBUG=true`.
- Do not deploy a schema change without a backup and a rollback decision.

## 14.11 Rollback

1. Stop the scheduler and queue worker if the fault involves job processing.
2. Roll back the application code.
3. Restore the previous environment configuration.
4. Run `php artisan config:cache` and `php artisan queue:restart`.
5. Restart the scheduler and worker.
6. Verify `GET /up` and the operations log.
7. Roll back migrations only when the Owner approves and no Audit data would be lost. Dropping `audit_logs` or `audit_retention_holds` is destructive.
8. Prefer a forward fix for data-preserving schema issues.
9. If `APP_KEY` changed, expect encrypted queue jobs and sessions to be invalid. Drain or discard them under an approved procedure.
10. Record the rollback reason and outcome.

## 14.12 Routine Checks

| Frequency | Check |
|---|---|
| Every deployment | Migrations, config cache, worker restart, scheduler presence, `/up`, purge dry-run |
| Daily | `audit.persist.failed`, `notification.email.failed`, queue backlog, failed jobs, purge completion |
| Weekly | Failed-job prune under U-37, disk usage, log rotation, SMTP deliverability spot check |
| Monthly | Retention hold review, database backup restore test, access review, dependency security review |
| Quarterly | HMAC key and secret review, audit access review, runbook rehearsal |

## 14.13 Operations Questions and Answers

| Question | Answer |
|---|---|
| Who runs the purge? | Laravel Scheduler, daily at 02:30 UTC. |
| Can an operator run it manually? | Yes, with `audit:purge`; dry-run first. |
| What happens to held records? | They are excluded from purge while the hold is active. |
| How is a hold released? | `audit:release <holdId>`; the audit row is not modified. |
| Who may place a hold? | Anyone with production shell access in SP-01; this is U-25. |
| Where are Audit rows read? | Through the internal `AuditReader` or restricted database access; there is no UI. |
| How is a failed login investigated? | Compute the HMAC for a candidate email with the approved key and match `attempted_identity_hmac`; casing and whitespace matter. |
| Can the HMAC key be rotated? | Not in SP-01; rotation requires a separate approved procedure (U-23). |
| How is a failed email delivery investigated? | Query `failed_jobs` and the `operations` log; do not expose payloads. The `exception` column must contain only the fixed delivery-failure message. |
| What if the queue is down? | Jobs remain in `jobs`; email is not delivered; Identity must preserve the pending registration. |
| What if the worker is down? | Jobs remain queued; monitor the backlog and restart the worker. |
| What if the scheduler is down? | Retention does not run; expired security records remain; restore cron. |
| How are failed jobs pruned? | Manually with `queue:prune-failed --hours=336` until U-37 is approved for scheduling. |
| Where is Mailpit? | Local only: native Windows binary, SMTP on `127.0.0.1:1025`, UI on `127.0.0.1:8025`. Docker is optional. |
| What prevents a phishing link in an authentication email? | Action URLs must match the `APP_URL` origin. A foreign, lookalike, userinfo, or scheme/port-mismatched host is rejected before dispatch (U-39 for any extra host). |
| Is there an Audit dashboard? | No. N-11 forbids it. |
| Is there a notification inbox? | No. In-app notifications are deferred (N-05). |
| How is delivery tracked? | Framework `jobs` and `failed_jobs`, plus operational logs. No delivery table (N-04). |
| How is a deployment rolled back? | Code and configuration first; migrations only with Owner approval and no data loss. |

## 14.14 Operational Limitations

- Single application instance; no multi-server coordination.
- No Horizon, Redis, Pulse, Telescope, Sentry, or external monitoring.
- No automated CI/CD pipeline.
- No automated backup verification in the application.
- No HMAC key rotation.
- No cryptographic audit tamper-evidence.
- No automated pruning of failed jobs until U-37 is resolved.
- No in-app notification or delivery dashboard.
- No production SMTP provider selected by this plan.
- No browser-based accessibility certification.

---

# 15. Risks and Mitigation

## 15.1 Method

Likelihood and impact use Low, Medium, and High. A risk is accepted only by the Project Owner and only when the residual position is documented. Mitigations are assigned to the task or phase that owns them.

## 15.2 Phase 0 Risks

| ID | Risk | Likelihood | Impact | Mitigation | Early signal |
|---|---|---|---|---|---|
| RK-01 | Implementation starts before blocking decisions are resolved | High | High | SP01-00 gate; written approval; no code before gate | A task begins with U-03 or U-20 through U-39 open |
| RK-02 | N-05 is reinterpreted and in-app notifications re-enter scope | Medium | High | Cross-reference N-05 in every Notifications task; scope guardrails | New notification table, bell, inbox, or read state appears |
| RK-03 | Plan approval is delayed | Medium | Medium | Clear decision list and approval block; no implementation workaround | Owner feedback not recorded |
| RK-04 | Assumed MySQL or test-database availability is false | Medium | High | Verify MySQL early in SP01-27; U-36 resolution | Test database cannot be provisioned |
| RK-05 | A referenced document is assumed to exist | Medium | Medium | Section 3.5 records unavailable documents; unresolved items instead of invention | A task cites a document not in the repository |

## 15.3 Phase 1 Risks (Shared UI)

| ID | Risk | Likelihood | Impact | Mitigation | Early signal |
|---|---|---|---|---|---|
| RK-06 | Shared UI scope creep under N-14 | High | Medium | Fixed inventory; approval for every new component; file listing | Sidebar, modal, table, or styleguide appears |
| RK-07 | A conditional asset is built without a confirmed consumer, or a mandatory one is deferred | Medium | Medium | Mandatory and conditional sets are explicit; U-29 must be resolved in Phase 0 or the asset is deferred | `page-header` or app layout appears with no consuming page |
| RK-08 | Identity or UserManagement duplicates the layouts later | Medium | Medium | Consumption rules; code review; shared namespace | Copied layout files |
| RK-09 | Tailwind misses module or Shared UI views | Medium | Low | `@source` entries; `npm run build`; spot check | Unstyled components |
| RK-10 | Accessibility gaps in forms and navigation | Medium | Medium | Semantic markup, labels, ARIA, manual keyboard review | Focus or label failure |
| RK-11 | Navigation routes are invented before modules exist | Medium | Medium | Consumer-supplied URL array; no route names in Shared UI | Broken links |
| RK-12 | Components are unproven without real consumers | Medium | Medium | Rendering tests; defer speculative components | Rework when Identity arrives |
| RK-13 | Layout design needs rework once Identity is built | Medium | Medium | Minimal shell; slots; iterative review | Large visual rewrite |
| RK-14 | Alpine.js is added for a minor interaction | Low | Medium | Native `<details>`; U-30; N-14 gate | New JS dependency |
| RK-15 | A duplicate `shared` prefix registration silently breaks layouts or components | Medium | High | Single `anonymousComponentPath` call; regression test asserting one path per prefix | One directory renders and the other throws "unable to locate component" |

## 15.4 Phase 2 Risks (Audit)

| ID | Risk | Likelihood | Impact | Mitigation | Early signal |
|---|---|---|---|---|---|
| RK-16 | SQLite tests pass but MySQL schema or JSON behaviour fails | High | High | SP01-27 MySQL parity; explicit schema assertions | MySQL migration or index failure |
| RK-17 | Append-only guards are bypassed by bulk queries or direct database access | Medium | High | Model guards, query-builder-only recorder, least-privilege grants, review | Any update/delete path outside purge |
| RK-18 | Fail-open hides a systemic database outage | Medium | High | `audit.persist.failed` monitoring; no silent discard; runbook | Spike in operational errors |
| RK-19 | HMAC key is missing, short, or reused | Medium | High | Config validation at use; deployment checklist; distinct key | Failed-login audit cannot hash |
| RK-20 | HMAC key rotation is required but unavailable | Medium | Medium | Document limitation; U-23; no ad hoc rotation | Investigation cannot match old records |
| RK-21 | Metadata leaks credentials or direct identifiers | Medium | High | Allowlist, denylist, scalar-only, size caps, tests | Sanitizer drops unexpected keys |
| RK-22 | Purge deletes a row that should be retained | Low | High | Eligibility query, active-hold exclusion, row lock, dry-run, MySQL test | Row count or hold mismatch |
| RK-23 | Purge fails on the hold foreign key | Medium | Medium | Delete released holds before logs; test the exact sequence | Restrict foreign-key exception |
| RK-24 | Retention has an off-by-one or timezone error | Medium | Medium | UTC storage; boundary tests at exactly 60 days; fixed clock | Early deletion near the boundary |
| RK-25 | Scheduler is not running in production | Medium | High | Cron entry, `schedule:list`, daily purge evidence | No purge output for a day |
| RK-26 | Recursive Audit failure through logging | Low | High | Nested try/catch around operational logging; no Audit call from logger | Recursion or repeated failure logs |
| RK-27 | Non-security retention is undefined and records grow indefinitely | High | Medium | `retain_until` null; documented limitation; U-28 | Unbounded table growth |
| RK-28 | Reader exposes too much or too many rows | Medium | Medium | Limit cap, bounded queries, no query builder, no route | Large result sets or ad hoc queries |
| RK-29 | Releasing and re-applying a hold destroys the earlier hold history | Medium | Medium | U-38 decision; Option B if history is required; the overwrite is documented under Option A | Investigator cannot tell when a record was previously held |
| RK-30 | A hold is treated as released without an explicit release | Low | High | Explicit release command; release of a non-active hold fails; purge excludes any active hold | Row deleted while an investigation was still open |

## 15.5 Phase 3 Risks (Notifications)

| ID | Risk | Likelihood | Impact | Mitigation | Early signal |
|---|---|---|---|---|---|
| RK-31 | Token leaks through the log mailer | High | High | Mailpit/SMTP only; runbook warning; log inspection | Token or action URL in `laravel.log` |
| RK-32 | Queue worker is absent or stops | High | High | Supervisor, `queue:monitor`, backlog check, runbook | Jobs remain in `jobs` |
| RK-33 | Retry sends duplicate email | Medium | High | One job per message; no queued mailable; payload reuse; tests | Multiple deliveries for one request |
| RK-34 | Expiry guard uses the wrong clock or timezone | Medium | Medium | UTC, fixed-time tests, dispatch and handle guards | Expired link delivered |
| RK-35 | Production mail fails SPF, DKIM, or DMARC | High | Medium | Provider setup and sender verification; operational check | Spam placement or bounces |
| RK-36 | `failed_jobs` retains an encrypted payload longer than intended | Medium | Medium | Restricted DB access; scheduled pruning; no payload copying | Aging rows beyond the retention window |
| RK-37 | `APP_KEY` rotation invalidates queued jobs | Medium | Medium | Drain queue before rotation; rollback plan | Decryption failures |
| RK-38 | `QUEUE_CONNECTION=sync` masks real queue behaviour | Medium | Medium | Database queue tests in SP01-25; operational worker test | Tests pass but production jobs fail |
| RK-39 | `Illuminate\Notifications` is introduced by habit | Medium | Medium | Custom job; static review; no `Notifiable` trait | New `notifications` table or channel |
| RK-40 | Local `dev --tries=1` confuses retry verification | Low | Low | U-35; job properties authoritative; runbook worker command | Only one local attempt |
| RK-41 | Expiry suppression hides a caller bug | Medium | Medium | Log `notification.email.expired`; monitor; Identity review | Spike in expired logs |
| RK-42 | An action URL points at an untrusted host and turns the email into a phishing or open-redirect vector | Medium | High | Trusted-origin rule against `APP_URL`; Laravel URL helpers only; U-39 for any extra host; rejection tests | A URL in a rendered email whose host differs from `APP_URL` |
| RK-43 | A transport exception persists the recipient, action URL, or token into `failed_jobs.exception` | Medium | High | Sanitized fixed-message exception with no previous exception; failed-job privacy test; restricted access; pruning | Sensitive text in a `failed_jobs` row |

## 15.6 Phase 4 Risks

| ID | Risk | Likelihood | Impact | Mitigation | Early signal |
|---|---|---|---|---|---|
| RK-44 | Closure relies on SQLite only | High | High | SP01-27 MySQL suite; schema evidence | MySQL tests skipped |
| RK-45 | Destructive command runs against development or production | Low | Critical | Explicit database target check; `sanad_ai_test` only; approval | Data loss or unexpected truncate |
| RK-46 | Time- or queue-dependent tests are flaky | Medium | Medium | Fixed clock; database queue; isolated test cases | Intermittent failures |
| RK-47 | Log assertions give false confidence | Medium | High | Integration and manual log inspection; no sensitive values | Sensitive data found later |
| RK-48 | Manual quality gate is skipped because there is no CI | High | Medium | Written checklist; evidence required for SP01-32 | Missing Pint or build output |
| RK-49 | Documentation drifts from implementation | Medium | Medium | Version check; acceptance mapping; final report | Mismatched schema or routes |
| RK-50 | Single developer misses a security defect | High | Medium | Separate security sweep in SP01-29; checklist | Findings appear after closure |

## 15.7 Cross-Phase Risks

| ID | Risk | Likelihood | Impact | Mitigation | Early signal |
|---|---|---|---|---|---|
| RK-51 | Scope leaks into Identity or UserManagement | High | High | Section 12.9 guardrails; no module code; Owner gate | New module directory |
| RK-52 | A new dependency is introduced | Medium | High | No new package requirement; review any `composer.json` or `package.json` change | Dependency diff |
| RK-53 | Git working tree contamination | Medium | Medium | Status review; only authorized files; no automatic staging | Unrelated modified files |
| RK-54 | Source document versions change | Medium | Medium | C-01; no version increment; review | Version number differs |
| RK-55 | In-app notification or delivery persistence reappears | Medium | High | N-04/N-05 checks; schema and route tests | New table, model, or route |
| RK-56 | Audit ownership is violated by Identity storage | Medium | High | C-05; Audit contract only; no parallel storage | Identity-owned audit table |

## 15.8 Residual Risk Acceptance

The Project Owner must explicitly accept or reject these residual positions before closure:

1. No cryptographic audit tamper-evidence.
2. No HMAC key rotation in the MVP, including the loss of comparability between pre-rotation and post-rotation digests.
3. No dedicated purge database identity.
4. Indefinite retention for non-security Audit categories.
5. Manual failed-job pruning.
6. No external monitoring or alerting integration.
7. No automated accessibility certification.
8. Single-server operations.
9. No CI/CD pipeline.
10. Current-state-only hold history if Option A is chosen (U-38).
11. Single-origin action URLs unless the Owner approves additional hosts (U-39).
12. Conditional Shared UI assets deferred past Phase 1 if U-29 leaves no confirmed consumer.

---

# 16. Verification and Sign-Off

## 16.1 Planning Deliverable Verification

| Check | Result | Evidence |
|---|---|---|
| Only the authorized planning document was created | Pass | `docs/SP-01_IMPLEMENTATION_PLAN.md` exists; `docs/` contains no other file created by this task |
| No application code was created or modified | Pass | No `app/Modules`, `app/Shared`, `app/Support/Observability`, or `app/Console` directory was created |
| No Blade, JavaScript, or CSS was created or modified | Pass | No new files under `resources/`; no new Vite entry |
| No migration was created or modified | Pass | Existing four migrations only |
| No model, controller, service, job, event, listener, command, or seeder was created | Pass | `app/` file listing unchanged |
| No route was created or modified | Pass | `routes/web.php`, `routes/api.php`, and `routes/console.php` unchanged |
| No `.env`, configuration, dependency, or database change was made | Pass | No `.env` edit; no `composer.json` or `package.json` change; no migration run |
| No Git staging, commit, push, or history change was made | Pass | `git status` shows only working-tree changes |
| The pre-existing test baseline remains green | Pass | `php artisan test --compact`: 38 passed, 318 assertions |
| Documentation versions remain 1.2 and 3.0 | Pass | Document control sections |
| No SP-01 implementation was started | Pass | No runtime artefact exists |

Working-tree note:

At the start of the plan-writing step, the working tree already contained `M SANAD_PROJECT_CONTEXT.md` and `?? IDENTITY_MODULE_SRS.md` from the approved documentation work. The plan-writing step did not modify them. The only new artefact is `docs/SP-01_IMPLEMENTATION_PLAN.md`. The modified context file contains the approved N-01–N-14 documentation and the N-05 reconciliation; it is not a code change.

Expected `git status --short` shape:

```text
 M SANAD_PROJECT_CONTEXT.md
?? IDENTITY_MODULE_SRS.md
?? docs/
```

Expected contents of `docs/`:

```text
docs/SP-01_IMPLEMENTATION_PLAN.md
```

No application file appears in the status.

## 16.2 Decision Preservation Verification

| Register | Count | Treatment in this plan |
|---|---|---|
| D-01 through D-20 | 20 | Preserved. No decision text is changed. Every decision has a compliance row in Section 4.5.1. |
| OPEN-01 through OPEN-13 | 13 | Preserved. Every open decision has a compliance row in Section 4.5.2. |
| C-01 through C-10 | 10 | Preserved. Every architecture constraint has a compliance row in Section 4.5.3. |
| N-01 through N-14 | 14 | Preserved. Every SP-01 decision has a compliance row in Section 4.5.4 and task-level evidence in Section 11.5. |

Verification points:

- No decision identifier is renamed, removed, or renumbered.
- No decision text is weakened.
- N-01 fail-open is limited to Audit persistence and does not weaken authentication, authorization, session/token revocation, or account-status checks.
- N-02 uses HMAC and never stores the raw attempted email.
- N-03 retains security events for 60 days and does not extend deletion to other categories.
- N-04 creates no `notification_deliveries` table.
- N-05 creates no in-app notification capability.
- N-06 uses a separate hold table and keeps audit records append-only.
- N-07 creates no future Identity or UserManagement event classes.
- N-08 uses exactly four attempts and 30/120/300 seconds.
- N-09 uses Mailpit locally and environment-driven SMTP in production.
- N-10 uses plaintext, allowlisted metadata and no credentials.
- N-11 creates no Audit UI.
- N-12 generates correlation IDs internally and ignores client values.
- N-13 records final email failure through operational logging, not Audit.
- N-14 limits Shared UI to the approved minimum.

## 16.3 N-05 Reconciliation Verification

The reconciliation is recorded in `SANAD_PROJECT_CONTEXT.md` and `IDENTITY_MODULE_SRS.md` as follows:

| Location | Reconciled position |
|---|---|
| `SANAD_PROJECT_CONTEXT.md` Section 6.11 | In-app notifications are deferred to a future release; MVP scope is email-only; authentication email remains in scope. |
| `SANAD_PROJECT_CONTEXT.md` Section 6.11, FR-082 | Marked `Deferred - Future Release (N-05)`; original intent preserved for future reconsideration. |
| `SANAD_PROJECT_CONTEXT.md` Section 6.11, FR-085 | Marked `Deferred - Future Release (N-05)`; read/unread state and in-app persistence are not in the MVP. |
| `SANAD_PROJECT_CONTEXT.md` Section 7.6 | `Notification access` is deferred with in-app notifications and is not part of the MVP application shell. |
| `SANAD_PROJECT_CONTEXT.md` Section 10.1 | The `notifications` entity is documented as future-release only and is not required in the MVP. |
| `SANAD_PROJECT_CONTEXT.md` Section 17.2 | The in-app notifications item is explicitly marked deferred from the MVP to a future release. |
| `SANAD_PROJECT_CONTEXT.md` Section 23.4 | Records the reconciliation and confirms that authentication email, OPEN-01, N-08, and ownership boundaries are unchanged. |
| `IDENTITY_MODULE_SRS.md` Section 10.1 | Records the email-only MVP notification scope for cross-document consistency. |

Conflict location:

- The legacy conflicting in-app notification text is in `SANAD_PROJECT_CONTEXT.md`, not `IDENTITY_MODULE_SRS.md`.
- `IDENTITY_MODULE_SRS.md` uses different section numbering and contains no in-app notification requirement.
- The Identity SRS required no requirement change; its Section 10.1 note is a consistency clarification.

No in-app notification implementation is authorized. Authentication-related email delivery, including verification and password-reset email, remains in the MVP and is unaffected.

## 16.4 Ownership Boundary Verification

| Boundary | Required position | Plan evidence |
|---|---|---|
| Identity owns authentication event semantics, occurrence, emission, and context (D-11, C-05) | Audit must not define Identity events | No event class, enum, constant, listener, or event name is created; `AuditEvent` is an Audit-owned DTO |
| Audit owns general audit storage, retrieval, and querying (C-05) | No parallel audit storage | Identity/UserManagement are not implemented; Audit contract and tables are the only audit storage |
| Notifications owns email delivery, failure handling, and technical retries (D-12, C-08) | Identity must not send SMTP | Notifications owns the dispatcher, job, mailables, and logs; Identity is not implemented |
| Identity owns notification decisions and token lifecycle (D-12, D-14) | Notifications must not generate or validate tokens | Job transports a caller-provided URL; no token generation, validation, or storage |
| Shared UI owns common layouts and components at `app/Shared/UI` (C-07, D-13) | Identity/UserManagement own their own views | Shared UI contains only the mandatory assets plus any conditional asset U-29 approved; no auth or profile view |
| UserManagement is the sole writer of `users.status` (C-06, D-04) | No status write in SP-01 | No `users` change, status write, or status UI |
| AccessControl owns RBAC (C-09, D-03) | No roles or permissions in SP-01 | No `spatie/laravel-permission`, role model, permission model, or policy |
| Identity owns the `users` authentication principal (C-06) | No `users` migration change | `users.name` U-03 remains open and unchanged |

Cross-module dependency checks:

- Audit does not import Identity, UserManagement, or Notifications.
- Notifications does not import Identity, UserManagement, or Audit.
- Shared UI does not import any module.
- Audit and Notifications share only the correlation primitive and the operations log channel.

## 16.5 Append-Only Verification

Planned enforcement:

- `audit_logs` has no `updated_at`.
- `audit_logs` has no soft deletes.
- `AuditLog` is guarded against mass assignment.
- `AuditLog::updating` and `AuditLog::deleting` throw `LogicException`.
- The recorder uses a query-builder insert.
- The purge command is the only application deletion path and selects only expired `retain_until` rows.
- Holds are stored in `audit_retention_holds`; hold operations never modify `audit_logs`.
- The hold model preserves history only if the Owner selects Option B (U-38). Under Option A the single row is updated, and that limitation is recorded.
- No route, controller, policy, or public service exposes update or delete.

Verification:

- Model update test throws.
- Model delete test throws.
- Hold placement and release leave all audit columns unchanged.
- Purge deletes only eligible, unheld rows.
- `route:list` shows no Audit route.

Documented limitation:

- Eloquent and query-builder bulk operations can bypass model events.
- A database administrator can alter rows.
- Application guards are not a substitute for database privileges.
- Least-privilege production grants are recommended; a dedicated purge identity is deferred to U-24.

## 16.6 No In-App and No Delivery Persistence Verification

The plan confirms:

- No `notifications` table.
- No `notification_deliveries` table.
- No notification model.
- No read/unread state.
- No notification bell, dropdown, inbox, route, controller, or view.
- No `Illuminate\Notifications` channel, `Notifiable` trait, or notification class.
- No delivery-tracking persistence.
- No in-app notification requirement in the MVP.

Email evidence uses:

- Laravel `jobs` for pending work.
- Laravel `failed_jobs` for exhausted work.
- The `operations` log for expiry, final failure, and hold events.

Verification:

- `Schema::hasTable('notifications')` is false.
- `Schema::hasTable('notification_deliveries')` is false.
- `route:list` contains no notification or audit route.
- Static review finds no `Illuminate\Notifications` usage.

## 16.7 Unresolved Items Summary

| ID | Item | Classification | Blocking phase | Status |
|---|---|---|---|---|
| U-03 | `users.name` nullable migration strategy | Owner decision (Identity sprint) | Nothing in SP-01 | Open; unchanged |
| U-20 | Migration location | Owner decision — Blocking | Phase 2 | Open — Owner decision |
| U-21 | Correlation location | Owner decision — Blocking | Phase 2 | Open — Owner decision |
| U-22 | HMAC contract, ownership, and dedicated column | Owner decision — Blocking | Phase 2 | Open — Owner decision |
| U-23 | HMAC rotation | Owner decision — Non-blocking | Documentation before Phase 4 closure | Open — may be deferred with the limitation documented |
| U-24 | Append-only enforcement level | Owner decision — Blocking for Phase 4 | Application guards: Phase 2. Grants evidence: Phase 4 | Open — Owner decision |
| U-25 | Hold operating mechanism and authorization | Owner decision — Blocking | Phase 2 | Open — Owner decision |
| U-26 | Metadata allowlist | Technical delegation with Owner review — Blocking | Phase 2 | Open — Owner review |
| U-27 | Include `AuditReader` | Owner decision — Non-blocking | Optional Phase 2 task | Open — default is inclusion |
| U-28 | Medical/general retention | Owner decision — Non-blocking | Revisit before Phase 4 closure | Open — future policy |
| U-29 | Shared UI inventory (mandatory vs conditional) | Owner decision — Blocking | Phase 1 | Open — Owner decision |
| U-30 | Alpine.js exclusion | Owner decision — Non-blocking | Nothing; default is exclusion | Open — default exclusion |
| U-31 | Queue topology and custom job | Owner decision — Blocking | Phase 3 | Open — Owner decision |
| U-32 | Operations log channel and retention | Technical delegation — Non-blocking | Nothing; default documented | Open — engineering default |
| U-33 | Mailpit port, from address, and Windows setup | Technical delegation — Non-blocking | Nothing; default documented | Open — engineering default |
| U-34 | Email copy and branding | Owner decision — Non-blocking | Phase 4 sign-off | Open — Owner review |
| U-35 | Composer `dev` script retry setting | Technical delegation — Non-blocking | Nothing | Open — may be deferred |
| U-36 | MySQL test database | Owner decision (provisioning) — Blocking for Phase 4 | Phase 4 | Open — provisioning required |
| U-37 | Failed-job pruning and retention | Owner decision — Non-blocking for Phase 3 | Phase 4 operational decision | Open — privacy controls apply regardless |
| U-38 | Hold history: Option A (current state) or Option B (historical records) | Owner decision — Blocking | Phase 2 | Open — Owner decision |
| U-39 | Additional trusted action-URL hosts beyond the `APP_URL` origin | Owner decision — Blocking only if extra hosts are required | Phase 3 only if needed | Open — default single-origin allowlist |

Assumptions A-01 through A-15 in Section 3.4 are not approved decisions. If an assumption is false, the affected task returns to SP01-00.

## 16.8 Files Changed by the Planning Step

| Path | Change | Purpose |
|---|---|---|
| `docs/SP-01_IMPLEMENTATION_PLAN.md` | Created | Authorized planning document |

No other file was created or modified by the plan-writing step. The pre-existing `M SANAD_PROJECT_CONTEXT.md` and `?? IDENTITY_MODULE_SRS.md` entries are from the approved documentation work and are not part of the plan-writing change.

## 16.9 Approval and Sign-Off

This plan is a draft for Project Owner review. It does not authorize implementation.

Requested decision:

- [ ] Approve the plan as written.
- [ ] Approve with changes recorded below.
- [ ] Reject and return for revision.

Required confirmations:

- [ ] The blocking unresolved items in Section 4.4 are resolved or explicitly deferred.
- [ ] U-38 (hold history Option A or B) is decided.
- [ ] U-39 (additional trusted action-URL hosts) is decided, or the single-origin default is accepted.
- [ ] U-29 (Shared UI inventory: mandatory and conditional sets) is decided.
- [ ] N-01 through N-14 remain approved and unchanged.
- [ ] The phase order Shared UI → Audit → Notifications → Integration and Verification is approved.
- [ ] No Identity or UserManagement event classes are authorized in SP-01.
- [ ] No in-app notification, `notifications` table, read/unread state, or `notification_deliveries` table is authorized.
- [ ] No Audit UI is authorized.
- [ ] The Shared UI inventory is approved.
- [ ] The MySQL test database is approved.
- [ ] The operations log channel and retention are approved.
- [ ] Failed-job sanitization, access restriction, and pruning retention are approved.
- [ ] The email copy is approved or assigned for review.

Recorded changes or conditions:

```text
______________________________________________________________________________
______________________________________________________________________________
______________________________________________________________________________
```

Project Owner:

```text
Name:      ______________________________________________________________

Signature: ______________________________________________________________

Date:      ______________________________________________________________
```

Implementation authorization:

```text
[ ] Authorized to begin Phase 1 only.
[ ] Authorized to begin Phases 1 and 2.
[ ] Authorized to begin the full SP-01 sequence.
[ ] Not authorized.
```

Until this block is completed and the blocking items are closed, SP-01 implementation remains blocked. No code, schema, configuration, dependency, database, staging, commit, or push action is authorized by this document.



