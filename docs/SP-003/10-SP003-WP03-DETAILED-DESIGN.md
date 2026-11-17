# SP-003 WP03 — Identity Registration Integration Detailed Design

## Document status

| Field | Value |
|---|---|
| Document | WP03 Detailed Design / Technical Specification |
| Version | 0.7 — WP05 status tracking updated |
| Status | WP03 Owner Accepted & Closed |
| Date | 2026-11-16 |
| Scope | SP-003 / WP03 — Identity Registration Event Integration |
| Governing baseline | Approved SP-003 documents; Decision Log Revision 1.4 including D-102 through D-108 |

This approved detailed design supplements, and does not revise, the approved SP-003 baseline or its Implementation Plan. O-011 and D-102 remain unchanged. WP03-P01 through WP03-P04 are Project Owner-approved and recorded as D-104 through D-107; D-103 records the timestamp representation; D-108 makes MySQL/InnoDB evidence a mandatory acceptance gate. These approvals authorize WP03 only. WP04 and later work packages remain out of scope. The implementation outcome and test evidence are recorded in `11-SP003-WP03-IMPLEMENTATION-REPORT.md`; implementation completion does not mean owner acceptance.

### Revision History

| Version | Date | Description |
|---|---|---|
| 0.2 | 2026-11-16 | Owner-approved WP03 design incorporating D-103 through D-108. |
| 0.3 | 2026-11-16 | Updated implementation status and linked the evidence report; approved decisions and scope are unchanged. |
| 0.4 | 2026-11-16 | Recorded formal Project Owner acceptance and closure; technical decisions and implementation evidence are unchanged. |
| 0.5 | 2026-11-17 | Updated only current WP04 phase and WP05 prerequisite status tracking; WP03 decisions/evidence unchanged. |
| 0.6 | 2026-11-17 | Updated current WP04 Phase 2 status to Owner Accepted & Closed; WP03 decisions/evidence unchanged. |
| 0.7 | 2026-11-17 | Updated current WP05 status to Owner Accepted & Closed and preserved its verification and transaction-boundary caveats; WP03 decisions/evidence unchanged. |

### Owner-approved WP03 decisions

| Decision | Approved outcome | Status |
|---|---|---|
| WP03-P01 / D-104 | Contain listener resolution, execution, logging, and fallback logging failures after Identity commit so registration continues successfully. | Owner Approved |
| WP03-P02 / D-105 | Add `usermanagement:ensure-personal-profile {user_id}` using the shared idempotent operation. | Owner Approved |
| WP03-P03 / D-106 | Use structured ERROR/WARNING logging through the existing operations channel and safe-context allowlist. | Owner Approved |
| WP03-P04 / D-107 | Manual recovery is the MVP compensation; no Outbox, queue, automatic retry, scheduled reconciliation, or guaranteed eventual delivery. | Owner Approved |
| D-103 | `occurred_at` uses `DateTimeImmutable`, canonicalized to UTC; default display timezone is `Asia/Riyadh`. | Owner Approved |
| D-108 | MySQL/InnoDB concurrency and constraint-classification evidence is required for technical acceptance. | Owner Approved acceptance gate |

## 1. Purpose and scope

Specify the smallest contract-based integration that lets Identity announce a completed account registration and UserManagement create one associated incomplete Personal Profile. Preserve ownership, after-commit behavior, idempotency, and the account if profile creation fails. This design covers only WP03.

### Prerequisites and boundaries

- WP01 and WP02 are owner accepted; WP02 supplies `personal_profiles` with nullable unique `user_id`, a foreign key to Identity's unsigned-bigint `users.id`, and the `incomplete` profile-completion default.
- D-102 fixes `personal_profiles.full_name` as `VARCHAR(255)`; WP03 must not change it.
- Identity owns account creation, credentials, verification, and account lifecycle. UserManagement owns profile persistence. AccessControl, Audit, and Notifications retain their respective ownership.
- Identity publishes an integration event and never writes UserManagement tables. UserManagement consumes the event and uses only its own profile model/table. The consumer needs only the scalar user identifier; it must not load or import Identity's private `User` model.
- No Outbox, new queue, retry framework, or cross-module database write is in this scope. Advanced retry/Outbox is explicitly deferred by O-011.

## 2. Pre-implementation repository findings

The following repository findings and file-state descriptions were recorded before WP03 implementation. Current implementation results are documented in `11-SP003-WP03-IMPLEMENTATION-REPORT.md`.

### Registration flow

1. `RegistrationController::passwordStore()` validates the password and pending-registration session, then calls `RegistrationService::createUserFromPending()`.
2. `RegistrationService::createUserFromPending()` encloses pending-row locking/validation, `User::forceCreate()`, and pending-row deletion in one `DB::transaction()` call. A `null` result means registration was invalid or an account already existed; no new account is created in that path.
3. The account's `email_verified_at` is set when it is created after the pending registration has been verified. Thus the account-creation transaction, not the earlier email-link confirmation, is the single reliable WP03 publication point.
4. After the service returns a user, the controller forgets the pending session, logs in the user, regenerates the session, records `registration.completed`, and redirects home.

The installed `Illuminate\Events\Dispatcher::dispatch()` recognizes `ShouldDispatchAfterCommit` and registers an `invokeListeners()` callback with the transaction manager; it does not catch exceptions from listener invocation. `ManagesTransactions` commits the PDO transaction before the transaction manager invokes commit callbacks. A synchronous listener exception can therefore escape after the account is already committed and interrupt the controller's subsequent login/redirect path. `ShouldDispatchAfterCommit` provides transaction ordering and rollback behavior; it does not isolate exceptions, persist delivery, or retry.

### Existing event infrastructure

- `AccountSuspended` and `AccountReactivated` in `app/Modules/Identity/Events/` implement `Illuminate\Contracts\Events\ShouldDispatchAfterCommit`.
- `IdentityServiceProvider` explicitly registers Identity-owned listeners using `Event::listen()`.
- `UserManagementServiceProvider` was registered in `bootstrap/providers.php`; its pre-implementation version was empty and documented that listeners are registered only when an authorized work package introduces them.
- At pre-implementation inspection, no `UserRegistrationCompleted` class, publication, consumer, or WP03 integration test existed.
- Existing Identity registration tests covered registration behavior, but did not then assert the WP03 event or resulting profile.
- UserManagement must explicitly contain listener resolution/handling and logging failures; after-commit dispatch alone does not provide exception isolation.

### Relevant files / approved WP03 implementation targets

| File at design review | Role | Approved WP03 implementation requirement |
|---|---|---|
| `app/Modules/Identity/Services/RegistrationService.php` — `createUserFromPending()` | Owns the account-creation transaction and returns `?User` | Publish the event inside the transaction after creating the user and deleting the pending record; event's after-commit contract defers consumption until commit. Publish only on the newly created user path. |
| `app/Modules/Identity/Events/` | Identity public event namespace; existing events use after-commit contract | Add `UserRegistrationCompleted` implementing `ShouldDispatchAfterCommit`, with the approved minimal payload. |
| `app/Modules/UserManagement/Providers/UserManagementServiceProvider.php` — `boot()` | Registers the event consumer through a guarded closure | Resolves and invokes the listener inside the failure-isolation boundary and safely records listener/logging failures. |
| `app/Modules/UserManagement/Listeners/CreatePersonalProfileFromRegistration.php` | Consumes the public scalar Identity event | Validates the event and delegates to the shared idempotent UserManagement operation; the provider contains resolution, execution, and logging failures. |
| `app/Modules/UserManagement/Models/PersonalProfile.php` | Owns Personal Profile persistence mapping | Reuse existing model and schema. No schema/model change is expected for WP03. |
| `app/Modules/UserManagement/Console/Commands/EnsurePersonalProfileCommand.php` and UserManagement provider | Register the approved console-only command `usermanagement:ensure-personal-profile {user_id}` using the same idempotent UserManagement operation. |
| `tests/Feature/Identity/RegistrationFlowTest.php` and `tests/Feature/UserManagement/` | Existing registration/persistence suites | Add focused cross-module feature and failure/idempotency coverage; preserve existing tests. |

These requirements are design commitments; implementation evidence is in the WP03 report. This document does not authorize work beyond WP03.

## 3. Event contract

### Approved contract

| Element | Specification |
|---|---|
| Event | `App\Modules\Identity\Events\UserRegistrationCompleted` |
| Publisher / owner | Identity |
| Consumer | UserManagement listener registered by `UserManagementServiceProvider` |
| Dispatch timing | Laravel after-commit event; dispatch from within the account-creation transaction after the new account and pending-record deletion are written |
| `user_id` | Required positive PHP integer containing the Identity account's stable unsigned-bigint key; never a model object |
| `occurred_at` | Required payload field approved by O-011; its approved PHP type is `DateTimeImmutable` and its canonical creation/normalization timezone is UTC under D-103. |
| Additional payload | None for MVP |
| Sensitive values | No email, password/hash, verification token, pending-registration model, credentials, or unrelated personal data |
| Idempotency identity | `user_id`; one linked Personal Profile maximum, enforced by the existing unique nullable `personal_profiles.user_id` constraint |

O-011 approves the event name, timing, and payload fields (`user_id`, `occurred_at`). D-103 approves the exact `DateTimeImmutable` type and UTC creation/normalization for `occurred_at`. `Asia/Riyadh` is the default user-facing display timezone only; it is not the internal event/storage timezone. Future user-specific timezone settings and any UI are deferred. If a later transport serializes this event, its timestamp and scalar type need a versioned transport contract; WP03 is in-process and does not introduce that transport.

### D-103 timestamp and timezone handling

- Create `occurred_at` as `DateTimeImmutable` and normalize it explicitly to UTC.
- Keep UTC as the canonical internal event/storage timezone.
- `Asia/Riyadh` is the default user-facing display timezone; WP03 introduces no display behavior, user timezone preference, or timezone UI.
- User-specific timezones remain deferred to a later release.

### Publication rules

- Dispatch once for the branch which actually creates a new account.
- Do not dispatch when validation returns `null`, when a duplicate account already exists, or when the account transaction rolls back.
- Do not publish from the controller after `createUserFromPending()` returns: at that point it would be outside the transaction and would not exercise Laravel's after-commit behavior.
- Event dispatch is an Identity-owned notification of a committed account, not a callback into UserManagement from Identity.
- The WP03 event must not have an unguarded synchronous consumer. Every MVP consumer must follow the approved WP03-P01/D-104 failure-isolation policy.

## 4. Transaction and after-commit flow

```mermaid
sequenceDiagram
    actor Browser
    participant RC as RegistrationController
    participant RS as Identity RegistrationService
    participant TX as DB transaction manager
    participant E as Identity UserRegistrationCompleted
    participant UM as Guarded UserManagement event subscription
    participant PP as PersonalProfile table

    Browser->>RC: Submit password for verified pending registration
    RC->>RS: createUserFromPending(pendingId, password)
    RS->>TX: Begin transaction; lock and validate pending row
    RS->>TX: Create Identity account; delete pending row
    RS->>E: Dispatch event(user_id, occurred_at) inside transaction
    Note over E,TX: ShouldDispatchAfterCommit registers callback; listener has not run
    RS->>TX: Commit account transaction
    TX-->>E: Invoke event listeners only after successful commit
    E->>UM: Invoke guarded subscription
    UM->>PP: Create incomplete profile if no profile is linked
    PP-->>UM: Created or already linked
    Note over UM: On Throwable, log safely, contain, and return normally
    RS-->>RC: Return new account
    RC->>RC: Login, regenerate session, record completion audit
    RC-->>Browser: Redirect to home
```

The event callback runs after the database commit, so it cannot roll the account transaction back. Without a guard, a listener exception can still escape `createUserFromPending()` after commit and interrupt the controller's login/redirect path. The guarded UserManagement subscription contains listener-resolution, handler, and logging `Throwable`, and returns normally so the controller can complete its success response. Test evidence is recorded in the WP03 implementation report.

A transaction rollback discards the after-commit callback. A successful commit invokes it. Nested transactions defer it until the outermost successful commit. Dispatch without an active transaction is immediate; the integration must retain the documented account transaction boundary.

## 5. Idempotent Personal Profile creation

### Handler behavior

1. Validate the event contract at the consumer boundary: `user_id` must be a positive integer; `occurred_at` must be a `DateTimeImmutable` normalized to UTC as required by D-103. Invalid contract data produces no profile and a diagnostic that excludes sensitive content.
2. Query UserManagement's `PersonalProfile` by `user_id`. If one exists, return success/already handled without updating any field or timestamp.
3. If absent, insert exactly one profile with the association and the approved initial state `profile_completion_status = incomplete`; leave `full_name`, birth date, gender, address, and other optional profile data at their approved nullable/default values. Supply the required timestamps through the application according to WP02's timestamp convention.
4. Rely on the database's unique `personal_profiles.user_id` constraint as the final concurrency guard. If two deliveries race and one insert loses the unique-key race, catch only the recognized duplicate-key violation, re-read by `user_id`, and return already handled if the winning linked row exists. Re-throw unrelated database errors to the guarded subscription; it logs and contains them without classifying them as duplicates.
5. Never update or overwrite an existing profile as part of duplicate-event handling. Do not infer identity from email/name, link an unassociated profile, create role selections, or create Patient/Caregiver Profiles.

The read-before-insert check alone is not concurrency-safe. `firstOrCreate`/equivalent may be used only if the exact installed framework behavior is confirmed to recover from the unique-key race without overwriting data; otherwise use explicit insert + narrowly classified duplicate handling + re-read. MySQL/InnoDB is the authoritative concurrent integration environment. SQLite tests cover ordinary idempotency and constraints but do not establish MySQL lock/race behavior.

## 6. Failure isolation and operational diagnostics

### Approved isolation boundary — WP03-P01 / D-104

Register the UserManagement event subscription as a closure in `UserManagementServiceProvider::boot()`. Enter `try` before resolving the listener, invoke the listener and profile operation inside that boundary, catch `Throwable`, log safely, and return normally. Laravel's dispatcher does not catch synchronous listener exceptions; this wrapper makes the dispatcher see normal completion, allowing the committed `DB::transaction()` call to return and the controller to finish login/session/audit/redirect. Guard the operations logger call too; if it throws, attempt only the same safe minimal context through PHP's configured error log inside a second non-throwing `try/catch`. A failure of both logging paths must not escape the listener boundary. Process termination/fatal engine errors remain outside this guarantee.

Do not catch broadly around Identity's `DB::transaction()`: that could hide a real account commit failure. The catch surrounds only the post-commit UserManagement subscription, including container resolution. It cannot protect against process termination, fatal engine errors, or failure before callback execution. The WP03 event must have no unguarded synchronous consumer. Any additional MVP consumer must follow the failure-isolation policy after the Project Owner approves it; until then, do not assume or add an additional consumer.

### Approved logging specification — WP03-P03 / D-106

| Property | Proposed requirement |
|---|---|
| Level | `ERROR` for failed profile create/recovery; `WARNING` for invalid event data or exact FK-confirmed missing account; no error log for an existing profile. |
| Channel | Existing configured operations channel (the established `audit.operations_channel` convention and fallback); no new logging subsystem. |
| Event name | Stable machine-readable name, e.g. `usermanagement.registration_profile_creation_failed`; distinguish `source=registration_event` from `source=recovery_command`. |
| Safe context | `user_id`, stable event name, source, `occurred_at` if available, existing `correlation_id` if available, exception class, bounded failure category, and recognized driver error code/constraint identifier only where needed. |
| Never log | Password/hash, token/code, email, name, profile fields, session contents, full exception message, stack trace, raw SQL, bindings, connection credentials, or arbitrary event serialization. |

Investigations use event name and `user_id` to locate the operations record, check profile existence through approved operational access, and invoke the approved recovery command. Do not expose diagnostic details in HTTP output. Treat the account ID as sensitive operational metadata and retain only the minimum context under existing access/retention controls.

### Failure behavior

| Failure point | Account | Profile | Proposed outcome |
|---|---|---|---|
| Account transaction rolls back | Not committed | No profile | After-commit callback does not run |
| Profile operation succeeds | Committed | One incomplete profile | Registration continues successfully |
| Duplicate/concurrent delivery | Committed | At most one linked profile | Existing profile unchanged; duplicate treated as handled |
| Profile operation throws | Committed | Absent or unchanged | Guarded subscription logs `ERROR`, returns normally; registration success response continues |
| Logger throws | Committed | Absent or unchanged | Safe minimal fallback log; registration success response continues |
| Process terminates before/during callback | Committed | May be absent | No guarantee from after-commit alone; recovery only if loss is identified |

## 7. Minimal internal recovery mechanism

### Approved Artisan command — WP03-P02 / D-105

A console-only command, `usermanagement:ensure-personal-profile {user_id}`, is the approved WP03 recovery surface. It accepts one explicit positive integer ID and calls the same UserManagement-owned idempotent profile operation as the listener. It must not republish `UserRegistrationCompleted`, query `users`, import `App\Models\User`, or inspect Identity tables. Recovery is a direct UserManagement repair operation, not a fabricated registration event.

The existing FK from `personal_profiles.user_id` to `users.id` is the account-existence check at insert time. If a profile already exists, return `already_present` unchanged without needing to check Identity. Otherwise attempt the insert: the FK accepts an existing account and rejects an unknown ID. Classify only the exact known FK violation as `account_not_found`; classify a recognized unique violation as a race only after re-reading and confirming the profile exists. Do not classify a broad SQLSTATE integrity class or arbitrary DB error as either case. Other exceptions are safely logged and return a generic nonzero exit status.

The command needs no application UI route or new AccessControl permission. It is available to operators with existing authorized application-console access; production console access and approval remain governed by current operational controls. Output is limited to `created`, `already_present`, `account_not_found`, or `failed`; exit 0 only for `created`/`already_present`. Invalid input (including values outside the supported positive integer range) and other failures return nonzero without SQL or exception details. Repeated calls are safe, and existing profile fields/timestamps are never changed.

### Manual compensation and Outbox assessment — WP03-P04 / D-107

The command is sufficient only as **manual compensation when a missing profile and its user ID are known**. It cannot discover a silent process loss between commit and callback or guarantee eventual creation. The Project Owner accepted this bounded MVP operational remedy and the residual delivery gap under D-107/O-011.

An Outbox is not required to implement O-011 as approved. Adding one would change the approved deferral and requires a separate owner decision and scope authorization. If automatic retries, detection of process death, or guaranteed eventual profile creation is required, the command is insufficient and durable delivery/reconciliation must be separately approved. No such infrastructure is included here.

```mermaid
sequenceDiagram
    actor Operator
    participant CLI as UserManagement Artisan command
    participant UC as UserManagement idempotent operation
    participant PP as personal_profiles / FK
    Operator->>CLI: ensure-profile <user_id>
    CLI->>UC: Invoke with scalar ID; no Identity model/table access
    UC->>PP: Find linked profile
    alt Existing profile
        PP-->>UC: Existing row
        UC-->>CLI: already_present; unchanged
    else No profile
        UC->>PP: Insert incomplete profile; FK checks account ID
        alt Created or unique-race winner found
            PP-->>UC: created / existing linked row
            UC-->>CLI: created / already_present; exit 0
        else Exact FK violation
            PP-->>UC: Referenced Identity account absent
            UC-->>CLI: account_not_found; nonzero exit
        else Unexpected DB error
            PP-->>UC: Failure
            UC-->>CLI: Generic failure; safe log; nonzero exit
        end
    end
```

## 8. Module boundary analysis

```mermaid
flowchart LR
    I[Identity RegistrationService] -->|publishes public event: user_id, occurred_at| C[Laravel event dispatcher]
    C -->|after successful commit| G[Guarded UserManagement subscription]
    G --> L[UserManagement listener]
    L -->|idempotent owned write| P[(personal_profiles)]
    OP[Authorized operator] -->|explicit user_id| CMD[Recovery Artisan command]
    CMD --> L
    I -. no write/import .-> P
    L -. no Identity model/table access .-> U[(Identity users)]
    AC[AccessControl] -. no role grant in WP03 .-> L
```

- The public event class belongs to Identity because Identity owns the fact that registration completed.
- UserManagement registers and implements its own consumer. Identity must not register/call that consumer or reference UserManagement persistence classes.
- Consumer input is a scalar account ID. `PersonalProfile`'s existing FK provides referential integrity without importing Identity's Eloquent model. Do not query `users` from the consumer to validate the ID; rely on the event contract and FK.
- UserManagement must not write `users.status`, credentials, verification fields, or any Identity table.
- No AccessControl role grant, role-selection row, audit table write, notification, or role-profile creation belongs to WP03. Existing registration audit remains owned by the current Identity flow.
- Provider registration is already active in `bootstrap/providers.php`; WP03 uses the existing UserManagement provider for its guarded subscription and recovery command. No parallel event infrastructure is needed.

## 9. Test strategy and acceptance evidence

### SQLite-compatible automated tests

Use the configured isolated test environment and the existing `RefreshDatabase`/factory conventions; do not substitute a development database.

1. **Successful registration:** complete verified registration; assert one user is committed, event consumer creates one linked profile, profile starts `incomplete`, and optional personal fields remain null.
2. **Event contract:** assert exact Identity event class, scalar `user_id`, and `DateTimeImmutable` `occurred_at` normalized to UTC under D-103; assert absence of model/credential/token payload. Confirm no `Asia/Riyadh` conversion is applied to the internal event timestamp.
3. **After-commit ordering:** use a real listener side effect observed within an outer transaction; prove it has not run before the outer commit and does run after commit. Avoid relying only on a fake that may replace dispatcher timing.
4. **Rollback:** dispatch during a transaction then roll it back; assert the consumer did not run and no profile exists.
5. **Null/non-created registration path:** invalid pending record and already-existing account do not publish the new-registration event.
6. **Idempotency and preservation:** invoke the consumer repeatedly for one `user_id`; exactly one row remains and pre-existing profile fields/timestamps are unchanged.
7. **Invalid event data:** zero/negative/non-integer identifier or invalid timestamp produces no profile and a sanitized diagnostic.
8. **Failure isolation:** inject listener resolution, profile-operation, and logger exceptions separately; none escapes the guarded subscription. Assert the committed account remains and the registration response still succeeds.
9. **Explicit recovery:** verify created/already-present/no-overwrite/invalid-ID/FK-confirmed-missing-account/unexpected-error results, exit codes, and repeated invocation.
10. **Re-invocation:** after an injected first failure, explicitly invoke the idempotent operation again; exactly one profile is created and account data is untouched. This is not an automatic retry.
11. **Identity regression:** existing registration flow, resend, expiry, authentication, and audit assertions remain valid.
12. **Boundary test:** architecture/static test confirms Identity has no UserManagement model/service dependency and consumer/command have no Identity private model/table access.

### MySQL-only integration tests

1. Assert `personal_profiles` is InnoDB and `user_id` FK/unique constraints are present (existing WP02 schema evidence may be reused; WP03 does not recreate schema).
2. Run genuinely concurrent duplicate delivery with separate connections/processes against InnoDB; assert one linked profile, no overwritten fields, and no unrelated database errors swallowed.
3. Verify the real MySQL after-commit and rollback behavior under the deployed Laravel/MySQL transaction configuration.
4. Verify the command's exact FK/unique violation classification; all unexpected database errors remain failures.

SQLite cannot prove InnoDB locking, MySQL duplicate-key classification, or concurrent interleaving behavior. Under D-108, these MySQL/InnoDB tests are mandatory for final technical acceptance. Use an isolated disposable test schema and explicit opt-in configuration; never use the development database. If the isolated environment is unavailable, report the gate as blocked and do not mark WP03 technically accepted.

### Acceptance criteria

WP03 is technically acceptable only when evidence demonstrates all of the following:

- New event exists in the Identity namespace and implements Laravel's `ShouldDispatchAfterCommit` contract.
- It is emitted only for an actually created account, from within the single registration transaction, with only `user_id` and `occurred_at`.
- A rollback emits no side effect; successful outermost commit invokes the consumer after commit.
- UserManagement creates one associated `incomplete` Personal Profile; duplicates and concurrent delivery do not duplicate or overwrite it.
- Listener, profile-operation, and logger failures after commit are contained at the UserManagement subscription boundary, safely logged, and do not make registration appear unsuccessful.
- A duplicate-key conflict is handled only after narrow classification and successful re-read; unexpected database errors are not treated as duplicate delivery.
- The recovery command repairs a known missing profile through the existing FK and shared idempotent operation without reading Identity-owned tables.
- No direct cross-module persistence, Identity private-model import in UserManagement, account status/credential write, role assignment, or deferred-work feature is added.
- SQLite feature/regression tests and explicitly isolated MySQL concurrency/schema integration evidence pass; test counts and skipped/risky results are reported accurately.

## 10. WP03 implementation-plan supplement

This supplement gives the WP03 task order without changing the approved dependency order (WP02 → WP03 and WP05 → WP04 → WP06/WP07).

1. **Preflight:** confirm the current WP02 migration/model contract and event/transaction APIs; confirm isolated SQLite/MySQL test configurations and operations logging channel. No schema changes expected.
2. **Contract:** add the Identity event implementing `ShouldDispatchAfterCommit` with the approved two-field payload and D-103 `DateTimeImmutable` UTC timestamp.
3. **Publication:** dispatch inside `RegistrationService::createUserFromPending()` only after the new user and pending-record deletion are written, on the newly-created branch. Do not dispatch for `null` outcomes.
4. **Consumer:** add a UserManagement-owned listener and register it through a guarded closure in `UserManagementServiceProvider::boot()`; catch resolution/handler `Throwable`, safely log, and return normally.
5. **Idempotent operation:** implement check/insert/duplicate-key re-read, without modifying an existing row; use application-managed timestamps and `incomplete` status.
6. **Recovery:** add the approved scoped Artisan command using the same UserManagement operation, with no UI, new permission, or Identity reads.
7. **Diagnostics:** implement only the approved structured log allowlist and protected logger fallback; command output must remain generic and safe.
8. **Tests:** add SQLite ordering, rollback, success-response-under-listener-failure, idempotency, recovery, logging-containment, and boundary tests; execute mandatory isolated MySQL/InnoDB concurrency/constraint tests under D-108.
9. **Review:** confirm no schema or deferred-package work, inspect module boundaries, run authorized focused/regression suites, and report evidence and limitations.

Expected implementation targets are the runtime targets in §2, the approved recovery command, and focused tests under `tests/Feature/Identity/` and `tests/Feature/UserManagement/`. No migration is expected because WP02 already provides the schema. Existing tests may be extended only with WP03 assertions, never weakened.

## 11. Decisions, open questions, risks

### Approved and unchanged

- **O-011:** `UserRegistrationCompleted` is emitted by Identity after successful database commit using Laravel after-commit handling; payload includes `user_id` and `occurred_at`; UserManagement creates the profile idempotently; failure cannot roll back the account; advanced Outbox/retry infrastructure is deferred.
- WP03 consumes the accepted WP02 schema and D-102 (`full_name VARCHAR(255)`) without altering either.
- WP03 does not start WP04, WP05, WP06, or WP07. In particular, it creates no role selections, does not implement profile completion, and does not create Patient/Caregiver Profiles or patient-number allocation.

### Approved WP03 decisions and acceptance gate

- WP03-P01 is approved and recorded as D-104: contain UserManagement subscription/listener/logger failures after Identity commit so registration continues.
- WP03-P02 is approved and recorded as D-105: add the internal Artisan recovery command using the shared idempotent operation.
- WP03-P03 is approved and recorded as D-106: use structured operations logging with the safe-context allowlist.
- WP03-P04 is approved and recorded as D-107: manual compensation is the MVP limit; durable delivery and automatic retries remain excluded.
- D-103 approves `DateTimeImmutable` timestamps normalized to UTC and `Asia/Riyadh` as default display timezone only.
- D-108 makes MySQL/InnoDB concurrency and driver-specific constraint-classification evidence mandatory for final technical acceptance. The implementation report records the executed gate results.

### Risks / blockers

- **Delivery gap:** synchronous after-commit dispatch has a crash window between commit and listener completion. O-011 explicitly defers durable Outbox/retry; MVP cannot claim eventual delivery or automatic recovery.
- **Manual recovery limits:** the command helps only when a missing profile and user ID are known; it provides no automatic retry or silent-loss discovery.
- **Operational access:** production Artisan access and the operator procedure must follow existing controls; a required approval/audit workflow would add scope.
- **Exception boundary:** the guard contains listener resolution/handling and logger `Throwable`, not process termination, PHP fatal errors, callback-manager failures, or other unguarded subscribers.
- **Constraint classification:** FK and unique identifiers vary by driver; verify exact MySQL behavior and never treat broad integrity exceptions as duplicates.
- **Concurrency evidence:** SQLite alone cannot establish MySQL/InnoDB race behavior. The isolated MySQL test result is recorded in the implementation report.
- **Timestamp contract:** D-103 settles the internal `DateTimeImmutable` UTC representation. `Asia/Riyadh` is display-only; no WP03 display feature or user-specific timezone setting is included. Introduce versioning if the event becomes a persisted/serialized contract.

O-011 and D-102 remain unchanged. D-103 through D-108 record the approved WP03 refinements. Any later change, especially durable delivery, requires a new owner decision and scope authorization.

## 12. Recommendation

**WP03 Owner Accepted & Closed.** P01–P04 and D-103–D-108 remain approved. The explicit-ID command provides safe manual compensation through the existing FK without reading Identity-owned tables, but does not provide durable delivery or guarantee eventual completion. See `11-SP003-WP03-IMPLEMENTATION-REPORT.md` for executed test and review evidence. Current package status: WP01 Owner Accepted; WP02 Owner Accepted; WP03 Owner Accepted & Closed; WP04 Phase 1 Owner Accepted & Closed, Phase 2 Owner Accepted & Closed, Phase 3 Not Started, implementation Not Started; WP05 Owner Accepted & Closed — WP04 must use its UserManagement-owned contract and preserve the documented transaction boundary; MySQL-specific schema and row-locking behavior remain unverified; WP06–WP07 Not Started. This is status tracking only and does not authorize WP04 implementation or bypass dependencies.
