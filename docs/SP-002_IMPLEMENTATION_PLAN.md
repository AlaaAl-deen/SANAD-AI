# SP-002 Implementation Plan — Draft

> **Superseded historical planning record:** The consolidated
> `SANAD_AI_UNIFIED_MVP_REQUIREMENTS_SP002_REV1.1.md` is the governing SP-002
> baseline. This draft is retained as a record of the earlier planning state;
> its authorization and deferral statements below do not describe the current
> implementation status.

**Project:** SANAD AI
**Document:** SP-002 Implementation Plan
**Status:** Draft — Pending Independent Architecture Review and Owner Approval
**Version:** 1.0 (draft — not approved)
**Date:** 15 November 2026
**Author:** OpenCode (Senior Software Architect / Engineering Planner)

---

## 1. Document Control and Status

| Field | Value |
|---|---|
| Document | `docs/SP-002_IMPLEMENTATION_PLAN.md` |
| Status | **Draft — Pending Independent Architecture Review and Owner Approval** |
| Version | 1.0 (draft) |
| Date | 15 November 2026 |
| Scope | SP-002 only, if authorized by the Project Owner |
| Planning authority | SP-001 closure acceptance (`Implementation Complete — Owner Accepted with Documented Deferrals`) |
| Implementation authorization | **None.** This document authorizes nothing and implements nothing. |

### Source documents and versions

| Document | Version | Position in governing hierarchy |
|---|---|---|
| `SANAD_PROJECT_CONTEXT.md` | 1.2 | Master project context |
| `IDENTITY_MODULE_SRS.md` | 3.0 | Module requirements baseline |
| `docs/SP-01_IMPLEMENTATION_PLAN.md` | 1.0 | Approved SP-01 execution plan |
| `docs/SP-01_FINAL_REPORT.md` | 1.0 | SP-01 closure evidence |
| `docs/SP-01_EXECUTION_LOG.md` | 1.0 | SP-01 execution record |
| `docs/SP-002_IMPLEMENTATION_PLAN.md` | 1.0 (draft) | This document |

### Closure context carried into planning

- SP-001 closed locally at commit `4a16ea19cf07e11176b712e29d4753ce9510944f`
  (`feat(sp-01): complete shared UI audit and notifications foundations`), branch
  `main`, no push performed.
- Final disposition: **Implementation Complete — Owner Accepted with Documented Deferrals**.
- Deferrals that must remain visible during SP-002 planning: MySQL parity (U-36, not
  tested), email copy/branding (U-34, deferred), HMAC rotation (U-23, MVP limitation),
  non-security audit retention (U-28), manual failed-job pruning (U-37), unexecuted
  manual operational checks, SP-01-27 / AC-26 (MySQL parity, deferred).

---

## 2. Executive Summary

SP-001 delivered the approved technical foundations required by the next approved
module, the Identity module:

- **Shared UI (mandatory set):** guest layout, `form-input`, `alert` at
  `app/Shared/UI`, with a single `shared` component path and Tailwind sources.
- **Audit:** public `AttemptedIdentityHasher` contract, internal HMAC
  implementation, dedicated `attempted_identity_hmac` column, correlation context,
  fail-open recorder, retention and holds, purge scheduling, operations channel,
  metadata allowlist.
- **Notifications:** email-only delivery contract, queued encrypted job with the
  approved retry policy, expiry guard, sanitized failure handling, failed-job
  privacy, Mailpit/SMTP configuration.

The SP-001 closure explicitly left the **Identity module implementation** as the
next approved module and confirmed that authentication email delivery, OPEN-01
(user-initiated resend policy), N-08 (technical retries), and module ownership
boundaries remain intact.

**SP-002 is proposed** to implement the approved Identity module foundation
(SRS Sprint 1 — Verify-First registration lifecycle and core web authentication)
on top of the completed SP-001 foundations, and — if the Owner approves — to
continue with the approved Identity password/account lifecycle work (SRS Sprint 2).

This planning document is a draft. It does not implement, modify, or authorize any
code, schema, test, dependency, or configuration change.

## 3. Project Context and SP-001 Dependencies

### 3.1 Context facts established by SP-001 closure

| Area | Established state |
|---|---|
| Shared UI | Mandatory guest layout, `form-input`, `alert`; application layout and `page-header` deferred (U-29). |
| Audit | HMAC contract + column; correlation; fail-open; retention; holds; purge; reader; operations channel. |
| Notifications | Dispatcher contract, job, mailables, templates, retries, expiry, failure privacy, Mailpit/SMTP. |
| Auth state | Laravel `users` table exists with `name`, `email`, `password`; `MustVerifyEmail` unused/commented; `users.status` not implemented; `users.name` nullability open (U-03). |
| Sanctum | Installed; guard `web`; token expiration 30 days; SPA routes disabled; stateful defaults. |
| Sessions | Database session driver default; lifetime 120 minutes. |
| Routes | Only welcome, `/up`, `/api/v1/health`, API fallback exist. No authentication routes yet. |

### 3.2 SP-002 implementation dependencies on SP-001

1. **Shared UI → Identity screens.** SP-002 consumes the mandatory guest layout,
   `form-input`, and `alert` components for the approved Identity screens:
   login, registration, verification notice, forgot-password, reset-password.
2. **Audit → Identity failed-login and security events.** SP-002 consumes the
   public hasher contract and recorder contract; it must not import Audit
   internals and must not write audit rows itself.
3. **Notifications → Identity delivery decisions.** SP-002 consumes the
   `AuthenticationEmailDispatcher` contract and must not send mail directly.
4. **Correlation → Identity requests.** SP-002 inherits the global
   `AssignCorrelationId` middleware and context contract.

### 3.3 Constraints inherited from SP-001 decisions

- N-01 fail-open; N-02 HMAC; N-03 security retention 60 days; N-04 no delivery
  table; N-05 email-only MVP; N-06 holds; N-07 no future module events in SP-01;
  N-08 retries; N-09 Mailpit/SMTP; N-10 metadata; N-11 no Audit UI; N-12 correlation;
  N-13 failure logging; N-14 Shared UI minimum.
- D-11, D-12, D-13, D-14, D-15, D-16; C-05, C-06, C-07, C-08.
- U-22, U-24, U-25, U-26, U-28, U-31, U-32, U-33, U-35, U-38, U-39.

---

## 4. SP-002 Scope

### 4.1 Proposed scope (draft)

**Primary proposed scope — Identity module, Sprint 1 (Verify-First registration and
core web authentication):**

1. Authentication model and configuration integration (SRS Task 1.1).
2. Login validation (Task 1.2).
3. Login operation — credential verification, eligibility, session establishment,
   session regeneration (Task 1.3).
4. Logout (Task 1.4).
5. Protected web route wiring and guest-only access (Task 1.5).
6. Verify-First registration stages (Task 1.6).
7. Login and registration interfaces using Shared UI (Task 1.7).
8. Authentication and registration tests (Task 1.8).

**Secondary proposed scope — Identity module, Sprint 2 (password management and
account lifecycle), only if separately approved:**

- Approved MVP password policy (Task 2.1).
- Password change with current-password requirement and session/PAT revocation
  (Task 2.2).
- Password reset configuration and request/reset operations with `active`-account
  eligibility (Tasks 2.3–2.5).
- Account eligibility/status event integration contract (Task 2.6).

### 4.2 Explicit exclusions proposed for SP-002

- AccessControl / RBAC implementation (AccessControl owns RBAC; C-09).
- UserManagement implementation (UserManagement owns `users.status` writes; C-06).
- Clinical, medication, analytics, or AI modules.
- In-app notification persistence or read/unread state (N-05).
- Audit UI or export.
- MySQL parity testing (U-36).

---

## 5. Goals and Non-Goals

### 5.1 Goals

- Establish the approved Verify-First registration lifecycle end to end within the
  limits of the approved MVP.
- Establish secure session-based web authentication (login, logout, protected
  routes, guest access).
- Emit Identity authentication security events through the Audit contract with
  failed-login HMAC pseudonymization.
- Deliver authentication emails exclusively through the Notifications dispatcher.
- Keep all module boundaries intact.

### 5.2 Non-goals

- No new database tables beyond what an approved Verify-First pending-state design
  requires (see Open Questions).
- No UserManagement responsibilities (profile management, status writes).
- No AccessControl responsibilities.
- No production operations, Mailpit runtime validation, or MySQL runs.

---

## 6. Requirements Traceability

| SRS / SP-001 requirement | Consumed by SP-002 (proposed) | SP-001 status |
|---|---|---|
| FR-ID-00x / approved Identity requirements (SRS §2–§21) | Implemented in proposed SP-002 tasks | Approved; not implemented |
| N-01 fail-open audit persistence | Failed-login event write path | Implemented |
| N-02 HMAC failed-login identity | Login failed event emission | Implemented (foundational) |
| N-03 security retention | Failed-login event retention | Implemented (foundational) |
| N-08 technical retries | Authentication email delivery | Implemented (foundational) |
| N-12 correlation IDs | Login/registration event correlation | Implemented (foundational) |
| N-14 Shared UI minimum | Identity screens consume guest layout/components | Implemented (foundational) |
| U-22, U-24, U-25, U-26, U-28, U-31, U-32, U-33, U-35, U-38, U-39 | Planning inputs | Owner decisions |

---

## 7. Architecture and Module Boundaries

### 7.1 Proposed module structure

- `app/Modules/Identity/...` (new module owning authentication use cases).
- Shared UI remains the only presentation provider for the mandatory guest assets.
- Audit remains storage/retrieval owner.
- Notifications remains delivery owner.
- UserManagement remains status writer (future).

### 7.2 Proposed boundaries

- Identity may depend on: Audit contracts (`AttemptedIdentityHasher`,
  `AuditRecorder`, `AuditReader` as needed), Notifications contract
  (`AuthenticationEmailDispatcher`), Shared UI anonymous components, Correlation
  context.
- Identity must not depend on Audit implementations or internal services.
- Identity must not send mail directly; it calls the dispatcher contract.
- Identity must not write `users.status`; UserManagement owns that write.

### 7.3 Overengineering guard

- SP-002 should reuse Laravel's authentication services where the approved design
  allows (e.g., session guard, password broker) and add only Identity-owned use
  cases, avoiding a bespoke auth stack.

---

## 8. Data Model and Database Changes

### 8.1 Existing state

- `users` table exists (`name`, `email`, `password`) — no `status` column yet;
  `users.name` nullability open (U-03); status ownership (C-06) deferred to
  UserManagement.

### 8.2 Proposed changes

- **Proposed:** pending-registration state storage for Verify-First. Mechanism not
  yet approved (DB table vs session). Requires Owner/architecture decision before
  implementation.

- **Not proposed in SP-002:** new audit schema, new notification tables (N-04/N-05).

### 8.3 Data integrity

- Verification token: hashed storage, single use, 10-minute expiry (D-14); token
  issuance/validation owned by Identity, transport by Notifications.
- Password hashing: bcrypt, min 8, max 72 bytes; password change/reset revoke
  sessions and PATs.
- Failed-login: HMAC only, no raw email in Audit.

---

## 9. Security and Authorization Design

- Login failed → compute HMAC of submitted identity via
  `App\Modules\Audit\Contracts\AttemptedIdentityHasher`; supply
  `attemptedIdentityHmac` on the Audit event; category `security`; correlation from
  context; metadata allowlist; fail-open recorder.
- No raw identity passed to `AuditRecorder`.
- Login success/logout/reset-request events: Identity-owned event semantics; Audit
  stores.
- Action URLs: Identity generates via Laravel trusted URL generation; Notifications
  validates against `APP_URL` origin.
- Password reset: eligibility limited to `active` accounts; generic public response;
  no account-existence disclosure.
- Session handling: regenerate session ID on login; logout invalidates session.
- Abuse: user-initiated resend policy (OPEN-01, 1–5 with cooldown; fifth not
  practically reachable within pending lifetime); technical retries (N-08) distinct
  and not counted as resends.

---

## 10. Integration Contracts

| Contract | Consumer in SP-002 | Producer in SP-001 | Status |
|---|---|---|---|
| `Audit\Contracts\AttemptedIdentityHasher` | Identity failed-login use case | Audit (implemented) | Existing |
| `Audit\Contracts\AuditRecorder` | Identity event emission | Audit (implemented) | Existing |
| `App\Modules\Notifications\Contracts\AuthenticationEmailDispatcher` | Identity delivery decisions | Notifications (implemented) | Existing |
| `App\Support\Observability\CorrelationContext` + middleware | Identity operations | SP-01 (implemented) | Existing |
| `app/Shared/UI` guest layout/components | Identity screens | SP-01 (implemented) | Existing |

---

## 11. Implementation Phases

| Phase | Content | Dependencies |
|---|---|---|
| Phase 1 | Task readiness: authentication model/config, guard/broker wiring review, repository gap checks (SRS 0.x/1.1–1.2) | SP-001 closed |
| Phase 2 | Login/logout/protected routes (SRS 1.3–1.5) | Phase 1 |
| Phase 3 | Verify-First registration lifecycle (SRS 1.6–1.8) | Phase 2 |
| Phase 4 (proposed only on Owner approval) | Password management and account lifecycle (SRS Sprint 2, Tasks 2.1–2.6) | Phase 3 |

---

## 12. Task Breakdown and Task IDs

Proposed SP-002 task set (draft IDs), aligned to SRS Sprint 1 Tasks 1.1–1.8:

| Task ID | Objective | Depends on |
|---|---|---|
| SP-002-01 | Confirm Identity model / auth config integration and repository readiness | SP-001 closure |
| SP-002-02 | Implement login validation | SP-002-01 |
| SP-002-03 | Implement login operation (verify, eligibility, session) | SP-002-02 |
| SP-002-04 | Implement logout and protected/guest routes | SP-002-03 |
| SP-002-05 | Implement Verify-First registration stages | SP-002-04 |
| SP-002-06 | Implement login/registration interfaces via Shared UI | SP-002-05 |
| SP-002-07 | Implement authentication and registration tests | SP-002-06 |
| SP-002-08 | (Proposed, separate authorization) Password management and account lifecycle — SRS Sprint 2 Tasks 2.1–2.6 |

---

## 13. Testing and Verification Strategy

- Unit tests for validation, policy, and use-case logic.
- Feature tests for login/logout/registration flows on SQLite.
- Integration tests for failed-login HMAC emission and authentication email dispatch.
- Security tests for token handling, action-URL trust, metadata, correlation.
- Regression: SP-001 suites must remain green (full suite currently 318 passed / 1797 assertions).
- MySQL verification: deferred (U-36); SP-002 must not be blocked on SQLite-only assumptions where behavior is intended to match.

---

## 14. Acceptance Criteria

Proposed SP-002 acceptance criteria (draft, pending Owner approval):

1. Verify-First registration works end to end within approved limits; no permanent user
   before verification + password setup.
2. Verification links expire after 10 minutes and cannot be reused; resend cooldowns
   enforced server-side; technical retries distinct from resends.
3. Valid users can authenticate; invalid credentials rejected; failed logins recorded
   via HMAC with no raw email in Audit.
4. Protected routes reject guests; logout invalidates session.

---

## 15. Risks and Mitigations

| Risk | Likelihood | Impact | Mitigation |
|---|---|---|---|
| Pending-registration state mechanism ambiguity | Medium | High | Owner decision before implementation |
| `users.status` column not yet present while eligibility requires it | High | High | Resolve ownership/U-03 before auth operations |
| Email copy pending owner review (U-34) | Medium | Medium | Keep draft; defer owner sign-off |
| MySQL deferral blocks integration parity claims | High | High | SQLite-only default; U-36 resolution required |

---

## 16. Open Questions and Owner Decisions

1. Is SP-002 definitively the **Identity module implementation** (SRS Sprint 1, with
   Sprint 2 proposed only on approval)?
2. Should SP-002 include Sprint 2 (password management/account lifecycle) tasks, or
   should they be deferred to a later sprint?
3. Pending-registration state storage mechanism (new table vs session) — proposal.
4. `users.status` strategy and lifecycle (C-06 ownership; U-03 for `users.name`).
5. Final Identity audit event-name catalog (plan lists future examples).
6. API authentication task decomposition (Sanctum installed; token issuance not yet
   implemented).
7. Owner approval of email copy/branding (U-34) before end-to-end email use.

## 17. Deferred Items

- MySQL parity (U-36).
- Email copy/branding (U-34).
- HMAC rotation (U-23).
- Non-security retention (U-28).
- Manual failed-job pruning (U-37).
- Manual operational checks.
- AccessControl, UserManagement, clinical/AI modules.

## 18. Dependencies and Prerequisites

- SP-001 foundations (closed).
- Owner decisions U-03, U-24, U-36, U-34, U-37, U-28, U-23.
- MySQL test database (U-36) for parity.

## 19. Definition of Ready

- Draft reviewed independently.
- Owner approval of scope, architecture, and tasks.
- Open Owner decisions resolved or explicitly deferred.

## 20. Definition of Done

- Approved SP-002 tasks implemented and tested per their acceptance criteria.
- SP-001 suites remain green.
- Documentation and final disposition updated.

## 21. Explicit Implementation Authorization Gate

- **Draft status:** Draft — Pending Independent Architecture Review and Owner Approval.
- **Implementation allowed:** **No.**
- Implementation may begin only after an Owner-approved task list, within an
  authorized sprint scope, and with all blocking decisions resolved.

---

**Final restriction:** This SP-002 planning document is a draft only. Preparing it does not authorize SP-002 implementation. Stop after this planning draft and wait for the Project Owner’s review and approval.
