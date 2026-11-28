# Software Architecture Document
## SP-003 — UserManagement: Profile Management

| Document Metadata | Value |
|---|---|
| Document ID | SANAD-SP003-ARCH |
| Document | Software Architecture Document |
| Module | UserManagement — Profile Management |
| Project | SANAD AI |
| Version | 1.1 |
| Status | Approved — documentation baseline; implementation authorization not granted |
| Baseline | Approved SP-003 Scope Definition and reviewed SP-003 SRS |
| Scope Decision | `users.status` write responsibility is excluded from SP-003 |
| Architecture Style | Modular Monolith |
| Prepared for | SANAD AI Project Owner, Architecture, Development, and QA |

## Revision History

| Version | Date | Description |
|---|---|---|
| 1.0 | 2026-11-16 | Initial SP-003 UserManagement architecture baseline. |
| 1.1 | 2026-11-16 | Consolidated and aligned approved decisions O-001 through O-012 and D-097 through D-101. |

> **Document status:** This document defines the intended architecture for SP-003. It is a design baseline, not implementation authorization. It does not authorize code, schema, route, configuration, or database changes.

---

**Revision 1.1 (2026-11-16):** Owner-approved decisions O-001 through O-012 reconciled. This documentation approval does not authorize implementation.

# 1. Introduction

## 1.1 Purpose

This document describes the software architecture for the SP-003 UserManagement Profile Management scope. It translates the approved scope and reviewed SRS into an architectural structure that can guide data modeling, integration design, implementation planning, and verification.

## 1.2 Scope

The architecture covers:
- Personal Profile management.
- Profile completion state and completion enforcement.
- Text phone numbers with duplicate prevention within each profile, and one optional free-text address. Profile photos are deferred to V2.
- Patient Profile creation and management.
- Caregiver Profile creation and owner-only viewing.
- Patient-number allocation.
- Creator-scoped Patient Profile search and access.
- Administrative profile viewing and the narrowly approved phone-number deletion exception.
- Integration with Identity, AccessControl, and Audit contracts.

The architecture does not include:
- Account authentication, credentials, sessions, or account lifecycle.
- Writing or managing `users.status`.
- RBAC implementation or role/permission storage.
- Care Network invitation workflow implementation, consent workflows, or advanced delegation. UserManagement publishes the on-behalf creation event; Care Network consumes it to create the V1 primary-caregiver relationship and patient-scoped permissions.
- Clinical records, diagnoses, medications, allergies, measurements, or alerts.
- Profile lifecycle status, archival, or hard deletion.
- Existing Patient Profile to account linking or duplicate-person matching.

## 1.3 Architectural Scope Decision: Account Status

The Project Owner confirmed that Identity exclusively owns account lifecycle and `users.status`; UserManagement must never write `users.status`.

Therefore:
- SP-003 UserManagement profile-management implementation shall not modify `users.status`.
- This SP-003 architecture shall not include account-status administration components, commands, routes, policies, or status-change use cases.
- Identity remains responsible for authentication and enforcement of account eligibility.
- Identity remains the sole owner and writer of `users.status`; this ownership boundary applies consistently across the project.
- The future account-status work must be separately scoped and authorized. It must not be smuggled into profile-management implementation.

Identity is the only module that may write `users.status`; no other module may do so.

## 1.4 Architecture References

This document is derived from:
- Approved SP-003 Scope Definition.
- Reviewed `01-SP003-SRS.md`.
- SANAD AI Modular Monolith project baseline.
- Existing Identity, Audit, Notifications, Shared UI, and AccessControl ownership boundaries.

If a detailed mechanism is not settled in the SRS, this document records it as an architectural constraint or open design item rather than silently selecting an implementation.

## 1.5 Terminology

| Term | Meaning |
|---|---|
| Identity User | Account principal owned by Identity, represented by the shared user identity. |
| Personal Profile | Shared personal data for a person, optionally associated with an Identity User. |
| Patient Profile | Role-specific profile that represents a person as a patient. |
| Caregiver Profile | Role-specific profile for an account holder acting as a caregiver. |
| Profile Creator | Account that originally created a Patient Profile. |
| Profile Completion | State indicating whether required personal information and initial role selection are complete. |
| Role Selection | Initial Patient/Caregiver selection, not a role profile or permission grant. |
| Contract | A published interface/event through which one module communicates with another without accessing its internals. |

---

# 2. Architecture Drivers

## 2.1 Functional Drivers

The architecture must support:
1. One Personal Profile per linked account.
2. Personal Profiles without linked accounts.
3. At most one Patient Profile and one Caregiver Profile per Personal Profile.
4. A person holding both role profiles.
5. Profile completion independent from role-profile existence.
6. Explicit role-profile creation.
7. Creator-scoped Patient Profile access.
8. Optional text phone numbers and one optional free-text address; profile photos are deferred to V2.
9. Globally unique, stable, non-reusable patient numbers.
10. Server-side completion and authorization enforcement.
11. Auditing of important profile changes.

## 2.2 Quality Drivers

- **Security:** Ownership and permissions must be enforced server-side.
- **Privacy:** Responses must expose only data needed for the operation.
- **Integrity:** Database constraints must protect uniqueness and relationships.
- **Consistency:** Event handling and create operations must be idempotent where required.
- **Maintainability:** Module internals remain encapsulated.
- **Testability:** Use cases and contracts must be independently verifiable.
- **Concurrency safety:** Simultaneous requests must not create duplicate profiles or patient numbers.

## 2.3 Technical Constraints

- Laravel 13 Modular Monolith.
- PHP 8.4 baseline.
- MySQL is the target database environment; SQLite may be used for suitable automated tests, but database-specific concurrency behavior must be verified against MySQL before release.
- Blade-based web UI and the existing project frontend conventions.
- Existing Identity, Audit, Notifications, Shared UI, and AccessControl modules are separate ownership areas.
- No independent microservice is introduced for UserManagement.

## 2.4 Scope Constraints

- No account-status writes in SP-003.
- No RBAC schema or role assignment implementation in UserManagement.
- No direct Care Network or clinical table access. V1 creator assignment is performed by Care Network in response to the published on-behalf profile event.
- No profile lifecycle transitions or hard-delete workflows.
- No account-linking or automatic duplicate matching.
- No unapproved expansion of administrative edit permissions.

---

# 3. Architectural Principles

## 3.1 Modular Monolith

UserManagement is implemented as a module within the existing Laravel application. It is not a separate deployable service.

The module owns its domain logic, application use cases, persistence mapping, validation, and module-facing interfaces.

## 3.2 Explicit Ownership

Each module is authoritative for its own data and behavior. UserManagement must not become a generic data-access layer for other modules.

## 3.3 Contract-Based Integration

Cross-module communication uses explicit contracts or events. A consumer must not depend on another module's internal controllers, models, repositories, or services.

## 3.4 Domain/Application Separation

- Domain concepts express profile rules and invariants.
- Application use cases orchestrate operations.
- Infrastructure implements persistence and integration adapters.
- Presentation handles HTTP requests and responses but does not own business rules.

## 3.5 Server-Side Security

All access rules are checked in backend application flows. UI visibility is not an authorization control.

## 3.6 Minimalism

Do not introduce generic frameworks, event buses, repositories, abstractions, or background infrastructure unless a concrete requirement needs them. Prefer the smallest structure that preserves module boundaries and testability.

---

# 4. System Context and Module Boundaries

## 4.1 Context Diagram

```mermaid
flowchart LR
    Browser[User Browser]
    API[Laravel Web / API Layer]

    subgraph App[Laravel Modular Monolith]
        Identity[Identity]
        UM[UserManagement]
        AC[AccessControl]
        Audit[Audit]
        UI[Shared UI]
        Notifications[Notifications]
        Care[Future Care Network]
        Health[Future Healthcare Modules]
    end

    DB[(Shared MySQL Database)]

    Browser --> API
    API --> UM
    API --> Identity
    UM --> Identity
    UM --> AC
    UM --> Audit
    API --> UI
    Identity --> Notifications

    UM -. no direct data ownership .-> Care
    UM -. no clinical data ownership .-> Health

    Identity --> DB
    UM --> DB
    AC --> DB
    Audit --> DB
```

The diagram represents logical dependencies and shared deployment, not permission for cross-module table writes. Each module remains the sole writer of its owned data.

## 4.2 Ownership Matrix

| Data / Capability | Owner | UserManagement Rule |
|---|---|---|
| User account and credentials | Identity | Read account identity through approved integration; never write Identity-owned account data. |
| Account eligibility enforcement | Identity | Rely on Identity's authentication/eligibility mechanisms. |
| `users.status` writes | Identity | Identity exclusively owns account lifecycle and `users.status`; UserManagement never writes it. |
| Personal Profile | UserManagement | Sole owner and writer. |
| Patient Profile | UserManagement | Sole owner and writer. |
| Caregiver Profile | UserManagement | Sole owner and writer. |
| Phone and address profile data | UserManagement | Sole owner and writer. Profile photos are deferred to V2. |
| Roles and permissions | AccessControl | Consume authorization decisions; no direct RBAC table writes. |
| Care relationships and consent | SANAD Care Network | No direct access or writes. |
| Clinical records and measurements | Healthcare / Monitoring | No direct access or writes. |
| Audit records | Audit | Call published Audit interface; no direct audit-table writes. |
| Email delivery | Notifications | Do not send mail directly. |

## 4.3 Dependency Direction

UserManagement may depend on stable published contracts from:
- Identity: account identity and registration-completed integration.
- AccessControl: authorization/permission decisions.
- Audit: audit recording contract.
- Care Network: profile-creation event contract only; Care Network owns relationship and permission persistence.

Other modules must not depend on UserManagement internals. If another module needs profile information, it must consume an explicitly published UserManagement query contract or application-facing interface. Care Network may consume the published `PatientProfileCreatedOnBehalf` event to apply the approved V1 creator policy.

## 4.4 Forbidden Dependencies

UserManagement must not:
- Import Identity controllers or private services.
- Write Identity tables or credentials.
- Modify `users.status` within SP-003.
- Read or write AccessControl role/permission tables directly.
- Read or write Care Network tables.
- Bypass the published on-behalf creation event when applying the approved V1 creator policy.
- Read or write clinical/monitoring tables.
- Write Audit storage directly.
- Send email directly through Laravel Mail.

---

# 5. UserManagement Module Structure

## 5.1 Proposed Logical Structure

The following is a logical architecture, not a mandate to create every directory or class. Exact paths and class names are finalized in the implementation plan.

```text
app/Modules/UserManagement/
├── Domain/
│   ├── PersonalProfiles/
│   │   ├── Models/
│   │   ├── ValueObjects/
│   │   └── Rules/
│   ├── PatientProfiles/
│   │   ├── Models/
│   │   └── Rules/
│   └── CaregiverProfiles/
│       ├── Models/
│       └── Rules/
├── Application/
│   ├── PersonalProfiles/
│   │   ├── UseCases/
│   │   └── DTOs/
│   ├── PatientProfiles/
│   │   ├── UseCases/
│   │   └── DTOs/
│   ├── CaregiverProfiles/
│   │   ├── UseCases/
│   │   └── DTOs/
│   └── Contracts/
├── Infrastructure/
│   ├── Persistence/
│   ├── Identity/
│   ├── AccessControl/
│   └── Audit/
├── Presentation/
│   ├── Web/
│   │   ├── Controllers/
│   │   └── Requests/
│   └── API/
│       ├── Controllers/
│       └── Requests/
├── Policies/
├── Providers/
├── Database/
│   ├── Migrations/
│   └── Factories/
└── Tests/
    ├── Unit/
    ├── Feature/
    └── Integration/
```

## 5.2 Structure Rules

- Domain rules must not depend on HTTP request objects.
- Controllers must remain thin and delegate to application use cases.
- Form Requests or equivalent request validators handle transport-level validation; domain invariants must also be enforced at the application/domain boundary.
- Persistence implementation is internal to UserManagement.
- Policies authorize operations using authenticated identity and AccessControl decisions.
- Module providers register routes, bindings, listeners, and policies without exposing internals.
- Avoid duplicate web and API business logic: both transports invoke the same application use cases.

## 5.3 Logical Subdomains

### Personal Profiles
Owns common personal information, account association, completion state, and contact data.

### Patient Profiles
Owns patient-specific profile identity, patient number, creator attribution, and creator-scoped operations.

### Caregiver Profiles
Owns the minimal caregiver role-profile record and owner-only viewing/creation.

These are logical areas within one UserManagement module, not separate Laravel modules or services.

---

# 6. Component Architecture

## 6.1 Personal Profile Components

| Component Responsibility | Description |
|---|---|
| Personal Profile creation handler | Creates a profile for a successfully registered account. |
| Personal Profile query service | Retrieves the authenticated user's own profile and authorized administrative views. |
| Personal Profile update use case | Validates and persists permitted personal-data changes. |
| Completion evaluator | Determines `incomplete` or `complete` from required fields and initial role selection. |
| Completion access middleware/policy | Restricts main functionality while profile completion is incomplete. |
| Contact manager | Adds/removes phone numbers and manages optional address data. |


The completion evaluator is the authoritative rule implementation. It requires gender `male` or `female` and at least one initial role selection in `personal_profile_role_selections`. Phone numbers are text with within-profile duplicate prevention; address is one optional free-text field. The UI may display the result but must not calculate authorization independently.

## 6.2 Patient Profile Components

| Component Responsibility | Description |
|---|---|
| Patient Profile creation use case | Creates a Patient Profile for self or another person under the approved rules. |
| Patient number allocator | Allocates a globally unique and never-reused patient number. |
| Patient Profile query service | Lists/searches creator-owned profiles and returns authorized details. |
| Creator authorization policy | Restricts creator view/edit operations to the original creator. |
| Patient data update use case | Updates the shared Personal Profile data of a created patient. |

## 6.3 Caregiver Profile Components

| Component Responsibility | Description |
|---|---|
| Caregiver Profile creation use case | Creates a minimal Caregiver Profile for its authenticated owner. |
| Caregiver Profile query service | Returns the owner's own Caregiver Profile and authorized administrative view. |
| Caregiver eligibility policy | Confirms the user selected Caregiver initially and has completed Personal Profile. |

## 6.4 Cross-Cutting Components

- Audit adapter for approved Audit contract.
- AccessControl authorization adapter.
- Identity event listener/handler.
- Transaction boundary management.
- Error mapping for web and API transports.
- Correlation context propagation where available.

Do not create a generic cross-module service locator or direct database access layer.

---

# 7. Domain Model

## 7.1 Conceptual Model

```mermaid
erDiagram
    USERS ||--o| PERSONAL_PROFILES : optionally_links
    PERSONAL_PROFILES ||--o{ PERSONAL_PROFILE_ROLE_SELECTIONS : selects
    PERSONAL_PROFILES ||--o{ PROFILE_PHONE_NUMBERS : has
    PERSONAL_PROFILES ||--o| PATIENT_PROFILES : may_have
    PERSONAL_PROFILES ||--o| CAREGIVER_PROFILES : may_have
    USERS ||--o{ PATIENT_PROFILES : creates

    USERS {
        bigint id PK
    }
    PERSONAL_PROFILES {
        bigint id PK
        bigint user_id FK "nullable unique unsigned bigint"
        string full_name
        date date_of_birth
        string gender "male or female"
        string address "nullable free text"
        string profile_completion_status "VARCHAR: incomplete or complete"
    }
    PERSONAL_PROFILE_ROLE_SELECTIONS {
        bigint personal_profile_id FK
        string role "patient or caregiver"
    }
    PROFILE_PHONE_NUMBERS {
        bigint id PK
        bigint personal_profile_id FK
        string phone_number
    }
    PATIENT_PROFILES {
        bigint id PK
        bigint personal_profile_id FK "unique"
        string patient_number UK
        bigint created_by_user_id FK
    }
    CAREGIVER_PROFILES {
        bigint id PK
        bigint personal_profile_id FK "unique"
    }
```

This is conceptual. The final physical schema, key types, column lengths, indexes, and deletion constraints are specified in the Data Model document.

## 7.2 Personal Profile Aggregate Boundary

Personal Profile is the shared-data root for:
- Full name.
- Date of birth.
- Gender.
- Completion state.
- Optional address.

- Associated phone-number collection.

Patient Profile and Caregiver Profile reference Personal Profile rather than copying shared personal attributes.

Initial role selections are persisted by UserManagement in `personal_profile_role_selections`; that selection is immutable after completion, grants no permissions, and does not create role-profile records. The final aggregate boundary must ensure phone changes and required-field changes are validated consistently.

## 7.3 Patient Profile

Patient Profile references:
- One Personal Profile.
- One original creator account.
- One system-generated patient number.

It does not own:
- Medical records.
- Care relationships.
- Consent.
- Health measurements.
- Patient lifecycle state.

## 7.4 Caregiver Profile

Caregiver Profile references one Personal Profile and contains only role-profile identity and timestamps in the MVP.

It does not own:
- Caregiver relationships.
- Delegated permissions.
- Professional credentials or specialties.
- Caregiver lifecycle state.

## 7.5 Profile Completion State

`profile_completion_status` is derived from the approved completion requirements and persisted as `incomplete` or `complete`.

The architecture must ensure:
- A role profile's existence does not determine Personal Profile completion.
- A Personal Profile may be complete without either role profile.
- If required data becomes invalid or absent, completion returns to incomplete.
- Patient/Caregiver role profiles remain present if completion becomes incomplete.

Completion is persisted in a VARCHAR `profile_completion_status`; application validation and domain rules allow only `incomplete` or `complete`, and recalculate it whenever required personal data or initial role selection is processed. Gender remains VARCHAR and application validation allows only `male` and `female`; MVP does not require MySQL ENUM or database-specific CHECK constraints for these fields. Address is one optional free-text value.

---

# 8. Application Layer and Use-Case Architecture

## 8.1 Application Use Cases

The following use cases are required logically. Exact class names are not prescribed.

### Personal Profile
- CreatePersonalProfileForRegisteredUser
- GetOwnPersonalProfile
- UpdateOwnPersonalProfile
- CompletePersonalProfile
- EvaluateProfileCompletion
- AddOwnPhoneNumber
- RemoveOwnPhoneNumber
- UpdateOwnAddress

### Patient Profile
- CreateOwnPatientProfile
- CreatePatientProfileForAnotherPerson
- GetOwnCreatedPatientProfiles
- SearchOwnCreatedPatientProfiles
- GetCreatedPatientProfileDetails
- UpdateCreatedPatientPersonalData
- SearchProfilesForAdministrator
- GetProfileForAdministrator
- DeletePhoneNumberAsAdministrator

### Caregiver Profile
- CreateOwnCaregiverProfile
- GetOwnCaregiverProfile

These names describe capabilities, not a requirement to create one class per line. Related operations may be grouped where this improves cohesion without obscuring authorization or transaction boundaries.

## 8.2 Common Application Flow

1. Transport layer receives request.
2. Authentication is established by Identity.
3. Completion gate is evaluated where relevant.
4. AccessControl permission and ownership policies are evaluated.
5. Request data is validated.
6. Application use case executes domain rules.
7. Persistence changes occur within the required transaction boundary.
8. Audit contract is invoked for auditable changes.
9. Transport layer returns a sanitized response.

The exact order of persistence and Audit interaction must respect the approved Audit failure policy and be finalized in the integration design.

## 8.3 Avoiding Duplicate Business Logic

Web and API controllers must call the same use cases. They must not implement separate profile-completion, creator-scope, patient-number, or role-eligibility rules.

---

# 9. Integration Architecture

## 9.1 Identity Integration

### Inbound Registration Event

Identity emits `UserRegistrationCompleted` after registration is successfully completed.

UserManagement consumes the event and creates the Personal Profile.

Required event information must be sufficient to identify the account principal. The event must not carry a password, credential, verification token, or unnecessary personal data.

### Boundary Rules

- Identity owns event semantics for completed registration.
- UserManagement owns Personal Profile creation.
- Identity must not write UserManagement tables.
- UserManagement must not modify Identity credentials or account data.
- Event handling must be idempotent.
- A transient profile-creation failure must preserve the account and leave profile creation pending until a successful idempotent handler invocation.

The approved event is `UserRegistrationCompleted`, dispatched after the successful account database commit using Laravel after-commit event handling. Its payload contains `user_id` and `occurred_at`. UserManagement handles it idempotently. Advanced Outbox and retry infrastructure are deferred; an event-listener failure cannot roll back the committed account.

## 9.2 AccessControl Integration

UserManagement requires authorization decisions for:
- Administrative profile search and view.
- Administrative phone-number deletion.
- Any other explicitly permission-controlled administrative operation.

UserManagement must not:
- Own role or permission tables.
- Assign roles.
- Infer permissions from role names in request data.
- Treat a selected Patient/Caregiver profile role as an AccessControl grant.

Administrative operations use these approved AccessControl permission identifiers: `usermanagement.personal_profiles.view_any`, `usermanagement.patient_profiles.view_any`, `usermanagement.caregiver_profiles.view_any`, and `usermanagement.profile_phone_numbers.delete`. The AccessControl adapter must follow its published contract.

## 9.3 Audit Integration

UserManagement uses the approved Audit recording contract for:
- Important Personal Profile changes.
- Patient personal-data changes by the creator.
- Administrative phone-number deletion.
- Other approved security- or privacy-significant profile mutations.

UserManagement must not write Audit tables directly.

Audit event names, payloads, and sensitive-field handling are specified in the Integration Contracts document.

## 9.4 Notifications Integration

SP-003 profile-management flows do not introduce direct email delivery requirements. If a future approved flow requires email, UserManagement must use the Notifications dispatcher contract rather than sending mail directly.

## 9.5 Care Network and Healthcare

Profile creation for another person dispatches `PatientProfileCreatedOnBehalf` inside the profile transaction. Care Network handles this event by assigning the creator as Primary Family Caregiver and persisting an active, patient-scoped relationship with every existing `PermissionGroup`. The Authorized Representative assignment and Care Network relationship/permissions commit or roll back with profile creation. Healthcare modules continue to enforce their existing authorization contracts. Other caregivers still require the existing invitation/approval workflow. This is the approved V1 onboarding policy; consent, caregiver hierarchy, and delegated authorization are deferred for reassessment in V2.

---

# 10. Event-Driven Flows

## 10.1 Registration-to-Profile Flow

```mermaid
sequenceDiagram
    participant U as User
    participant I as Identity
    participant E as UserManagement Event Handler
    participant P as Personal Profile Application Service
    participant DB as UserManagement Persistence

    U->>I: Complete verified registration
    I->>I: Commit account registration
    I-->>E: UserRegistrationCompleted
    E->>P: Create profile for account
    P->>DB: Check existing profile / create incomplete profile
    DB-->>P: Persisted or existing
    P-->>E: Success / already exists
    E-->>I: Event handled
```

The diagram describes the successful path. The approved event is dispatched after the account database commit using Laravel after-commit handling; advanced Outbox and retry infrastructure are deferred.

## 10.2 Transient Profile-Creation Failure

Required behavior:
1. The Identity account remains valid.
2. UserManagement does not create a partial or duplicate Personal Profile.
3. Profile creation remains pending until the idempotent handler is safely re-invoked.
4. The user cannot access main system functionality until the Personal Profile exists and is complete.
5. Profile completion and logout, plus technically necessary routes, remain available as applicable.
6. Re-invocation must be idempotent.

Advanced Outbox and retry infrastructure are deferred. Re-invocation of the idempotent event handler may safely complete a missing profile; the operational trigger and observability are implementation details, and failure never rolls back the committed account.

## 10.3 Duplicate Event Delivery

If the registration event is delivered more than once:
- The handler checks for an existing Personal Profile associated with the account.
- It does not create a second profile.
- A repeated event returns a safe already-processed/existing result.
- Database uniqueness remains the final concurrency safeguard.

---

# 11. Authorization Architecture

## 11.1 Authorization Layers

Authorization consists of distinct checks:

1. **Authentication:** Identity confirms the account principal.
2. **Account eligibility:** Identity enforces whether the account may authenticate/use protected functionality.
3. **Profile completion:** UserManagement determines whether the profile is complete.
4. **Role eligibility:** UserManagement verifies initial Patient/Caregiver selection for role-profile creation.
5. **Administrative permission:** AccessControl decides whether the actor has the required administrative permission.
6. **Resource ownership:** UserManagement verifies own-profile or creator relationship.
7. **Clinical/Care Network authorization:** Owned by their respective future/current modules, never inferred by UserManagement.

## 11.2 Policy Responsibilities

Policies should express at least:
- View own Personal Profile.
- Update own Personal Profile.
- Manage own phone numbers.
- Create own Patient Profile.
- Create Patient Profile for another person.
- View/list/edit a Patient Profile created by the actor.
- Create own Caregiver Profile.
- View own Caregiver Profile.
- Administrative profile search/view.
- Administrative phone-number deletion.

The permission identifiers are approved; policy class structure and adapter implementation are implementation details.

## 11.3 Completion Gate

The completion gate must be applied centrally to protected web and API functionality.

Allowed while incomplete:
- Profile completion and correction.
- Logout.
- Technically necessary authentication, verification, and profile-recovery routes.

Blocked while incomplete:
- Main application functionality.
- Patient/Caregiver role functions.
- Any API endpoint that exposes protected application functionality.

The gate must not block the user from fixing the information that caused the incomplete state.

## 11.4 Creator Authorization

Patient Profile creator access is enforced using `created_by_user_id`.

This relation:
- Is immutable in MVP.
- Enables creator-scoped profile list, search, view, and edit.
- Does not prove consent.
- Does not establish a Care Network relationship.
- Does not grant access to health records or measurements.

## 11.5 Administrator Authorization

Administrators:
- May search/view profiles within AccessControl permissions.
- Cannot edit Personal, Patient, or Caregiver Profile data.
- May delete a phone number only through a separately authorized operation.
- May view Audit History only with the appropriate Audit permission.

---

# 12. Transaction and Consistency Architecture

## 12.1 Personal Profile Creation

The create operation must:
- Associate at most one Personal Profile with an account.
- Be idempotent under repeated registration events.
- Use a database uniqueness constraint on the optional account association.
- Preserve the account if profile creation fails.
- Avoid partially persisted profile data.

After-commit event handling is approved; advanced Outbox and retry infrastructure are deferred. Any basic failure reporting/re-invocation must preserve the committed Identity account and idempotency.

## 12.2 Patient Profile Creation — WP06

Patient Profile creation is one atomic profile operation covering:
- Validation of required patient personal data.
- Creation of a Personal Profile when creating a profile for another person.
- Patient Profile persistence.
- Creator attribution.

WP06 reserves the patient number first in a dedicated InnoDB transaction, using a locking read of the existing counter row, then increments and persists the counter and commits the reservation. Patient Profile persistence occurs in a separate atomic transaction. If it fails, the committed number remains consumed and a gap is allowed. The final profile transaction must not permit a profile without its required Personal Profile or creator attribution.

## 12.3 Caregiver Profile Creation

Caregiver Profile creation is an independent atomic transaction:
- Validate account ownership.
- Validate completed Personal Profile.
- Validate initial Caregiver role selection.
- Ensure no existing Caregiver Profile.
- Create the role profile.

## 12.4 Independent Role-Profile Transactions

Patient Profile and Caregiver Profile creation are independent. Failure in one must not delete or invalidate the other.

## 12.5 Duplicate Create Requests

Application checks provide a clear existing-profile response. Database unique constraints remain the final defense against races.

## 12.6 Patient Number Allocation — WP06 Only

WP06 owns the patient-number allocator and dedicated UserManagement database counter. In a dedicated InnoDB transaction, a locking read locks the existing counter row, the allocator increments and persists the counter, and the transaction commits the reservation. Patient Profile persistence follows in a separate atomic transaction. A later failure cannot make the number reusable; gaps are permitted. This allocator and counter are not WP02 deliverables.

## 12.7 Shared Personal Data

Full name, date of birth, and gender exist once in Personal Profile. Patient and Caregiver Profiles reference that data. Changes therefore appear consistently wherever the shared profile is read.

---

# 13. Security and Privacy Architecture

## 13.1 Least Privilege

Every use case receives only the data and permissions needed to perform its operation.

## 13.2 Data Exposure

- Patient list responses omit phone numbers and addresses.
- Detail responses expose only fields allowed to the actor.
- Creator information is returned only where the use case requires it and the actor is authorized.
- Audit History is administrator-only.

## 13.3 Sensitive Data

- Passwords, verification tokens, and authentication secrets are never part of UserManagement events or profile data.
- Audit payloads must avoid unnecessary personal-data duplication.
- Logs and error responses must not expose private profile content.

## 13.4 Profile Photos

Profile-photo fields, upload, storage, delivery, and access are deferred to V2. No photo component or profile-photo field is included in SP-003 MVP.

## 13.5 V1 Primary Family Caregiver Policy

Creating a Patient Profile for another person automatically assigns the authenticated creator as Primary Family Caregiver for that profile. Care Network persists an active relationship and the complete existing permission set in the same transaction as profile creation. This policy is patient-scoped and does not grant system administration or access to unrelated profiles. Other caregivers continue through explicit invitation and approval. The former V1 no-implicit-consent restriction is superseded by the approved onboarding policy; consent, caregiver hierarchy, and delegated authorization will be reassessed in V2.

---

# 14. Error Handling Architecture

## 14.1 Error Categories

- Validation errors.
- Authentication/eligibility errors delegated to Identity.
- Profile-completion restriction.
- Role-selection eligibility errors.
- Resource ownership/authorization errors.
- Duplicate role-profile creation.
- Patient-number allocation conflicts.
- Persistence failures.
- Integration-event processing failures.
- Audit contract failures.


## 14.2 Error Mapping

Application/domain outcomes should be mapped to transport-appropriate responses by the presentation layer.

- Web requests receive safe user-facing validation or access messages.
- API requests follow the approved project response envelope.
- HTTP status codes remain authoritative.
- Raw SQL errors, stack traces, internal class names, or sensitive values are not exposed.

## 14.3 Audit Failure

UserManagement uses the existing `AuditRecorder` contract and its Fail-Open behavior: an Audit persistence failure does not block the primary authorized business operation and is reported through the approved operational logging path. Authentication, authorization, and business validation remain mandatory.

---

# 15. Architecture Decisions and Constraints

| ID | Decision / Constraint | Status |
|---|---|---|
| ARCH-001 | UserManagement is part of the Laravel Modular Monolith. | Approved project architecture |
| ARCH-002 | UserManagement owns Personal, Patient, and Caregiver Profile data. | Approved SP-003 scope |
| ARCH-003 | Identity owns accounts, credentials, and authentication. | Approved project boundary |
| ARCH-004 | AccessControl owns RBAC data and permission decisions. | Approved project boundary |
| ARCH-005 | UserManagement does not write `users.status` in SP-003. | Identity exclusively owns `users.status`; UserManagement never writes it |
| ARCH-006 | No direct cross-module table writes. | Approved architectural constraint |
| ARCH-007 | Cross-module interaction uses explicit contracts/events. | Approved architectural principle |
| ARCH-008 | Personal Profile is shared by Patient and Caregiver Profiles. | Approved SP-003 decision |
| ARCH-009 | Role Profiles are explicitly created and are not automatically created by role selection. | Approved SP-003 decision |
| ARCH-010 | Patient and Caregiver Profile creation are independent atomic transactions. | Approved SP-003 decision |
| ARCH-011 | Patient numbers use a dedicated database counter with transaction and locking; committed reservations are never reused. | Owner-approved O-006 |
| ARCH-012 | `UserRegistrationCompleted` is dispatched after account commit with `user_id` and `occurred_at`; advanced Outbox/retry infrastructure is deferred. | Owner-approved O-011 |
| ARCH-013 | Profile photos and delivery/access are deferred to V2; no MVP photo fields or flows. | Owner-approved O-005/O-012 |
| ARCH-014 | No role-profile lifecycle state or hard-delete workflow in MVP. | Approved SP-003 decision |
| ARCH-015 | V1 profile creator is assigned as Primary Family Caregiver with all existing patient-scoped care permissions; other caregivers require invitation/approval. Reassess consent and delegation in V2. | Owner-approved V1 authorization policy |

---

# 16. Architecture Validation

The architecture shall be validated before implementation authorization.

## 16.1 Boundary Validation

- Identity has no dependency on UserManagement persistence internals.
- UserManagement does not write Identity-owned tables.
- UserManagement does not modify `users.status` in SP-003.
- UserManagement does not access AccessControl tables directly.
- UserManagement does not access Care Network or clinical tables.
- UserManagement uses the Audit contract rather than writing Audit storage.

## 16.2 Data and Consistency Validation

- One account cannot have multiple Personal Profiles.
- One Personal Profile cannot have duplicate Patient or Caregiver Profiles.
- Patient number is unique under concurrent creation.
- Repeated registration events do not create duplicate Personal Profiles.
- Patient/Caregiver Profile transactions are independent.
- Shared personal data is not duplicated in role-profile tables.

## 16.3 Authorization Validation

- Incomplete profiles cannot access main web/API functionality.
- Users cannot read or modify another user's Personal Profile.
- Creators cannot access another creator's Patient Profiles.
- Caregiver role membership alone does not expose another Caregiver Profile.
- Administrators cannot edit profiles except for authorized phone deletion.
- Profile access does not grant clinical or Care Network access.

## 16.4 Operational Validation

- Registration-to-profile failure leaves the account intact.
- Pending profile creation is recoverable and idempotent.
- Error responses do not leak sensitive information.
- Audit integration follows the published contract and failure policy.

---

# 17. Remaining Implementation Details

The owner decisions O-001 through O-012 are resolved. These implementation details remain to be finalized without changing the approved boundaries:

1. Exact non-semantic column lengths and index choices.
2. Date-of-birth bounds and localization.
3. MySQL collation and partial-name matching behavior.
4. Pagination defaults and performance targets, if required by project-level NFRs.
5. Final Laravel class paths, use-case grouping, and AccessControl adapter shape.
6. Audit event names and metadata mapping, verified against the existing AuditRecorder contract and metadata allowlist before being documented as final.
7. Operational diagnostics and safe re-invocation after an after-commit event-listener failure; no advanced Outbox/retry infrastructure in MVP.

Profile-photo fields, upload, storage, delivery, and access are deferred to V2.

# Appendix A — Architecture Traceability

| SRS Area | Architecture Sections |
|---|---|
| PFR — Personal Profile | 5, 6, 7, 8, 12 |
| PCR — Profile Completion | 6, 7, 8, 11 |
| CMR — Contact Management | 6, 7, 13 |
| PPR — Patient Profile | 6, 7, 8, 11, 12 |
| CGR — Caregiver Profile | 6, 7, 8, 12 |
| PNR — Patient Number | 6, 12 |
| PSR — Patient Search | 6, 8, 11 |
| AZR — Authorization | 4, 11, 13 |
| ADR — Audit | 4, 6, 9, 14 |
| NFR — Non-functional | 2, 3, 4, 12, 13, 14, 16 |

# Appendix B — Implementation Guardrails

1. Do not implement account-status management as part of SP-003.
2. Do not modify Identity-owned authentication behavior.
3. Do not add role assignment or RBAC tables to UserManagement.
4. Do not create Care Network relationships or consent as a side effect of profile creation.
5. Do not add clinical fields to profile tables.
6. Do not add Patient/Caregiver lifecycle status or deletion workflows.
7. Do not implement account linking or automatic duplicate matching.
8. Do not expose administrator edit capabilities beyond the approved phone deletion exception.
9. Do not allow profile completion logic to exist only in the frontend.
10. Do not start implementation until the remaining SP-003 documents and implementation authorization are approved.
