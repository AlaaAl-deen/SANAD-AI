# SP-003 WP04 — Personal Profile Completion and Self-Service
## Requirements Analysis — Phase 1

| Field | Value |
|---|---|
| Work package | WP04 — Personal Profile Completion and Self-Service |
| Version | 1.4 |
| Status | Owner Accepted & Closed — WP04 Phase 1 Requirements Analysis. WP04 Phase 2 is also Owner Accepted & Closed; WP04 as a whole is not closed. |
| Prepared | 2026-11-16 |
| Classification key | OWNER APPROVED / DOCUMENTED / INFERRED / OPEN ENGINEERING DETAIL / RESOLVED CONFLICT |
| Dependency status | WP05 is Owner Accepted & Closed; its contract remains required where WP04 uses initial-role selection |

This document analyzes the approved baseline and repository state and records the five owner-approved WP04 Phase 1 decisions D-109 through D-113. These decisions do not authorize WP04 detailed design or implementation. Open engineering details remain open and are not owner decisions.

### Revision History

| Version | Date | Description |
|---|---|---|
| 1.0 | 2026-11-16 | Initial WP04 Phase 1 requirements analysis. |
| 1.1 | 2026-11-16 | Reconciled approved WP04 decisions D-109 through D-113 and aligned requirement traceability; detailed design and implementation remain unauthorized. |
| 1.2 | 2026-11-17 | Recorded explicit Project Owner acceptance and formal closure of WP04 Phase 1; D-109 through D-113 remain unchanged. Phase 2 review remains separate. |
| 1.3 | 2026-11-17 | Updated current WP04 Phase 2 status to Owner Accepted & Closed; Phase 3 and implementation remain Not Started; D-109 through D-113 are unchanged. |
| 1.4 | 2026-11-17 | Recorded WP05 Owner Accepted & Closed and its MySQL-verification and transaction-boundary caveats; WP04 remains not started. |

## 1. Purpose and scope

WP04 will enable an authenticated account holder to view and maintain their own Personal Profile, complete required data, manage optional contact data, and be restricted from main application functionality while their profile is incomplete. It will persist the derived completion state and use the existing Audit integration for significant changes.

The analysis is limited to the owner self-service and completion responsibilities allocated to WP04. It does not design WP05 persistence, administrative profile access/phone deletion assigned to WP08, role-profile creation, account lifecycle, or any V2 feature. In particular, it does not propose a role-selection table or model, and it does not define application routes or endpoints.

## 2. Sources inspected

The following current repository documents were read. The first eight are the approved SP-003 baseline; the last two record decisions and completed WP03 evidence.

| Source | Version / relevant sections |
|---|---|
| `docs/SP-003/00-SP003-SCOPE.md` | Version 1.1; §§3–4, 6, 8 |
| `docs/SP-003/01-SP003-SRS.md` | Version 1.2; PFR, PCR, CMR, UC-001–003, AZR, ADR, §§8–14 |
| `docs/SP-003/02-SP003-ARCHITECTURE.md` | Version 1.1; module boundaries, contracts, completion enforcement |
| `docs/SP-003/03-SP003-DATA-MODEL.md` | Version 1.1; Personal Profile and phone schema, §§10.5–10.6, §§12.1–12.12 |
| `docs/SP-003/04-SP003-AUTHORIZATION-AND-PRIVACY.md` | Version 1.2; §§4, 7–10, 11, 13 |
| `docs/SP-003/05-SP003-INTEGRATION-CONTRACTS.md` | Version 1.2; §§5–7, 11–13 |
| `docs/SP-003/06-SP003-TEST-STRATEGY.md` | Version 1.2; §6 scenario matrix, §13–15 traceability |
| `docs/SP-003/07-SP003-IMPLEMENTATION-PLAN.md` | Version 1.2; §§2, 5–7, WP04, WP05, §§9, 15 |
| `docs/SP-003/08-SP003-DECISION-LOG.md` | Version 1.6; O-001–O-012, D-097–D-113, current package status |
| `docs/SP-003/11-SP003-WP03-IMPLEMENTATION-REPORT.md` | Version 1.1; implementation, event, idempotency, failure isolation, acceptance status |

Relevant implementation was inspected read-only: WP02 PersonalProfile and ProfilePhoneNumber models and migrations; WP03 `UserRegistrationCompleted`, `RegistrationService`, UserManagement event listener/provider, idempotent provisioning operation/repository, recovery command, and implementation report. The existing Audit contract, event DTO/category, Fail-Open decorator, metadata sanitizer, and `config/audit.php` allowlist were also inspected to assess integration compatibility.

No source documents outside this list were modified. The WP04 directory did not exist before this analysis; this is its first document.

## 3. Current architecture and implementation context

### 3.1 Module ownership

- **APPROVED:** Identity owns authentication, account credentials, sessions, account lifecycle, and `users.status`. The trusted authenticated account identifier is the owner-scope input. UserManagement must not query Identity private models/tables or write account state. Sources: SRS §2.3; Integration Contracts §5; Decision Log O-007/O-011.
- **APPROVED:** UserManagement owns Personal Profile data and profile-level authorization. AccessControl owns permission definitions/evaluation. Audit owns persistence and audit-history access. Care Network owns consent and caregiver relationships; clinical access belongs to clinical modules. Sources: SRS §2.3; Architecture module boundaries; Authorization §2; Integration Contracts §§5–7.
- **INFERRED:** For an account holder, the profile lookup should be scoped from trusted authentication context to the existing linked `personal_profiles.user_id`. A client-provided profile/user ID is only a resource selector and never proof of ownership. Nullable `user_id` supports accountless patient data in later work, not self-service access by an unlinked person.

### 3.2 WP02 data available to WP04

The actual WP02 migration creates `personal_profiles` with nullable `user_id`, `full_name VARCHAR(255) NULL`, `date_of_birth DATE NULL`, `gender VARCHAR(16) NULL`, `profile_completion_status VARCHAR(16) DEFAULT 'incomplete'`, `address TEXT NULL`, and non-null application-managed timestamps. `profile_phone_numbers` stores text in `phone_number VARCHAR(32) NOT NULL`, linked to a Personal Profile; uniqueness is `(personal_profile_id, phone_number)`. Both tables explicitly request InnoDB.

The models provide the PersonalProfile-to-phoneNumbers relation and date cast. WP02 has **not** created role-selection persistence; D-097 assigns `personal_profile_role_selections` to WP05. WP03 only creates the initial incomplete Personal Profile after registration and offers an idempotent recovery operation; the WP03 report confirms it does not implement completion, role selections, or profile editing.

### 3.3 Current package status

The Project Owner explicitly accepted and closed WP04 Phase 1 and Phase 2 on 2026-11-17. D-109 through D-113 remain owner-approved and unchanged. Phase 2 is accepted as sufficient for MVP implementation, not as a claim that every design detail is resolved; remaining refinements may be considered if implementation demonstrates a concrete need. Phase 3 and implementation have not started. WP05 is Owner Accepted & Closed; wherever its integration contract is required, WP04 must use the UserManagement-owned contract and preserve its transaction boundary. MySQL-specific schema and row-locking behavior remain unverified; SQLite results do not establish MySQL concurrency guarantees. WP04 closure does not authorize bypassing module ownership or integration dependencies.

## 4. Functional requirements

| ID / classification | Requirement and evidence |
|---|---|
| F-01 — **APPROVED** | An authenticated owner can retrieve their own Personal Profile; changing an identifier must not return another user's profile. SRS PFR-006; Authorization §4.1; AZR-001. |
| F-02 — **APPROVED** | An owner can edit permitted Personal Profile fields; significant changes are audited. SRS PFR-007, UC-002; Authorization §4.1. |
| F-03 — **APPROVED** | Completion requires valid full name, date of birth, gender and at least one initial role selection. Phone and address are optional. SRS PCR-001/002; BR-006/007. |
| F-04 — **APPROVED** | Status is only `incomplete` or `complete`; it represents profile completion, not account status or role-profile existence. Completion is recalculated after required data changes and returns to `incomplete` if a required condition fails; it may return to `complete` when conditions are restored. SRS PFR-009/PCR-004; Data Model O-008/§10.6. |
| F-05 — **OWNER APPROVED (D-111)** | Incomplete users may only log out, use the completion page, view/edit their own profile, and manage their own phones/address. Dashboard, healthcare, Care Network, and admin functions are blocked. Web denial redirects; API denial is 403 `PROFILE_INCOMPLETE`. Exact route mappings remain implementation detail. |
| F-06 — **OWNER APPROVED (D-110)** | Owner-only phone operations support add/view/direct update/delete; duplicate values are blocked within a profile and allowed across profiles. No OTP, advanced normalization, verification, primary flag, or label. |
| F-07 — **APPROVED** | One optional free-text address is supported; its absence does not affect completion. Photos and upload are excluded from MVP and deferred to V2. SRS CMR-002/003; Data Model O-003/O-005/O-012. |
| F-08 — **APPROVED** | A required-data change that makes the Personal Profile incomplete does not delete or alter Patient/Caregiver role profiles. Completion is independent from role-profile existence. SRS PCR-004; Data Model §10.6; Scope §4.1. |
| F-09 — **APPROVED** | Initial role selection is fixed after completion; it neither grants AccessControl permission nor creates a role profile. SRS PCR-005/AZR-005; Data Model O-001; Authorization §4.5. |
| F-10 — **DOCUMENTED** | The WP04 plan includes owner-scoped retrieval, required-field validation, completion calculation/persistence, owner-only updates, optional phone/address management, significant-change audit, incomplete-profile enforcement, and feature/authorization/audit testing. Implementation Plan WP04. |
| F-11 — **APPROVED / scope boundary** | Administrative profile search/view and the narrowly permitted administrative phone deletion are separate from owner self-service and assigned to WP08. WP04 must not add general administrative editing. Implementation Plan WP08; SRS CMR-004/AZR-004; Authorization §7. |

## 5. Data and validation requirements

### 5.1 Approved and documented field rules

- **Full name — APPROVED:** required to complete; may be null on the initial registration profile; storage maximum is 255 characters per D-102 (`VARCHAR(255)`). No second profile email field. Sources: SRS PFR-005/PFR-008/PCR-002; Decision Log D-102.
- **Date of birth — APPROVED/DOCUMENTED:** required for completion and stored as `DATE`. Exact bounds and localization are explicitly left as implementation details by Data Model §12.12 and Implementation Plan §2.2/WP04. No age threshold is approved here.
- **Gender — APPROVED:** required for completion; only `male` or `female`, held as VARCHAR without a DB enum/check requirement. Sources: Data Model O-002/D-100; SRS PCR-002.
- **Phone — APPROVED:** optional text, `VARCHAR(32)` in the existing schema; same-profile duplicate prevention; no advanced normalization, ownership validation, or OTP. Sources: Data Model O-004/D-099; WP02 migration.
- **Address — APPROVED/DOCUMENTED:** one optional free-text value, physically `TEXT`; not required for completion. O-003 leaves exact maximum/type selection as an implementation detail, and the current column is already `TEXT`.
- **Completion — APPROVED:** only `incomplete`/`complete`; derive from all required personal values and a valid initial role selection, not a role-profile row. Sources: Data Model O-008/D-100/§10.6; SRS PCR-001–004.

### 5.2 Engineering details still needing specification

These are not approved validation rules. They should be proposed in WP04 detailed design within the stated storage and business constraints:

1. Name trimming, whitespace-only rejection, Unicode character counting, and whether values are stored in their original or normalized form. The approved 255-character limit must be respected; it does not establish a broader legal-name policy.
2. DOB rule for future dates, supported calendar range, and locale/input conversion. No minimum age or other age eligibility rule is documented.
3. Address application-level size and whether blank/whitespace input is normalized to `NULL`; do not introduce a structured-address schema.
4. Phone outer-whitespace handling and duplicate comparison. Without approved normalization, differently formatted strings may remain distinct; do not silently add a country-code/normalization policy.
5. Whether incomplete submissions may explicitly clear required fields. Existing requirements contemplate required data being removed and status regressing; an implementation should distinguish an omitted field from an explicit clear.

## 6. Authorization and privacy

- **APPROVED:** resolve the actor from Identity's trusted session/API-authentication context; never trust submitted `user_id`, owner, or creator IDs. Enforce resource ownership server-side for every read and mutation. Sources: Integration Contracts §5; Authorization §§4.1/11/13; SRS AZR-001.
- **APPROVED:** web and API completion rules must be equivalent; identifier substitution cannot expose data; permission to view does not imply edit or clinical access. Sources: SRS AZR-001/002; Authorization §§2, 11, 13; Implementation Plan §9.2.
- **RESOLVED BY D-111:** the approved functional allowlist and web/API responses are specified. Exact route names, HTTP methods, and endpoint mappings remain for WP04 detailed design and are not invented here.
- **APPROVED:** ordinary administrators are read-only for profile data except the explicit permission-gated, audited phone deletion. That exception is WP08 work, not a general WP04 write path. Sources: SRS CMR-004/AZR-004; Authorization §§7.2–7.3; O-009.
- **APPROVED:** no profile photos/uploads in MVP (SRS CMR-003; Data Model O-005/O-012). Responses and logs should minimize personal data; do not return internals, SQL, or protected values (Authorization §9.5/§11.6).

## 7. Audit requirements

### 7.1 Established contract

- **APPROVED:** significant personal-data changes use the existing `AuditRecorder` contract, with the Audit module retaining audit storage/history ownership. Audit persistence follows the existing Fail-Open decorator; WP04 must not create a parallel log store. Sources: SRS ADR-001/003; Decision Log O-010; Integration Contracts §7.
- **OWNER APPROVED (D-112):** MVP records need actor, action, affected resource, and timestamp only. Old/new values, per-field details, Before/After values, and advanced metadata are excluded. Administrative phone deletion is audited without retaining the phone value.
- **DOCUMENTED:** significant changes include at least important Personal Profile field changes. Whether owner phone add/update/remove and completion-state transitions are individually “significant” is not enumerated exhaustively. Do not omit a requirement already specified by the SRS; finalize mapping before tests.

### 7.2 Contract compatibility finding

The current Audit implementation accepts an `AuditEvent` with a validated event-type string, `AuditCategory`, actor, optional subject type/ID pair, UTC `DateTimeImmutable`, and metadata. `AuditCategory` currently offers `security`, `medical`, `operational`, and `general`. `MetadataSanitizer` drops unknown and non-scalar metadata. `config/audit.php` currently allowlists only `component`, `reason_code`, `status_from`, `status_to`, `auth_method`, `template`, `delivery_attempt`, `error_class`, `duration_ms`, `request_method`, `request_path`, `queue`, `hold_id`, and `retention_days`.

The inspected Audit implementation exposes the existing AuditRecorder/Fail-Open path and event fields for actor, action/event type, affected subject/resource, and occurrence time; the approved MVP tuple therefore appears representable without field-value metadata. No compatibility gap was identified in this read-only review. WP04 detailed design must verify the concrete mapping against the contract; if a required fact is unavailable, document the gap for review. Do not invent new event schemas or metadata keys, include raw PII, or change Audit implementation. (D-112.)

## 8. State, update, and consistency requirements

- **DOCUMENTED / INFERRED:** UC-002 says the user changes “one or more fields,” which supports sparse/partial update semantics. The HTTP/API method and omitted-vs-null representation are not fixed. Recommended design convention (not approved): omitted fields preserve current values; explicit nullable clear is a deliberate mutation; required-field clearing is accepted only with a resulting `incomplete` state and gate.
- **APPROVED:** when any required condition fails, set `incomplete`; only set `complete` if all required personal data and valid initial role selection are present; preserve existing role profiles through regression. Sources: SRS PCR-002/004; Data Model §10.6.
- **INFERRED:** profile field persistence and recomputed completion status must be one atomic operation. Otherwise a saved field set could disagree with the stored completion status. A WP05 role-selection read used in the same decision must observe the consistent committed selection state.
- **ENGINEERING RECOMMENDATION (not an owner decision):** perform the owner-scoped update and completion recomputation in one DB transaction; lock/re-read the Personal Profile row before applying a sparse update, and evaluate role selection through WP05's same-database contract. This serializes concurrent updates without a new schema/version column. Agree conflict behavior (serialized latest submitted patch versus stale-write rejection) in design; do not add an optimistic-lock column without approval.
- **APPROVED:** optional phone/address deletion does not change role-profile records. Removing phone data cannot make a profile incomplete because phone is optional; address is also optional.
- **WP05 coordination:** WP04 must not write or mutate role selections after completion. Required role state remains part of the completion predicate even if completion regresses due to another required field becoming invalid.

## 9. WP05 hard dependency analysis

### What WP04 requires from WP05

1. A persisted initial selection of Patient and/or Caregiver for a Personal Profile; at least one selection is required before completion (SRS PCR-001).
2. A way to determine, through a stable UserManagement-owned contract, whether the profile has a valid initial selection when computing completion.
3. A way for the completion UI/application operation to submit the initial choice through the approved WP05 operation, with validation and persistence under WP05 ownership.
4. The rule that selection is immutable after completion, does not grant AccessControl permissions, and does not create Patient/Caregiver Profile rows (O-001; SRS PCR-005).

### Interface and ordering recommendation

WP04 can define its completion calculator against a **contract boundary** without knowing the WP05 physical schema. The WP05 planning package should publish and obtain approval for the selection values/validation and a UserManagement-owned application contract that can persist the initial choice and report whether a valid selection exists. The exact contract name, method signatures, table columns, model, and enum are intentionally not prescribed here. WP04 should not query a guessed table or create a parallel role representation.

The Implementation Plan §5 and Dependency Graph explicitly make WP05 a predecessor of WP04 (`WP05 → WP04`). WP03 is also a WP04 predecessor and is Owner Accepted & Closed. WP05 is Owner Accepted & Closed, so that package dependency is satisfied. WP04 remains not started and requires its own authorization; it must use the accepted UserManagement contract without assuming WP05 internals and preserve the documented transaction boundary. MySQL-specific row-locking behavior remains unverified.

## 10. Testing and acceptance requirements

No tests were written or run for this analysis. Future WP04 verification should cover at least:

1. Owner retrieves and edits own profile; no linked profile behavior is safe and does not create a profile implicitly.
2. Cross-user identifier substitution, spoofed owner IDs, unauthenticated access, and inconsistent web/API authorization are denied without data leakage.
3. Required-field valid/missing/invalid cases; values at field limits; optional phone/address absent while completion succeeds; missing role selection prevents completion.
4. Incomplete → complete, complete → incomplete after a required value is cleared/invalidated, and restoration → complete; status remains distinct from `users.status`.
5. Existing role-profile rows remain unchanged when completion regresses or optional values are removed.
6. Phone add/view/direct update/delete; owner-only authorization; same-profile duplicate rejection; cross-profile duplicate acceptance; zero numbers allowed; and storage-boundary handling.
7. Address set/change/clear without affecting completion.
8. Audit contract tests for actor, action, affected resource, timestamp, no old/new values or advanced metadata, and Fail-Open behavior.
9. Incomplete web/API gate tests for every approved allowed operation and blocked function; verify web redirect to completion page and API 403 `PROFILE_INCOMPLETE`. Exact route/method mappings come from approved detailed design.
10. WP05 integration through its approved contract: accepted initial roles satisfy the role predicate; empty/invalid selections do not; post-completion role changes are denied.
11. Atomicity on persistence/audit failures, simultaneous owner updates, and consistent completion calculation against committed WP05 role state.
12. Regression: Identity account lifecycle, WP03 event/recovery behavior, access-control contracts, Audit contracts, and existing routes remain unchanged.

Acceptance should require the approved WP05 contract integration, implementation of the approved allowlist and responses, privacy-minimized audit mapping through the existing contract, owner-scope negative tests, full web/API gate coverage, and completion regression tests in addition to the WP04 plan criteria.

## 11. Requirements traceability matrix

| Requirement | Source | Classification | Analysis / acceptance evidence |
|---|---|---|---|
| Owner view/edit | SRS PFR-006/007, UC-002; Authorization §4.1; Integration §5 | APPROVED | Owner query uses trusted actor; cross-user denial. |
| Required completion data | SRS PCR-001/002; BR-006; Data Model O-001/O-002/O-008 | APPROVED | Full name, DOB, gender, initial role(s); valid values; no role-profile inference. |
| Completion gate | SRS PCR-003; Authorization §4.2; tests PP-016–020 | OWNER APPROVED (D-111) | Approved functions and responses are fixed; exact endpoint mapping is design detail. |
| Recalculate/regress state | SRS PCR-004; Data Model §10.6 | APPROVED | Missing/invalid required value causes incomplete; role profiles preserved. |
| Optional phone collection | Scope §4.1; SRS CMR-001/UC-003; Data Model O-004/D-099 | OWNER APPROVED (D-110) | Add/view/direct update/delete; owner-only; same-profile uniqueness. |
| Optional address | SRS CMR-002; Data Model O-003; WP02 migration | APPROVED | One free-text value; no completion dependency; input cap is engineering detail. |
| Gender | Data Model O-002/D-100; SRS PCR-002 | APPROVED | Only `male`/`female`. |
| Full-name maximum | Decision Log D-102; WP02 migration | APPROVED | `VARCHAR(255)` / maximum 255 characters. |
| Account/module boundary | SRS §2.3; Integration §5; WP03 report | APPROVED | Identity owns account/status; UserManagement uses trusted context and own profile model. |
| Audit changes | SRS ADR-001/002; Decision Log O-010; Integration §7 | OWNER APPROVED (D-112) | Actor/action/resource/time only; no values. Existing AuditRecorder/Fail-Open; no gap identified in inspected contract, verify concrete mapping in detailed design. |
| Initial role persistence | SRS PCR-001/005; Data Model O-001; Plan WP05/WP04 graph | OWNER APPROVED; hard dependency (D-113) | WP05 provides and approves stable UserManagement contract before WP04 implementation; WP04 cannot access WP05 internals. |
| Photos | SRS CMR-003; Data Model O-005/O-012 | APPROVED V2 deferral | No MVP fields, upload, storage, or access. |

## 12. Approved and documented decisions

### Approved

- Owner-only Personal Profile self-service; server-side enforcement (SRS PFR-006/007; AZR-001).
- Completion requires valid personal fields and at least one initial role; optional phone/address; gender limited to `male`/`female` (PCR/CMR; O-001–O-004).
- Completion is separate from account/profile lifecycle and uses only `incomplete`/`complete`; completion recalculation is not lifecycle behavior (O-008; D-100; D-109).
- D-102: full name maximum 255 characters.
- O-009: AccessControl permission identifiers for administrative access; self-service remains owner scoped.
- O-010: existing AuditRecorder/Fail-Open contract; no duplicate audit storage.
- O-011 and WP03: registration-time creation is already implemented and accepted; WP04 starts from that incomplete profile and does not change Identity or WP03.
- Profile photos are deferred to V2 (O-005/O-012).
- WP05 is the hard predecessor for WP04 and owns the contract required for completion-role validity (D-113; Implementation Plan dependency graph).

### Documented but not owner-decided implementation choices

- DOB bounds/localization, address size/type beyond its current `TEXT` storage, indexes/collation, and selected validation mechanics are described as implementation details (Data Model §12.12; Plan §2.2). They still need a reviewed WP04 detailed-design decision within the approved envelope.
- Update protocol's HTTP/transport and omitted-versus-null semantics remain unselected.
- The approved simple audit tuple appears supported by the inspected contract; detailed event mapping is an engineering verification for WP04 detailed design, not a pending owner decision.

## 13. Inferences

1. A partial-update application operation is the closest reading of UC-002 (“one or more fields”); omitted fields should not be cleared accidentally. This is an inference, not an approved HTTP/API method.
2. Completion status and the field change that causes it must commit atomically to avoid inconsistent state.
3. A duplicate phone check must be scoped to `personal_profile_id`; global uniqueness would contradict O-004/D-099.
4. A self-service user cannot access an accountless `PersonalProfile` merely by guessing its internal ID.
5. WP04 must not alter Identity account state, AccessControl role/permission assignment, Audit storage, role-profile records, or Care Network/clinical data.

## 14. Owner-approved decision register

WP04-D01 through WP04-D05 are resolved and recorded as owner-approved Decision Log entries D-109 through D-113. The approvals settle the requirements conflicts stated below; they do not settle all implementation details or authorize detailed design or implementation.

### WP04-D01 — Completion status versus profile lifecycle — APPROVED (D-109)

- **Approved outcome:** `profile_completion_status` is only the Personal Profile data-completion indicator, with `incomplete` and `complete`. It may transition as required-data validity changes. This is not account status, Personal Profile lifecycle, or Patient/Caregiver Profile lifecycle behavior. No new lifecycle states or transitions are introduced.
- **Pre-reconciliation evidence:** Scope §8 previously said “No profile lifecycle status transitions” without distinguishing completion status; SRS PCR-004 and Data Model §10.6 require `complete`/`incomplete` transitions. Scope §8 now contains the D-109 clarification.
- **Approval:** Project Owner, 2026-11-16; see Decision Log D-109.

### WP04-D02 — Owner phone-number update support — APPROVED (D-110)

- **Approved outcome:** An owner can add, view, directly update, and delete their own phone numbers. Duplicates are rejected within the same profile and allowed across profiles; operations are owner-only. No advanced normalization, OTP/verification, primary flag, or label is introduced.
- **Pre-reconciliation evidence:** Scope/Authorization/Plan referenced update while the SRS use case/tests did not. The SRS and Test Strategy now explicitly cover direct update.
- **Approval:** Project Owner, 2026-11-16; see Decision Log D-110.

### WP04-D03 — Incomplete-profile explicit allowlist — APPROVED (D-111)

- **Approved outcome:** Allow logout, completion page, own Personal Profile view/edit, and own phone/address management. Block dashboard, healthcare, Care Network management, and administrative functions. Blocked web requests redirect to the completion page; blocked API requests return 403 `PROFILE_INCOMPLETE`.
- **Evidence:** The pre-reconciliation baseline used generic route wording. D-111 now defines the functional allowlist and interface responses; only exact route/method mappings remain open.
- **Implementation detail:** Exact route names, HTTP methods, and endpoint mappings remain for WP04 detailed design; do not invent names or expand the approved allowlist.
- **Approval:** Project Owner, 2026-11-16; see Decision Log D-111.

### WP04-D04 — Simplified MVP audit policy — APPROVED (D-112)

- **Approved outcome:** MVP audit captures actor identity, operation/action type, affected Personal Profile/resource, and timestamp only. It does not require/store old/new personal-data values, per-field detail, Before/After values, or advanced metadata. Continue using the existing Audit contract and Fail-Open behavior; do not add a parallel subsystem. Any missing basic contract capability is a compatibility gap for review.
- **Evidence:** D-112 reconciles broader legacy descriptions for WP04 MVP. The inspected contract exposes basic actor/action/resource/time concepts; profile-value metadata is not required. Verify the concrete mapping during authorized detailed design.
- **Approval:** Project Owner, 2026-11-16; see Decision Log D-112.

### WP04-D05 — WP05 role-selection integration contract — APPROVED (D-113)

- **Approved outcome:** WP05 owns initial role-selection persistence/management and must provide a UserManagement-owned application contract for WP04's completion validity predicate. WP04 must not access WP05 tables/internal models, duplicate the representation, or implement role persistence.
- **Evidence:** SRS PCR-001/005; Data Model O-001; Implementation Plan WP05 precondition and dependency graph (`WP05 → WP04`). WP05 is Owner Accepted & Closed; MySQL-specific schema and row-locking behavior remain unverified.
- **Implementation detail and dependency:** The UserManagement-owned `InitialRoleSelectionContract` is available and Owner Accepted & Closed. WP04 consumers must preserve its documented transaction boundary; WP04 remains not started and requires separate authorization (`WP05 → WP04`).
- **Approval:** Project Owner, 2026-11-16; see Decision Log D-113.

## 15. Conflicts and documentation gaps

1. **RESOLVED — completion/lifecycle wording:** Scope §8.9 now distinguishes Personal Profile completion recalculation from lifecycle behavior (D-109).
2. **RESOLVED — phone update:** the SRS and test strategy now include direct owner phone update, matching Scope, Authorization, and Plan (D-110).
3. **RESOLVED — incomplete-profile policy:** allowlisted functions and web/API denial behavior are explicit; exact route/method mapping remains implementation design (D-111).
4. **RESOLVED — audit data minimization:** MVP audit is limited to actor, action, affected resource, and timestamp; no old/new values or advanced metadata (D-112).
5. **RESOLVED — WP05 dependency:** WP05 is Owner Accepted & Closed and its UserManagement application contract is available; WP04 remains contract-dependent wherever initial-role selection is used, without access to internals (D-113).
6. **OPEN ENGINEERING VERIFICATION:** WP04 detailed design must verify the existing Audit contract supports the four required audit facts. If not, document a compatibility gap and escalate; do not extend the Audit implementation in this task.
7. **OPEN ENGINEERING DETAILS:** DOB bounds/localization, exact route/method/endpoint mapping, validation mechanics, partial-update/null semantics, and handling of contract unavailable/error outcomes remain for their authorized design/planning phases. MySQL-specific schema and row-locking behavior remain unverified; WP04 consumers must preserve the contract transaction boundary.

No source/requirement conflict changes Identity, WP03, or the approved owner decisions. These gaps are reported, not corrected by this task.

## 16. Recommended next planning phase

1. WP04 Phase 1 requirements analysis and D-109 through D-113 are Owner Accepted & Closed as of 2026-11-17. WP04 Phase 2 is separately Owner Accepted & Closed; neither status alone authorizes implementation.
2. WP05 is Owner Accepted & Closed. Where required, WP04 must consume the UserManagement-owned contract and preserve its documented transaction boundary; MySQL-specific locking behavior remains unverified. Preserve the `WP05 → WP04` dependency, and do not begin WP04 without its own authorization.
3. WP04 Phase 2 detailed design is Owner Accepted & Closed. Its documented unresolved details remain deferred; WP04 Phase 3 requires separate authorization and must preserve the approved allowlist and module boundaries.
4. Keep unresolved engineering details explicitly open; submit detailed design for review. Implementation requires separate explicit authorization.

## 17. Authorization and execution statement

This is requirements analysis and decision documentation only. The Project Owner formally accepted and closed Phases 1 and 2 on 2026-11-17. No application code, models, migrations, routes, configuration, or tests were created or modified. No tests or database commands were run, and no database/schema/data changes were made. No Git staging, commit, or push was performed. Phase 3 and WP04 implementation have not started. WP05 is Owner Accepted & Closed and remains a required contract dependency wherever its integration applies; its MySQL-specific schema and row-locking behavior remain unverified. WP04 consumers must preserve the documented transaction boundary. The five recorded owner decisions are approved; remaining engineering details are deferred and do not constitute new owner decisions.
