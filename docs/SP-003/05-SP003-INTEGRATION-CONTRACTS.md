# SP-003 --- Integration Contracts

## UserManagement Module

**Document ID:** SP003-INTEGRATION-CONTRACTS\
**File:** `05-SP003-INTEGRATION-CONTRACTS.md`\
**Version:** 1.3\
**Status:** Approved integration baseline — WP05 Owner Accepted & Closed; WP04 implementation remains not started\
**Project:** SANAD AI\
**Module:** UserManagement\
**Related Work Package:** SP-003 --- UserManagement (Manage Profiles)\
**Document Type:** Inter-Module Integration and Contract Specification

------------------------------------------------------------------------

## Document Control

  Field         Value
  ------------- ---------------------------------------------
  Document ID   SP003-INTEGRATION-CONTRACTS
  Version       1.3
  Status        Approved integration baseline — WP05 Owner Accepted & Closed; WP04 implementation remains not started
  Owner         SANAD AI Project Owner
  Scope         SP-003 UserManagement integration contracts
  Supersedes    None
  Approval      Project Owner approved the integration baseline and accepted WP05 as closed on 2026-11-17; WP04 implementation is not authorized by this status update

### Revision History

  -----------------------------------------------------------------------
  Version                 Date                    Description
  ----------------------- ----------------------- -----------------------
  1.0                     2026-11-16              Initial integration
                                                  contract specification
                                                  for SP-003
  1.1                     2026-11-16              Consolidated approved SP-003 decisions O-001 through O-012 and D-097 through D-101.
  1.2                     2026-11-16              Aligned completion, phone, incomplete-profile, audit, and WP05 integration rules with owner-approved decisions D-109 through D-113.
  1.3                     2026-11-17              Recorded WP05 Owner Accepted & Closed, its published application contract, and the transaction-boundary and MySQL-verification caveats.

  -----------------------------------------------------------------------

------------------------------------------------------------------------

**Revision 1.1 (2026-11-16):** Owner-approved decisions O-001 through O-012 reconciled. This documentation approval does not authorize implementation.

**Revision 1.2 (2026-11-16):** Recorded the approved WP04 self-service, incomplete-profile, audit-minimization, and WP05 contract boundary requirements in D-109 through D-113. This update does not authorize implementation.

**Revision 1.3 (2026-11-17):** Recorded WP05 Owner Accepted & Closed and the available `InitialRoleSelectionContract` operations. WP04 consumers must preserve the documented transaction boundary. MySQL-specific schema and row-locking behavior remain unverified; SQLite results do not establish MySQL concurrency guarantees. WP04 remains not started and requires its own authorization.

## 1. Purpose and Scope

### 1.1 Purpose

This document defines the integration boundaries and contracts required
for the UserManagement module in SP-003.

It specifies how UserManagement interacts with Identity, AccessControl,
Audit, and other SANAD AI modules without taking ownership of their data
or bypassing their interfaces.

The document is intended to guide implementation planning, module
integration, automated testing, and future maintenance.

### 1.2 In Scope

-   Identity-to-UserManagement registration-completion integration.
-   Creation of a Personal Profile after successful user registration.
-   Idempotent profile-creation behavior and handling of transient
    failures.
-   UserManagement's use of authenticated identity context.
-   Authorization checks through AccessControl.
-   Audit event integration.
-   Boundaries with SANAD Care Network, Healthcare, Monitoring, and
    Notifications.
-   Contract validation, failure behavior, and integration testing
    expectations.

### 1.3 Out of Scope

-   Implementation of Identity authentication, registration,
    verification, passwords, sessions, or account lifecycle.
-   Implementation of roles and permissions inside AccessControl.
-   Caregiver invitations, care relationships, consent, delegation, or
    patient-account linking.
-   Clinical records and monitoring data.
-   Notification delivery implementation.
-   Advanced Outbox and retry infrastructure; these are deferred.
-   New public API endpoints unless explicitly included in the approved
    SP-003 implementation plan.

### 1.4 Normative Language

**MUST** and **MUST NOT** indicate mandatory requirements. **SHOULD**
and **SHOULD NOT** indicate recommended behavior. **MAY** indicates an
optional behavior.

A contract marked **Approved Boundary** reflects an established
module-ownership decision. A contract marked **Proposed Contract** is a
design specification for owner review and is not an implementation
authorization until approved.

------------------------------------------------------------------------

## 2. Integration Principles

### 2.1 Module Ownership

Each module remains the sole owner of its private data and business
rules:

  -----------------------------------------------------------------------
  Module                              Owns
  ----------------------------------- -----------------------------------
  Identity                            User accounts, authentication,
                                      verification, passwords, sessions,
                                      account lifecycle and account
                                      status

  UserManagement                      Personal Profiles, Patient
                                      Profiles, Caregiver Profiles,
                                      profile completion

  AccessControl                       Roles and permissions

  SANAD Care Network                  Invitations, care relationships,
                                      consent, delegations, care-access
                                      authorization

  Healthcare                          Clinical records and health
                                      information

  Monitoring                          Glucose and blood pressure readings
                                      and monitoring workflows

  Audit                               Audit-log persistence and
                                      authorized audit-history access

  Notifications                       Message delivery and notification
                                      infrastructure
  -----------------------------------------------------------------------

### 2.2 No Direct Cross-Module Table Access

UserManagement MUST NOT directly read or write another module's private
tables to perform an integration.

Other modules MUST NOT directly write UserManagement-owned profile
tables.

Integrations MUST use approved events, application services, or explicit
module contracts.

### 2.3 No Cross-Module Ownership Transfer

An integration call or event does not transfer ownership of the source
data. For example, Identity's registration event informs UserManagement
that a user registration has completed; it does not make UserManagement
an owner of the user account.

### 2.4 Minimal Data Exchange

Contracts MUST exchange only the data needed by the receiving module.
Authentication secrets, passwords, verification tokens, and unrelated
personal data MUST NOT be included in profile-creation events.

### 2.5 Explicit Failure Semantics

Every integration MUST define what happens when the receiving module is
unavailable, the request is invalid, or a duplicate request is received.
Failure MUST NOT silently create inconsistent ownership or duplicate
profile records.

------------------------------------------------------------------------

## 3. Integration Context

### 3.1 Primary SP-003 Integration

The primary lifecycle integration is:

1.  Identity completes the registration process.
2.  Identity emits `UserRegistrationCompleted`.
3.  UserManagement receives the event.
4.  UserManagement creates the Personal Profile associated with the
    registered user.
5.  The Personal Profile initially has incomplete required personal data
    because registration does not collect the user's name, date of
    birth, or gender.
6.  The user completes the required profile data after signing in.
7.  UserManagement updates `profile_completion_status` based on the
    required data.

### 3.2 Context Diagram

``` mermaid
flowchart LR
    I[Identity Module] -->|UserRegistrationCompleted| U[UserManagement]
    U -->|Authorization check| A[AccessControl]
    U -->|Audit event| AU[Audit]
    U -.->|No direct data access| C[SANAD Care Network]
    U -.->|No direct data access| H[Healthcare]
    U -.->|No direct data access| M[Monitoring]
    U -.->|Approved notification integration only| N[Notifications]
```

### 3.3 Integration Direction

-   Identity initiates the registration-completion notification.
-   UserManagement owns the resulting Personal Profile creation.
-   UserManagement requests permission decisions from AccessControl
    where required.
-   UserManagement sends relevant audit events through the Audit
    contract.
-   UserManagement does not use the creator attribution field as a
    substitute for Care Network authorization.

------------------------------------------------------------------------

## 4. Identity Integration Contract

### 4.1 Contract Name

`UserRegistrationCompleted`

### 4.2 Contract Status

**Approved Boundary:** Identity is responsible for notifying
UserManagement after successful registration completion. UserManagement
is responsible for creating the Personal Profile. Identity MUST NOT
write UserManagement tables.

**Approved Contract (O-011):** Identity dispatches the event after the successful account database commit using Laravel after-commit event handling. The event payload contains `user_id` and `occurred_at`.

### 4.3 Trigger

Identity emits the event only after the registration workflow has
reached its defined successful completion point, including the required
email verification step.

The event is dispatched only after the account database transaction commits. The event uses Laravel after-commit event handling. Adding this notification does not change the account lifecycle or allow a post-commit profile failure to roll back the account.

### 4.4 Proposed Event Payload

The event payload contains only:

| Field | Required | Description |
|---|---|---|
| `user_id` | Yes | Identity account identifier, matching the existing unsigned bigint key. |
| `occurred_at` | Yes | Timestamp at which registration completion was recorded. |

The event class name identifies the event type. No password, verification token, credential, or unnecessary personal data is included.

### 4.5 Data That MUST NOT Be Included

The event MUST NOT include:

-   Password or password hash.
-   Email verification token.
-   Session token or API token.
-   Authentication secrets.
-   User-supplied profile fields that Identity does not own.
-   Clinical or monitoring data.
-   Unnecessary account metadata.

The event's purpose is to identify the completed registration and allow
UserManagement to create the corresponding Personal Profile.

### 4.6 UserManagement Consumer Behavior

Upon receiving a valid event, UserManagement MUST:

1.  Validate the event type and required fields.
2.  Confirm that the referenced account identifier is present and
    structurally valid.
3.  Check whether a Personal Profile already exists for that `user_id`.
4.  If none exists, create one with the required association to the
    account.
5.  Set `profile_completion_status` to `incomplete` because required
    personal data has not yet been collected.
6.  Avoid inventing placeholder names, dates of birth, or gender values.
7.  Treat repeated delivery of the same event as safe and idempotent.

The Personal Profile may have `full_name = NULL` at this stage. Required
completion fields are governed by the SP-003 SRS and Data Model.

### 4.7 Duplicate Event Handling

If the same event is delivered more than once, UserManagement MUST NOT
create duplicate Personal Profiles.

The unique association between `personal_profiles.user_id` and the
account, together with an idempotent application-level operation, MUST
protect against duplicate creation.

If a profile already exists for the referenced account, the consumer
MUST treat the event as already handled or return an equivalent
non-error duplicate result. It MUST NOT overwrite existing profile data.

### 4.8 Transient Failure Handling

If Personal Profile creation fails because of a transient failure:

-   The Identity account remains successfully registered.
-   The failure MUST NOT cause UserManagement to delete or roll back the
    Identity account.
-   Personal Profile creation remains incomplete/pending until successfully handled; safe idempotent re-invocation is supported, but advanced automatic retry/Outbox infrastructure is deferred.
-   Any event redelivery or handler re-invocation MUST be idempotent.
-   The user MUST remain restricted from main application functionality
    until the required Personal Profile exists and is complete, subject
    to the approved profile-completion policy.
-   The incomplete-profile server-side allowlist permits logout, the
    completion page, viewing/editing the user's own Personal Profile,
    and managing their own phone numbers and address. Dashboard,
    healthcare, Care Network management, and administrative functions
    are blocked. Blocked web requests redirect to the completion page;
    blocked API requests return HTTP 403 with `PROFILE_INCOMPLETE`.
    Exact route names, methods, and endpoint mappings are WP04 detailed-
    design decisions and do not expand this allowlist. (WP04-D03; D-111.)

Advanced Outbox and retry infrastructure are deferred. The event handler is idempotent and may be safely invoked again to complete a missing profile; the operational re-invocation and diagnostics are implementation details. No profile failure may roll back the committed account.

### 4.9 Permanent or Invalid Event Failure

An event with missing required fields or an unsupported event type MUST
be rejected or quarantined according to the application's established
event-handling conventions. It MUST NOT result in a partially populated
profile.

The implementation MUST provide enough diagnostic information for
investigation without logging secrets or unnecessary personal data.

### 4.10 Identity Responsibilities

Identity MUST:

-   Remain the owner of the user account.
-   Publish the registration-completion notification through the agreed
    integration.
-   Avoid writing UserManagement tables.
-   Avoid assuming that successful account registration means the
    Personal Profile is complete.

Identity MUST NOT:

-   Create or update Personal Profiles directly.
-   Populate profile fields owned by UserManagement.
-   Set `profile_completion_status`.
-   Use UserManagement tables to determine account authentication state.

------------------------------------------------------------------------

## 5. Authenticated User Context Contract

### 5.1 Purpose

UserManagement needs a trusted account identity for owner-scoped profile
operations and creator-scoped Patient Profile operations.

### 5.2 Source of Identity

The authenticated user identifier MUST be supplied by the trusted
authentication context established by Identity, through the
application's approved web-session or API-authentication mechanism.

A client-supplied `user_id`, `created_by_user_id`, or owner identifier
MUST NOT be trusted as proof of actor identity.

### 5.3 UserManagement Responsibilities

UserManagement MUST:

-   Obtain the authenticated actor from the trusted application context.
-   Use that actor identifier for own-profile scoping.
-   Set `created_by_user_id` from the authenticated actor when creating
    a Patient Profile.
-   Reject or ignore attempts to override creator attribution through
    ordinary client input.
-   Avoid managing sessions, credentials, or account status.

### 5.4 Missing or Invalid Context

If a protected operation has no valid authenticated actor, the operation
MUST be denied and handled through Identity's established authentication
response behavior.

Internal system operations must use an explicitly defined trusted
invocation path and MUST NOT impersonate a normal user through
client-supplied identifiers.

------------------------------------------------------------------------

## 6. AccessControl Integration Contract

### 6.1 Ownership Boundary

AccessControl owns role and permission definitions and their assignment
to accounts. UserManagement owns resource-level profile rules.

### 6.2 Permission Checks

Where an operation requires an administrative capability, UserManagement
MUST check the relevant AccessControl permission through the approved
integration.

At minimum, permission checks are required for:

-   Administrative profile search.
-   Administrative profile viewing.
-   Administrative phone-number deletion.
-   Authorized Audit History access, through the relevant owning module.

The owner-approved permission identifiers are `usermanagement.personal_profiles.view_any`, `usermanagement.patient_profiles.view_any`, `usermanagement.caregiver_profiles.view_any`, and `usermanagement.profile_phone_numbers.delete`. The AccessControl adapter must use the owning module’s published permission-check contract.

### 6.3 Two-Layer Authorization

Administrative operations require both:

1.  The applicable AccessControl permission.
2.  The UserManagement policy for the specific resource and operation.

A broad permission MUST NOT override the explicit SP-003 rule that
administrators are read-only except for phone-number deletion.

### 6.4 Role Selection Is Not Resource Authorization

### 6.4.1 WP05 Role-Selection Application Contract

WP05 owns initial role-selection persistence and management. WP05 is Owner
Accepted & Closed. WP04 uses only the UserManagement-owned
`InitialRoleSelectionContract`, which exposes `replaceForProfile`,
`hasValidInitialSelectionForCompletion`, and `isEligibleForRoleProfile`.
WP04 MUST NOT access WP05 tables or internal models, create a duplicate
role-selection representation, or implement selection persistence.
Completion and role-profile eligibility checks lock the Personal Profile
row; the caller must keep the same transaction open through the completion
state write or role-profile insert. MySQL-specific schema and row-locking
behavior remain unverified; SQLite results do not establish MySQL
concurrency guarantees. WP05 remains a prerequisite wherever this
integration is required, but its closure does not authorize WP04
implementation (`WP05 → WP04`). (WP04-D05; D-113.)

A selected Patient or Caregiver role is not, by itself, a grant to view
or edit arbitrary Patient Profiles.

The existence of a Caregiver Profile is not a Care Network relationship
and does not authorize clinical access.

### 6.5 Failure Behavior

If AccessControl cannot provide a required permission decision,
UserManagement MUST fail closed for the protected operation. It MUST NOT
assume permission.

------------------------------------------------------------------------

## 7. Audit Integration Contract

### 7.1 Ownership Boundary

Audit owns audit-log persistence, retrieval, and audit-history access
controls.

UserManagement is responsible for identifying relevant profile actions
and invoking the approved Audit integration.

### 7.2 Events to Audit

For MVP, the integration must record significant profile changes using:

-   Actor.
-   Action.
-   Affected profile/resource.
-   Timestamp.
-   No old/new personal-data values or detailed per-field changes.

The administrative deletion of a profile phone number MUST always be
audited.

### 7.3 MVP Audit Facts (Conceptual; Not an Audit API Schema)

The following is a conceptual event shape, not a finalized Audit API
schema:

  ------------------------------------------------------------------------
  Information                               Required Description
  --------------------- ---------------------------- ---------------------
  Actor identifier                               Yes Authenticated actor
                                                     responsible for the
                                                     action

  Action name                                    Yes Specific profile
                                                     operation

  Resource type                                  Yes Personal Profile,
                                                     Patient Profile,
                                                     Caregiver Profile, or
                                                     phone record

  Resource identifier                            Yes Identifier of the
                                                     affected resource

  Occurred timestamp                             Yes Time of the action

  Changed fields / value details                No   Excluded from MVP
  Context/correlation                            No  Not required for
  identifier                                         MVP audit record
  ------------------------------------------------------------------------

Use the existing Audit contract without new event schemas, metadata
keys, or persistence. Support for actor, action, resource, and timestamp
must be verified against the current contract; record any unsupported
required fact as a compatibility gap for review. Old/new values and
detailed change data are not an MVP requirement. (WP04-D04; D-112.)

### 7.4 Audit Failure

UserManagement uses the existing `AuditRecorder` contract and its Fail-Open behavior. If Audit persistence fails, the primary authorized business operation is not blocked solely by that failure; the existing Audit recorder reports the failure through operational logging. Authentication, authorization, and business validation remain mandatory. No parallel audit persistence is introduced. Event names and metadata mapping must be verified against the Audit contract and metadata allowlist before being documented as final.

### 7.5 Audit History

UserManagement MUST NOT create its own audit-history store. Audit
History access is restricted to authorized administrators under the
Audit module's access policy.

------------------------------------------------------------------------

## 8. SANAD Care Network Boundary

### 8.1 Ownership

SANAD Care Network owns invitations, requests, care relationships,
consent, authorized representatives, delegations, and care-access
permissions.

### 8.2 UserManagement Restrictions

UserManagement MUST NOT:

-   Create care relationships as a side effect of Patient Profile
    creation.
-   Treat `created_by_user_id` as a care relationship.
-   Infer patient consent from data entry by a caregiver.
-   Grant clinical access because a user created a Patient Profile.
-   Query or mutate Care Network private tables directly.
-   Implement patient-account linking as part of SP-003.

### 8.3 Future Integration

If a future workflow requires profile information in a Care Network
operation, it must use an explicitly approved contract and the Care
Network's authorization rules. This future possibility does not expand
SP-003 scope.

------------------------------------------------------------------------

## 9. Healthcare and Monitoring Boundaries

### 9.1 Healthcare

Healthcare owns clinical records and health information. UserManagement
MUST NOT create, update, or retrieve clinical data as part of
profile-management operations.

### 9.2 Monitoring

Monitoring owns glucose and blood pressure readings and monitoring
workflows. UserManagement MUST NOT access or modify monitoring records
as a consequence of profile access.

### 9.3 Authorization Independence

A successful UserManagement authorization decision MUST NOT be reused as
a Healthcare or Monitoring authorization decision.

The owning module MUST independently evaluate its applicable
authorization requirements, including Care Network relationship and
consent requirements where relevant.

------------------------------------------------------------------------

## 10. Notifications Boundary

Notifications owns message delivery and notification infrastructure.

UserManagement MAY invoke an approved Notifications contract when a
future or approved profile workflow requires notification delivery. It
MUST NOT:

-   Send messages by directly accessing Notifications-owned storage.
-   Store or manage delivery credentials.
-   Treat notification delivery as proof of consent or authorization.
-   Assume that a notification was delivered merely because a request
    was submitted.

No new notification workflow is introduced by this SP-003 contract
document unless separately approved.

------------------------------------------------------------------------

## 11. Contract Validation and Error Semantics

### 11.1 Input Validation

Every integration input MUST be validated at the receiving module
boundary.

Validation includes:

-   Required fields.
-   Supported event or operation type.
-   Identifier format consistent with the owning module.
-   Timestamp format where applicable.
-   Authorization context where required.
-   Rejection of unexpected sensitive fields.

### 11.2 Idempotency

The Identity registration-completion integration MUST be idempotent.

Repeated delivery or retry MUST NOT create duplicate Personal Profiles
or overwrite existing user-entered profile data.

Patient Profile and Caregiver Profile creation are also independently
idempotent under their approved business rules: if the corresponding
profile already exists, the operation returns a clear existing-profile
result rather than creating a duplicate.

### 11.3 Transaction Boundaries

Patient Profile creation and Caregiver Profile creation are independent
atomic transactions. Neither operation should partially create its own
profile record.

Personal Profile creation in response to registration is a separate
UserManagement operation. Failure does not roll back the already
successful Identity account.

### 11.4 Error Categories

The implementation SHOULD distinguish at least:

-   Invalid contract input.
-   Missing or invalid authenticated context.
-   Permission denied.
-   Resource not found or not accessible.
-   Duplicate/already-exists result.
-   Temporary dependency failure.
-   Permanent processing failure.
-   Internal unexpected failure.

Client responses MUST avoid exposing internal implementation details or
protected data.

### 11.5 Correlation and Diagnostics

Where the application's infrastructure supports it, integration
operations SHOULD carry a correlation identifier or event identifier to
support tracing.

Diagnostics MUST NOT include passwords, tokens, verification secrets, or
unnecessary personal information.

------------------------------------------------------------------------

## 12. Integration Security Requirements

1.  Module integrations MUST use trusted internal interfaces.
2.  Client input MUST NOT be allowed to impersonate an internal module
    or authenticated user.
3.  UserManagement MUST validate the Identity event before processing
    it.
4.  UserManagement MUST NOT accept passwords, tokens, or authentication
    secrets in the registration event.
5.  Administrative actions MUST pass AccessControl checks and
    UserManagement resource-level checks.
6.  Failure to obtain a required authorization decision MUST result in
    denial.
7.  Audit integration MUST capture the required actor and action
    context.
8.  Creator attribution MUST be assigned from the trusted authenticated
    actor, not from an untrusted request field.
9.  Cross-module private tables MUST NOT be queried or mutated directly.
10. Integration errors MUST not leak profile data or internal secrets.
11. Events and internal requests MUST be protected against duplicate
    processing where duplicate delivery is possible.
12. Profile access MUST remain separate from Care Network consent and
    clinical authorization.

------------------------------------------------------------------------

## 13. Integration Test Requirements

Integration tests for SP-003 MUST demonstrate at least the following.

### 13.1 Identity to UserManagement

-   A valid `UserRegistrationCompleted` event results in one Personal
    Profile associated with the correct user.
-   The new Personal Profile starts incomplete.
-   No placeholder personal data is generated.
-   Re-delivery does not create a duplicate profile.
-   An existing profile is not overwritten by duplicate event delivery.
-   A transient UserManagement failure does not delete or invalidate the
    Identity account.
-   Re-invoking the idempotent handler after a transient failure can complete profile creation without duplication; no advanced automatic retry or Outbox infrastructure is required in MVP.
-   An invalid event is rejected without creating a profile.

### 13.2 Authenticated Context

-   Own-profile operations use the trusted authenticated user
    identifier.
-   A client cannot impersonate another user by changing a submitted
    user identifier.
-   `created_by_user_id` is assigned from the authenticated actor.
-   An unauthenticated request cannot perform a protected profile
    operation.

### 13.3 AccessControl

-   Administrative search requires the relevant permission.
-   Administrative viewing requires the relevant permission.
-   Administrative phone deletion requires the specific permission and
    resource-level policy.
-   Missing or failed permission evaluation results in denial.
-   A permission to view does not grant permission to edit.

### 13.4 Audit

-   Significant profile changes produce the required audit information.
-   Administrative phone deletion produces an audit record.
-   The audit actor is the actual authenticated administrator.
-   Audit persistence failure follows the existing Fail-Open AuditRecorder contract and operational logging behavior.
-   UserManagement does not persist a duplicate audit log.

### 13.5 Cross-Module Boundaries

-   Creating a Patient Profile does not create a Care Network
    relationship.
-   Creating a Patient Profile does not imply patient consent.
-   Caregiver role selection does not grant access to another patient's
    profile.
-   Profile access does not grant access to Healthcare or Monitoring
    data.
-   UserManagement does not directly access private tables owned by
    other modules.

------------------------------------------------------------------------

## 14. Acceptance Criteria

This document's integration contracts are acceptable for SP-003 when:

1.  Identity remains the sole owner of account and authentication data.
2.  Identity notifies UserManagement after successful registration
    completion.
3.  UserManagement creates the associated Personal Profile without
    Identity writing UserManagement tables.
4.  The registration event contains only the minimum required data.
5.  Personal Profile creation is idempotent.
6.  Transient profile-creation failure preserves the Identity account;
    safe idempotent handler re-invocation can complete profile creation.
7.  Authenticated actor identity is obtained from the trusted Identity
    context.
8.  Creator attribution is set by the server from the authenticated
    actor.
9.  Administrative permission checks are delegated to AccessControl and
    combined with UserManagement resource-level rules.
10. Audit events are sent through the Audit module's approved contract.
11. UserManagement does not create a parallel audit store.
12. No Patient Profile creation operation creates a Care Network
    relationship or implies consent.
13. UserManagement does not directly access private tables belonging to
    other modules.
14. Healthcare and Monitoring authorization remain independent from
    profile authorization.
15. Duplicate and failure scenarios are covered by automated integration
    tests.
16. Exact contract schemas are aligned with the owning modules before
    implementation.

------------------------------------------------------------------------

## 15. Approved Contracts and Remaining Implementation Details

The following owner decisions are closed and govern this integration:

| Contract | Approved behavior | Remaining implementation detail |
|---|---|---|
| Identity event | `UserRegistrationCompleted` is dispatched after successful account DB commit using Laravel after-commit handling; payload has `user_id` and `occurred_at`; UserManagement creation is idempotent; failure cannot roll back account creation. | Safe event-handler diagnostics and re-invocation path. Advanced Outbox/retry infrastructure is deferred. |
| Identity key | `user_id` matches existing unsigned bigint `users.id`. | Serialization follows the existing Laravel event contract. |
| AccessControl | Use `usermanagement.personal_profiles.view_any`, `usermanagement.patient_profiles.view_any`, `usermanagement.caregiver_profiles.view_any`, and `usermanagement.profile_phone_numbers.delete`. | Adapter shape follows the owning AccessControl integration contract. |
| Audit | Use the existing `AuditRecorder` contract and Fail-Open behavior; MVP records actor, action, affected resource, and timestamp only; no parallel persistence or old/new values. | Confirm support for the four required facts during WP04 detailed design; escalate any gap without changing Audit here. |
| Photos | Photo fields, upload, storage, delivery, and access are deferred to V2. | No MVP photo integration. |

Other remaining details include correlation-context propagation using the established project convention and exact internal application-service interfaces. They do not reopen O-001 through O-012.

## 16. Traceability

  -----------------------------------------------------------------------
  Integration Contract                Related SP-003 Decision /
                                      Requirement
  ----------------------------------- -----------------------------------
  `UserRegistrationCompleted`         Identity notifies UserManagement
                                      after successful registration;
                                      UserManagement creates Personal
                                      Profile

  Personal Profile starts incomplete  Registration does not collect
                                      required personal details; no dummy
                                      data

  Idempotent profile creation         One Personal Profile per account;
                                      duplicate delivery must not
                                      duplicate records

  Re-invocation after failure          Preserve Identity account; safely
                                      complete profile creation idempotently

  Trusted authenticated context       User owns own Personal Profile;
                                      creator attribution comes from
                                      authenticated actor

  AccessControl permission checks     Admin search/view permissions and
                                      narrow phone-deletion exception

  Audit integration                   Significant profile changes and
                                      administrative phone deletion are
                                      audited

  Care Network boundary               Creator attribution is not a care
                                      relationship or consent

  Healthcare boundary                 Profile access does not grant
                                      clinical-data access

  Monitoring boundary                 Profile access does not grant
                                      reading access

  Notifications boundary              Notifications owns message delivery

  No direct cross-module table access Modular Monolith module ownership
                                      and integration boundaries

  Independent role-profile            Patient and Caregiver Profile
  transactions                        creation are separate atomic
                                      operations
  -----------------------------------------------------------------------

### 16.1 Related Documents

-   `00-SP003-SCOPE.md`
-   `01-SP003-SRS.md`
-   `02-SP003-ARCHITECTURE.md`
-   `03-SP003-DATA-MODEL.md`
-   `04-SP003-AUTHORIZATION-AND-PRIVACY.md`
-   `06-SP003-TEST-STRATEGY.md` (planned)
-   `07-SP003-IMPLEMENTATION-PLAN.md` (planned)

### 16.2 Traceability Note

Exact requirement identifiers should be inserted after the SRS
identifier scheme is reconciled across the SP-003 documentation set. No
requirement identifiers are invented in this document.

------------------------------------------------------------------------

## Approval

  Role                  Name   Status           Date
  --------------------- ------ ---------------- ------
  Project Owner                Approved 2026-11-16   
  Architecture Review          Pending review   

**End of Document**
