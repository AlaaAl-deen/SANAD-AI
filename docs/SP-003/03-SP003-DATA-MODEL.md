# Data Model Specification
## SP-003 — UserManagement: Profile Management

| Document Metadata | Value |
|---|---|
| Document ID | SANAD-SP003-DATA |
| Document | Data Model Specification |
| Module | UserManagement — Profile Management |
| Project | SANAD AI |
| Version | 1.2 |
| Status | Approved data model baseline; WP06 implementation separately authorized by the Project Owner |
| Baseline | Approved SP-003 Scope Definition, reviewed SRS, approved Architecture |
| Database Platform | MySQL (target); Laravel 13 application |
| Architecture | Modular Monolith |
| Prepared for | SANAD AI Project Owner, Architecture, Development, and QA |

## Revision History

| Version | Date | Description |
|---|---|---|
| 1.0 | 2026-11-16 | Initial SP-003 UserManagement data model baseline. |
| 1.1 | 2026-11-16 | Consolidated and aligned approved decisions O-001 through O-012 and D-097 through D-101. |
| 1.2 | 2026-11-17 | Recorded owner-approved D-114: exact six-digit patient-number format, maximum sequence, and controlled overflow behavior. |

> **Document status:** This document defines the logical and proposed physical data model for SP-003. It is a design baseline and does not itself grant implementation authorization. WP06 implementation is separately authorized by the Project Owner.

---

**Revision 1.1 (2026-11-16):** Owner-approved decisions O-001 through O-012 reconciled. This documentation approval does not authorize implementation.

# 1. Introduction

## 1.1 Purpose

This document specifies the data entities, attributes, relationships, constraints, indexes, integrity rules, and transaction-sensitive data operations required by SP-003 UserManagement Profile Management.

It translates the reviewed SRS and approved architecture into a database design that can be reviewed before implementation planning.

## 1.2 Scope

The data model covers:
- Personal Profiles.
- Profile phone numbers.
- Patient Profiles.
- Caregiver Profiles.
- Patient-number allocation support.
- Account references and creator attribution.
- Profile completion state.
- Initial role selections persisted in UserManagement-owned `personal_profile_role_selections`.

## 1.3 Governing Decisions

The following approved rules are treated as fixed:
1. A Personal Profile may optionally reference one User Account.
2. A User Account may have at most one Personal Profile.
3. A Personal Profile may exist without an account.
4. One Personal Profile may have at most one Patient Profile and at most one Caregiver Profile.
5. A person may have both role profiles.
6. Full name, date of birth, and gender are shared Personal Profile data, not duplicated in role-profile tables.
7. Patient Profile requires a unique patient number and original creator account.
8. Caregiver Profile is minimal and account-linked through Personal Profile.
9. Patient and Caregiver Profile tables have no lifecycle `status` field in MVP.
10. No hard-delete or archival workflow is included.
11. Phone numbers are stored as a child collection; zero or many are allowed.
12. `profile_completion_status` has `incomplete` and `complete` values and is not account lifecycle status.
13. SP-003 does not modify `users.status`.
14. Care Network and clinical data are outside this model.

## 1.4 Requirement Language

- **Approved:** Explicitly confirmed by the Project Owner.
- **Required:** Necessary to satisfy an approved SRS requirement.
- **Proposed:** Recommended physical design, pending review.
- **Open:** Must not be implemented until resolved.
- **Deferred:** Excluded from SP-003 MVP.

---

# 2. Data Modeling Principles

## 2.1 Ownership

UserManagement owns and writes:
- `personal_profiles`
- `profile_phone_numbers`
- `personal_profile_role_selections` (WP05)
- `patient_profiles` and `patient_number_counters` (WP06)
- `caregiver_profiles` (WP07)

WP02 is limited to `personal_profiles` and `profile_phone_numbers`. The later-package tables are forward design only and are not WP02 implementation deliverables.

Identity owns the shared account principal (`users`) and authentication data. UserManagement may reference the account identifier for association and attribution but shall not write Identity-owned account fields.

## 2.2 No Cross-Module Data Ownership

Foreign-key references to the shared `users` principal do not transfer ownership of the `users` table to UserManagement.

UserManagement shall not:
- Insert, update, or delete rows in `users`.
- Modify credentials, email, sessions, tokens, or account status.
- Own roles or permissions.
- Write Care Network or clinical tables.
- Write Audit storage.

## 2.3 Normalization

- Shared personal attributes are stored once in `personal_profiles`.
- Patient and Caregiver Profile tables store only role-specific attributes.
- Phone numbers are stored in a child table because a profile can have multiple numbers.
- No duplicate name/date-of-birth/gender columns are introduced in role-profile tables.

## 2.4 Integrity Over Convenience

Application validation is required, but database constraints are the final authority for uniqueness and referential integrity.

## 2.5 Approved Values and Deferred Features

The document does not invent:
- Non-semantic column lengths and date-of-birth bounds are implementation details.
- Profile photos, including fields and delivery, are deferred to V2.

All listed policy choices are approved; only implementation details remain.

---

# 3. Entity Relationship Overview

## 3.1 Conceptual ER Diagram

```mermaid
erDiagram
    USERS ||--o| PERSONAL_PROFILES : "optionally linked"
    PERSONAL_PROFILES ||--o{ PERSONAL_PROFILE_ROLE_SELECTIONS : "selected roles"
    PERSONAL_PROFILES ||--o{ PROFILE_PHONE_NUMBERS : "has"
    PERSONAL_PROFILES ||--o| PATIENT_PROFILES : "may have"
    PERSONAL_PROFILES ||--o| CAREGIVER_PROFILES : "may have"
    USERS ||--o{ PATIENT_PROFILES : "original creator"

    USERS {
        bigint id PK
    }

    PERSONAL_PROFILES {
        bigint id PK
        bigint user_id FK "nullable, unique when present"
        string full_name "nullable until completed"
        date date_of_birth
        string gender "VARCHAR: male or female"
        string profile_completion_status "VARCHAR: incomplete or complete"
        text address "nullable free text"
        datetime created_at
        datetime updated_at
    }

    PERSONAL_PROFILE_ROLE_SELECTIONS {
        bigint id PK
        bigint personal_profile_id FK
        string role "patient or caregiver"
        datetime created_at
        datetime updated_at
    }

    PROFILE_PHONE_NUMBERS {
        bigint id PK
        bigint personal_profile_id FK
        string phone_number
        datetime created_at
        datetime updated_at
    }

    PATIENT_PROFILES {
        bigint id PK
        bigint personal_profile_id FK "unique"
        string patient_number UK
        bigint created_by_user_id FK
        datetime created_at
        datetime updated_at
    }

    CAREGIVER_PROFILES {
        bigint id PK
        bigint personal_profile_id FK "unique"
        datetime created_at
        datetime updated_at
    }
```

The diagram is conceptual. The exact column types, lengths, key strategies, and migration definitions must be confirmed against the existing repository conventions and the decisions in this document.

## 3.2 Relationship Cardinality

| Relationship | Cardinality | Rule |
|---|---|---|
| User → Personal Profile | 1 to 0..1 | A user may have zero or one Personal Profile; a Personal Profile may be unlinked. |
| Personal Profile → Phone Numbers | 1 to 0..N | Zero or many phone records. |
| Personal Profile → Patient Profile | 1 to 0..1 | At most one Patient Profile per Personal Profile. |
| Personal Profile → Caregiver Profile | 1 to 0..1 | At most one Caregiver Profile per Personal Profile. |
| User → Created Patient Profiles | 1 to 0..N | One account may create multiple patient profiles. |

---

# 4. Table Specification: `personal_profiles`

## 4.1 Purpose

Stores shared personal information for a person. It may be associated with an Identity User Account or may exist independently for a patient who has no account.

## 4.2 Proposed Columns

| Column | Proposed Type | Nullability | Constraints / Notes |
|---|---|---:|---|
| `id` | `BIGINT UNSIGNED` | NOT NULL | Primary key; align with the existing `users.id` key strategy. |
| `user_id` | `BIGINT UNSIGNED` | NULL | FK to `users.id`; match Identity’s actual unsigned bigint key; unique when non-NULL. |
| `full_name` | `VARCHAR` | NULL | Nullable on initial account-profile creation; required for completion. Length requires validation/design confirmation. |
| `date_of_birth` | `DATE` | NULL | Required for completion; may be absent while incomplete. |
| `gender` | `VARCHAR` | NULL | Required for completion; only `male` and `female` are allowed in MVP. |
| `profile_completion_status` | `VARCHAR` | NOT NULL | Allowed values only: `incomplete`, `complete`; default `incomplete`. |
| `address` | Free-text column | NULL | One optional free-text address. |
| `created_at` | `TIMESTAMP` | NOT NULL | Supplied and maintained by the application. |
| `updated_at` | `TIMESTAMP` | NOT NULL | Supplied and maintained by the application. |

**Implementation note:** The timestamp columns are `NOT NULL`; the application supplies and maintains their values. Do not use Laravel's `$table->timestamps()` unmodified because the installed framework creates nullable timestamp columns. Other non-semantic string lengths and index choices remain physical implementation details.

## 4.3 Constraints

1. `id` is the primary key.
2. `user_id` references `users.id`.
3. `user_id` is nullable.
4. A unique constraint/index applies to `user_id`.
5. MySQL permits multiple NULL values in a unique index; therefore multiple accountless Personal Profiles remain possible.
6. Application validation and domain rules accept only `incomplete` or `complete` for `profile_completion_status`; no MySQL ENUM or database-specific CHECK is required in MVP.
7. `full_name`, `date_of_birth`, and `gender` may be NULL while incomplete.
8. A profile marked `complete` must satisfy the required completion rules, including initial role selection persisted in `personal_profile_role_selections`.
9. No `status` account-lifecycle field is introduced.
10. No email field is introduced.
11. No duplicate-detection unique constraint on name plus date of birth is introduced.

## 4.4 Candidate Indexes

| Index | Columns | Purpose |
|---|---|---|
| Primary | `id` | Entity identity. |
| Unique | `user_id` | Enforce at most one Personal Profile per account; multiple NULLs allowed in MySQL. |
| Search | `full_name` | Support profile search where query strategy benefits from it; partial matching behavior must be tested. |
| Optional | `date_of_birth` | Add only if a supported query requires it; no duplicate-person matching is included in MVP. |

Do not add indexes speculatively. Final indexes must correspond to actual query patterns and MySQL query-plan evidence.

## 4.5 Completion Invariant

The application must not mark a Personal Profile `complete` unless:
- `full_name` is present and valid.
- `date_of_birth` is present and valid.
- `gender` is present and valid according to the approved allowed-value policy.
- At least one initial role has been selected and that selection is durably represented.

Initial role selection is persisted in UserManagement-owned `personal_profile_role_selections` (WP05); completion must not be marked complete without at least one valid selection. Gender and completion-state values are enforced through application-level validation and domain rules. MVP does not require MySQL ENUM or database-specific CHECK constraints for these fields.

---

# 4.6 Table Specification: `personal_profile_role_selections` — WP05

This forward design is assigned to WP05; it is not a WP02 migration deliverable. Store one row per selected role, separate from AccessControl roles and permissions.

| Column | Proposed Type | Nullability | Constraints / Notes |
|---|---|---:|---|
| `id` | `BIGINT UNSIGNED` | NOT NULL | Primary key. |
| `personal_profile_id` | `BIGINT UNSIGNED` | NOT NULL | FK to `personal_profiles.id`. |
| `role` | `VARCHAR` | NOT NULL | `patient` or `caregiver`; validated by the application. |
| `created_at` | `TIMESTAMP` | NOT NULL | Supplied and maintained by the application. |
| `updated_at` | `TIMESTAMP` | NOT NULL | Supplied and maintained by the application. |

Enforce uniqueness on `(personal_profile_id, role)`. Selections are immutable after profile completion; they grant no permission and do not automatically create role-profile records. Exact non-semantic column lengths remain an implementation detail.

# 5. Table Specification: `profile_phone_numbers`

## 5.1 Purpose

Stores zero or more phone numbers associated with a Personal Profile.

## 5.2 Proposed Columns

| Column | Proposed Type | Nullability | Constraints / Notes |
|---|---|---:|---|
| `id` | `BIGINT UNSIGNED` | NOT NULL | Primary key. |
| `personal_profile_id` | `BIGINT UNSIGNED` | NOT NULL | FK to `personal_profiles.id`. |
| `phone_number` | `VARCHAR(32)` | NOT NULL | Stored as text; no advanced normalization, OTP/ownership verification, or specialized validation library in MVP. |
| `created_at` | `TIMESTAMP` | NOT NULL | Supplied and maintained by the application. |
| `updated_at` | `TIMESTAMP` | NOT NULL | Supplied and maintained by the application. |

## 5.3 Constraints and Rules

- Each phone number belongs to exactly one Personal Profile.
- A Personal Profile may have zero or many phone records.
- Deleting all phone records is permitted and does not affect profile completion.
- Duplicate phone values within one Personal Profile are prohibited by a unique constraint on `(personal_profile_id, phone_number)`.
- Duplicate phone values across different Personal Profiles are allowed.
- No `is_primary` field in MVP.
- No `label` field in MVP.
- No global uniqueness constraint on `phone_number`.
- Administrative phone deletion is permitted only through the specifically authorized operation and must be audited.
- Phone deletion must not delete the parent Personal Profile.

## 5.4 Indexes

| Index | Columns | Purpose |
|---|---|---|
| Primary | `id` | Row identity. |
| Non-unique | `personal_profile_id` | Efficient retrieval of a profile's phone collection. |
| Unique | `personal_profile_id`, `phone_number` | Prohibit duplicate phone values within the same profile. |

A unique constraint on `(personal_profile_id, phone_number)` prohibits duplicates within the same profile. Values remain non-unique across profiles. No phone verification, SMS/OTP, ownership verification, or advanced normalization is required in MVP.

---

# 6. Table Specification: `patient_profiles` — WP06 Forward Design

## 6.1 Purpose

Represents a person as a patient in the system. It references shared personal data and stores patient-specific identity and creator attribution.

## 6.2 Proposed Columns

| Column | Proposed Type | Nullability | Constraints / Notes |
|---|---|---:|---|
| `id` | `BIGINT UNSIGNED` | NOT NULL | Primary key. |
| `personal_profile_id` | `BIGINT UNSIGNED` | NOT NULL | Unique FK to `personal_profiles.id`. |
| `patient_number` | `VARCHAR(10)` | NOT NULL | Globally unique, system-generated identifier with exact format `PAT-` plus six digits; maximum `PAT-999999`. |
| `created_by_user_id` | `BIGINT UNSIGNED` | NOT NULL | FK to Identity `users.id` using the matching unsigned bigint type; original creator account; immutable in MVP. |
| `created_at` | `TIMESTAMP` | NOT NULL | Creation timestamp. |
| `updated_at` | `TIMESTAMP` | NOT NULL | Update timestamp. |

## 6.3 Constraints

1. `id` is primary key.
2. `personal_profile_id` is required and unique.
3. `patient_number` is required and globally unique.
4. `created_by_user_id` is required.
5. The referenced Personal Profile must contain required patient data and be complete for this creation flow.
6. No `status` column.
7. No lifecycle transitions.
8. No hard-delete operation in MVP.
9. No clinical data columns.
10. No `administrative_notes` column in MVP.
11. The original creator attribution is immutable in MVP.

## 6.4 Candidate Indexes

| Index | Columns | Purpose |
|---|---|---|
| Primary | `id` | Entity identity. |
| Unique | `personal_profile_id` | At most one Patient Profile per Personal Profile. |
| Unique | `patient_number` | Global patient-number uniqueness and direct lookup. |
| Non-unique | `created_by_user_id` | Creator-scoped list/search. |
| Optional composite | `created_by_user_id`, `id` | Evaluate against actual list ordering and pagination queries. |

## 6.5 Patient Number Format

Approved exact format:

`PAT-000001`

Rules:
- Prefix: `PAT-`.
- Sequence: exactly six numeric digits with mandatory leading zeros.
- First number: `PAT-000001`.
- Maximum number: `PAT-999999` (sequence value `999999`).
- Number is globally unique.
- Number is stable after assignment.
- Number is never reused.
- Gaps are permitted.
- It is not a credential, secret, or proof of identity.

When the sequence reaches `999999`, allocation stops and returns a clear, controlled operational error. The counter must never wrap around, reset, reuse a reserved number (including one whose Patient Profile was deleted), or automatically expand to seven or more digits. Any future format or capacity change requires a separate Project Owner decision and an explicit versioned change. (D-114)

---

# 7. Table Specification: `caregiver_profiles` — WP07 Forward Design

## 7.1 Purpose

Represents an account holder as a caregiver. The MVP record is intentionally minimal.

## 7.2 Proposed Columns

| Column | Proposed Type | Nullability | Constraints / Notes |
|---|---|---:|---|
| `id` | `BIGINT UNSIGNED` | NOT NULL | Primary key. |
| `personal_profile_id` | `BIGINT UNSIGNED` | NOT NULL | Unique FK to `personal_profiles.id`. |
| `created_at` | `TIMESTAMP` | NOT NULL | Creation timestamp. |
| `updated_at` | `TIMESTAMP` | NOT NULL | Update timestamp. |

## 7.3 Constraints

- `personal_profile_id` is required and unique.
- Referenced Personal Profile must be linked to an eligible account.
- Owner must have selected Caregiver initially.
- Owner must have completed Personal Profile.
- Creation is self-service after authentication.
- Administrator cannot create a Caregiver Profile on behalf of another user.
- No `status` field.
- No caregiver type, professional credentials, specialty, or experience fields.
- No relationship, invitation, consent, or delegation fields.
- No hard-delete operation in MVP.

---

# 8. Patient Number Allocation Data — WP06 Forward Design

## 8.1 Requirement

Patient number allocation must be globally unique, concurrency-safe, stable, and never reuse an allocated number. Gaps are permitted.

## 8.2 Approved Design: Dedicated Counter Record

The approved WP06 design is a UserManagement-owned counter table. It is not a WP02 migration or allocator deliverable:

`patient_number_counters`

| Column | Type | Purpose |
|---|---|---|
| `id` | `BIGINT UNSIGNED` | NOT NULL; primary key or fixed singleton key. |
| `sequence_name` | `VARCHAR` | NOT NULL; identifies the patient-number sequence, e.g. `patient`. |
| `last_issued_number` | `BIGINT UNSIGNED` | NOT NULL; highest reserved numeric value. |
| `created_at` | `TIMESTAMP` | NOT NULL; supplied and maintained by the application. |
| `updated_at` | `TIMESTAMP` | NOT NULL; supplied and maintained by the application. |

Approved constraints:
- Unique `sequence_name`.
- One counter row for the patient-number sequence.
- Counter update locks and increments the row in a transaction.
- Commit the number reservation before Patient Profile persistence so it is never reused.
- If subsequent Patient Profile creation fails, the reserved number remains consumed and a gap is allowed.

**WP06 reservation strategy:** The counter table must use InnoDB. In a dedicated InnoDB transaction, lock the existing patient counter row using a locking read, increment and persist the counter, then commit the reservation. Create the Patient Profile in a separate atomic transaction. A failure after reservation never makes that number reusable; gaps are allowed. This is the approved O-006 strategy as refined by D-101, and is documented for WP06 only.

## 8.3 Alternatives Not Selected

| Option | Description | Considerations |
|---|---|---|
| A — Counter row | Lock and increment one counter record. | Centralized, understandable; contention must be evaluated. |
| B — Database sequence / native allocator | Use a database-supported sequence mechanism where available. | Verify MySQL platform support and portability requirements. |
| C — Auto-increment reservation entity | Use a dedicated allocation record with auto-increment identity. | Gaps are naturally possible; mapping and formatting need care. |

The owner selected the dedicated database counter with transaction and locking. The alternatives below are recorded for traceability and are not selected for MVP.

---

# 9. Foreign Keys and Delete Behavior

## 9.1 Proposed Relationships

| Child Table | FK Column | Parent | Required | Proposed Delete Behavior |
|---|---|---|---:|---|
| `personal_profiles` | `user_id` | `users.id` | No | RESTRICT / NO ACTION; no account hard-delete flow in SP-003. |
| `personal_profile_role_selections` | `personal_profile_id` | `personal_profiles.id` | Yes | RESTRICT / NO ACTION; role selection table is assigned to WP05. |
| `profile_phone_numbers` | `personal_profile_id` | `personal_profiles.id` | Yes | RESTRICT / NO ACTION in MVP; phone records are removed explicitly. |
| `patient_profiles` | `personal_profile_id` | `personal_profiles.id` | Yes | RESTRICT / NO ACTION; profile hard deletion is excluded. |
| `patient_profiles` | `created_by_user_id` | `users.id` | Yes | RESTRICT / NO ACTION; preserve creator attribution. |
| `caregiver_profiles` | `personal_profile_id` | `personal_profiles.id` | Yes | RESTRICT / NO ACTION; profile hard deletion is excluded. |

The final migration must use the actual key type and deletion semantics supported by the repository and target MySQL configuration.

## 9.2 Why Cascading Deletes Are Not the Default

The MVP excludes hard deletion of Personal, Patient, and Caregiver Profiles. Cascading deletes could silently destroy profile data or creator attribution if an upstream record is deleted.

Therefore, the proposed default is restrictive deletion behavior. Any future deletion/archive lifecycle must define retention, legal, clinical, consent, and audit implications separately.

---

# 10. Data Integrity and Transaction Rules

## 10.1 Personal Profile Creation from Registration

- Identity emits `UserRegistrationCompleted`.
- UserManagement creates one incomplete Personal Profile associated with the account.
- `user_id` uniqueness prevents more than one linked profile.
- Repeated event handling must be idempotent.
- A post-commit profile failure leaves the Identity account intact. The idempotent handler may be re-invoked; advanced Outbox/retry infrastructure is deferred.
- No partial profile should be treated as successfully created.

Identity emits the event after database commit using Laravel after-commit handling; advanced Outbox/retry infrastructure is deferred.

## 10.2 Patient Profile Creation for Self

A single patient-creation business operation must:
1. Verify authenticated account and initial Patient selection.
2. Verify Personal Profile completion.
3. Verify no Patient Profile already exists.
4. Reserve and commit a number in the dedicated WP06 counter transaction.
5. Create Patient Profile with the authenticated account as creator in a separate atomic transaction.

If Patient Profile persistence fails after reservation, the number remains consumed and a gap is allowed.

## 10.3 Patient Profile Creation for Another Person

A single patient-creation business operation must:
1. Validate full name, date of birth, and gender.
2. Reserve and commit a number in the dedicated WP06 counter transaction.
3. In a separate atomic profile transaction, create an accountless Personal Profile (`user_id = NULL`), mark it complete according to the approved patient-data completion rule, and create Patient Profile with the authenticated creator account.

If the profile transaction fails, all profile records roll back while the committed patient-number reservation remains consumed.

No account, email, consent, Care Network relationship, or clinical access is created.

## 10.4 Caregiver Profile Creation

A single atomic operation must:
1. Identify the authenticated owner.
2. Retrieve the owner's Personal Profile.
3. Verify Personal Profile completion.
4. Verify initial Caregiver selection.
5. Verify no Caregiver Profile exists.
6. Create the Caregiver Profile.

## 10.5 Shared Personal Data Changes

Changes to full name, date of birth, or gender update Personal Profile only. Patient and Caregiver Profile tables contain no copies of these values.

## 10.6 Completion State Consistency

Whenever required Personal Profile data changes:
- Re-evaluate completion.
- Persist `incomplete` if a required field is missing or invalid.
- Persist `complete` only when every required condition is satisfied.
- Preserve existing Patient/Caregiver Profiles if completion becomes incomplete.

Initial role selections are durably represented in `personal_profile_role_selections`; completion is stored in VARCHAR with only `incomplete` and `complete`.

---

# 11. Query and Index Requirements

## 11.1 Patient Profile Creator List

The primary creator query is logically:

```sql
SELECT patient_profiles.*
FROM patient_profiles
WHERE created_by_user_id = ?
ORDER BY /* approved alphabetical name expression */, id
LIMIT ? OFFSET ?;
```

The display name resides in `personal_profiles`, so the real query joins `patient_profiles` to `personal_profiles`.

The exact collation, case/accent behavior, and stable alphabetical sort expression must be selected against the target MySQL configuration. `id` or another stable unique tie-breaker should be included to make pagination deterministic.

## 11.2 Search

Supported search inputs:
- Partial patient name.
- Patient number.

Search must always be scoped to the creator for ordinary users. Administrative search is separately permission-gated.

The exact matching behavior (prefix/contains, case sensitivity, accent sensitivity) is an implementation-level query decision and must be verified with MySQL.

## 11.3 List Projection

Patient list queries return only:
- `patient_number`
- `full_name`
- `date_of_birth`
- `gender`
- `created_at`

They do not return:
- Phone numbers.
- Address.

- Other unrelated personal data.

## 11.4 Index Design Rule

Indexes must support:
- Unique account association.
- Creator-scoped patient queries.
- Unique patient number.
- Unique role-profile-to-person association.
- Phone collection lookup.

Additional indexes require a query use case and evidence. Do not add indexes solely because a column exists.

---

# 12. Approved Decisions and Remaining Implementation Details

Owner decisions O-001 through O-012 are resolved and closed as recorded below. Remaining physical choices are implementation details within these approved boundaries.

## 12.1 O-001 — Initial Role Selection Persistence

Persist each initial role in UserManagement-owned `personal_profile_role_selections`, associated with a Personal Profile. Selection is immutable after completion, grants no AccessControl permission, and does not automatically create Patient or Caregiver Profile records.

## 12.2 O-002 — Gender

Store gender as VARCHAR; application validation and domain rules accept only `male` and `female` in MVP. No MySQL ENUM or database-specific CHECK is required.

## 12.3 O-003 — Address

Store one optional free-text address. Maximum length/type selection is an implementation detail.

## 12.4 O-004 — Phone Numbers

Store phone numbers as text. MVP does not require advanced normalization, specialized validation, SMS/OTP verification, or ownership verification. Prohibit duplicate values within one profile using `(personal_profile_id, phone_number)` uniqueness; duplicates across profiles are allowed.

## 12.5 O-005 and O-012 — Profile Photos

Profile-photo fields, upload, storage, delivery, and access are deferred to V2. No photo columns or upload functionality are included in MVP.

## 12.6 O-006 — Patient Number Allocation

WP06 uses a dedicated InnoDB `patient_number_counters` table. In its own transaction, lock the existing counter row using a locking read, increment and persist the counter, then commit the reservation before starting the separate atomic Patient Profile transaction. Numbers are globally unique, stable, never reused, and gaps are allowed after failed reservations. This counter and allocation strategy are WP06 forward design, not WP02 deliverables.

## 12.7 O-007 — Identity Key Type

Foreign keys referencing `users.id` use Identity's actual unsigned bigint type.

## 12.8 O-008 — Completion Status

Use VARCHAR with only `incomplete` and `complete` allowed in MVP.

## 12.9 O-009 — AccessControl Permissions

Use `usermanagement.personal_profiles.view_any`, `usermanagement.patient_profiles.view_any`, `usermanagement.caregiver_profiles.view_any`, and `usermanagement.profile_phone_numbers.delete`.

## 12.10 O-010 — Audit Contract

Use the existing `AuditRecorder` contract and its Fail-Open behavior. Event names and metadata must conform to the actual Audit event type validation and metadata allowlist; exact mapping is an implementation detail and must be verified against that contract before it is documented as final.

## 12.11 O-011 — Registration Event

Identity dispatches `UserRegistrationCompleted` after successful account database commit using Laravel after-commit event handling. The event carries `user_id` and `occurred_at`. UserManagement creates the Personal Profile idempotently. Profile creation failure cannot roll back the account. Advanced Outbox and retry infrastructure are deferred.

## 12.12 Remaining Implementation Details

Confirm exact column lengths and indexes, date-of-birth bounds/localization, MySQL search collation/matching, and pagination defaults/performance targets during implementation. These do not reopen the approved decisions.

# 13. Deferred Data Model Elements — Not in SP-003 MVP

Do not add the following columns, tables, or relationships as part of this scope:

- Patient/Caregiver lifecycle `status`.
- Archived/deleted timestamps or lifecycle transition history.
- Hard-delete support.
- Patient administrative notes.
- Caregiver type, specialty, credentials, employment, or experience.
- Primary phone flag or phone label.
- Patient-to-account linking workflow.
- Duplicate-person matching/review tables.
- Care Network relationships, invitations, requests, consent, or delegation.
- Diagnoses, medications, allergies, measurements, or clinical records.
- Audit storage tables owned by Audit.
- Role/permission tables owned by AccessControl.
- Account-status administration or `users.status` writes.

---

# 14. Migration and Deployment Considerations

## 14.1 Migration Order

### MySQL Preflight — Required Before WP02 Begins

Before WP02 implementation begins, a read-only MySQL preflight is mandatory. Verify the actual storage engine of the Identity-owned `users` table and the actual data type of `users.id`; confirm that the key type matches the proposed foreign-key column type. Review the definitions for every UserManagement table requiring foreign keys and confirm each explicitly specifies InnoDB before creation. After creation, verify that each resulting UserManagement table actually uses InnoDB and retain the verification evidence with the migration review record. Do not infer an existing table's engine from the MySQL server default or Laravel connection configuration. If the Identity `users` engine is incompatible with the required foreign keys, or `users.id` is incompatible with the proposed foreign-key column type, stop WP02 and escalate to the Project Owner for review and an Identity-owned remediation decision. UserManagement must not modify the Identity `users` table or change its storage engine as part of WP02.

The eventual migration plan must respect dependencies:
1. Confirm existing `users` table engine and key type as specified by the preflight above.
2. **WP02:** Create `personal_profiles`.
3. **WP02:** Create `profile_phone_numbers`.
4. **WP05:** Create `personal_profile_role_selections` after its parent table exists.
5. **WP06:** Create and initialize `patient_number_counters`.
6. **WP06:** Create `patient_profiles` after its counter and parent tables exist.
7. **WP07:** Create `caregiver_profiles` after its parent table exists.

The sequence respects table dependencies and the approved work-package allocation. Later-package tables are forward design only until those packages are authorized; this sequence is not authorization to run migrations.

## 14.2 Existing Data

Before migrations are authorized:
- Inspect existing schema and migration history.
- Confirm whether any profile-related tables already exist.
- Avoid destructive `migrate:fresh` or data-reset commands.
- Define a rollback plan for every migration.
- Confirm target MySQL behavior for unique nullable indexes and foreign keys.

No existing user data should be altered or discarded as a shortcut.

## 14.3 Database Parity

Automated SQLite tests may support fast verification, but final evidence must include MySQL checks for:
- Unique nullable `user_id` behavior.
- Foreign-key constraints and deletion behavior.
- Counter concurrency/locking.
- Collation and alphabetical search.
- Transaction rollback and reserved-number gaps.

---

# 15. Data Model Acceptance Criteria

The data model is ready for implementation planning only when:

1. All required entities and relationships are reviewed.
2. Primary/foreign-key types match the actual repository schema.
3. Account association is nullable and unique when present.
4. Phone collection supports zero or many records.
5. Patient and Caregiver Profile references are unique per Personal Profile.
6. Patient creator reference is required and immutable in MVP.
7. Patient number is globally unique and allocated by the approved locked database counter.
8. No profile lifecycle status fields are present in Patient/Caregiver tables.
9. No clinical, Care Network, or RBAC data is introduced.
10. Initial role-selection persistence uses UserManagement-owned `personal_profile_role_selections`.
11. Gender is VARCHAR with only `male` and `female`.
12. Address is one optional free-text field.
13. Phone text values are unique within each profile and may repeat across profiles; no advanced normalization or verification is required.
14. Profile photos are deferred to V2 and absent from MVP schema.
15. Foreign-key deletion behavior is confirmed.
16. MySQL-specific integrity and concurrency behavior is testable.
17. Implementation verifies the approved schema against MySQL constraints and the repository key types.

---

# Appendix A — Proposed Physical Table Inventory

| Table | Owner | Work package | Status |
|---|---|---|---|
| `personal_profiles` | UserManagement | WP02 | Required |
| `profile_phone_numbers` | UserManagement | WP02 | Required |
| `personal_profile_role_selections` | UserManagement | WP05 | Approved forward design |
| `patient_number_counters` | UserManagement | WP06 | Approved forward design; dedicated locked counter |
| `patient_profiles` | UserManagement | WP06 | Required forward design |
| `caregiver_profiles` | UserManagement | WP07 | Required forward design |
| `users` | Identity | Existing shared account principal; referenced only |
| AccessControl role/permission tables | AccessControl | Existing/other module ownership; not specified here |
| Audit tables | Audit | Existing/other module ownership; not specified here |

# Appendix B — Traceability

| SRS Requirement Area | Data Model Coverage |
|---|---|
| PFR | `personal_profiles`, account association, completion state |
| PCR | completion invariant and approved role-selection persistence |
| CMR | `profile_phone_numbers`, optional free-text address; photos deferred to V2 |
| PPR | `patient_profiles`, creator reference, patient number |
| CGR | `caregiver_profiles` |
| PNR | patient-number uniqueness and allocation design |
| PSR | creator/name/patient-number query and index requirements |
| AZR | ownership references and data minimization; policy behavior remains in Authorization document |
| ADR | audit storage excluded; event payload details remain in Integration Contracts |
| NFR | constraints, concurrency, referential integrity, MySQL verification |

# Appendix C — Change Control

Any change to approved rules—including account association, role-profile cardinality, patient-number uniqueness, creator immutability, no-status policy, or no-hard-delete policy—requires explicit Project Owner approval and synchronized updates to the SRS, Architecture, and this Data Model document.

O-001 through O-012 are owner-approved and closed. Any new change requires the change-control process; remaining physical details are implementation details within the approved decisions.
