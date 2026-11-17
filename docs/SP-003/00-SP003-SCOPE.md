# SANAD AI --- SP-003 UserManagement Module

## Scope Definition

  Attribute       Value
  --------------- ----------------------------------
  Document ID     SANAD-SP003-SCOPE-001
  Version         1.1 — Approved Documentation Baseline
  Status          Approved by Project Owner; implementation not authorized
  Project         SANAD AI
  Work Package    SP-003 --- UserManagement Module
  Document Type   Scope Definition

------------------------------------------------------------------------

**Revision 1.0 (2026-11-16):** Owner-approved decisions O-001 through O-012 reconciled. This documentation approval does not authorize implementation.

**Revision 1.1 (2026-11-16):** Recorded approved WP04 decisions D-109 through D-113 in the Decision Log and aligned the relevant scope statements. This documentation update does not authorize implementation.

## 1. Purpose

This document defines the scope and boundaries of SP-003 ---
UserManagement Module for the SANAD AI MVP. It identifies included
capabilities, excluded or deferred capabilities, module ownership, and
high-level acceptance criteria.

This document is the scope baseline for the SP-003 SRS and subsequent
engineering design documents. It defines **what is in and out of
scope**. Detailed, testable behavior belongs in the SRS.

## 2. Module Overview

UserManagement manages personal and role-specific profile records for
people represented in SANAD AI.

The MVP profile model contains:

-   **Personal Profile:** common personal information about a person.
-   **Patient Profile:** role-specific profile as a patient.
-   **Caregiver Profile:** role-specific profile as a caregiver.

A User Account and a Personal Profile are separate concepts. Identity
owns accounts and authentication. UserManagement owns Personal Profile
and role-profile data.

A person may have a Personal Profile without a SANAD AI account. A
Personal Profile may be associated with at most one User Account. A
Personal Profile may have at most one Patient Profile and at most one
Caregiver Profile. Patient and Caregiver Profiles are created
independently and may exist separately or together.

## 3. Objectives

SP-003 MVP aims to:

1.  Provide a consistent Personal Profile for each person represented in
    the system.
2.  Support Personal Profiles with or without an associated User
    Account.
3.  Support independently created Patient Profiles and Caregiver
    Profiles.
4.  Maintain creation attribution and approved ownership rules for
    Patient Profiles.
5.  Enforce approved profile visibility and editing boundaries.
6.  Keep profile completion independent from role-profile creation.
7.  Generate and maintain a unique, stable Patient Number.
8.  Provide authorized patient search, listing, and detail views.
9.  Preserve data integrity and prevent duplicate role profiles for one
    Personal Profile.
10. Maintain boundaries between profile management, account identity,
    access control, care relationships, and clinical data.

## 4. In-Scope Capabilities

### 4.1 Personal Profile Management

-   Create a Personal Profile following successful user registration
    through the Identity-owned registration flow.
-   Associate a Personal Profile with at most one User Account.
-   Allow a Personal Profile to exist without an associated User
    Account.
-   Allow users to view and update their own Personal Profile.
-   Maintain full name, date of birth, gender, optional phone numbers,
    one optional free-text address. Profile photos are deferred to V2 and are not part of MVP.
-   Support zero or more text phone numbers per Personal Profile; duplicate numbers are prohibited within one profile but allowed across profiles.
-   Allow users to add, update, and delete their own phone numbers.
-   Maintain profile completion independently from the existence of
    Patient or Caregiver Profiles.
-   Require completion of approved required personal data before access
    to main system functionality.
-   Return profile completion to incomplete when required personal data
    becomes invalid or incomplete.
-   Preserve associated role profiles when optional Personal Profile
    data is changed or removed.

### 4.2 Patient Profile Management

-   Allow a user who selected the Patient role to request their own
    Patient Profile after Personal Profile completion.
-   Allow a user with an existing Caregiver Profile to create a Patient
    Profile for another person.
-   Support a patient with no User Account, email address, phone number,
    or personal device.
-   Create or associate the patient's Personal Profile as required.
-   Require full name, date of birth, and gender (`male` or `female`) for Patient Profile creation.
-   Support optional contact and profile information.
-   Record the creating account in `created_by_user_id`.
-   Allow the recorded creator to view and edit the Patient Profile and
    associated personal data within approved MVP rules.
-   Allow authorized administrators to search for and view Patient
    Profiles according to AccessControl permissions, without general
    editing capability.
-   Provide patient search, paginated results, and patient detail views
    within the approved access scope.
-   Generate and maintain a unique, stable `patient_number`.

### 4.3 Caregiver Profile Management

-   Allow an authenticated user to request creation of their own
    Caregiver Profile after completing their Personal Profile.
-   Require the Caregiver role to have been selected during initial
    profile completion.
-   Require explicit profile creation; selecting the role alone does not
    create a Caregiver Profile.
-   Allow the owner to view their own Caregiver Profile.
-   Keep Caregiver Profile data minimal and separate from Personal
    Profile data.
-   Do not provide a separate Caregiver Profile data-editing workflow in
    MVP; personal data is managed through Personal Profile.

### 4.4 Authorization and Privacy Boundaries

-   Enforce profile access rules on the server.
-   Restrict a caregiver's patient search and access to Patient Profiles
    created by that caregiver, subject to approved rules.
-   Prevent access based solely on the Caregiver role, knowledge of a
    Patient Number, or knowledge of a profile URL.
-   Restrict access to another caregiver's Caregiver Profile.
-   Allow authorized administrators to search and view profiles
    according to AccessControl permissions.
-   Prevent general administrator editing of personal and role-profile
    data.
-   Permit the specifically approved administrator phone-number deletion
    exception, with audit recording.
-   Keep profile access separate from access to clinical records and
    monitoring data.

### 4.5 Audit Support

-   Record significant personal-data changes through the Audit
    capability.
-   Record administrator phone-number deletion through Audit.
-   Restrict Audit History visibility to authorized administrators; it
    is not exposed to the profile owner or patient in MVP.

### 4.6 Data Integrity

-   Enforce at most one Personal Profile per User Account.
-   Enforce at most one Patient Profile per Personal Profile.
-   Enforce at most one Caregiver Profile per Personal Profile.
-   Make an existing User Account--Personal Profile association
    immutable in MVP.
-   Use atomic creation for each role-profile creation operation.
-   Make repeated role-profile creation requests safe: do not duplicate
    an existing profile and return a clear result.
-   Enforce uniqueness in the database as the final protection against
    duplicates and concurrent requests.
-   Do not include profile lifecycle `status` fields in Patient Profile
    or Caregiver Profile in MVP; lifecycle transitions are deferred.

## 5. Out of Scope and Deferred Capabilities

### 5.1 Deferred to V2



-   Patient duplicate detection and matching.
-   Automatic or manual linking of a newly registered account to an
    existing unlinked Patient Profile.
-   Patient identity verification and approval flows for linking an
    account to an existing Patient Profile.
-   Changing, removing, or reassigning the User Account--Personal
    Profile association.
-   Adding or removing roles after initial Personal Profile completion.
-   Profile or account deactivation and reactivation workflows.
-   Profile archival workflows.
-   Profile deletion workflows and hard deletion.
-   Caregiver--patient relationship management, invitations, consent,
    delegation, and authorized-manager concepts.
-   Administrative editing or correction of personal and role-profile
    data, except the explicitly approved phone-number deletion
    operation.
-   Caregiver professional information, qualifications, specialties, and
    experience.
-   Patient administrative notes.
-   Duplicate review and resolution workflows.
-   Advanced lifecycle and recovery behavior beyond approved MVP
    requirements.

### 5.2 Owned by Other Modules or Domains

-   User account registration, authentication, passwords, sessions, and
    account identity lifecycle: **Identity**.
-   Roles and permissions: **AccessControl**.
-   Caregiver--patient relationships, invitations, consent, and care
    authorization: **SANAD Care Network**.
-   Diagnoses, medications, allergies, clinical records, and other
    medical information: **Healthcare**.
-   Blood glucose, blood pressure, and other monitoring readings:
    **Monitoring**.
-   Audit record storage and audit infrastructure: **Audit**.
-   Notification delivery: **Notifications**.

UserManagement must not take ownership of these responsibilities or
directly modify another module's owned data.

## 6. Module Boundaries and Ownership

  -----------------------------------------------------------------------
  Concern                 Owning Module / Domain  UserManagement Boundary
  ----------------------- ----------------------- -----------------------
  User accounts and       Identity                Consumes approved
  authentication                                  identity
                                                  events/contracts; does
                                                  not own or write
                                                  Identity tables

  Personal and role       UserManagement          Owns profile records
  profiles                                        and profile business
                                                  rules

  Roles and permissions   AccessControl           Uses approved
                                                  authorization
                                                  capabilities; does not
                                                  own role/permission
                                                  data

  Care relationships and  SANAD Care Network      Does not infer
  consent                                         relationships or
                                                  authorization from
                                                  profile creation

  Clinical information    Healthcare              Does not store or
                                                  manage clinical records

  Monitoring readings     Monitoring              Does not store or
                                                  manage readings

  Audit records           Audit                   Uses audit capability
                                                  for required events

  Notification delivery   Notifications           Does not own delivery
                                                  infrastructure
  -----------------------------------------------------------------------

`created_by_user_id` is historical creation attribution. It is not proof
of patient identity, consent, caregiver relationship, or authorization
to access clinical information.

## 7. Primary Actors and Stakeholders

-   **Authenticated User:** manages their own Personal Profile and
    requests role profiles selected during initial profile completion.
-   **Patient Profile Creator:** the account recorded in
    `created_by_user_id`; may view and edit the Patient Profile they
    created within approved MVP rules.
-   **Authorized Administrator:** searches for and views profiles
    according to AccessControl permissions and may perform the
    specifically approved phone-number deletion operation.
-   **Identity Module:** provides the account-registration completion
    event/contract that initiates Personal Profile creation.
-   **AccessControl Module:** provides role and permission decisions.
-   **Audit Module:** records significant profile changes and approved
    administrative phone-number deletion.

A person represented by a Patient Profile without an account is not an
authenticated actor in the MVP system.

## 8. High-Level Constraints

1.  SANAD AI follows a Laravel Modular Monolith architecture; Laravel
    owns web, API, business logic, and database access.
2.  UserManagement owns its profile data and respects module data
    ownership boundaries.
3.  Identity remains the sole owner of user-account and authentication
    data.
4.  A Personal Profile can exist without a User Account.
5.  Role-profile creation is explicit and independent from role
    selection.
6.  A user may create a role profile later without a time limit,
    provided the role was selected during initial profile completion and
    the corresponding profile does not already exist.
7.  Profile completion is independent from role-profile existence.
8.  Required profile completion data are full name, date of birth,
    gender (`male` or `female`), and selected role(s); phone numbers
    and one free-text address are optional. Profile photos are deferred to V2.
9.  No Patient Profile or Caregiver Profile lifecycle status transitions are implemented in MVP. Personal Profile `profile_completion_status` is a separate completion indicator, not a profile or account lifecycle status; it may transition between `incomplete` and `complete` as required-field validity changes. This completion recalculation is not a lifecycle transition. (WP04-D01; D-109.)
10. No profile hard deletion is implemented in MVP.
11. All profile access restrictions must be enforced server-side.
12. Profile visibility does not grant access to clinical or monitoring
    data.
13. Advanced operational details of cross-module failure handling are
    not expanded in this scope document and remain subject to the
    approved planning boundary.

## 9. High-Level Acceptance Criteria

SP-003 scope is correctly represented when:

1.  Every SP-003 capability can be mapped to an in-scope item in this
    document.
2.  No excluded or V2 capability is implemented as an MVP requirement
    without an approved scope change.
3.  Identity, UserManagement, AccessControl, Care Network, Healthcare,
    Monitoring, Audit, and Notifications responsibilities remain
    separated.
4.  User Account, Personal Profile, Patient Profile, and Caregiver
    Profile remain distinct concepts.
5.  Approved ownership and authorization boundaries are preserved.
6.  The SRS and subsequent design documents remain consistent with this
    scope baseline.
7.  Any approved scope change is recorded in the Decision Log and
    reflected in dependent documents.

## 10. Dependencies and Related Documents

This document is the scope baseline for:

-   `01-SP003-SRS.md`
-   `02-SP003-ARCHITECTURE.md`
-   `03-SP003-DATA-MODEL.md`
-   `04-SP003-AUTHORIZATION-AND-PRIVACY.md`
-   `05-SP003-INTEGRATION-CONTRACTS.md`
-   `06-SP003-TEST-STRATEGY.md`
-   `07-SP003-IMPLEMENTATION-PLAN.md`
-   `08-SP003-DECISION-LOG.md`

`09-SP003-CLOSURE-REPORT.md` is prepared after implementation and
verification.

## 11. Implementation Details to Confirm

The owner decisions O-001 through O-012 are resolved in the Decision Log. Remaining implementation details may be finalized within those approved boundaries: exact non-semantic column lengths and index choices, date-of-birth bounds and localization, deterministic MySQL search collation and matching behavior, pagination defaults/performance targets, final route and view design, and operational handling of event-listener failures without Outbox infrastructure. These details do not reopen the approved business decisions.

## 12. Document Approval

  Role                    Name   Status           Date
  ----------------------- ------ ---------------- ------
  Project Owner           ---    Approved        2026-11-16
  Architecture Reviewer   ---    Pending Review   ---

------------------------------------------------------------------------

**Document Status:** Approved by Project Owner — implementation not authorized\
**Change Control:** Any change to the approved scope must be reviewed
and recorded in the SP-003 Decision Log before dependent documents are
updated.
