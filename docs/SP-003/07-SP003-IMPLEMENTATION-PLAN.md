# SP-003 --- Implementation Plan

## UserManagement Module

**Document ID:** SP003-IMPLEMENTATION-PLAN\
**File:** `07-SP003-IMPLEMENTATION-PLAN.md`\
**Version:** 1.6\
**Status:** Approved implementation plan — WP05 Owner Accepted & Closed; WP06 implementation authorized; WP07 retains separate authorization requirements\
**Project:** SANAD AI\
**Module:** UserManagement\
**Related Work Package:** SP-003 --- UserManagement (Manage Profiles)\
**Document Type:** Engineering Implementation Plan

------------------------------------------------------------------------

## Document Control

  Field         Value
  ------------- ---------------------------------------------
  Document ID   SP003-IMPLEMENTATION-PLAN
  Version       1.6
  Status        Approved implementation plan — WP05 Owner Accepted & Closed; WP06 implementation authorized; WP07 retains separate authorization requirements
  Owner         SANAD AI Project Owner
  Scope         SP-003 UserManagement profile functionality
  Supersedes    None
  Approval      Project Owner approved WP06 patient-number decision D-114 and authorized WP06 implementation on 2026-11-17; WP06 acceptance remains pending

### Revision History

  Version   Date         Description
  --------- ------------ ----------------------------------------
  1.0       2026-11-16   Initial implementation plan for SP-003
  1.1       2026-11-16   Consolidated and aligned approved decisions O-001 through O-012 and D-097 through D-101.
  1.2       2026-11-16   Aligned WP04 scope, completion semantics, phone operations, incomplete-profile gate, audit minimum, and WP05 hard dependency with owner-approved decisions D-109 through D-113.
  1.3       2026-11-17   Recorded WP04 Phase 1 Owner Accepted & Closed status and clarified that Phase 2 review, Phase 3, and implementation remain separate and not started.
  1.4       2026-11-17   Recorded Project Owner acceptance and closure of WP04 Phase 2; deferred design details remain open, and WP05 remains a prerequisite wherever its integration is required.
  1.5       2026-11-17   Recorded WP05 Owner Accepted & Closed and its MySQL-verification and transaction-boundary caveats; WP04 remains not started and requires separate authorization.
  1.6       2026-11-17   Recorded owner-approved D-114, closed the WP06 patient-number readiness gate, and recorded explicit WP06 implementation authorization; WP06 acceptance remains pending.

------------------------------------------------------------------------

**Revision 1.1 (2026-11-16):** Owner-approved decisions O-001 through O-012 reconciled. This documentation approval does not authorize implementation.

**Revision 1.2 (2026-11-16):** Reconciled WP04 work-package requirements with owner-approved decisions D-109 through D-113. This plan update does not authorize WP04 detailed design or implementation.

**Revision 1.3 (2026-11-17):** Recorded formal WP04 Phase 1 owner acceptance/closure status. WP04 implementation remains not started; WP05 remains a hard prerequisite.

**Revision 1.4 (2026-11-17):** Recorded the Project Owner's acceptance and closure of WP04 Phase 2 as sufficient for MVP implementation. Deferred matters remain unresolved; this status update does not authorize implementation or waive WP05 dependencies or module boundaries.

**Revision 1.5 (2026-11-17):** Recorded the Project Owner's acceptance and closure of WP05. WP04 remains not started and requires its own authorization. WP04 consumers must use the UserManagement-owned `InitialRoleSelectionContract` and preserve its transaction boundary. MySQL-specific schema and row-locking behavior remain unverified; SQLite results do not establish MySQL concurrency guarantees.

**Revision 1.6 (2026-11-17):** Recorded Project Owner-approved patient-number format and overflow decision D-114 and closed the WP06 readiness gate. WP06 implementation is explicitly authorized; its implementation and owner acceptance remain pending.

## 1. Purpose and Scope

### 1.1 Purpose

This document defines a controlled implementation sequence for SP-003
--- UserManagement (Manage Profiles).

It translates the approved scope, requirements, architecture, data
model, authorization policy, integration contracts, and test strategy
into ordered engineering work packages with dependencies, deliverables,
validation gates, and completion criteria.

### 1.2 In Scope

The implementation plan covers:

-   UserManagement module foundation and boundaries.
-   Personal Profile persistence and application behavior.
-   Identity registration-completion integration.
-   Profile completion and enforcement.
-   Initial role-selection persistence according to the final approved
    data-model decision.
-   Patient Profile creation, patient-number generation, search, detail,
    and creator-scoped editing.
-   Caregiver Profile creation and owner-only viewing.
-   Administrative search/view and the phone-number deletion exception.
-   Authorization, audit, privacy, and integration behavior.
-   Automated testing, regression, documentation, and closure evidence.

### 1.3 Out of Scope

This plan does not authorize implementation of:

-   Care Network invitations, relationships, consent, delegation, or
    patient-account linking.
-   Healthcare records, diagnoses, medications, allergies, or clinical
    workflows.
-   Monitoring readings or monitoring workflows.
-   Post-completion role changes.
-   Role-profile creation for roles not selected during initial
    completion.
-   Profile deactivation, reactivation, archival, or hard deletion.
-   Duplicate-person detection.
-   General administrative profile editing.
-   V2 features and deferred decisions.
-   Changes to Identity account lifecycle or `users.status` ownership.
-   Changes to SP-001 or SP-002 behavior except approved integration
    work required by SP-003.

### 1.4 Implementation Authority

This plan is an execution guide, not permission to begin implementation. The Project Owner has approved this documentation baseline and resolved O-001 through O-012. Implementation remains unauthorized until the owner separately authorizes the implementation phase. Before work begins, record the baseline branch, commit, and working-tree state.

No source files, migrations, configuration, or database state are
modified by the preparation of this document.

------------------------------------------------------------------------

## 2. Governing Documents and Precedence

Implementation MUST follow the approved SP-003 documentation set:

1.  `00-SP003-SCOPE.md`
2.  `01-SP003-SRS.md`
3.  `02-SP003-ARCHITECTURE.md`
4.  `03-SP003-DATA-MODEL.md`
5.  `04-SP003-AUTHORIZATION-AND-PRIVACY.md`
6.  `05-SP003-INTEGRATION-CONTRACTS.md`
7.  `06-SP003-TEST-STRATEGY.md`

### 2.1 Precedence

-   The approved scope governs module boundaries and MVP exclusions.
-   The SRS governs functional requirements and business behavior.
-   The Architecture document governs module structure and design
    boundaries.
-   The Data Model governs persistence structure after its open
    decisions are resolved and the document is approved.
-   Authorization and Privacy governs access rules and data exposure.
-   Integration Contracts govern inter-module communication.
-   Test Strategy governs verification and release evidence.
-   This Implementation Plan governs work order, dependencies, and
    execution gates.

If a contradiction is found, implementation MUST stop for the affected
behavior until the owner-approved documents are reconciled. The
implementation team MUST NOT silently choose one interpretation.

### 2.2 Resolved Owner Decisions and Remaining Implementation Details

Owner decisions O-001 through O-012 are approved and closed. The plan assigns Personal Profile and phone persistence to WP02; role-selection persistence to WP05; the dedicated InnoDB patient counter and Patient Profile to WP06; and Caregiver Profile to WP07. It uses gender values `male` and `female`, one free-text address, `VARCHAR(32)` phone values with within-profile uniqueness and no advanced normalization or verification, non-null application-maintained timestamps, no MVP photo fields or workflows, unsigned bigint foreign keys to `users.id`, VARCHAR completion state with application-level value rules, the four approved AccessControl identifiers, the existing Fail-Open AuditRecorder contract, and the after-commit Identity event carrying `user_id` and `occurred_at`.

Remaining implementation details include field lengths/indexes, date-of-birth bounds/localization, MySQL matching/collation, pagination defaults, AccessControl adapter shape, exact WP04 route/method mappings, and operational re-invocation after a listener failure. WP04 detailed design must verify that the existing Audit contract supports the approved actor/action/resource/timestamp facts; any gap is escalated without extending Audit here. These are engineering details, not authorization to implement.

------------------------------------------------------------------------

## 3. Implementation Principles

### 3.1 Incremental Delivery

Implement in small, reviewable work packages. Each package must have a
clear purpose, changed-file scope, tests, and acceptance evidence.

### 3.2 Contract-First Integration

Confirm the owning module's contract before implementing an integration.
Do not guess event names, permission identifiers, audit schemas, or
internal API shapes beyond the approved contracts.

### 3.3 Database Constraints as Final Protection

Application validation is required, but uniqueness, foreign keys, and
other integrity constraints must also be enforced by the database where
specified by the approved Data Model.

### 3.4 Server-Side Authorization

All authorization rules must be enforced server-side for web and API
requests. UI visibility is supplementary only.

### 3.5 No Cross-Module Private Table Access

UserManagement must not directly read or write private tables owned by
Identity, AccessControl, Audit, Care Network, Healthcare, Monitoring, or
Notifications.

### 3.6 No Unapproved Scope Expansion

Do not add lifecycle statuses, account-management screens, role changes, patient linking, consent, clinical data, profile-photo fields/upload/access, or other V2 features as convenience work.

### 3.7 Safe Database Operations

Every migration and database-affecting command must be reviewed before
execution. Destructive commands must never target a non-test database.
Database migrations and test execution must follow the project's
approved environment safeguards.

### 3.8 Owner Review Gates

At defined checkpoints, present changed files, migration summaries, test
results, known limitations, and proposed commit boundaries to the
project owner. Do not claim acceptance without explicit owner approval.

------------------------------------------------------------------------

## 4. Baseline and Pre-Implementation Checks

Before creating or changing SP-003 implementation files, perform and
record the following checks.

### 4.1 Repository State

-   Confirm repository root.
-   Confirm current branch.
-   Record current HEAD commit.
-   Inspect working-tree status.
-   Identify modified, staged, and untracked files.
-   Identify any owner-maintained documents or unrelated changes.
-   Do not overwrite or discard existing work.

### 4.2 Existing Module Inspection

Inspect the current implementation of:

-   Identity and its registration-completion lifecycle.
-   Existing `UserRegistrationCompleted` event or equivalent contract.
-   AccessControl integration and permission-check conventions.
-   Audit integration and event schema.
-   Existing module directory and namespace conventions.
-   Route, controller, request-validation, policy, service, and resource
    conventions.
-   Existing test organization, factories, and database setup.

The purpose is to reuse established project conventions and identify
actual contracts, not to redesign completed modules.

### 4.3 Environment and Test Safety

-   Confirm PHP and Laravel versions used by the project.
-   Confirm the configured database connection for each test command.
-   Confirm a dedicated test database exists and is selected.
-   Confirm no test or migration command will target production or an
    unintended development database.
-   Record the existing test baseline before implementation changes.

### 4.4 Baseline Gate

**Gate G0 --- Baseline Accepted**

Proceed only when the repository state, current contracts, environment,
and test baseline are understood and recorded.

Deliverable: baseline inspection report with branch, commit,
working-tree summary, dependency findings, and baseline test results.

------------------------------------------------------------------------

## 5. Work Package Overview

  ----------------------------------------------------------------------------
  Work Package      Name              Primary Outcome    Depends On
  ----------------- ----------------- ------------------ ---------------------
  SP003- WP01       Module Foundation UserManagement     G0, approved design
                                      structure and      decisions
                                      internal           
                                      boundaries         

  SP003-WP02        Personal Profile  Core profile       WP01, Data Model
                    Persistence       tables and         approval
                                      constraints        

  SP003-WP03        Registration      Idempotent profile WP02, Identity
                    Integration       creation from      contract
                                      Identity event     

  SP003-WP05        Role Selection    Persist initial    WP02
                    and Eligibility   role selections
                                      and enforce
                                      eligibility

  SP003-WP04        Profile Completion Complete profile WP02, WP03, WP05
                    and Self-Service  editing and self-
                                      service behavior

  SP003-WP06        Patient Profile   Creation,          WP02, WP04, WP05
                                      numbering, search, 
                                      detail,            
                                      creator-scoped     
                                      editing            

  SP003-WP07        Caregiver Profile Explicit           WP02, WP04, WP05
                                      self-creation and  
                                      owner-only viewing 

  SP003-WP08        Administrative    Permission-gated   WP06, WP07,
                    Access and Audit  search/view and    AccessControl/Audit
                                      phone deletion     contracts
                                      exception          

  SP003-WP09        Security and      Cross-module and   WP03--WP08
                    Integration       negative           
                    Hardening         authorization      
                                      validation         

  SP003-WP10        Regression and    Full test evidence WP01--WP09
                    Acceptance        and owner review   
  ----------------------------------------------------------------------------

Dependency order is authoritative: after WP02, complete WP03 and WP05 before WP04; WP04 then unlocks WP06 and WP07. Work packages may be split into smaller tasks, but their dependencies and scope boundaries must remain intact.

The overview lists WP04 after its prerequisites WP02, WP03, and WP05, and before WP06 and WP07, matching the detailed package sequence and Dependency Graph.

------------------------------------------------------------------------

## 6. Detailed Implementation Work Packages

## WP01 --- UserManagement Module Foundation

### Objective

Establish the module's implementation structure consistent with the
approved Modular Monolith architecture.

### Tasks

1.  Inspect existing module conventions and namespace structure.
2.  Establish the UserManagement module boundary without modifying
    unrelated modules.
3.  Define the module's internal layers according to the approved
    architecture.
4.  Establish route and service registration conventions where required.
5.  Establish test namespace and module test organization.
6.  Add only the minimum foundation required for subsequent work
    packages.

### Constraints

-   Do not implement profile behavior in this package.
-   Do not create migrations before Data Model decisions are approved.
-   Do not add direct dependencies on other modules' private models or
    tables.
-   Do not modify Identity authentication or account lifecycle.

### Deliverables

-   UserManagement module skeleton.
-   Documented namespace and registration points.
-   Foundation tests or architecture checks where applicable.

### Acceptance Criteria

-   Module is discoverable through the existing Laravel application
    structure.
-   Module structure follows the approved architecture.
-   No unrelated module behavior changes.
-   No cross-module private table access is introduced.

------------------------------------------------------------------------

## WP02 --- Personal Profile Persistence

### Objective

Implement the approved Personal Profile persistence model and its
supporting phone-number records.

WP02 persistence is limited to `personal_profiles` and `profile_phone_numbers`. The role-selection table is assigned to WP05; the counter and Patient Profile are assigned to WP06; Caregiver Profile is assigned to WP07. Later-package schema in the Data Model is forward design, not a WP02 deliverable.

### Mandatory MySQL Preflight (WP02 Entry Gate)

Before WP02 begins, a read-only MySQL preflight is mandatory. Verify the actual storage engine of the Identity-owned `users` table and the actual data type of `users.id`; confirm that the key type matches the proposed foreign-key column type. Review the definitions for every UserManagement table requiring foreign keys and confirm each explicitly specifies InnoDB before creation. After creation, verify that each resulting UserManagement table actually uses InnoDB and retain the verification evidence with the migration review record. Do not infer an existing table's engine from the MySQL server default or Laravel connection configuration. If the Identity `users` engine is incompatible with the required foreign keys, or `users.id` is incompatible with the proposed foreign-key column type, stop WP02 and escalate to the Project Owner for review and an Identity-owned remediation decision. UserManagement must not modify the Identity `users` table or change its storage engine as part of WP02.

### Tasks

1.  Apply the approved Data Model, including closed decisions O-001 through O-012; settle only non-semantic physical details within those constraints.
2.  Confirm Identity user key type and foreign-key compatibility.
3.  Create the Personal Profile migration.
4.  Create the profile phone-number child-table migration.
5.  Apply approved nullable and unique constraints for account
    association.
6.  Apply approved foreign-key and delete behavior.
7.  Add models or persistence entities following project conventions.
8.  Add factories or test fixtures using synthetic data.
9.  Add database integrity tests.

### Constraints

-   `personal_profiles.user_id` remains nullable and unique when
    populated.
-   All WP02 `created_at` and `updated_at` columns are `TIMESTAMP NOT NULL`; the application supplies and maintains both values. Do not use Laravel's `$table->timestamps()` unmodified.
-   `profile_phone_numbers.phone_number` is `VARCHAR(32) NOT NULL` and unique only as part of `(personal_profile_id, phone_number)`.
-   A Personal Profile may exist without a linked account.
-   `full_name` may be NULL on initial registration-triggered creation.
-   Do not add contact email to Personal Profile.
-   Phone numbers may be zero or many; do not add primary/label fields
    in MVP.
-   Do not add unapproved duplicate-person uniqueness rules.
-   Do not introduce profile lifecycle status fields.
-   Create the approved UserManagement-owned `personal_profile_role_selections` structure in WP05; role intent is separate from AccessControl permissions.

### Deliverables

-   Approved Personal Profile and phone-number schema.
-   Persistence layer.
-   Database constraint tests.
-   Migration review evidence.

### Acceptance Criteria

-   Schema matches the approved Data Model.
-   Nullable and unique account association behaves correctly.
-   Multiple phone numbers are supported.
-   Invalid foreign keys and duplicate account associations are
    rejected.
-   No unapproved fields or lifecycle columns are introduced.

------------------------------------------------------------------------

## WP03 --- Identity Registration Integration

### Objective

Create a Personal Profile after Identity reports successful registration
completion.

### Tasks

1.  Inspect the actual Identity event and publication contract.
2.  Implement the approved `user_id` and `occurred_at` payload using the existing unsigned bigint user key.
3.  Implement the UserManagement consumer/handler using the established
    project convention.
4.  Validate event type and required fields.
5.  Create an incomplete Personal Profile for the referenced account.
6.  Implement application-level idempotency.
7.  Rely on database uniqueness as final duplicate protection.
8.  Preserve the committed account on listener failure and ensure the idempotent handler may be re-invoked; do not add advanced Outbox or retry infrastructure.
9.  Add integration tests for valid, duplicate, invalid, and
    transient-failure scenarios.

### Constraints

-   Identity remains the owner of user accounts.
-   Identity MUST NOT write UserManagement tables.
-   No passwords, verification tokens, or authentication secrets may be
    included in the event.
-   Do not overwrite an existing profile on duplicate event delivery.
-   Do not roll back or delete a successful Identity account because
    profile creation failed.
-   Advanced outbox/dead-letter infrastructure must not be added unless
    separately approved.

### Deliverables

-   Registration-completion consumer/handler.
-   Idempotent Personal Profile creation operation.
-   Integration tests and failure-behavior evidence.

### Acceptance Criteria

-   A valid event creates exactly one incomplete Personal Profile.
-   Duplicate delivery does not create duplicates or overwrite user
    data.
-   Invalid events create no profile.
-   Transient post-commit failure preserves the Identity account; re-invoking the idempotent handler creates one profile. Advanced retry/Outbox infrastructure is deferred.
-   UserManagement does not mutate Identity-owned records.

------------------------------------------------------------------------

## WP05 --- Initial Role Selection and Eligibility

### Objective

Persist the user's initial role selection and use it to determine
eligibility for explicit Patient Profile and Caregiver Profile creation.

### Precondition

The owner-approved role-selection decision is closed: persist initial selections in UserManagement-owned `personal_profile_role_selections`. This work package must precede WP04 because completion depends on the stored selection.

### Tasks

1.  Record the approved ownership and schema decision.
2.  Implement storage for the initial selected role set through the
    approved module contract.
3.  Validate selected roles against the approved initial role catalog.
4.  Associate role selection with Personal Profile completion; it grants no permissions and does not create role profiles.
5.  Ensure multiple initial roles can be selected.
6.  Prevent post-completion role additions/removals in MVP.
7.  Expose a reliable eligibility check for role-profile creation.
8.  Add persistence, validation, and authorization tests.

### Constraints

-   Role selection is not role-profile creation.
-   Role selection does not grant access to Patient Profiles or clinical
    data.
-   Do not modify AccessControl role assignment behavior unless the
    approved design explicitly requires it.
-   Do not add role-change functionality after completion.
-   Do not create Patient or Caregiver Profiles automatically.

### Deliverables

-   Approved initial-role selection persistence.
-   Eligibility rules for role-profile creation.
-   Tests for multiple roles, missing roles, and disallowed
    post-completion changes.

### Acceptance Criteria

-   Initial role selection is persisted using the approved ownership
    model.
-   Both Patient and Caregiver can be selected.
-   A selected role does not automatically create a role profile.
-   A role profile cannot be created for an unselected role.
-   Post-completion role changes are denied in MVP.

------------------------------------------------------------------------


## WP04 --- Personal Profile Completion and Self-Service

**Current phase status (2026-11-17):** Phase 1 — Owner Accepted & Closed; Phase 2 — Owner Accepted & Closed; Phase 3 — Not Started; WP04 implementation — Not Started. Phase 2 is accepted as sufficient for MVP implementation, while documented details remain deferred for refinement if implementation demonstrates a concrete need. WP05 is Owner Accepted & Closed; WP04 must use its UserManagement-owned contract wherever required and preserve the documented transaction boundary. MySQL-specific schema and row-locking behavior remain unverified; SQLite results do not establish MySQL concurrency guarantees. WP04 still requires its own authorization.

### Objective

Allow an authenticated user to complete and maintain their own Personal
Profile.

### Tasks

1.  Implement owner-scoped profile retrieval.
2.  Implement validation for required personal fields using approved
    SRS/Data Model values.
3.  Implement profile completion calculation and persistence.
4.  Implement owner-only update operations.
5.  Implement owner-only phone-number add, view, direct update, and delete behavior. Prevent duplicates within one profile and permit duplicates across profiles. No advanced normalization, verification, primary flag, or label is introduced. (WP04-D02; D-110.)
6.  Implement one optional free-text address. Do not implement profile-photo fields or upload; photos are deferred to V2.
7.  Audit significant changes through the Audit contract.
8.  Enforce incomplete-profile restrictions on web routes and API
    operations.
9.  Add feature, authorization, and audit tests.

### Constraints

-   Required completion data: full name, date of birth, gender, and
    initial role selection.
-   WP05 is Owner Accepted & Closed. WP04 must consume only the UserManagement-owned `InitialRoleSelectionContract` for role-selection behavior and must not access WP05 tables or internal models. Completion and role-profile eligibility checks lock the Personal Profile row; the caller must keep the same transaction open through its completion-state write or role-profile insert. MySQL-specific locking remains unverified, and SQLite results do not establish MySQL concurrency guarantees. (WP04-D05; D-113.)
-   Phone numbers and address remain optional; profile photos are deferred to V2.
-   Use only the approved gender values `male` and `female`; use text phone values with duplicate prevention within a profile and no advanced normalization/verification; use one free-text address. Date-of-birth bounds remain an implementation detail.
-   Do not add profile-photo fields or upload functionality; photos are deferred to V2.
-   A user may edit only their own Personal Profile.
-   Changes to required data that make the profile incomplete must
    return completion state to `incomplete`.
-   Completion may move only between `incomplete` and `complete` as required-data validity changes; this is not a Personal Profile lifecycle transition. No new lifecycle behavior is introduced. (WP04-D01; D-109.)
-   Enforce the approved incomplete-profile allowlist and response behavior: web denial redirects to the completion page; API denial returns 403 `PROFILE_INCOMPLETE`. Exact route names, methods, and endpoint mappings are fixed in WP04 detailed design. (WP04-D03; D-111.)
-   MVP audit identifies actor, action, affected resource, and timestamp only; it does not store old/new personal-data values, detailed per-field changes, Before/After values, or advanced metadata. Use the existing AuditRecorder and Fail-Open behavior. (WP04-D04; D-112.)
-   Optional data removal must not alter role-profile records.
-   The account lifecycle remains owned by Identity.

### Deliverables

-   Personal Profile self-service operations.
-   Profile completion enforcement.
-   Validation and audit integration.
-   Web/API feature tests.

### Acceptance Criteria

-   User can view and edit own profile.
-   Cross-user access is denied.
-   Completion status follows approved required-field rules.
-   Incomplete users cannot access main functions through web or API.
-   Optional fields remain optional.
-   Significant changes are audited.

------------------------------------------------------------------------

## WP06 --- Patient Profile

### Objective

Implement Patient Profile creation and creator-scoped management for
self and family-created patient profiles.

### Precondition

**Mandatory WP06 readiness gate — CLOSED (D-114, 2026-11-17):** The Project Owner approved the exact `PAT-` plus six-digit format, first number `PAT-000001`, maximum `PAT-999999`, and stop-with-controlled-error overflow behavior. The sequence must never wrap, reset, reuse a reserved number, or expand automatically. Implement with the existing dedicated InnoDB counter and committed reservation strategy in O-006/D-101. WP06 implementation is authorized; WP06 acceptance remains pending.

### Tasks

1.  Implement Patient Profile persistence according to the approved Data
    Model.
2.  Implement explicit Patient Profile creation.
3.  Support a patient with no linked account.
4.  Set `created_by_user_id` from the trusted authenticated actor.
5.  Implement patient-number generation and formatting using the approved dedicated InnoDB counter and committed reservation semantics.
6.  Reserve the number in a dedicated InnoDB transaction: lock the existing patient counter row using a locking read, increment and persist it, then commit the reservation.
7.  Create Patient Profile in a separate atomic transaction after the reservation commits. If profile creation fails, the number remains consumed and is never reused; gaps are allowed.
8.  Enforce one Patient Profile per Personal Profile.
9.  Implement idempotent duplicate-create behavior.
10. Implement creator-scoped list and search by partial name or patient
    number.
11. Implement pagination, alphabetical sorting, and authorized result
    counts.
12. Implement detail view with approved fields.
13. Implement creator-scoped editing of patient personal data.
14. Add database, feature, authorization, and concurrency tests.

### Constraints

-   Required patient data: full name, DOB, gender.
-   Patient may have no account, email, phone, or device.
-   `created_by_user_id` is required and immutable through ordinary
    profile editing.
-   Patient number is generated, stable, globally unique, readable, and
    never reused.
-   Patient number uses exactly six zero-padded digits after `PAT-`; `PAT-999999` is the maximum. At exhaustion, stop allocation with a controlled operational error; do not wrap, reset, reuse, or automatically expand the format. (D-114.)
-   Gaps in patient numbers are allowed.
-   Patient number is not an authentication credential or identity
    proof.
-   Do not add a `status` field or lifecycle transitions.
-   Do not implement patient-account linking or automatic identity
    matching.
-   Do not infer consent or Care Network authority from creator
    attribution.
-   Creator access does not grant Healthcare or Monitoring access.

### Deliverables

-   Patient Profile persistence and application operations.
-   Patient number generator.
-   Creator-scoped search, list, detail, and edit behavior.
-   Concurrency and authorization test evidence.

### Acceptance Criteria

-   Eligible users can explicitly create Patient Profiles.
-   Creator attribution is server-assigned.
-   A patient without an account can be represented.
-   Duplicate and concurrent creation cannot produce duplicate role
    profiles or patient numbers.
-   Creators can access only their own created Patient Profiles.
-   List responses omit phone numbers and addresses.
-   No clinical or Care Network access is granted.

------------------------------------------------------------------------

## WP07 --- Caregiver Profile

### Objective

Implement explicit self-creation and owner-only viewing of Caregiver
Profiles.

### Tasks

1.  Implement Caregiver Profile persistence.
2.  Verify authenticated account ownership.
3.  Verify Personal Profile completion.
4.  Verify initial Caregiver role selection.
5.  Implement explicit create operation.
6.  Enforce one Caregiver Profile per Personal Profile.
7.  Implement idempotent duplicate-create behavior.
8.  Implement owner-only viewing.
9.  Implement administrative read-only viewing through AccessControl.
10. Add transaction, feature, and authorization tests.

### Constraints

-   Caregiver Profile requires an account-linked Personal Profile.
-   It is created by the owner, not by an administrator.
-   Role selection alone does not create the profile.
-   No separate Caregiver Profile edit interface is introduced.
-   No professional fields, specialties, credentials, or status fields
    are added.
-   Do not grant access to patient profiles or clinical data through
    Caregiver Profile existence.

### Deliverables

-   Caregiver Profile persistence and creation operation.
-   Owner-only view.
-   Administrative read-only view.
-   Automated test evidence.

### Acceptance Criteria

-   Only an eligible owner can create their own Caregiver Profile.
-   Incomplete profiles and unselected roles are rejected.
-   Duplicate creation does not create duplicate records.
-   Another caregiver cannot view the profile.
-   Administrators cannot edit it.
-   No care relationship or clinical permission is created.

------------------------------------------------------------------------

## WP08 --- Administrative Access and Audit

### Objective

Implement the narrow administrative capabilities approved for SP-003.

### Tasks

1.  Use approved permission identifiers: `usermanagement.personal_profiles.view_any`, `usermanagement.patient_profiles.view_any`, `usermanagement.caregiver_profiles.view_any`, and `usermanagement.profile_phone_numbers.delete`; confirm the AccessControl adapter contract.
2.  Implement permission-gated administrative profile search.
3.  Implement permission-gated read-only detail views.
4.  Implement the explicitly approved administrative phone-number
    deletion exception.
5.  Integrate all relevant operations with Audit.
6.  Restrict Audit History retrieval to authorized administrators
    through the Audit contract.
7.  Add positive and negative authorization tests.
8.  Add audit-failure tests according to the approved consistency
    strategy.

### Constraints

-   Administrators are read-only for profile data by default.
-   The only approved administrative mutation is phone-number deletion
    with audit.
-   Administrators cannot edit names, DOB, gender, address, patient number, creator attribution, or role-profile associations. Profile-photo functionality is deferred to V2.
-   AccessControl permission does not override UserManagement resource
    and field-level rules.
-   UserManagement does not create a parallel audit store.

### Deliverables

-   Administrative search and read-only views.
-   Narrow phone deletion operation.
-   Audit integration and test evidence.

### Acceptance Criteria

-   Search and view require appropriate AccessControl permissions.
-   Unauthorized administrative requests are denied.
-   All administrative profile edits are denied except phone deletion.
-   Phone deletion records actor, time, affected resource, and required
    actor, action, affected resource, and timestamp only; no phone value or old/new personal-data values are retained under the MVP audit policy.
-   Audit History is not exposed to ordinary users or creators.

------------------------------------------------------------------------

## WP09 --- Security and Integration Hardening

### Objective

Validate the integrated module against cross-module boundaries, privacy
rules, and adversarial request patterns.

### Tasks

1.  Review all routes, controllers, application services, and API
    resources for authorization enforcement.
2.  Test direct identifier manipulation and IDOR scenarios.
3.  Verify server-side profile-completion restrictions.
4.  Verify API response field minimization.
5.  Verify no direct access to other modules' private tables.
6.  Verify no implicit Care Network, consent, Healthcare, or Monitoring
    authorization.
7.  Verify safe integration failure behavior.
8.  Review logging and exception responses for personal-data leakage.
9.  Verify profile photos are absent from MVP schema and workflows (V2 deferral).
10. Resolve security findings before acceptance or submit documented
    deferrals for owner decision.

### Deliverables

-   Security review checklist.
-   Negative authorization test results.
-   Cross-module boundary verification.
-   Findings and remediation report.

### Acceptance Criteria

-   No known critical/high authorization or privacy defect remains
    unresolved without explicit owner-approved deferral.
-   Direct requests cannot bypass access policy.
-   No sensitive information is leaked through errors or list responses.
-   Cross-module boundaries are preserved.

------------------------------------------------------------------------

## WP10 --- Regression, Acceptance, and Closure Preparation

### Objective

Establish evidence that SP-003 meets its approved requirements and is
ready for owner acceptance.

### Tasks

1.  Run all SP-003 unit, feature, integration, database, security, and
    concurrency tests.
2.  Run relevant Identity/SP-002 regression tests.
3.  Run relevant Audit/SP-001 regression tests.
4.  Run relevant AccessControl and application regression tests.
5.  Review migrations and database state.
6.  Review changed files and module boundaries.
7.  Record test results, skipped tests, blocked tests, and known
    limitations.
8.  Prepare implementation summary and proposed commit boundary.
9.  Present results to the owner for review.
10. Create the closure report only after implementation is complete and
    the owner has reviewed the evidence.

### Deliverables

-   Full test execution report.
-   Regression evidence.
-   Known limitations and deferrals.
-   Changed-file and migration summary.
-   Owner acceptance record.
-   Closure report preparation inputs.

### Acceptance Criteria

-   Mandatory tests pass.
-   Critical and high defects are resolved or explicitly deferred by the
    owner with documented risk.
-   Regression suite passes or failures are explained and accepted
    through the project decision process.
-   No unapproved scope expansion exists.
-   Owner explicitly accepts the implementation result.

------------------------------------------------------------------------

## 7. Dependency Graph

``` mermaid
flowchart TD
    G0[ G0: Baseline Accepted ] --> WP01[WP01: Module Foundation]
    WP01 --> WP02[WP02: Personal Profile Persistence]
    WP02 --> WP03[WP03: Identity Registration Integration]
    WP02 --> WP05[WP05: Initial Role Selection]
    WP02 --> WP04[WP04: Profile Completion and Self-Service]
    WP03 --> WP04
    WP05 --> WP04
    WP04 --> WP06[WP06: Patient Profile]
    WP05 --> WP06
    WP04 --> WP07[WP07: Caregiver Profile]
    WP05 --> WP07
    WP06 --> WP08[WP08: Admin Access and Audit]
    WP07 --> WP08
    WP03 --> WP09[WP09: Security and Integration Hardening]
    WP04 --> WP09
    WP06 --> WP09
    WP07 --> WP09
    WP08 --> WP09
    WP09 --> WP10[WP10: Regression and Acceptance]
```

The graph represents logical dependencies. Work may be parallelized only
where dependencies, shared files, migrations, and review capacity allow
it. Parallel work must not create conflicting schema or contract
changes.

------------------------------------------------------------------------

## 8. Migration and Database Execution Strategy

### 8.1 Migration Order

The migration order follows table dependencies and the approved work-package allocation, using the actual Identity key definition:

1.  **WP02:** `personal_profiles`.
2.  **WP02:** `profile_phone_numbers`.
3.  **WP05:** `personal_profile_role_selections`.
4.  **WP06:** `patient_number_counters` (initialized with the patient sequence row).
5.  **WP06:** `patient_profiles`.
6.  **WP07:** `caregiver_profiles`.

Later-package tables remain forward design until their packages are authorized. If a dependency requires a different migration order, reconcile the plan before execution.

### 8.2 Migration Review

Before each migration is executed:

-   Review table and column definitions.
-   Review nullability and defaults.
-   Review indexes and unique constraints.
-   Review foreign-key targets and delete behavior.
-   Confirm no prohibited lifecycle/status columns are present.
-   Confirm no cross-module private data is duplicated.
-   Confirm the target database is safe.

### 8.3 Data Migration

No legacy profile-data migration is assumed by this plan. If existing
data is discovered, stop and assess it separately. Do not invent a
backfill strategy or modify existing records without owner approval.

### 8.4 Rollback

Each migration should have a reviewed rollback path where technically
safe. Rollback must not be used to erase valid user data in a shared or
production environment. Any production data migration or rollback
requires a separate approved operational procedure.

------------------------------------------------------------------------

## 9. API and UI Implementation Guidance

### 9.1 Interface Scope

Implement only the web and API interfaces required by the approved SRS
and architecture. Do not add public endpoints or administrative
workflows solely for convenience.

### 9.2 Web and API Parity

Authorization and profile-completion rules must be equivalent across web
and API. A feature available through one interface must not create a
bypass through the other.

### 9.3 Validation

Validation rules must be centralized or consistently reused so that web
and API behavior cannot diverge.

### 9.4 Response Minimization

API resources and UI views must expose only fields authorized for the
current actor and required by the current screen or operation.

### 9.5 No UI-Only Security

Hiding links, buttons, or fields is not sufficient. Every protected
operation must be checked by the server.

------------------------------------------------------------------------

## 10. Commit and Review Strategy

### 10.1 Commit Boundaries

Prefer small, logically coherent commits aligned with completed work
packages or meaningful sub-packages.

Potential commit groupings include:

-   Module foundation.
-   Personal Profile schema and persistence.
-   Registration event integration.
-   Personal Profile completion.
-   Role selection.
-   Patient Profile.
-   Caregiver Profile.
-   Administrative access and audit.
-   Security hardening and tests.

These are suggested groupings, not mandatory commit messages or a
requirement to create exactly this number of commits.

### 10.2 Before Each Commit

Review:

-   Changed and untracked files.
-   Diff for secrets, generated files, unrelated changes, and accidental
    edits.
-   Migration correctness.
-   Relevant tests.
-   Scope compliance.
-   Documentation updates.

### 10.3 Owner Review

Provide the owner with a concise report containing:

-   Work package completed.
-   Files created or modified.
-   Migrations added.
-   Tests run and results.
-   Known limitations or deferred items.
-   Proposed commit message and boundary.

Do not commit, push, merge, or deploy unless separately authorized under
the project's workflow.

------------------------------------------------------------------------

## 11. Risk Register

  ---------------------------------------------------------------------------
  ID                Risk                 Impact            Mitigation
  ----------------- -------------------- ----------------- ------------------
  R-01              Role-selection       Approved storage  Verify schema and
                    persistence          contract           immutable selection
                    implementation risk                    behavior in WP05                             

  R-02              Identity event       Registration      Implement approved
                    delivery failure    profile missing   after-commit event;
                                                           preserve account and
                                                           handler idempotency           before WP03

  R-03              User key type        Migration or FK   Confirm Identity
                    mismatch             failure           schema before WP02

  R-04              Patient number       Duplicate patient Use approved
                    concurrency race     numbers           atomic
                                                           counter/sequence
                                                           and concurrency
                                                           tests

  R-05              Creator scope        Unauthorized      Enforce scoped
                    implemented only in  patient data      server-side
                    UI                   access            queries and
                                                           negative tests

  R-06              Admin permissions    Unauthorized      Enforce
                    too broad            profile mutation  AccessControl plus
                                                           field/resource
                                                           policy

  R-07              Audit persistence    Missing audit     Use existing
                    failure               record            Fail-Open recorder;
                                                           verify operational
                                                           failure logging

  R-08              Photo support       Scope expansion   Keep all photo
                    enters MVP             risk             fields and workflows
                                                           deferred to V2

  R-09              Incomplete-profile   Access-control    Central
                    restriction misses   bypass            server-side
                    API routes                             enforcement and
                                                           API tests

  R-10              Direct cross-module  Architecture      Contract-based
                    table access creates violation         integration and
                    coupling                               architecture
                                                           review

  R-11              Existing uncommitted Loss of owner     Baseline
                    work is overwritten  work              inspection and
                                                           strict
                                                           changed-file
                                                           review

  R-12              Test commands target Data loss         Verify database
                    wrong database                         target before
                                                           destructive/test
                                                           commands
  ---------------------------------------------------------------------------

------------------------------------------------------------------------

## 12. Definition of Done

A work package is done only when:

-   Its approved scope is implemented.
-   Relevant automated tests pass.
-   Database changes are reviewed and safely applied where applicable.
-   Authorization and validation are enforced server-side.
-   No unrelated files or behaviors are changed.
-   Relevant documentation is updated.
-   Known limitations are recorded.
-   The work package's acceptance criteria are demonstrated.
-   Owner review is completed where required by the project workflow.

SP-003 as a whole is done only when WP01--WP10 are complete, mandatory
tests and regression checks meet the approved exit criteria, all
deferrals are documented, and the owner explicitly accepts the result.

------------------------------------------------------------------------

## 13. Execution Gates

  -----------------------------------------------------------------------
  Gate              Name              Required Evidence Approval
  ----------------- ----------------- ----------------- -----------------
  G0                Baseline Accepted Repository,       Owner
                                      contracts,        
                                      environment, and  
                                      test baseline     
                                      report            

  G1                Foundation        Module structure  Owner
                    Accepted          and architecture  
                                      checks            

  G2                Data Model Ready  Approved schema,  Owner
                                      migration review, 
                                      integrity tests      

  G3                Identity          Event contract,   Owner
                    Integration       idempotency,      
                    Accepted          retry tests       

  G4                Role Eligibility  Approved role     Owner
                    Accepted          storage and       
                                      eligibility tests 

  G5                Personal Profile  Completion,       Owner
                    Accepted          self-service,     
                                      web/API           
                                      enforcement tests 

  G6                Role Profiles     Patient and       Owner
                    Accepted          Caregiver         
                                      behavior,         
                                      numbering,        
                                      creator-scope     
                                      tests             

  G7                Admin and Audit   Permission matrix Owner
                    Accepted          and audit         
                                      evidence          

  G8                Security Accepted Negative tests    Owner
                                      and cross-module  
                                      boundary review   

  G9                SP-003 Acceptance Full test report, Owner
                                      regression,       
                                      limitations,      
                                      owner review      
  -----------------------------------------------------------------------

A gate cannot be considered passed solely because code has been written.
Required evidence must be presented and reviewed.

------------------------------------------------------------------------

## 14. Deferred Work and Change Control

### 14.1 Deferred to V2

The following remain outside this implementation plan:

-   Patient-account linking and identity matching.
-   Care Network invitations, consent, relationships, and delegation.
-   Post-completion role changes.
-   Adding unselected roles.
-   Profile lifecycle operations.
-   Duplicate-person detection.
-   Administrative general-purpose editing.
-   Phone labels and primary-phone designation.
-   Patient Profile administrative notes.
-   Professional caregiver profile data.
-   Clinical and monitoring functionality.
-   Advanced operational retry infrastructure unless separately
    approved.

### 14.2 Change Control

Any proposed change to approved scope, data ownership, authorization,
schema, or integration contracts must be documented and approved before
implementation.

A change that affects multiple documents requires those documents to be
reconciled. Do not implement a local change that silently contradicts
another approved document.

### 14.3 Defect Versus Change

A defect is behavior that violates an approved requirement. A new
capability or altered business rule is a change request, not a defect
fix.

------------------------------------------------------------------------

## 15. Traceability

  -----------------------------------------------------------------------
  Implementation Work Package         Governing Documents
  ----------------------------------- -----------------------------------
  WP01 --- Module Foundation          Scope, Architecture

  WP02 --- Personal Profile           SRS, Architecture, Data Model
  Persistence                         

  WP03 --- Registration Integration   SRS, Architecture, Integration
                                      Contracts

  WP04 --- Profile Completion         SRS, Authorization and Privacy,
                                      Test Strategy; depends on WP05 role storage

  WP05 --- Role Selection             SRS, Data Model, Decision Log

  WP06 --- Patient Profile            SRS, Data Model, Authorization and
                                      Privacy, Test Strategy

  WP07 --- Caregiver Profile          SRS, Data Model, Authorization and
                                      Privacy, Test Strategy

  WP08 --- Admin and Audit            Authorization and Privacy,
                                      Integration Contracts, Test
                                      Strategy

  WP09 --- Security Hardening         Architecture, Authorization and
                                      Privacy, Integration Contracts,
                                      Test Strategy

  WP10 --- Regression and Acceptance  Test Strategy, Scope, all approved
                                      SP-003 documents
  -----------------------------------------------------------------------

### 15.1 Related Documents

-   `00-SP003-SCOPE.md`
-   `01-SP003-SRS.md`
-   `02-SP003-ARCHITECTURE.md`
-   `03-SP003-DATA-MODEL.md`
-   `04-SP003-AUTHORIZATION-AND-PRIVACY.md`
-   `05-SP003-INTEGRATION-CONTRACTS.md`
-   `06-SP003-TEST-STRATEGY.md`
-   `08-SP003-DECISION-LOG.md`
-   `09-SP003-CLOSURE-REPORT.md` (created after implementation)

------------------------------------------------------------------------

## Approval

  Role                  Name   Status           Date
  --------------------- ------ ---------------- ------
  Project Owner                Approved 2026-11-16   
  Architecture Review          Pending review   
  QA / Test Review             Pending review   

**End of Document**
