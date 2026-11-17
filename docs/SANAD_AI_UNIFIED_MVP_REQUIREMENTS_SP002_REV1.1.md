# SANAD AI --- Unified MVP Requirements & SP-002 Implementation Plan

## Revision 1.1 --- Consolidated Engineering Baseline

**Project:** SANAD AI\
**Purpose:** Resolve cross-document gaps and establish one executable
MVP baseline for Identity implementation\
**Source baselines:** `SANAD_PROJECT_CONTEXT.md` v1.2;
`IDENTITY_MODULE_SRS.md` v3.0; SP-001 closure and approved N-01--N-14
decisions; SP-002 draft v1.0\
**Prepared:** 15 November 2026\
**Status:** Consolidated planning baseline --- owner-delegated
engineering decisions recorded\
**Implementation status:** This document authorizes planning and task
execution preparation. It does not authorize an AI coding agent to
modify code unless the Project Owner separately gives an explicit
implementation instruction.

------------------------------------------------------------------------

# 1. Executive Decision

SANAD AI is being prepared for an MVP launch. The objective is not to
implement every feature in the broader product vision before release.
The objective is to deliver a coherent, secure, demonstrable first
release with the smallest complete set of capabilities.

This document reconciles the Master Context, Identity SRS, SP-001
decisions, and SP-002 draft. Where the source documents contain an
approved decision, that decision is preserved. Where an implementation
choice remained unresolved, this document records the selected
engineering decision. Where a feature is not essential to the first
release, it is explicitly deferred rather than left ambiguous.

**Authority rule:** This document is the consolidated
implementation-planning baseline for SP-002. It does not silently
rewrite the source SRS documents or change their version numbers. If a
source requirement conflicts with this document, the approved Identity
decisions C-01--C-10, D-01--D-20 and SP-001 N-01--N-14 remain
authoritative unless this document explicitly records a
Project-Owner-delegated resolution. Any future change must be recorded
in the decision log and reflected in the source documents through a
controlled amendment.

# 2. MVP Objective and Scope Boundary

## 2.1 Product objective

Deliver a web-based home healthcare MVP for diabetes and hypertension
that enables a patient or authorized family caregiver to organize
patient information, record health measurements, manage medication
information, review descriptive trends, and receive informational
summaries.

The system must not diagnose, prescribe, change treatment, or replace
qualified healthcare professionals.

## 2.2 MVP capabilities

The overall MVP includes:

1.  Identity: registration, email verification, login, logout, password
    reset and essential account security.
2.  User and patient profiles.
3.  Caregiver relationships and consent.
4.  Blood glucose and blood pressure recording and history.
5.  Medication records, schedules and adherence logging.
6.  Descriptive analytics and documented rule-based informational
    alerts.
7.  AI-generated structured health summaries based only on authorized,
    supplied data.
8.  Laravel--FastAPI integration.
9.  Audit logging and patient-level authorization.
10. Responsive Blade web interface.

## 2.3 Explicitly deferred

The following are not MVP release blockers unless a concrete dependency
is approved:

-   Machine Learning and predictive models.
-   React and Flutter clients.
-   Public or third-party Personal Access Token issuance through Sanctum
    where no approved external consumer exists.
-   In-app notifications, notification inbox, read/unread state and
    notification preferences. MVP notifications are email-only.
-   MFA, persistent Remember Me cookies, email-address changes after
    account creation and self-service account deletion.
-   Redis, microservices decomposition, and a separate notification
    platform.
-   n8n automation unless the core MVP is already stable.
-   Advanced analytics beyond descriptive methods and documented rules.

**Important:** Deferring PAT issuance does not remove the Laravel REST
API foundation or the internal Laravel--FastAPI integration. It means no
user PAT issuance flow will be built without an approved external API
consumer.

# 3. Consolidated Architecture and Ownership

  -----------------------------------------------------------------------
  Concern                             Owner / rule
  ----------------------------------- -----------------------------------
  Laravel application, web, API and   One Laravel 13 Modular Monolith
  business logic                      

  Web interface                       Laravel Blade, Tailwind CSS,
                                      JavaScript / Alpine.js

  Primary database                    MySQL

  Web authentication                  Laravel Session Authentication

  External API user authentication    Sanctum PAT only when a real,
                                      approved consumer requires it

  Intelligence service                Independent Python / FastAPI
                                      service; no direct MySQL access

  Identity                            Authentication principal,
                                      registration, credentials, login
                                      eligibility enforcement and
                                      authentication event emission

  UserManagement                      User/profile data and sole write
                                      authority for account status after
                                      account creation

  AccessControl                       Roles, permissions, role-permission
                                      relationships and RBAC; a role
                                      alone never grants access to
                                      patient health records

  Audit                               General audit storage/retrieval;
                                      receives Identity security events
                                      through approved contracts

  Notifications                       Email delivery, delivery failures
                                      and technical retries; Identity
                                      decides when and why an
                                      authentication email is sent

  Shared UI                           `app/Shared/UI`; shared guest
                                      layout and reusable UI components

  Scheduler / Queue                   Laravel Scheduler and database
                                      Queue driver; Redis is not required
  -----------------------------------------------------------------------

No module may duplicate another module's ownership or access its
internal implementation when a public contract exists.

# 4. Project and Identity Baselines

The following baselines are accepted for this consolidated plan:

-   `SANAD_PROJECT_CONTEXT.md` Version 1.2: approved project
    architecture and MVP product scope.
-   `IDENTITY_MODULE_SRS.md` Version 3.0: requirements baseline,
    including C-01--C-10 and the 14 November refinements.
-   SP-001: closed locally; commit `4a16ea1`; owner accepted with
    documented deferrals.
-   SP-002 v1.0: superseded as a planning draft by this Revision 1.1.

The SRS header may continue to state that final document review is
pending until its controlled amendment is committed. For SP-002
planning, the Project Owner has delegated the engineering decisions
recorded below. This does not imply that every feature in the full
Identity SRS must be delivered before MVP launch.

# 5. Final Decisions --- Previously Unresolved Matters

These decisions are selected for the MVP and are no longer open
questions for SP-002 planning.

## DEC-002-01 --- Pending registration persistence

**Decision:** Use a dedicated MySQL table named `pending_registrations`,
not browser/session storage.

**Rationale:** Registration must survive browser closure, device changes
and email round trips; it must support server-side cooldown enforcement,
one active pending registration per email according to database
uniqueness behavior, expiry cleanup and delivery retries.

**Minimum data responsibilities:** - Email address. - Hashed
verification token only; never store the raw token. - Token expiry
timestamp. - Original pending-registration expiry timestamp (24 hours
from creation). - Resend counter and timestamps required to enforce
cooldowns. - Creation and update timestamps.

Do not store the password, plaintext verification token, or unnecessary
profile data in this table. Use a unique index for the pending email
according to the configured MySQL collation. Do not introduce a custom
email-normalization layer or custom lowercase/whitespace policy.

A new allowed user-initiated resend invalidates the previous token and
creates a new token. A technical delivery retry reuses the same
message/token and does not change the resend counter, token, cooldown or
original 24-hour expiry.

## DEC-002-02 --- SP-002 Identity scope for MVP

**Decision:** SP-002 includes the complete MVP-critical web Identity
path: SRS Sprint 1 plus the essential and security-critical parts of
Sprint 2.

Included: - Authentication model and configuration integration. - Login,
logout, guest and protected routes. - Verify-First registration. - Email
verification and resend policy. - Password setup, password change and
password reset. - Account eligibility enforcement. - Login rate
limiting. - Logout From All Devices. - Session and token revocation
behavior, including future PAT revocation compatibility. -
Authentication security events through Audit. - Notifications dispatcher
integration. - Scheduler and database Queue processing needed by the
above. - Required tests and operational verification.

Not included in SP-002: - Building UserManagement, AccessControl,
clinical, medication, analytics or AI modules. - Issuing user PATs
without an approved API consumer. - Building in-app notification
infrastructure or Audit UI. - MFA, Remember Me or persistent login
cookies.

## DEC-002-03 --- Database test strategy

**Decision:** Keep fast SQLite tests for unit and most feature tests,
and add a focused MySQL integration suite for database-sensitive
behavior.

The focused MySQL suite must cover: - Email uniqueness and collation
behavior. - `pending_registrations` uniqueness and concurrent duplicate
attempts. - Migrations and rollback safety. - User creation and relevant
foreign-key/transaction behavior. - Session storage and revocation
behavior where database sessions are selected.

This is not a claim that full MySQL parity has been completed. The scope
is deliberately targeted to the behavior that SQLite may not represent
faithfully.

## DEC-002-04 --- Documentation baseline

**Decision:** Treat Master Context v1.2 and Identity SRS v3.0 as the
requirements baselines for this work. This consolidated document is the
SP-002 implementation-planning baseline. Do not silently change their
version numbers. Record any required corrections in their amendment
histories through a separate controlled documentation update.

## DEC-002-05 --- SMTP provider

**Decision:** Use Mailpit for local development and test capture. Use
Brevo SMTP as the initial hosted MVP transactional email provider,
subject to successful account activation, sender/domain verification,
and a real delivery test before public launch.

Keep all SMTP settings environment-driven. Identity must not depend on
Brevo-specific code or contact Brevo directly. Notifications owns
delivery. If Brevo onboarding, sender verification, deliverability or
regional access prevents launch, replace the SMTP configuration with
another provider without changing Identity contracts.

Never commit SMTP credentials or API keys. Use an SMTP key, not a Brevo
API key, for SMTP relay configuration.

## DEC-002-06 --- Initial administrator provisioning

**Decision:** Use a dedicated Artisan Command, not an automatically
executed Seeder.

The command must: - Be explicitly invoked by an authorized operator. -
Prompt securely for required credentials or use a one-time secure input
mechanism. - Never contain a fixed password or secret in source
control. - Be safe against accidental duplicate administrator
creation. - Assign the administrator role only through the
AccessControl-owned role mechanism. - Never permit public
self-registration to grant administrative privileges.

## DEC-002-07 --- `users.name` migration

**Decision:** `users.name` is nullable. Registration does not ask for a
name. UserManagement owns profile data.

Before changing the schema, inspect the current migration history and
existing rows. Prepare a reversible migration that changes the column to
nullable without dropping or rewriting existing values. Do not combine
this migration with unrelated schema changes.

## DEC-002-08 --- `users.status` ownership and default

**Decision:** The shared `users` table contains `status` with exactly
`active`, `inactive`, and `suspended`. UserManagement is the sole
application-level writer after account creation. Identity reads and
enforces eligibility on every authenticated request.

For newly created accounts, use a database default of `active` so
Identity does not implement a separate status-management workflow.
Identity must not explicitly update status during login, password reset,
or other authentication operations. Existing rows must be migrated
safely; do not assume their status without inspecting the data and
agreeing on a safe backfill.

Only `active` accounts may log in or continue authenticated requests.
Password reset links and completion are available only to active
accounts. Inactive and suspended accounts receive generic public
responses.

## DEC-002-09 --- Session revocation strategy

**Decision:** Use database-backed web sessions for the MVP target
environment, provided repository inspection confirms this is compatible
with the existing application setup. Ensure the session table can
identify sessions by user ID and has an appropriate index.

Required behavior: - Ordinary logout invalidates the current session. -
Password change keeps the current session active and revokes all other
web sessions; revoke all PATs. - Password reset revokes all web sessions
and all PATs. - Logout From All Devices requires the current password,
revokes every web session including the current one and all PATs, then
requires re-authentication. - Suspension revokes all sessions and PATs
synchronously through the approved internal event contract; it must not
depend on a delayed queue job.

If repository inspection reveals a non-database session driver or a
missing session user identifier, report the gap and prepare the smallest
compatible migration/configuration change before implementation. Do not
claim revocation works until tests prove it.

## DEC-002-10 --- Per-request account eligibility

**Decision:** Implement one centralized authenticated-request
enforcement point (middleware or an equivalent shared guard
integration). It must reload or otherwise reliably verify the current
account status on every authenticated request. Do not scatter duplicated
status checks through controllers.

The check applies to authenticated web requests and any authenticated
API routes that are actually enabled. Guest routes remain accessible.

## DEC-002-11 --- Multiple pending-registration abuse

**Decision:** Permit only one active pending-registration record per
email according to MySQL's configured uniqueness semantics. Reuse or
safely replace the existing pending record according to the approved
resend workflow; do not create parallel records to reset cooldowns.

Enforce rate limits server-side using the submitted identity and source
IP. Do not introduce custom email normalization. Existing-account and
pending-registration responses must not reveal account existence.

## DEC-002-12 --- Login rate limiter key strategy

**Decision:** Apply the approved three-failed-attempt / 15-minute block
using a composite identity-and-IP key, not an email-only global lockout.
Resolve an existing account's identifier using the database's own email
comparison behavior where possible; otherwise use the submitted
identifier as supplied. Protect the cache key with a keyed hash so raw
email is not exposed in cache keys.

This avoids allowing one shared IP to lock every user globally and
reduces simple case-variation bypasses for existing accounts. Error
messages remain generic. Do not invent an additional global IP threshold
that could lock out legitimate shared-network users. Add focused tests
for shared-IP behavior and targeted account lockout.

## DEC-002-13 --- Password validation implementation

**Decision:** Use Laravel-supported password hashing and validation,
supplemented by a small custom validation rule for the byte limit where
necessary.

Requirements: - bcrypt. - Minimum 8 characters. - Maximum 72 UTF-8
bytes. - Spaces, symbols and supported Unicode are allowed. - No
artificial character-class composition rules. - Reject over-limit input;
never truncate. - Confirmation follows exactly the same rules. - Require
current password for password change and Logout From All Devices. - Do
not change the repository's configured `password_timeout` without a
separate decision.

## DEC-002-14 --- API authentication boundary

**Decision:** Keep the existing API/Sanctum foundation, but defer
Personal Access Token issuance and user token-management UI until an
actual external API consumer is approved. Do not issue PATs to ordinary
Blade users. The Laravel--FastAPI server-to-server integration must use
a separately designed service-authentication mechanism and must not be
confused with user authentication.

## DEC-002-15 --- Scheduler and Queue

**Decision:** Use Laravel Scheduler and Laravel Queue with the database
driver. Redis is not required for MVP.

Required scheduled/background responsibilities: - Delete expired pending
registrations. - Delete authentication security events after 60 days,
except documented investigation holds. - Process authentication
emails. - Retry failed technical email delivery according to the
approved Notifications policy.

The deployment must run the scheduler and queue worker. A defined
schedule or queued job is not proof of operation; runtime verification
is required.

# 6. Identity Requirements --- Consolidated MVP Contract

## 6.1 Verify-First registration

1.  User submits an email address only.
2.  The system checks existing account and pending-registration
    conditions without revealing account existence.
3.  The system creates or updates one pending-registration record under
    the approved anti-abuse rules.
4.  A random verification token is generated; only its secure hash is
    stored.
5.  The verification link expires after 10 minutes.
6.  Opening the link alone does not complete verification. An explicit
    confirmation step is required to protect against email scanners and
    link-preview systems.
7.  After successful verification, the user sets and confirms a
    password.
8.  The permanent user is created transactionally only after
    verification and password setup.
9.  The new user receives the database-default `active` status.
10. Profile completion is handed to UserManagement; Identity does not
    create profile fields or duplicate profile ownership.

Pending registration expires 24 hours after its original creation.
Resending never extends this lifetime.

## 6.2 Resend policy

  User-initiated resend   Rule
  ----------------------- --------------------------------------------
  First                   Allowed
  Second                  Allowed
  Third                   Allowed only after 6-hour cooldown
  Fourth                  Allowed only after 12-hour cooldown
  Fifth                   Allowed only after 24-hour cooldown
  Sixth and later         Blocked until pending registration expires

The fifth resend is not practically reachable within the original
24-hour pending lifetime. This is intentional and must not be "fixed" by
changing approved cooldowns or extending the registration lifetime.

Technical delivery retries belong to Notifications. They reuse the same
message and token, do not increment the user resend counter, do not
create a token, do not change cooldowns, and never deliver an expired
link as usable.

## 6.3 Login and session behavior

-   Only active users may authenticate.
-   Successful login regenerates the session ID.
-   Three failed attempts trigger a 15-minute block under DEC-002-12.
-   Generic errors prevent account enumeration.
-   Guest-only and protected routes are correctly separated.
-   Session inactivity lifetime remains 120 minutes.
-   Remember Me and persistent login cookies are not implemented.

## 6.4 Password management

-   Password change requires the current password, changes the hash,
    keeps the current session active, revokes other sessions and revokes
    all PATs.
-   Password reset token lifetime is 60 minutes and tokens are
    single-use.
-   Reset request responses are generic.
-   Reset links are issued and reset completion is allowed only for
    active accounts.
-   Reset never changes account status.
-   Successful password reset revokes all sessions and all PATs.

## 6.5 Account suspension and logout from all devices

-   Account status values remain `active`, `inactive`, `suspended`.
-   Every authenticated request checks current status.
-   Suspension revokes all sessions and PATs synchronously through the
    approved internal event contract.
-   Reactivation does not restore old sessions or tokens; the user must
    authenticate again.
-   Logout From All Devices is a separate account-security action,
    requires current-password confirmation, revokes all sessions
    including the current session and all PATs, and requires
    re-authentication.

## 6.6 Security events and Audit

Identity owns authentication event meaning, triggering and context.
Audit owns persistence and retrieval. Identity must use the approved
public Audit contracts and must not write Audit tables directly or
create parallel storage.

-   Failed-login identity is pseudonymized with the approved HMAC
    contract.
-   Raw email, passwords, password hashes, raw verification tokens,
    reset tokens and PAT secrets must not be written to Audit or
    ordinary logs.
-   Authentication security events are retained for 60 days, subject to
    documented investigation holds.
-   Audit persistence follows the approved SP-001 failure policy.
-   Correlation context is propagated according to SP-001.

## 6.7 Notifications and email

-   MVP notification channel is email only.
-   Identity decides when an authentication email is required, its
    purpose and payload.
-   Notifications owns delivery, failure handling and technical retries.
-   Identity must not call SMTP providers directly.
-   SMTP settings are environment-driven.
-   Local email tests use Mailpit; hosted MVP uses the configured SMTP
    provider after sender/domain verification.
-   A failed email delivery must not create a permanent unverified user
    or destroy the pending registration.

# 7. SP-002 Execution Structure

SP-002 is organized into three implementation work packages. These are
delivery groupings, not permission to skip acceptance criteria.

## WP-0 --- Repository Readiness and Schema Decisions

Tasks: 1. Verify SP-001 closure and current Git working tree. 2. Inspect
Laravel 13 application bootstrap, routes, providers and module
structure. 3. Inspect User model, guards, session driver, authentication
routes and middleware. 4. Inspect users, password reset, sessions and
Sanctum schema. 5. Inspect queue driver, scheduler entry point, failed
jobs and mail configuration. 6. Verify the actual presence/configuration
of Sanctum, Spatie, Notifications, Audit and Shared UI contracts. 7.
Inspect existing user records and migration history before schema
changes. 8. Record the actual baseline test result; do not copy
historical counts without rerunning. 9. Produce a gap report and
migration plan before changing code.

Exit criteria: - No duplicate authentication stack is proposed. - Every
dependency is classified as installed, configured, tested or missing. -
Database and session assumptions are verified. - Any destructive or
irreversible migration is rejected. - Owner-visible blockers are
documented.

## WP-1 --- Core Web Authentication and Verify-First

Tasks: 1. Integrate existing User model and Laravel session guard. 2.
Implement login validation and generic error behavior. 3. Implement
login, active-account eligibility and session regeneration. 4. Implement
ordinary logout and guest/protected route behavior. 5. Implement
database-backed pending registration. 6. Implement secure token
generation, hashed storage, 10-minute expiry and explicit confirmation.
7. Implement password setup after verification and transactional
permanent-user creation. 8. Implement exact resend cooldowns and
pending-registration anti-abuse controls. 9. Integrate authentication
email through Notifications dispatcher. 10. Implement login and
registration Blade screens using `app/Shared/UI`. 11. Add functional,
integration, abuse and regression tests.

Exit criteria: - Full Verify-First flow works end to end. - No permanent
user exists before verification and password setup. -
Expired/reused/replaced tokens are rejected. - Resend rules are
server-enforced and persist across devices. - Technical delivery retries
do not mutate resend state. - Login, logout and protected routes work
securely. - No account enumeration or secret leakage is found.

## WP-2 --- Essential Account Security and MVP Readiness

Tasks: 1. Implement approved password policy and byte-boundary
validation. 2. Implement password change with current-password
confirmation and correct session/PAT revocation. 3. Configure password
reset with 60-minute single-use tokens and active-account eligibility.
4. Implement centralized per-request status enforcement. 5. Implement
suspension/reactivation event integration and synchronous revocation. 6.
Implement Logout From All Devices. 7. Implement the approved login rate
limiter. 8. Configure pending-registration cleanup and 60-day
security-event retention. 9. Configure database queue processing and
failed-delivery retry. 10. Add MySQL-focused tests for collation,
uniqueness, migration and transactions. 11. Verify Audit, Notifications,
Shared UI and correlation contracts. 12. Document deployment settings
and operational runbook.

Exit criteria: - Password and account lifecycle requirements pass. -
Session revocation behavior is proven by tests, not inferred. - Status
checks occur on every authenticated request. - Scheduler and queue
worker are actually running in the target environment. - Authentication
email delivery is demonstrated through the configured SMTP provider. -
MySQL-specific constraints are verified. - SP-001 regression suite
remains green.

# 8. Explicit Task Register and Traceability

  ----------------------------------------------------------------------------------------
  Task                    Requirement area        Primary verification
  ----------------------- ----------------------- ----------------------------------------
  SP-002-01               Repository and          Inspection report; no duplicate
                          dependency readiness    infrastructure

  SP-002-02               Schema and migrations   Reversible migrations; MySQL schema
                                                  tests

  SP-002-03               Login and session auth  Feature tests; session regeneration

  SP-002-04               Logout and route        Guest/authenticated route tests
                          protection              

  SP-002-05               Pending registration    Full lifecycle; token expiry/reuse tests
                          and verification        

  SP-002-06               Resend policy and abuse Cooldown boundaries; duplicate pending
                          controls                tests

  SP-002-07               Notifications           Dispatcher contract; retry invariants
                          integration             

  SP-002-08               Identity Blade          Shared UI consumption; validation
                          interfaces              feedback

  SP-002-09               Password                8-char and 72-byte boundaries; reset
                          policy/change/reset     eligibility

  SP-002-10               Status enforcement and  Per-request checks; suspension event
                          revocation              tests

  SP-002-11               Logout From All Devices Current password; all sessions/PATs
                                                  revoked

  SP-002-12               Rate limiting and       Three failures/15 minutes; HMAC; no raw
                          security events         identity

  SP-002-13               Scheduler and Queue     Cleanup, retention and email retry
                                                  runtime tests

  SP-002-14               MySQL integration and   Unique/collation/migration/transaction
                          regression              tests

  SP-002-15               Operational readiness   Runbook; SMTP, worker, scheduler, backup
                          and documentation       checks
  ----------------------------------------------------------------------------------------

Dependencies must be established after WP-0 inspection. Do not assume a
task is ready merely because its predecessor has a completed label.

# 9. Required Test Matrix

## Registration

-   Successful email-only registration.
-   Explicit confirmation required after link open.
-   No permanent user before verification and password setup.
-   10-minute token expiry.
-   Token single-use and previous token invalidation.
-   24-hour pending-registration expiry.
-   Exact resend cooldown boundaries.
-   Fifth resend remains practically unreachable; no lifetime extension.
-   Multiple pending-registration attempts cannot reset cooldowns.
-   Technical retry reuses the same token and does not change counters.
-   Failed email delivery preserves pending registration.

## Authentication and sessions

-   Active user login succeeds.
-   Inactive and suspended login fail generically.
-   Session ID regenerates after login.
-   Ordinary logout invalidates current session.
-   Guest routes reject authenticated users where required.
-   Protected routes reject guests.
-   Every authenticated request checks status.
-   Session inactivity timeout remains 120 minutes.
-   Remember Me is absent.

## Passwords

-   Minimum 8 characters.
-   72 UTF-8 byte boundary accepted.
-   More than 72 bytes rejected.
-   Multibyte Unicode byte boundary tested.
-   Confirmation follows identical rules.
-   No truncation.
-   Password change requires current password.
-   Password reset token is single-use and expires after 60 minutes.
-   Reset only works for active accounts.
-   Reset does not change status.
-   Password change/reset revoke the required sessions and PATs.

## Security and integration

-   Three failed attempts produce a 15-minute block for the composite
    identity/IP key.
-   Shared-IP users are not globally locked out by one user's failures.
-   Raw email and secrets are absent from Audit/log output.
-   HMAC failed-login identity is emitted through the approved contract.
-   Audit failure follows SP-001 fail-open policy.
-   Correlation ID is present.
-   Notifications technical retries are distinct from user resends.
-   Suspension revokes sessions/PATs synchronously.
-   Logout From All Devices revokes current and other sessions and all
    PATs.
-   MySQL collation and uniqueness behavior are tested.
-   SP-001 regression tests remain green.

# 10. MySQL and SQLite Verification Policy

SQLite remains the default fast test database for most unit and feature
tests. It is not the sole evidence for database-sensitive behavior.

A focused MySQL suite is mandatory before MVP release for: 1. Email
uniqueness under the actual configured collation. 2. Unique pending
registration behavior under concurrent attempts. 3. Migration of
`users.name` to nullable without data loss. 4. `users.status`
migration/default/backfill safety. 5. Transactional permanent-user
creation. 6. Session storage and revocation if database sessions are
used.

Do not introduce custom email normalization to hide a collation
difference. Document the actual MySQL behavior and test the same
behavior the deployed system will use.

# 11. MVP Release Gate

MVP is not considered launch-ready solely because the application builds
or all SQLite tests pass.

All of the following must be true:

-   Core registration, login, logout and password recovery work end to
    end.
-   Patient and caregiver authorization boundaries are tested before any
    real patient data is used.
-   No cross-patient data exposure is possible in the implemented MVP
    paths.
-   Authentication and sensitive actions are audited through the
    approved Audit contract.
-   SMTP sender/domain is verified and real verification/reset email
    delivery is tested.
-   Queue worker and Scheduler are running in the target environment.
-   HTTPS is enabled for public deployment; secure cookie settings are
    configured.
-   Secrets are stored outside source control.
-   Database backup and restore procedure is tested.
-   MySQL-focused tests pass.
-   SP-001 regression suite passes.
-   Critical/high security defects are closed or explicitly accepted by
    the Project Owner with documented mitigation.
-   AI summaries are constrained to supplied authorized data, clearly
    informational, and never presented as diagnosis or treatment
    instructions.
-   A complete synthetic-data demonstration works without requiring real
    patient information.

# 12. Explicit Non-Goals for SP-002

SP-002 must not: - Build the entire SANAD AI MVP. - Implement
UserManagement, AccessControl, clinical or AI modules. - Write
`users.status` from Identity. - Build a parallel Audit or Notifications
system. - Send SMTP directly from Identity. - Add custom email
normalization. - Issue PATs without an approved external consumer. - Add
Remember Me, MFA or in-app notifications. - Add Redis or introduce
microservices. - Change approved password, token, cooldown, session or
retention values. - Modify unrelated files or refactor unrelated
modules.

# 13. Risks and Mitigations

  -----------------------------------------------------------------------
  Risk                                Mitigation
  ----------------------------------- -----------------------------------
  Existing schema differs from        WP-0 inspection before migration
  documents                           

  MySQL collation differs from SQLite Focused MySQL tests; no
                                      normalization workaround

  Email provider activation or        Mailpit locally; Brevo hosted only
  deliverability delay                after sender verification; provider
                                      remains replaceable

  Queue/Scheduler defined but not     Deployment checklist and runtime
  running                             verification

  Session revocation cannot be proven Select compatible session storage
                                      and test all-device revocation

  Identity scope delays clinical MVP  Deliver only the complete
  work                                MVP-critical Identity path; defer
                                      nonessential features

  API scope expands without a         Defer PAT issuance until an
  consumer                            approved consumer exists

  Sensitive patient data exposed      Patient-level authorization tests
                                      and synthetic demo data
  -----------------------------------------------------------------------

# 14. Deferred Requirements Register

  -----------------------------------------------------------------------
  Requirement                         MVP decision
  ----------------------------------- -----------------------------------
  MFA                                 V2

  Remember Me / persistent cookies    Excluded from MVP

  Email change after account creation V2

  Self-service account deletion       V2

  In-app notifications                Future release

  User PAT issuance                   Deferred until an approved external
                                      consumer exists

  Advanced ML                         Excluded from MVP

  Full MySQL parity suite             Deferred; targeted MySQL tests
                                      remain mandatory

  HMAC key rotation                   Existing documented deferral; must
                                      not contradict SP-001 security
                                      requirements

  Non-security audit retention        Existing documented deferral

  Manual failed-job pruning           Existing documented deferral;
                                      operational failure handling still
                                      required
  -----------------------------------------------------------------------

# 15. Decision Log --- Closure of SP-002 Open Questions

  -----------------------------------------------------------------------
  Previous open question              Final disposition
  ----------------------------------- -----------------------------------
  Is SP-002 the Identity              Yes, limited to the consolidated
  implementation?                     scope in this document

  Include Sprint 2?                   Include MVP-critical password and
                                      account-security tasks; defer
                                      non-MVP features

  Pending state: table or session?    Dedicated MySQL
                                      `pending_registrations` table

  `users.status` strategy?            Shared users column; default active
                                      for new users; UserManagement sole
                                      writer after creation; Identity
                                      enforces

  `users.name`?                       Nullable; reversible migration
                                      after data inspection

  Audit event catalog?                Use the approved SP-001 Audit
                                      contracts and Identity-owned event
                                      semantics; finalize event
                                      names/metadata in the task design
                                      before implementation

  API authentication?                 No PAT issuance until an approved
                                      external consumer exists

  SMTP provider?                      Mailpit local; Brevo SMTP initial
                                      hosted provider after verification;
                                      configurable and replaceable

  Initial administrator?              Dedicated Artisan Command

  Session revocation?                 Database-backed session strategy
                                      for target deployment, subject to
                                      WP-0 compatibility inspection

  Per-request status check?           Centralized authenticated
                                      middleware/guard enforcement

  Multiple pending registrations?     One active record per email under
                                      database uniqueness; no resend
                                      reset through duplicate
                                      registrations

  Login limiter key?                  Composite identity + IP keyed hash;
                                      no global email-only lockout

  Password validator?                 Laravel-supported validation plus
                                      UTF-8 byte-length rule

  MySQL testing?                      Focused MySQL integration suite
                                      mandatory; SQLite remains for fast
                                      tests

  Sprint 3 scope?                     PAT issuance deferred; API
                                      foundation remains

  Scheduler/Queue?                    Laravel Scheduler + database Queue;
                                      target runtime verification
                                      mandatory
  -----------------------------------------------------------------------

# 16. Definition of Ready

SP-002 implementation may start only when: 1. SP-001 closure commit is
verified in the repository. 2. Working tree and current branch state are
recorded. 3. WP-0 inspection report is complete. 4. Relevant public
contracts from Audit, Notifications, Correlation and Shared UI are
verified. 5. Existing schema/data and session/queue/mail configuration
are inspected. 6. Migration plan is reviewed for reversibility and data
safety. 7. Task dependencies and acceptance tests are mapped. 8. No
unresolved decision blocks the first authorized task.

# 17. Definition of Done

SP-002 is complete only when: 1. All included tasks meet their
acceptance criteria. 2. Core Identity flows work end to end. 3. Security
and abuse tests pass. 4. MySQL-focused tests pass. 5. SP-001 regression
tests remain green. 6. Scheduler, Queue and SMTP behavior are
demonstrated in the target environment. 7. Module boundaries remain
intact. 8. Documentation, test evidence, known limitations and deferred
items are updated. 9. The Project Owner accepts the implementation with
any remaining deferrals explicitly recorded.

# 18. Coding-Agent Operating Instructions

The coding agent must: - Read this document and the source Master
Context, Identity SRS and SP-001 closure record before proposing code
changes. - Treat this document as the consolidated SP-002 planning
baseline. - Start with WP-0; do not assume the repository matches
documentation. - Work only on the explicitly authorized SP-002 task. -
Present the intended files, schema impact, contracts, tests and risks
before modifying code. - Avoid unrelated refactoring. - Never invent
missing requirements or change approved constants. - Never claim a test,
migration, email, scheduler, queue worker or runtime behavior was
verified unless it was actually executed and the evidence is reported. -
Stop and report if repository evidence conflicts with this baseline or a
migration risks existing data. - Never expose credentials, tokens,
patient data or secrets in output. - Do not start the next task
automatically after completing a task; report evidence and wait for the
next task authorization.

**Final status:** SP-002 planning baseline consolidated as Revision 1.1.
The previous SP-002 v1.0 draft is superseded for planning. Repository
inspection and implementation remain separate execution steps.
