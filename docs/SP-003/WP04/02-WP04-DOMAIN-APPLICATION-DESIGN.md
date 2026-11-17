# SP-003 WP04 — Personal Profile Completion and Self-Service
## Phase 2: Domain & Application Design

| Document Control | Value |
|---|---|
| Document ID | SANAD-SP003-WP04-DOMAIN-APPLICATION-DESIGN |
| Version | 1.4 |
| Status | Owner Accepted & Closed — WP04 Phase 2; remaining design details are documented as deferred implementation-stage considerations |
| Work package | WP04 — Personal Profile Completion and Self-Service |
| Prepared | 2026-11-17 |
| Classification | APPROVED / EXISTING / PROPOSED / UNRESOLVED / DEPENDENCY |

### Revision History

| Version | Date | Description |
|---|---|---|
| 1.0 | 2026-11-17 | Initial Phase 2 domain and application design draft; no implementation authority. |
| 1.1 | 2026-11-17 | Revised WP05 transaction-boundary analysis, audit-operation matrix, missing-profile behavior, and partial-update/null semantics. Phase 2 remains pending owner review. |
| 1.2 | 2026-11-17 | Reconciled WP05-unavailable flow alternatives, documented WP04/WP05 coordination ownership and open contract questions, and added exact SRS audit traceability. All design questions remain unresolved pending owner review. |
| 1.3 | 2026-11-17 | Recorded Project Owner acceptance and closure of WP04 Phase 2. The design is accepted as sufficient for MVP; unresolved matters remain deferred, with refinements permitted if implementation demonstrates a concrete need. |
| 1.4 | 2026-11-17 | Reconciled WP05 Owner Accepted & Closed status and recorded the accepted contract's transaction boundary and unverified MySQL caveat; WP04 remains not started. |

> **Phase status:** WP04 Phase 1 — Owner Accepted & Closed. WP04 Phase 2 — Owner Accepted & Closed by Project Owner on 2026-11-17; accepted as sufficient for MVP implementation, not as a claim that every detail is resolved. Deferred refinements may be considered when implementation demonstrates a concrete need. WP04 Phase 3 — Not Started. WP04 Implementation — Not Started. WP05 — Owner Accepted & Closed; its UserManagement-owned contract remains a prerequisite wherever that integration is required. MySQL-specific schema and row-locking behavior remain unverified; SQLite results do not establish MySQL concurrency guarantees. WP04 consumers must preserve the contract's documented transaction boundary. WP04 still requires its own authorization, and closure does not authorize bypassing module ownership or integration dependencies.

## 1. Purpose and scope

This document translates the approved WP04 requirements into a proposed domain and application design for Personal Profile self-service, completion calculation, phone/address management, owner scoping, and incomplete-profile restrictions. It is a design proposal, not an implementation instruction.

WP05 is Owner Accepted & Closed. WP04 may depend only on the UserManagement-owned `InitialRoleSelectionContract`; WP04 must preserve its documented transaction boundary and must not access WP05 persistence internals. MySQL-specific schema and row-locking behavior remain unverified. Actual route names and endpoint mappings belong to the later WP04 Web/API & Authorization Design phase. WP04 remains not started and requires separate authorization.

This phase does not design or implement routes, controllers, requests, middleware, views, UI, migrations, database objects, WP05 persistence, role profiles, administrative work assigned to WP08, or V2 features.

## 2. Sources and traceability baseline

The following current repository documents were inspected:

| Source | Version / use |
|---|---|
| `00-SP003-SCOPE.md` | 1.1 — scope, ownership, exclusions, completion/lifecycle distinction |
| `01-SP003-SRS.md` | 1.2 — PFR, PCR, CMR, use cases, audit, errors, acceptance |
| `02-SP003-ARCHITECTURE.md` | 1.1 — modular boundaries, domain/application responsibilities, transaction and audit principles |
| `03-SP003-DATA-MODEL.md` | 1.1 — Personal Profile and phone schema, role selection assigned to WP05 |
| `04-SP003-AUTHORIZATION-AND-PRIVACY.md` | 1.2 — owner scope, incomplete-profile allowlist, privacy and audit |
| `05-SP003-INTEGRATION-CONTRACTS.md` | 1.2 — Identity, WP05, and Audit contracts |
| `06-SP003-TEST-STRATEGY.md` | 1.2 — WP04 behavioral and integration coverage |
| `07-SP003-IMPLEMENTATION-PLAN.md` | 1.4 — WP04 scope and `WP05 → WP04` dependency/status |
| `08-SP003-DECISION-LOG.md` | 1.8 — O-001–O-012, D-097–D-113, and WP04 Phase 1/2 closure status |
| `WP04/01-WP04-REQUIREMENTS-ANALYSIS.md` | 1.3 — Phase 1 Owner Accepted & Closed; decisions and deferred engineering details |

The existing WP02/WP03 code inspected includes the PersonalProfile and ProfilePhoneNumber Eloquent models, both migrations, the `EnsurePersonalProfileForUser` operation and repository, registration listener/provider, registration event, Identity registration service, recovery command/logger, and Audit contract/DTO/recorder implementations. No implementation file was modified.

### Classification

- **APPROVED:** An owner-approved requirement or decision; fixed for this design.
- **EXISTING:** Behavior or structure verified in the repository.
- **PROPOSED:** A recommended design that still requires review and is not implementation authority.
- **UNRESOLVED:** An engineering or contract detail without sufficient approved evidence.
- **DEPENDENCY:** Work owned by WP05 or another package.

## 3. Binding owner decisions

| Decision | Binding design constraint |
|---|---|
| D-109 / WP04-D01 | Completion status has only `incomplete` and `complete`. Recalculation between them is not profile lifecycle behavior. No new lifecycle status/state is introduced. |
| D-110 / WP04-D02 | Owner-only phone add/view/direct update/delete; duplicates are blocked within one Personal Profile and allowed across profiles. No advanced normalization, verification/OTP, primary flag, or labels. |
| D-111 / WP04-D03 | Server-side allowlist: logout, completion page, own profile view/edit, own phone/address management. Dashboard, healthcare, Care Network, and admin functions are blocked. Blocked web requests redirect to completion; blocked APIs return 403 `PROFILE_INCOMPLETE`. Exact mappings are deferred. |
| D-112 / WP04-D04 | MVP audit facts: actor, action, affected resource, timestamp. No old/new values, detailed per-field history, Before/After values, or advanced metadata. Existing Audit contract and Fail-Open behavior only. |
| D-113 / WP04-D05 | WP05 owns initial role selections and provides the UserManagement application contract. WP04 must not access WP05 persistence internals. WP05 is a hard prerequisite for implementation. |

O-001 through O-012, D-097 through D-108, and the module ownership boundaries remain unchanged.

## 4. Existing architecture and implementation context

### 4.1 Existing UserManagement persistence

**EXISTING:** `PersonalProfile` is an Eloquent model under `App\Modules\UserManagement\Models`. It stores nullable `user_id`, nullable `full_name`, `date_of_birth`, `gender`, and `address`, plus `profile_completion_status`; it casts date of birth to a date and exposes a `phoneNumbers()` has-many relationship. `ProfilePhoneNumber` stores `personal_profile_id` and `phone_number` and belongs to the PersonalProfile. The models do not define a relationship to Identity's User model.

**EXISTING:** WP02 migrations create `personal_profiles` and `profile_phone_numbers` as InnoDB tables. `personal_profiles.user_id` is nullable/unique and references `users.id` with RESTRICT behavior. The phone table has a unique constraint on `(personal_profile_id, phone_number)` and a supporting profile index. Profile fields are nullable to support an initial incomplete profile. The schema declares non-null `created_at` and `updated_at`; Eloquent's default timestamp behavior manages these on normal model saves, and WP03 also explicitly supplies UTC timestamps when creating the registration profile.

**EXISTING:** The only current UserManagement application/repository operation is `EnsurePersonalProfileForUser` / `PersonalProfileRepository::ensureForUser`, used by WP03 for idempotent account provisioning. It is not a WP04 profile editing or completion service and should not be expanded into a catch-all use case without a cohesion reason.

**EXISTING:** WP03 creates the initial profile after Identity commits registration, and the recovery command safely re-invokes that provisioning operation. WP03 owns that registration/recovery responsibility; WP04 starts from the existing profile and must not create a replacement or alter Identity state.

### 4.2 Existing Audit contract

**EXISTING:** `AuditRecorder::record(AuditEvent): void` is synchronous. `AuditEvent` requires `eventType`, `AuditCategory`, actor type/ID, optional subject type/ID as a pair, and a `DateTimeImmutable` occurrence time. It normalizes the timestamp to UTC. Metadata, IP, user agent, and correlation ID are optional. `DatabaseAuditRecorder` inserts synchronously. The configured `FailOpenAuditRecorder` catches `Throwable` from the inner recorder and reports a minimized operational log; logging failure is swallowed. `AuditEvent` construction occurs before the recorder call and is not covered by that decorator.

**EXISTING / GAP:** The four D-112 facts can be represented by the existing DTO's actor fields, event type, subject fields, and `occurredAt`, with empty metadata. However, the DTO also requires an event type and category. The code validates event-type syntax and offers the categories `security`, `medical`, `operational`, and `general`, but the inspected approved documentation does not establish a WP04 event-type/category mapping. This is a required mapping decision, not a missing storage field. Do not choose values by inference.

### 4.3 Architecture implications

- **APPROVED:** UserManagement owns profile data and operations; Identity owns account authentication/lifecycle/status; AccessControl owns permissions; Audit owns audit persistence/history; Care Network and clinical data remain outside this module.
- **EXISTING:** The module uses `Domain`, `Application`, `Infrastructure`, and `Presentation` areas. Both web and API should invoke the same application behavior.
- **PROPOSED:** Keep the design inside the existing UserManagement module. Use Eloquent persistence internally and the existing AuditRecorder/WP05 contract at their published boundaries. Do not introduce another module, service, queue, outbox, or generic framework.

## 5. Domain responsibilities

| Responsibility | WP04 owns | Does not own / dependencies | Expected behavior |
|---|---|---|---|
| Personal Profile owner scope | Resolving a profile through trusted authenticated actor ID and `personal_profiles.user_id` | Identity credentials, sessions, User model internals, account lifecycle/status | A nullable/unlinked profile is never found through a guessed client identifier. |
| Required personal data | UserManagement validation of full name, date of birth, and gender for completion | Identity name/email/password; medical or clinical data | Missing/invalid required data means `incomplete`; exact validation bounds remain open where not specified. |
| Completion | Deriving and persisting only `incomplete`/`complete` | `users.status`; existence of Patient/Caregiver profiles; AccessControl permissions | Recalculate after required data changes and initial role selection; regression and restoration are allowed. |
| Initial role-selection predicate | Consume WP05's approved UserManagement contract result | WP05 tables/models/schema/persistence; AccessControl role grants | At least one valid initial selection is required; do not infer from role-profile rows. |
| Optional address | One free-text address on PersonalProfile; set/change/clear | Completion predicate; postal/geocoding standards not approved | Null/absence is allowed and does not affect completion. |
| Phone collection | Owner-scoped add/view/direct update/delete for profile phone children | Verification, OTP, global uniqueness, labels, primary number | Enforce same-profile uniqueness; allow cross-profile duplicates; rely on DB uniqueness for race safety. |
| Completion restriction | Decide whether the authenticated profile is incomplete and apply the approved functional allowlist | Route names, middleware wiring, healthcare/Care Network/admin policies | Enforce centrally on server side in the later transport design; web/API denial behavior differs only as approved. |
| Audit invocation | Identify approved profile actions and submit minimal facts through AuditRecorder | Audit storage/history, custom schema, new metadata | Fail Open for recorder persistence; event taxonomy remains unresolved. |

## 6. Domain model and proposed components

### 6.1 Entity sufficiency

**EXISTING:** `PersonalProfile` and `ProfilePhoneNumber` adequately represent the WP04-owned persisted concepts. The profile is the natural conceptual aggregate root for shared fields and its phone collection; the database FK and composite unique constraint already express the relevant relationships/invariant. No new table, column, model, or schema change is justified by WP04.

**PROPOSED:** Treat owner scoping and child mutation as operations through the PersonalProfile boundary. Do not return or mutate a phone row based only on its client-supplied ID; first constrain it through the actor-owned profile.

### 6.2 Minimal rule component

**PROPOSED:** Use one small, stateless completion rule/policy that takes the candidate required profile facts and the WP05 contract's boolean/assessment that at least one valid initial selection exists, then yields only `complete` or `incomplete`. It contains no database access, HTTP behavior, Identity model, or WP05 persistence knowledge. This is justified because the same predicate is needed by profile updates and initial completion and must not be duplicated between transports.

The evaluator should not be a new entity or a persistence repository. A value object for phone, address, full name, or profile status is not justified by the current MVP rules; existing scalar fields and validation are sufficient. Reconsider only if later approved invariants make those values more than validated strings/dates.

### 6.3 Application coordination

**PROPOSED:** Application operations coordinate trusted actor context, owner-scoped retrieval, validation, the completion rule, persistence transactions, WP05's contract when needed, and post-commit Audit. Domain rules stay independent of HTTP. Infrastructure adapts the current Eloquent models and external module contracts. The current `EnsurePersonalProfileForUser` remains dedicated to WP03 provisioning.

## 7. Completion predicate and state behavior

### 7.1 Predicate

Let `P` be the existing PersonalProfile and `R` be the authoritative WP05 contract result for a valid initial selection:

| Input | Required condition |
|---|---|
| Full name | Present and valid under approved limits, including the D-102 255-character maximum. Exact whitespace/normalization policy remains open. |
| Date of birth | Present and a valid date. Bounds, future-date handling, and age/localization rules remain open. |
| Gender | Present and exactly one approved value: `male` or `female`. |
| Initial role selection | WP05 confirms at least one valid persisted selection through its approved contract. |
| Phone numbers | Not an input to completion. |
| Address | Not an input to completion. |
| Patient/Caregiver Profile rows | Not an input to completion. |
| `users.status` | Not an input to completion and never written by UserManagement. |

**PROPOSED rule:** `complete` iff every required personal field is present/valid and `R` confirms at least one valid initial selection. Otherwise `incomplete`. An unavailable/ambiguous WP05 result is not the same as “no selection”; do not mark a profile complete from an unknown result.

### 7.2 Recalculation and transitions

- Initial WP03 provisioning remains `incomplete`.
- When a required field is explicitly cleared, persist null and `incomplete` together, preserving role-selection and role-profile rows. Reject invalid non-null input without changing stored data; if already-stored facts are found invalid during evaluation, calculate `incomplete`.
- When required personal fields are restored, mark `complete` only after WP05 confirms a valid persisted selection.
- Completion may move repeatedly between the two approved values. It never changes Identity account status and does not create/delete Patient or Caregiver profiles.
- Phone/address changes do not recalculate completion because they are optional.
- **Scenario A — required field explicitly cleared:** persist the requested clear and `incomplete` atomically within UserManagement. No positive WP05 result is needed to establish `incomplete`; do not delete role-selection or role-profile data.
- **Scenario B — valid candidate data, WP05 unavailable/unknown:** never mark `complete`. Whether to commit the candidate profile fields with `incomplete` or roll back the entire UserManagement update remains **PROPOSED / UNRESOLVED** and requires owner-approved policy informed by WP05 contract guarantees. Neither outcome is approved here.
- **Scenario C — WP05 confirms no valid initial selection:** the completion predicate is false; keep/set `incomplete`. Do not infer a selection from Patient/Caregiver Profile rows.
- **Scenario D — WP05 confirms a valid selection with an approved consistency guarantee:** the predicate may evaluate to `complete`, subject to the approved WP05 contract and the atomic UserManagement transaction. A positive but stale/unguaranteed result cannot establish completion.

### 7.3 Application-level partial-update and null semantics

These conceptual semantics apply independently of HTTP method or serialization:

| Patch meaning | Application behavior |
|---|---|
| Field omitted | Caller does not intend to change it. Preserve the current stored value. |
| Explicit null for nullable optional field (for example, address) | Treat as an intentional clear and persist null. |
| Explicit null for a required completion field (full name, DOB, or gender) | Treat as an intentional clear, not omission. Where the field is nullable in the existing schema, persist the clear and recalculate `incomplete` in the same UM transaction. Do not silently preserve the old value. |
| Invalid non-null supplied value | Reject validation and make no field/status change for that operation. If the evaluator encounters already-missing/invalid stored facts while recalculating, the result is `incomplete`. |
| Phone number data | Not part of the PersonalProfile patch. Add/update/delete only through their separate owner-scoped phone operations. |

This model permits completion regression for an explicit clear and restoration after valid data is supplied again. Whether empty strings are normalized to null and how requests express omission/null are transport concerns for Phase 3; no PATCH/PUT or JSON behavior is selected here.

### 7.4 Validation separation

Transport validation may reject malformed input early, but the application/domain boundary must still enforce invariants. Application validation verifies allowed gender, name storage maximum, a valid DOB, and phone storage/duplicate rules. Exact DOB bounds, full-name trimming, empty-string normalization, address input limit, and phone character/whitespace rules are not specified by owner decisions and remain unresolved; do not silently treat database column length as a complete business-validation policy.

## 8. Application operation catalogue

These are conceptual operations, not approved class or method names. Related operations may be grouped in implementation if authorization and transaction boundaries remain explicit.

| Operation | Purpose/input/output | Preconditions and authorization | Persistence/transaction | Audit and principal failures |
|---|---|---|---|---|
| Retrieve own profile | Input: trusted actor ID. Output: own profile fields and own phone collection as required by the consumer. | Authenticated actor; lookup is constrained by `user_id = actor ID`; client profile ID is never ownership proof. | Read-only query; no transaction ordinarily required. | No profile-change audit. Return a non-disclosing not-found/denial outcome if no linked profile exists. |
| Update own Personal Profile | Input: trusted actor ID and sparse patch for name, DOB, gender, and/or address; phone numbers are excluded. Output: current profile and completion result. | Existing linked profile; owner policy before mutation. Omitted field preserves its stored value. Explicit null is a clear request, not omission. | Short UM transaction saves the merged fields and status together. WP05 must be consulted outside a held UM lock/transaction unless its approved contract later proves a safe in-transaction guarantee. | SRS-required significant profile changes are audited after commit. Invalid non-null values are rejected; explicit required-field clears can persist and regress completion. |
| Complete profile / coordinate initial selection | Input: actor ID, required personal values, and initial choice submitted through WP05-owned behavior. Output: completion result. | Owner; profile exists; WP05 contract available; selection not changed after completion. | No final cross-module transaction order is approved. A WP05 validity result may be read before UM transaction only if WP05 guarantees it remains valid through completion; otherwise an approved consistency token/revalidation mechanism is needed. UM never assumes atomicity with WP05. | SRS-required significant profile changes are audited. WP05 owns selection audit coverage. Without reliable WP05 validity, do not mark complete. |
| Recalculate completion | Internal input: candidate profile facts plus WP05 validity result with defined freshness/unknown semantics. Output: one of the two allowed states. | Called by profile update/completion flow, not an independent client action. | Pure calculation; persist status with the field change in UM transaction. The source of WP05 result must satisfy an approved consistency strategy. | Standalone audit of derived status is unresolved; underlying field audit follows SRS requirements. |
| Retrieve own phone numbers | Input: trusted actor ID. Output: phone collection for linked owner profile. | Owner-scoped parent profile; no arbitrary child ID lookup. | Read-only relation/query. | No audit by default; reads are not listed as auditable changes. |
| Add phone | Input: actor ID and phone string. Output: created phone resource/result. | Owner profile exists; phone satisfies approved storage/business validation. | Insert child row; composite unique constraint is final duplicate-race defense. | SRS does not explicitly require self-service phone-add audit; operation coverage is unresolved. Same-profile duplicate is a safe conflict; unexpected DB errors remain failures. |
| Update phone directly | Input: actor ID, phone resource selector, replacement string. Output: updated phone/result. | Find target through the actor-owned profile; never trust a supplied profile/user ID. | Transaction with owner-scoped target lookup and row lock; update value. Unique constraint prevents collision with another phone on that profile. | SRS does not explicitly require self-service phone-update audit; operation coverage is unresolved. Duplicate conflict maps safely; foreign/unowned target is non-disclosing not-found/denial. |
| Delete phone | Input: actor ID and phone resource selector. Output: deletion result. | Target must belong to the actor's linked profile. Administrative deletion is WP08, not this operation. | Owner-scoped delete in a short transaction. | SRS does not explicitly require self-service phone-delete audit; operation coverage is unresolved. Do not include the deleted phone value in any audit. |
| Set/update/clear address | Input: actor ID and optional address value (`null` explicitly clears). Output: updated profile. | Owner profile exists; free-text rule and any eventual length limit applied. | Stored on PersonalProfile; may use the short UM profile transaction. Address does not change completion. | Address is not individually named by the SRS audit list; whether it qualifies as an important profile change is unresolved. No value is recorded. |

## 9. Ownership and authorization design

1. Identity establishes the authenticated principal. A trusted application boundary extracts only the scalar actor identifier; UserManagement does not import Identity's private `User` model or query account tables.
2. UserManagement retrieves the self-service profile using the actor ID against its own `personal_profiles.user_id` association. Client-supplied profile/user/owner IDs are ignored for owner resolution; a resource ID may select a phone only after scoping through the owned profile.
3. Nullable `personal_profiles.user_id` means an accountless profile is not self-service-accessible. A guessed ID cannot link it to an account or prove ownership.
4. Owner authorization is applied in the application operation and reinforced by a UserManagement policy at the eventual presentation boundary. Both web and API call the same operation and domain rules.
5. AccessControl permission checks are not a substitute for self-ownership; the approved incomplete-profile allowlist is an additional gate. Administrative access and phone deletion are separate WP08 behavior.
6. For an authenticated account whose linked PersonalProfile is missing, fail closed: WP04 does not assume provisioning succeeded, silently create a profile, automatically provision a replacement, or retry provisioning itself. WP04 may return a safe application-level profile-unavailable failure result. WP03 remains responsible for initial provisioning and its established idempotent recovery command (`usermanagement:ensure-personal-profile {user_id}`). Exact HTTP status, route behavior, UI message, and recovery UX remain for Phase 3.

No route middleware, route names, request shape, or endpoint path is designed here.

## 10. Phone and address rules

### 10.1 Phone operations

- **Add:** insert a phone child under the actor-owned PersonalProfile. No global phone uniqueness or verification is introduced.
- **View:** retrieve only children of that actor-owned profile.
- **Direct update:** resolve the phone row through the owned profile, then replace its value. Do not emulate update by deleting and recreating a row unless implementation constraints require it and this is reviewed; owner approval is for direct update behavior.
- **Delete:** delete only the selected child belonging to the actor-owned profile. This is distinct from the administrative WP08 deletion permission.
- **Duplicate:** the database unique key `(personal_profile_id, phone_number)` is authoritative under concurrent inserts/updates. Pre-checks may improve feedback but cannot replace catching the named unique violation. Map only that exact constraint violation to duplicate conflict; rethrow other query failures. Cross-profile duplicates remain valid.
- **Concurrency:** a row lock serializes competing updates to one phone row; the unique constraint resolves races where two rows in the same profile are changed to the same value. No optimistic-lock column is needed for the proposed baseline.
- **Normalization:** no country-code conversion, OTP, verification, primary flag, or label. Whether exact string comparison includes trimming and how MySQL collation treats case/characters is unresolved. Do not add normalization silently.

### 10.2 Address

Address is one optional free-text field on PersonalProfile. Set/change replaces its value; explicit null clears it; omission in a sparse update preserves it. It is never a completion prerequisite. The schema uses nullable `TEXT`, but the approved documents do not settle a user-input maximum or trimming rule; leave these as design questions rather than inventing a semantic limit.

## 11. Transaction and consistency strategy

### 11.1 Profile fields and completion status

**APPROVED architectural rule:** The UserManagement field update and its `profile_completion_status` value must commit atomically within UserManagement. This does not imply atomicity with WP05. The UserManagement transaction uses InnoDB, owner-scopes the PersonalProfile row, and saves the merged profile fields and derived status together; no client-supplied ID selects the owner.

**Cross-module call risk:** Calling WP05 while the UserManagement transaction is open and its PersonalProfile row is locked can extend the transaction/lock lifetime across module work, increase contention and deadlock/timeout exposure, couple WP04 to WP05 latency/failure, and conceal whether the contract opens or participates in a transaction. The Modular Monolith does not itself guarantee that the WP05 contract shares the connection or transaction. The current WP05 contract is not yet defined, so this design does not prescribe that sequence.

**Alternative A — Read WP05 before opening the UserManagement transaction (preferred only if its guarantee is approved):** This avoids holding a UserManagement lock during the cross-module call. It creates a time-of-check/time-of-use race: the role selection could change or become invalid between the positive WP05 read and the profile transaction committing `complete`. D-113 alone does not prove selection stability before completion. This alternative is safe only if WP05 guarantees that the accepted validity result remains stable through the completion write, or provides an approved conditional/versioned revalidation mechanism that UserManagement can use without accessing WP05 internals.

**Alternative B — Call WP05 while the UserManagement transaction/row lock is held:** This narrows the visible time gap but incurs the lock-lifetime and hidden transaction risks above. It still does not create cross-module atomicity unless WP05 explicitly guarantees shared transaction participation; no such guarantee exists. Do not use this as the presumed solution.

**Alternative C — WP05-owned consistency handshake:** WP05 planning may determine that a stable selection guarantee, version/token revalidation, or another WP05-owned mechanism is technically necessary. Such a mechanism must be specified and approved by WP05 without WP04 knowing its storage schema. It is an option for WP05 planning, not a design decision or new WP04 requirement approved here.

**UNRESOLVED / IMPLEMENTATION BLOCKER:** WP05 must define a reliable validity read; stable/immutable selection behavior across validation and completion (or a necessary consistency/versioning mechanism); distinct valid, invalid, unavailable, and failure outcomes; failure semantics; and any required retry/idempotency behavior. Until then, no WP04 sequence can safely turn a positive selection read into `complete`. An unknown/unavailable result must never be treated as valid or simply as “no selection.”

If required personal fields are explicitly cleared or otherwise fail the completion predicate, UserManagement can derive `incomplete` without a positive WP05 result; it must not delete role-selection data or role-profile rows. A request changing only optional address data requires no completion recalculation or WP05 call.

### 11.2 Concurrent updates and retries

The proposed locking read serializes profile patches. With sparse-update semantics, concurrent updates to different fields re-read and preserve each other's committed fields; two updates to the same field resolve by commit/lock order, with the later applied patch winning. Stale-write rejection is not required by an approved decision and no version column is proposed. Deadlock/lock-timeout failures should be surfaced as safe retryable operation failures; retries must not repeat WP05 writes or audit side effects inside a retried database closure.

### 11.3 Phone transactions and database constraints

Phone add/update/delete uses a short transaction scoped to the actor-owned profile. MySQL InnoDB's unique composite index, not a prior application query, resolves concurrent duplicate races. Catch and classify only the named phone composite unique constraint; an FK failure, connection failure, or unrelated unique violation must not be mislabeled as duplicate phone input. Existing WP02 repository code demonstrates narrow driver/constraint classification for its own provisioning constraints; phone handling should follow the same principle without reusing the unrelated provisioning repository as a catch-all.

### 11.4 Audit timing and failure

**PROPOSED:** Record the AuditEvent synchronously after the profile transaction has committed. The current FailOpenAuditRecorder then ensures a persistence failure does not roll back or make the already-committed profile mutation appear unsuccessful. This avoids coupling profile correctness to audit-table availability and avoids executing the audit insert inside a retriable profile transaction.

This is not atomic or durable delivery: process termination between business commit and the Audit call can leave a committed change without an audit row. An outbox/queue is explicitly outside the approved MVP design and must not be introduced here. The Audit contract is synchronous; its Fail-Open decorator catches failures from `record`, but not an invalid AuditEvent created before the call. The implementation must use a reviewed, valid mapping and ensure mapping errors cannot turn a committed operation into a failure response; exact safe diagnostics remain to be finalized within existing operational logging conventions.

No cross-module transaction guarantee is claimed. WP05 writes are performed by WP05-owned behavior; Audit is invoked through AuditRecorder; neither is assumed to join the UserManagement transaction.

## 12. WP05 integration boundary

**DEPENDENCY — D-113:** WP04 needs only these conceptual capabilities from WP05:

1. Accept/coordinate the user's initial Patient and/or Caregiver selection through WP05-owned validation and persistence.
2. Report whether the PersonalProfile has at least one valid, persisted initial selection for completion calculation.
3. Enforce the approved rule that selection cannot be added/removed after completion.
4. Define safe repeated submission/lookup behavior and communicate unavailable, invalid, and valid outcomes distinctly.
5. Specify consistency/freshness and transaction semantics so WP04 knows when a positive validity result can safely support `complete`.

WP04 must not know WP05 table/column names, Eloquent models, enum implementation, or storage. The UserManagement-owned `InitialRoleSelectionContract` is available and Owner Accepted & Closed. Its completion and eligibility checks lock the Personal Profile row; WP04 must keep the same transaction open through the completion-state write. MySQL-specific row-locking remains unverified, and SQLite results do not establish MySQL concurrency guarantees. If the contract is unavailable or returns an unknown/error outcome, WP04 must not infer a valid selection or report a newly completed profile. A previously committed selection may exist while the PersonalProfile remains incomplete; this is a safe partial outcome, not cross-module atomicity.

### 12.1 Mutual completion and selection coordination

Completion and initial-selection immutability create a contract coordination dependency. WP05 owns selection state and its validation/persistence; UserManagement owns PersonalProfile fields, `profile_completion_status`, and the completion predicate. WP05 prevents prohibited selection changes after completion without writing or taking ownership of completion state. UserManagement consumes WP05 state through the accepted application contract. For completion and role-profile eligibility checks, the contract locks the PersonalProfile row; the caller must keep the same transaction open through its state write. MySQL-specific locking behavior remains unverified. WP04 implementation remains not started and requires separate authorization.

| Concern | Owner | Boundary |
|---|---|---|
| PersonalProfile fields | UserManagement | WP05 does not write them. |
| `profile_completion_status` | UserManagement | WP05 does not write it or decide it. |
| Initial role-selection data | UserManagement module; implementation assigned to WP05 | WP04 does not access selection persistence internals. |
| Validation and persistence of initial selection | UserManagement module through the WP05 work-package deliverable | Performed behind the approved application contract; no cross-module write. |
| Completion predicate | UserManagement | Uses an authoritative result through the approved contract. |
| Cross-module coordination contract | To be defined and approved during WP05 planning | Application contracts only; no direct database access, shared repositories, cross-module writes, or assumed shared transaction. |

WP05 planning must resolve, without presupposing an implementation protocol: (1) how WP05 determines whether completion has occurred, including whether it consumes a UserManagement-owned contract or another approved coordination mechanism; (2) how selection mutation is prevented while completion is finalized; (3) how concurrent selection and completion requests are handled; (4) behavior when either module is unavailable; (5) safe retries and repeated requests; and (6) how stale completion or selection results are detected or prevented. It must also define the validity-read freshness and failure outcomes already listed in §12. No locking strategy, distributed/shared transaction, method signature, or protocol is selected by this draft.

## 13. Audit integration design

### 13.1 Existing-field mapping

| D-112 fact | Existing AuditEvent field | Notes |
|---|---|---|
| Actor identity | `actorType` / `actorId` | Self-service actor is the trusted authenticated user. Never use submitted actor IDs. |
| Operation/action type | `eventType` | Required string with syntax validation. Exact WP04 identifiers are not approved/found; do not invent them. |
| Affected resource | `subjectType` / `subjectId` | Use the affected UserManagement resource identifier; never include the resource's personal-data values. |
| Operation timestamp | `occurredAt` | Required `DateTimeImmutable`; AuditEvent normalizes it to UTC. |

No custom metadata, IP, user agent, correlation, or personal-data values are needed to satisfy D-112. Existing optional fields remain unused unless separately approved. `AuditCategory` is mandatory in the DTO; the available categories are Audit-owned and no WP04 category mapping was found in approved requirements. Do not select one by assumption.

### 13.2 Audit-operation matrix

D-112 approves the **facts recorded** (actor, action, affected resource, timestamp) and excludes values/advanced metadata. It does not itself say which mutations require an event. The SRS's audit scope is the separate authority for operation coverage.

| Operation | Exact approved SRS evidence | MVP audit classification | Audit responsibility / dependency |
|---|---|---|---|
| Full name change | PFR-007 acceptance criterion 2; ADR-001; §11.1 bullet 1. These require important/significant changes, without naming full name individually. | **Required only when it meets the approved general importance/significance criterion.** The SRS gives no field-by-field threshold. | UserManagement identifies/invokes; Audit persists. D-112 facts only; event-type/category mapping blocks implementation. |
| Date of birth change | PFR-007 acceptance criterion 2; ADR-001; §11.1 bullet 1; no DOB-specific audit clause. | **Required only when it meets the approved general importance/significance criterion.** The SRS gives no field-by-field threshold. | UserManagement identifies/invokes; Audit persists. No DOB value recorded. |
| Gender change | PFR-007 acceptance criterion 2; ADR-001; §11.1 bullet 1; no gender-specific audit clause. | **Required only when it meets the approved general importance/significance criterion.** The SRS gives no field-by-field threshold. | UserManagement identifies/invokes; Audit persists. No gender value recorded. |
| Address change/clear | PFR-004 data list; CMR-002; PFR-007 acceptance criterion 2; ADR-001; §11.1 bullets 1 and 4. No address-specific audit requirement or significance threshold. | **Unresolved** whether an address change/clear meets the general criterion. The SRS does not establish that every address mutation is significant. | UserManagement/Audit boundary; coverage requires a reviewed decision within §11.1. No address value recorded. |
| Owner phone addition | CMR-001; UC-003. Neither expressly requires audit. ADR-001 and §11.1 bullets 1 and 4 provide only general criteria. | **Unresolved** whether addition is significant; not explicitly required operation-by-operation. | UserManagement/Audit boundary; do not assume all writes are audited. |
| Owner phone direct update | CMR-001 acceptance criterion 2; UC-003. They authorize direct update but do not expressly require audit. ADR-001 and §11.1 bullets 1 and 4 are general. | **Unresolved** whether update is significant; not explicitly required operation-by-operation. No phone value may be recorded. | UserManagement/Audit boundary; do not assume all writes are audited. |
| Owner phone deletion | CMR-001; UC-003; no explicit owner-delete audit clause. ADR-001/§11.1 general criteria may apply. | **Unresolved** for owner deletion. Administrative deletion is explicitly required by CMR-004 acceptance criterion 2, ADR-002, and UC-009 steps 3–4, but that is WP08 scope. | WP08 owns the administrative operation; Audit persists. Never include the deleted value. |
| Profile completion-status change | PFR-009; PCR-004. These define completion values/recalculation/regression but do not state that status changes themselves require an audit event. §11.1 bullets 1 and 4 remain general. | **Not explicitly required as a standalone status-only event.** Whether an underlying field operation qualifies under the general rule is classified by that operation, not settled by a status transition. | UserManagement owns status. Audit coverage follows the underlying operation's approved classification. |
| Initial role selection | PCR-001 and PCR-005 specify selection/persistence and immutability; neither expressly requires an audit. ADR-001 and §11.1 bullet 4 are general. | **Unresolved** whether selection is security/privacy-significant; no explicit operation-specific audit requirement. | WP05 owns selection and must determine invocation responsibility through approved coordination; WP04 must not duplicate WP05's event. |

SRS §11.1 bullet 2 separately requires auditability for creator changes to patient personal data; that is outside the WP04 owner self-service operations in this matrix. §11.1 does not enumerate the fields or define a field-by-field significance threshold for its general categories. D-112 defines audit content, not operation coverage. Read-only retrieval is not listed as auditable in the cited WP04 requirements.
### 13.3 Failure isolation

Use the existing `AuditRecorder` binding, which resolves to `FailOpenAuditRecorder`. A persistence error is logged by that decorator to the configured operations channel with minimized identifiers and is swallowed. The primary authorized profile operation remains committed and successful. Authentication, owner authorization, validation, and database integrity failures are not made fail-open. Do not add audit storage, event tables, queues, custom metadata, or a second audit subsystem.

The existing DTO supports the four required facts but imposes mandatory `eventType` and `category` values. This design therefore records an **unresolved mapping/approval gap**: confirm an existing approved taxonomy or obtain approval for compatible values before implementation. It is not evidence that the Audit schema lacks actor/resource/time fields.

## 14. Error and failure behavior

| Condition | Application/domain behavior | Boundary/privacy rule |
|---|---|---|
| No actor / unauthenticated | Do not execute owner operation; Identity remains responsible for authentication. | No profile data returned. Transport response is later design. |
| No PersonalProfile linked to actor | Fail closed and return a safe application-level profile-unavailable result; do not silently create or automatically provision a replacement. | Do not reveal whether another user's/profile's row exists. WP03 owns initial provisioning and its established recovery command. HTTP status, route, message, and recovery UX are Phase 3 details. |
| Profile or phone belongs to another actor | Owner-scoped lookup returns no resource. | Same non-disclosing result as absent target; no mutation. |
| Required field explicitly cleared | Persist null for the requested required field and `incomplete` atomically; do not preserve the old value. | Clear is distinct from omission. Exact transport encoding is Phase 3. |
| Invalid non-null required value | Reject validation and do not mutate fields/status. Existing invalid stored facts, if encountered in a recalculation, yield `incomplete`. | Do not report `complete` from invalid facts. |
| WP05 says no valid selection | Keep/set `incomplete`; role selection is not inferred from role-profile existence. | No permission is granted by selection. |
| WP05 unavailable/unknown | Do not set `complete`. Whether the candidate UM data update rolls back or commits with `incomplete` remains unresolved until WP05 validity/failure semantics and consistency strategy are approved. | Do not misclassify unavailable as “no selection”; no cross-module atomicity is assumed. |
| Same-profile duplicate phone | Map only violation of `profile_phone_numbers_profile_phone_unique` to a duplicate conflict. | No phone value in logs/audit. Cross-profile duplicate remains allowed. |
| Unexpected DB/FK/connection error | Roll back the relevant UserManagement transaction and surface a safe persistence failure. | Do not label unrelated DB failure as duplicate. |
| Audit persistence failure after commit | Existing Fail-Open recorder logs minimized failure context; keep the already-committed profile operation successful. | No PII/old/new values in operational log. |
| Invalid event mapping/DTO construction | Must not change a committed profile response; treat as an engineering/configuration defect and report safely through existing operations logging. | Concrete event/category choices remain pending approval. |
| Blocked functionality for incomplete user | Apply D-111 server-side allowlist. | Web redirects to completion page; API is 403 `PROFILE_INCOMPLETE`; actual route mapping deferred. |

## 15. Proposed interaction flows

### 15.1 Required-field update and completion recalculation

```mermaid
sequenceDiagram
    participant Caller as Authenticated application boundary
    participant UM as UserManagement application operation
    participant DB as UserManagement InnoDB persistence
    participant W5 as Accepted InitialRoleSelectionContract
    participant Audit as Existing AuditRecorder / Fail-Open
    Caller->>UM: Update own profile using trusted actor ID and patch
    UM->>UM: Distinguish omitted fields, explicit null clears, and invalid values
    alt Required field explicitly cleared
        UM->>DB: Begin short transaction; owner-scope/lock, save clear + incomplete, commit
    else Candidate fields are valid and may satisfy completion
        UM->>DB: Begin transaction; owner-scope and lock PersonalProfile
        UM->>W5: Check completion eligibility inside the same transaction
        alt WP05 confirms no valid selection
            UM->>DB: Save fields + incomplete; commit
        else WP05 positive result has approved stable/conditional guarantee
            Note over W5,DB: The contract locks the same PersonalProfile row; keep this transaction open through the status write
            UM->>DB: Save fields + status atomically; commit
        else No stable validity guarantee / result unavailable
            Note over UM,W5: Never mark complete; unavailable is not equivalent to no selection
            alt Candidate UM update is committed under a future approved policy
                UM->>DB: Begin short transaction; owner-scope/lock, save fields + incomplete, commit
                UM-->>Caller: Candidate fields saved; profile remains incomplete
            else Candidate UM update is rolled back under a future approved policy
                UM->>DB: Do not commit candidate fields; preserve prior profile state
                UM-->>Caller: Safe dependency-unavailable outcome; no completion claim
            end
        end
    else Invalid non-null input
        UM-->>Caller: Validation failure; no profile/status mutation
    end
    opt Successful committed mutation classified as auditable
        UM->>Audit: Record approved minimal facts after commit
        Note over Audit: Persistence failure is Fail-Open; not atomic with profile commit
    end
```

This diagram is explanatory only and does not authorize an implementation sequence. It preserves the unresolved commit-versus-rollback alternatives for an unavailable/error result; neither is approved. The accepted contract requires completion eligibility to be checked inside the same transaction that holds through the status write, and it locks the same PersonalProfile row used by role replacement. MySQL-specific schema and row-locking behavior remain unverified; SQLite results do not establish MySQL concurrency guarantees. WP04 must not claim those guarantees until MySQL verification is available.

### 15.2 Phone direct update

```mermaid
sequenceDiagram
    participant Caller as Authenticated application boundary
    participant UM as UserManagement phone operation
    participant DB as UserManagement InnoDB persistence
    participant Audit as Existing AuditRecorder / Fail-Open
    Caller->>UM: Update phone resource with trusted actor ID
    UM->>DB: Begin transaction; find phone through actor-owned profile
    UM->>DB: Update phone value
    alt Composite unique constraint conflict
        DB-->>UM: Named same-profile duplicate violation
        UM->>DB: Roll back
        UM-->>Caller: Safe duplicate conflict
    else Update succeeds
        UM->>DB: Commit
        opt Operation is classified auditable
            UM->>Audit: Record actor/action/resource/time only
        end
        UM-->>Caller: Updated result
    end
```

## 16. Requirements-to-design traceability

| Requirement/decision | Design sections | Coverage |
|---|---|---|
| Owner-only profile and phone access | §§8–10, 14 | Trusted actor scalar; owner-scoped profile/child lookup; no guessed-ID access. |
| Required fields and completion predicate | §§5, 7, 8, 11 | Name, DOB, gender, WP05 selection; optional data excluded. |
| Completion regression/restoration, D-109 | §§3, 7, 11 | Two allowed values only; status saved with profile changes; no lifecycle behavior. |
| Phone CRUD and uniqueness, D-110 | §§3, 8, 10, 11, 14, 15.2 | Direct update; composite DB key handles concurrent duplicates. |
| Incomplete-profile restrictions, D-111 | §§3, 5, 9, 14 | Functional allowlist and exact approved web/API denial semantics; routes deferred. |
| Minimal Audit and Fail-Open, D-112 | §§4.2, 11.4, 13, 14 | Existing DTO/recorder; post-commit recommendation; no PII metadata; mapping gap noted. |
| WP05 contract and hard dependency, D-113 | §§1, 4, 7, 8, 11, 12 | Contract-only dependency, no table/model assumptions; no cross-module atomicity claim. |
| Identity boundary and `users.status` | §§4, 5, 9, 14 | Identity owns account; WP04 only uses trusted actor ID and never writes account status. |
| Optional address, D-003/O-003 | §§5, 7, 8, 10, 13 | One free-text field; set/change/clear; no effect on completion. |
| Existing schema and no extra tables | §§4, 6, 10–11 | Reuses WP02 entities/constraints; no schema change proposed. |

## 17. Design decision register

These are deferred design questions, not owner decisions. Recommendations remain proposals. Phase 2 closure accepts this design as sufficient for MVP; it does not resolve these questions. Further refinement may be considered when implementation demonstrates a concrete need, subject to the applicable work-package authorization and dependencies.

| ID | Question / evidence | Options and recommendation | Responsible owner / work package | Impact / gate |
|---|---|---|---|---|
| WP04-DD01 | Which profile mutations meet the SRS general importance/significance criteria? PFR-007 criterion 2, ADR-001, and §11.1 bullets 1 and 4 require important or significant changes but provide no field-by-field threshold. CMR-001/UC-003 do not expressly require owner phone CRUD audit. | Preserve the operation classifications in §13.2; resolve coverage through approved requirements/owner decision without assuming every mutation is significant. | WP04 design owner with Project Owner review; consult Audit owner as needed. | Resolve coverage before WP04 implementation/test acceptance; preserve the general SRS requirement and D-112 facts. |
| WP04-DD02 | Which existing `AuditEvent.eventType` values and `AuditCategory` are approved for WP04? DTO requires both; no WP04 mapping was found. | Find an already approved project taxonomy or obtain approval for compatible mappings; do not infer values. | WP04 design owner, Audit owner, and Project Owner for any new approval. | **Blocks implementation** of audited operations until mapping is approved. |
| WP04-DD03 | What WP04 behavior should apply when the role-selection contract is unavailable or returns an error, and what MySQL integration evidence is required? D-113's contract is now implemented and Owner Accepted & Closed; its operations and transaction boundary are documented. | Preserve the rule that an unknown/error result is not “no selection” and must never establish `complete`. The contract locks the Personal Profile row for completion and role-profile eligibility checks; the caller must keep the same transaction open through its state write. No broader cross-module atomicity is assumed. | WP04 Phase 3 and implementation design, with Project Owner review for unresolved business failure behavior. | WP04 remains not started and separately authorized. MySQL-specific schema and row-locking behavior remain unverified; SQLite results do not establish MySQL concurrency guarantees. |
| WP04-DD04 | What are DOB bounds, name trimming/empty handling, address input limit, and phone whitespace/collation duplicate semantics? Existing schema establishes storage types/lengths, not all business behavior. | Specify validation within approved requirements; preserve explicit clear versus omission. Avoid normalization that changes phone meaning. | WP04 design; Project Owner only where a business rule is needed. | Blocks final validation matrix and implementation acceptance; do not assume unspecified policy. |
| WP04-DD05 | Does a missing linked profile have an end-user recovery flow? WP03 has an operational idempotent recovery command; D-111 defines behavior for incomplete profiles but not missing-profile UI. | Fail closed and use WP03 recovery operationally; define safe later web/API handling without adding WP04 auto-provisioning. | WP04 Phase 3 design; WP03 owns provisioning/recovery mechanism. | Phase 3 transport/recovery UX detail; WP04 must not silently create the profile. |
| WP04-DD06 | What is the transport representation for partial update/null and same-field concurrency response? SRS UC-002 permits changing one or more fields and PCR-004 allows regression, but HTTP/serialization semantics are unspecified. | Proposed application semantics: omitted preserves; explicit null clears; required-field clear recalculates incomplete; invalid non-null input is rejected; phone data uses separate operations. These remain deferred design proposals, not owner decisions. | WP04 Phase 3 for transport mapping; Project Owner input if a business rule needs decision. | Phase 3 maps the semantics if needed; refine during implementation only if a concrete need arises and authorization permits. |
| WP04-DD07 | If valid candidate profile data is submitted while WP05 validity is unavailable or unknown, should UserManagement commit candidate fields with `incomplete` or roll back the whole update? No approved source settles this. | Preserve both outcomes as alternatives. Never mark `complete` from unknown/unavailable validity; do not treat it as “no selection.” | Project Owner policy decision informed by WP05 planning; WP04 consumes the agreed behavior. | Blocks final WP04 application behavior and implementation; exact transport failure outcome is a Phase 3 dependency. |

## 18. Risks, assumptions, and safeguards

- **Dependency risk:** WP05 is Owner Accepted & Closed and its contract is available. WP04 remains dependent on that UserManagement-owned contract wherever initial-selection integration is required; closure does not permit bypassing the contract or module boundaries.
- **Audit mapping risk:** The DTO supports the four approved facts but requires event type/category. Do not guess values. The synchronous Fail-Open path also has a process-death gap after profile commit; no outbox is authorized.
- **Phase status:** Phases 1 and 2 are Owner Accepted & Closed on 2026-11-17. Phase 2 is sufficient for MVP implementation, while its unresolved matters remain deferred; Phase 3 and implementation have not started. WP05 is Owner Accepted & Closed; its contract is a prerequisite wherever its integration is required. MySQL-specific schema and row-locking behavior remain unverified, and WP04 consumers must preserve the documented transaction boundary.
- **Validation risk:** Schema maximums do not answer trimming, DOB range, address limit, phone formatting, or MySQL collation behavior. Define only after review and keep within D-109–D-113 and existing O/D decisions.
- **Concurrency risk:** Profile row locking and phone unique constraints are recommended for MySQL/InnoDB. Cross-module WP05 state cannot be called atomic until the contract explicitly establishes transaction behavior.
- **Missing-profile risk:** WP04 cannot assume a profile exists or create one. Keep protected access denied and use WP03's provisioning/recovery ownership.
- **No implementation evidence:** This is a draft design; no tests, migrations, database calls, or runtime checks were performed as part of this phase.

## 19. Independent architecture review

| Review check | Result |
|---|---|
| Identity owns authentication/account lifecycle/status; WP04 avoids its private model/table | PASS — actor ID crosses as trusted scalar; no `users.status` write. |
| UserManagement owns its profile data/operations | PASS — existing WP02 entities reused. |
| WP04 does not depend on WP05 internals | PASS — the accepted UserManagement application contract is the boundary; WP04 must preserve its transaction requirement. |
| AccessControl roles/permissions are not conflated with initial selection | PASS — selection is only a completion predicate and grants no permission. |
| Care Network/clinical ownership preserved | PASS — outside domain and application scope. |
| No unnecessary abstraction/schema | PASS — one small pure completion rule proposed; no value objects, new tables, or concurrency columns proposed. |
| Atomicity claims supported | PASS WITH CAVEAT — contract callers must keep the same transaction open through the state write; MySQL row-locking behavior remains unverified and no broader cross-module atomicity is claimed. |
| Audit failure behavior supported | PASS WITH MAPPING GAP — existing Fail-Open handles recorder failures; event/category mapping remains unresolved. |
| No MVP expansion | PASS — no V2 features, outbox, queue, extra audit store, or role-profile creation. |
| Owner decisions D-109–D-113 respected | PASS — each is traced in §16. |

## 20. Proposed next phase

Following formal Phase 2 closure, the next proposed activity is **WP04 Web/API & Authorization Design**, which remains Not Started and requires its own authorization. It may define route and endpoint mappings, request/response shapes, transport validation, middleware/policy placement, and incomplete-profile response integration while preserving D-111's fixed allowlist. WP05 is Owner Accepted & Closed; where role-selection integration is required, WP04 must consume its UserManagement-owned contract and preserve the documented transaction boundary. MySQL-specific schema and row-locking behavior remain unverified. This update does not authorize Phase 3 or WP04 implementation.

**WP04 Phase 1: Owner Accepted & Closed.**

**WP04 Phase 2 — Domain & Application Design: Owner Accepted & Closed (Project Owner, 2026-11-17).**

**WP04 Phase 3: Not Started.**

**WP04 Web/API & Authorization Design: Not Started.**

**WP04 Implementation: Not Started.**

**WP05: Owner Accepted & Closed (2026-11-17). MySQL-specific schema and row-locking behavior remain unverified; WP04 consumers must preserve the documented contract transaction boundary.**

