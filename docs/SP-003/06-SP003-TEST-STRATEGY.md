# SP-003 --- Test Strategy

## UserManagement Module

**Document ID:** SP003-TEST-STRATEGY\
**File:** `06-SP003-TEST-STRATEGY.md`\
**Version:** 1.2\
**Status:** Approved — documentation baseline; implementation authorization not granted\
**Project:** SANAD AI\
**Module:** UserManagement\
**Related Work Package:** SP-003 --- UserManagement (Manage Profiles)\
**Document Type:** Quality Assurance and Test Strategy

------------------------------------------------------------------------

## Document Control

  Field         Value
  ------------- ---------------------------------------------
  Document ID   SP003-TEST-STRATEGY
  Version       1.2
  Status        Approved — documentation baseline; implementation authorization not granted
  Owner         SANAD AI Project Owner
  Scope         SP-003 UserManagement profile functionality
  Supersedes    None
  Approval      Project Owner approved the documentation baseline; implementation authorization not granted

### Revision History

  Version   Date         Description
  --------- ------------ ------------------------------
  1.0       2026-11-16   Initial SP-003 test strategy
  1.1       2026-11-16   Consolidated and aligned approved decisions O-001 through O-012 and D-097 through D-101.
  1.2       2026-11-16   Aligned WP04 completion, phone, incomplete-profile, simplified audit, and WP05 contract verification with owner-approved decisions D-109 through D-113.

------------------------------------------------------------------------

**Revision 1.1 (2026-11-16):** Owner-approved decisions O-001 through O-012 reconciled. This documentation approval does not authorize implementation.

**Revision 1.2 (2026-11-16):** Added WP04 direct phone-update, explicit incomplete-profile response, and simplified audit assertions aligned with owner-approved decisions D-109 through D-113. This update does not authorize implementation.

## 1. Purpose and Scope

### 1.1 Purpose

This document defines the quality-assurance strategy for implementing
and validating SP-003 --- UserManagement (Manage Profiles).

It establishes the test levels, coverage expectations, test data
principles, authorization and privacy scenarios, integration checks, and
acceptance gates required before SP-003 can be considered complete.

### 1.2 In Scope

Testing covers:

-   Personal Profile creation after Identity registration completion.
-   Personal Profile completion, viewing, editing, and optional-data
    management.
-   Profile completion enforcement across web and API.
-   Patient Profile creation, viewing, editing, search, and
    creator-scoped access.
-   Caregiver Profile creation and owner-only viewing.
-   Patient number generation and uniqueness.
-   Field validation, database constraints, and transaction behavior.
-   Authorization, privacy, and administrative restrictions.
-   Audit integration.
-   Identity, AccessControl, and other module boundaries.
-   Security, regression, and acceptance testing.

### 1.3 Out of Scope

The following are not SP-003 test targets except for verifying that
SP-003 does not improperly implement or access them:

-   Identity registration, email verification, password, session, and
    account-lifecycle internals.
-   AccessControl role/permission administration internals.
-   Care Network invitations, relationships, consent, delegation, and
    patient-account linking.
-   Healthcare clinical records.
-   Monitoring readings and monitoring workflows.
-   Notifications delivery infrastructure.
-   Profile deactivation, reactivation, archival, and hard deletion.
-   V2 features and deferred business rules.

### 1.4 Normative Language

**MUST** and **MUST NOT** indicate mandatory expectations. **SHOULD**
and **SHOULD NOT** indicate recommended expectations. **MAY** indicates
optional behavior.

This strategy defines what must be demonstrated. It does not prescribe a
specific testing library or implementation structure unless an existing
project convention already requires it.

------------------------------------------------------------------------

## 2. Quality Objectives

SP-003 testing must provide evidence that:

1.  Profile data is created and maintained according to the approved
    business rules.
2.  Identity and UserManagement ownership boundaries are preserved.
3.  Users cannot access or mutate profiles outside their authorized
    scope.
4.  Profile completion restrictions are enforced on the server.
5.  Patient Profile creator access is limited to profiles created by
    that account.
6.  Caregiver role selection does not create unintended access.
7.  Administrative access remains read-only except for the approved
    phone-number deletion operation.
8.  Patient numbers are unique, stable, and safely generated under
    concurrent requests.
9.  Optional-data changes do not damage role profiles.
10. Audit and integration behavior is reliable and traceable.
11. V1 creator authorization is assigned through the active Care Network
    relationship and remains limited to that patient; profile access by
    itself grants no clinical authority.
12. The implementation does not introduce unapproved lifecycle
    operations or deferred V2 functionality.

------------------------------------------------------------------------

## 3. Test Levels

### 3.1 Unit Tests

Unit tests validate isolated business rules and application components
without depending on the full application stack.

Examples:

-   Profile completion calculation.
-   Required-field validation.
-   Role-selection validation.
-   Patient number formatting and allocation rules, where separable from
    database concurrency behavior.
-   Authorization policy decisions.
-   Duplicate-profile handling logic.
-   Mapping and validation of integration event payloads.

Unit tests MUST NOT be treated as sufficient evidence for database
constraints, HTTP authorization, or cross-module integration.

### 3.2 Feature / Application Tests

Feature tests validate complete application behavior through the
application's supported request or application-service boundary.

Examples:

-   Completing a Personal Profile.
-   Creating a Patient Profile.
-   Creating a Caregiver Profile.
-   Searching and viewing creator-owned Patient Profiles.
-   Administrative profile viewing.
-   Administrative phone-number deletion.
-   Profile completion route restrictions.
-   Web and API authorization behavior.

### 3.3 Integration Tests

Integration tests validate interactions between UserManagement and its
owning or dependent modules.

Examples:

-   Identity registration-completion event to Personal Profile creation.
-   AccessControl permission evaluation.
-   Audit event submission.
-   Handling of duplicate events and temporary dependency failures.

Integration tests MUST use the agreed module contracts. They MUST NOT
bypass module boundaries by querying another module's private tables as
a substitute for its contract.

### 3.4 Database / Persistence Tests

Database tests validate schema constraints and persistence behavior,
including:

-   Foreign keys.
-   Unique constraints.
-   Nullable `personal_profiles.user_id`.
-   Unique association of a Personal Profile to an account when
    `user_id` is non-null.
-   One Patient Profile per Personal Profile.
-   One Caregiver Profile per Personal Profile.
-   Phone-number child records and allowed multiplicity.
-   Patient number uniqueness.
-   Required creator attribution.
-   Transaction atomicity for Patient Profile and Caregiver Profile
    creation.
-   Permitted delete behavior and absence of unintended cascade
    deletion.

### 3.5 Security Tests

Security tests validate that direct requests, manipulated identifiers,
role assumptions, and unauthorized API calls cannot bypass access
policy.

These tests include both positive authorization and negative
authorization scenarios.

### 3.6 Regression Tests

Regression tests rerun relevant existing test suites to confirm SP-003
does not break SP-001, SP-002, Identity, Audit, or existing application
behavior.

The exact regression suite and baseline must be identified before
implementation begins.

------------------------------------------------------------------------

## 4. Test Environment and Configuration

### 4.1 Environment

Tests SHOULD run in a dedicated test environment isolated from
development and production data.

The test environment must use the project's supported
Laravel/PHP/database versions and required extensions.

### 4.2 Database Isolation

-   Automated tests MUST NOT run against production data.
-   Tests that mutate database state MUST use an isolated test database
    or an approved transaction/refresh strategy.
-   Test database configuration MUST be explicit and verifiable.
-   Destructive database commands MUST NOT target a non-test database.
-   Concurrency tests may require a dedicated database test setup
    because ordinary per-test transactions can hide real locking
    behavior.

### 4.3 External Dependencies

Identity, AccessControl, and Audit dependencies should be represented
through their real approved integration in integration tests.

For isolated unit or feature tests, test doubles MAY be used where
appropriate, provided they do not conceal contract incompatibilities.

### 4.4 Test Data

Test data MUST be synthetic. Do not use real patient, caregiver, health,
or account data.

Fixtures and factories MUST create only the minimum data required by
each test.

### 4.5 Repeatability

Tests SHOULD be deterministic and repeatable. They MUST NOT depend on
test execution order, external SMTP availability, real notification
delivery, or uncontrolled production services.

------------------------------------------------------------------------

## 5. Test Data and Test Actors

### 5.1 Core Test Actors

The test suite should represent at least these actors:

  -----------------------------------------------------------------------
  Actor                               Purpose
  ----------------------------------- -----------------------------------
  User A                              Own Personal Profile operations

  User B                              Another account used for cross-user
                                      denial tests

  Creator A                           Creates Patient Profiles and
                                      manages only those profiles

  Creator B                           Creates separate Patient Profiles
                                      to verify isolation

  Caregiver-only user                 Has Caregiver role/profile but is
                                      not the target patient's creator

  Patient-role user                   Selects Patient role and tests
                                      explicit Patient Profile creation

  Dual-role user                      Selects Patient and Caregiver roles

  Administrator with view permission  Searches and views profiles

  Administrator without required      Verifies permission denial
  permission                          

  System/event consumer               Processes Identity
                                      registration-completion event
  -----------------------------------------------------------------------

### 5.2 Profile Data Variants

Test data should cover:

-   Personal Profile with all required fields missing after
    registration.
-   Personal Profile with required fields completed.
-   Personal Profile with optional fields absent.
-   Personal Profile with one phone number.
-   Personal Profile with multiple phone numbers.
-   Personal Profile with all phone numbers removed.
-   Patient Profile for a person without an account.
-   Patient Profile created by its own patient's account.
-   Patient Profile created by another user's account.
-   User with both Patient and Caregiver role selections.
-   User with only one selected role.
-   User who selected a role but has not created the corresponding role
    profile.

### 5.3 Boundary and Invalid Data

Include valid, invalid, minimum, maximum, malformed, and boundary values
as defined by the SRS and Data Model.

Use the approved gender values (`male`, `female`), one free-text address, and text phone rules. Duplicate phone values are prohibited within a profile and allowed across profiles. Profile-photo tests and file constraints are deferred to V2.

------------------------------------------------------------------------

## 6. Personal Profile Test Coverage

### 6.1 Registration-Triggered Creation

  -------------------------------------------------------------------------------
  ID                      Scenario                  Expected Result
  ----------------------- ------------------------- -----------------------------
  PP-001                  Valid                     One Personal Profile is
                          registration-completion   created for the referenced
                          event received            account

  PP-002                  New Personal Profile      `profile_completion_status`
                          created from registration is `incomplete`

  PP-003                  Registration event        No placeholder name, DOB, or
                          contains no personal      gender is generated
                          details                   

  PP-004                  Same event delivered      No duplicate Personal Profile
                          twice                     

  PP-005                  Different event           Existing profile is
                          references an account     preserved; no duplicate is
                          with an existing Personal created
                          Profile                   

  PP-006                  Event lacks required      Event rejected; no profile
                          identifier                created

  PP-007                  Temporary post-commit   Identity account remains;
                          profile-creation failure  handler may be re-invoked

  PP-008                  Retry after temporary     Exactly one associated
                          failure                   Personal Profile is created
  -------------------------------------------------------------------------------

### 6.2 Profile Completion

  -----------------------------------------------------------------------
  ID                      Scenario                Expected Result
  ----------------------- ----------------------- -----------------------
  PP-009                  User submits all        Profile completion
                          required personal       becomes `complete`
                          fields and selected     
                          role(s)                 

  PP-010                  Full name is missing    Completion remains
                                                  `incomplete`

  PP-011                  Date of birth is        Completion remains
                          missing                 `incomplete`

  PP-012                  Gender is missing or    Completion remains
                          invalid                 `incomplete` or request
                                                  is rejected

  PP-013                  Required role selection Completion is not
                          is missing              accepted

  PP-014                  Optional phone and       Completion may still be
                          address are absent     `complete`
                          absent                  

  PP-015                  Required data later     Completion returns to
                          becomes incomplete      `incomplete`

  PP-016                  Incomplete user         Dashboard, healthcare,
                          requests dashboard,    Care Network, and admin
                          healthcare, Care        functions are blocked
                          Network, or admin      server-side

  PP-017                  Incomplete user         Request is allowed
                          accesses                
                          profile-completion      
                          route                   

  PP-018                  Incomplete user         Request is allowed
                          requests logout         

  PP-019                  Incomplete user         Own profile view/edit,
                          accesses own profile,  phone and address
                          phone or address        management are allowed

  PP-020                  Incomplete user API     Denied with HTTP 403
                          request to blocked      `PROFILE_INCOMPLETE`;
                          functionality           blocked web request
                                                  redirects to completion
  -----------------------------------------------------------------------

### 6.3 Personal Profile Ownership and Editing

  -----------------------------------------------------------------------
  ID                      Scenario                Expected Result
  ----------------------- ----------------------- -----------------------
  PP-021                  User views own Personal Allowed
                          Profile                 

  PP-022                  User edits own Personal Allowed subject to
                          Profile                 validation

  PP-023                  User requests another   Denied without
                          user's profile by       protected-data leakage
                          identifier              

  PP-024                  User submits another    Server ignores/rejects
                          user's ID as owner      spoofed ownership

  PP-025                  User adds optional      Phone record is created
                          phone number            

  PP-025A                 User directly updates   Own phone is updated;
                          own phone number        same-profile duplicate
                                                  is rejected; cross-profile
                                                  duplicate is allowed

  PP-026                  User adds duplicate     Duplicate within-profile
                          phone to same profile   value is rejected

  PP-027                  User removes own phone  Only selected phone
                          number                  record is removed

  PP-028                  User removes all own    Allowed
                          phone numbers           

  PP-029                  User removes optional   Optional data removed
                          address                 without deleting role
                                                  profiles

  PP-030                  User changes full name, Shared profile data is
                          DOB, or gender          updated and required
                                                  audit behavior occurs
  -----------------------------------------------------------------------

### 6.4 Role Selection and Role Profiles

  -----------------------------------------------------------------------
  ID                      Scenario                Expected Result
  ----------------------- ----------------------- -----------------------
  PP-031                  User selects Patient    Both selections are
                          and Caregiver during    recorded according to
                          initial completion      the approved design

  PP-032                  User selects Patient    Personal Profile may
                          but does not create     still be complete
                          Patient Profile         

  PP-033                  User selects Caregiver  Personal Profile may
                          but does not create     still be complete
                          Caregiver Profile       

  PP-034                  User attempts to add a  Denied/deferred in MVP
                          role after completion   

  PP-035                  User attempts to create Denied
                          a role profile for an   
                          unselected role         

  PP-036                  User changes optional   Existing role profiles
                          Personal Profile data   remain unchanged

  PP-037                  Required personal data  Role profiles remain;
                          becomes incomplete      main functions are
                                                  restricted
  -----------------------------------------------------------------------

------------------------------------------------------------------------

## 7. Patient Profile Test Coverage

### 7.1 Creation

  ------------------------------------------------------------------------------------
  ID                      Scenario                Expected Result
  ----------------------- ----------------------- ------------------------------------
  PT-001                  Eligible authenticated  Patient Profile is created
                          user explicitly         
                          requests own Patient    
                          Profile                 

  PT-002                  Caregiver creates       Profile is created with supplied
                          Patient Profile for     required patient data
                          another person          

  PT-003                  Patient has no account  Patient Profile is created with
                                                  `personal_profiles.user_id = NULL`

  PT-004                  Patient has no email,   Creation remains possible
                          phone, or device        

  PT-005                  Required patient name   Creation is rejected
                          is missing              

  PT-006                  Required DOB is missing Creation is rejected
                          or invalid              

  PT-007                  Required gender is      Creation is rejected
                          missing or invalid      

  PT-008                  Request is repeated for Clear existing-profile result; no
                          an existing Patient     duplicate
                          Profile                 

  PT-009                  Concurrent duplicate    Database uniqueness prevents
                          create requests         duplicate Patient Profiles

  PT-010                  Patient Profile         Transaction rolls back its partial
                          creation fails partway  writes
  ------------------------------------------------------------------------------------

### 7.2 Creator Attribution and Editing

  -----------------------------------------------------------------------
  ID                      Scenario                Expected Result
  ----------------------- ----------------------- -----------------------
  PT-011                  User creates a Patient  `created_by_user_id` is
                          Profile                 set from authenticated
                                                  actor

  PT-012                  Client submits a        Client value is
                          different creator ID    rejected or ignored

  PT-013                  Creator views a Patient Allowed
                          Profile they created    

  PT-014                  Creator edits patient   Allowed subject to
                          personal data for their validation
                          Patient Profile         

  PT-015                  Different caregiver     Denied
                          requests the same       
                          Patient Profile         

  PT-016                  Creator attempts to     Denied
                          modify                  
                          `created_by_user_id`    

  PT-017                  Creator changes patient Shared Personal Profile
                          full name, DOB, or      data changes;
                          gender                  role-profile data is
                                                  not duplicated

  PT-018                  Creator removes         Allowed without
                          optional patient        changing role-profile
                          contact data            existence
  -----------------------------------------------------------------------

### 7.3 Patient Number — WP06

  -----------------------------------------------------------------------
  ID                      Scenario                Expected Result
  ----------------------- ----------------------- -----------------------
  PT-019                  Patient Profile is      A readable patient
                          created                 number is assigned

  PT-020                  Multiple profiles are   Patient numbers are
                          created sequentially    unique

  PT-021                  Multiple profiles are   No duplicate patient
                          created concurrently    number

  PT-022                  Profile creation fails  Reserved number is never
                          after a number is       reused; gaps are permitted
                          reserved                

  PT-023                  Existing patient number Update is denied
                          is requested for update 

  PT-024                  Client supplies a       Server-generated value
                          patient number during   is used; client cannot
                          creation                choose or override it

  PT-025                  Patient Profile is      Previously assigned
                          created after another   numbers remain stable
                          profile                 
  -----------------------------------------------------------------------

WP06 implements the approved dedicated InnoDB counter. In its own transaction, it locks the existing patient counter row with a locking read, increments and persists the counter, then commits the reservation before profile persistence begins in a separate atomic transaction. Concurrency tests verify unique values; failure tests verify a committed reservation remains consumed. SQLite can cover surrounding application behavior, but counter-locking and concurrency evidence must run against MySQL/InnoDB.

### 7.4 Search and List

  -----------------------------------------------------------------------
  ID                      Scenario                Expected Result
  ----------------------- ----------------------- -----------------------
  PT-026                  Creator searches by     Only creator-owned
                          partial patient name    matching profiles are
                                                  returned

  PT-027                  Creator searches by     Only creator-owned
                          patient number          matching profile is
                                                  returned

  PT-028                  Creator searches for    No protected profile
                          another creator's       details are disclosed
                          patient number          

  PT-029                  Results are listed      Only approved list
                                                  fields are returned

  PT-030                  Patient list response   Phone numbers and
                          is inspected            addresses are absent

  PT-031                  Results exceed one page Pagination works
                                                  without leaking other
                                                  creators' records

  PT-032                  Results are sorted      Ordering follows the
                          alphabetically          approved search
                                                  behavior

  PT-033                  Result count is         Count reflects only the
                          displayed               actor's authorized
                                                  result set
  -----------------------------------------------------------------------

### 7.5 Patient Detail and Administration

  -----------------------------------------------------------------------
  ID                      Scenario                Expected Result
  ----------------------- ----------------------- -----------------------
  PT-034                  Creator opens patient   Authorized basic data
                          detail                  and optional contact
                                                  details are shown

  PT-035                  Administrator with      Read-only detail is
                          permission opens        shown
                          patient detail          

  PT-036                  Administrator attempts  Denied
                          to edit patient data    

  PT-037                  Administrator attempts  Denied
                          to delete Patient       
                          Profile                 

  PT-038                  Patient Profile creator Denied
                          attempts to access      
                          Audit History           

  PT-039                  Unauthorized actor      Denied without data
                          changes profile ID in   leakage
                          URL/API                 
  -----------------------------------------------------------------------

------------------------------------------------------------------------

## 8. Caregiver Profile Test Coverage

  -----------------------------------------------------------------------
  ID                      Scenario                Expected Result
  ----------------------- ----------------------- -----------------------
  CG-001                  Eligible user           One Caregiver Profile
                          explicitly creates own  is created
                          Caregiver Profile       

  CG-002                  User did not select     Creation denied in MVP
                          Caregiver role          
                          initially               

  CG-003                  User Personal Profile   Creation denied until
                          is incomplete           completion

  CG-004                  User attempts to create Denied
                          Caregiver Profile for   
                          another account         

  CG-005                  Administrator attempts  Denied
                          to create Caregiver     
                          Profile for user        

  CG-006                  User selects Caregiver  No Caregiver Profile is
                          role but does not       created
                          request profile         
                          creation                

  CG-007                  User requests duplicate Existing-profile
                          Caregiver Profile       result; no duplicate
                          creation                

  CG-008                  Concurrent duplicate    Unique constraint
                          requests                prevents duplicate

  CG-009                  Caregiver Profile       Transaction rolls back
                          creation fails partway  partial writes

  CG-010                  Owner views own         Allowed
                          Caregiver Profile       

  CG-011                  Another caregiver views Denied
                          this Caregiver Profile  

  CG-012                  Administrator with      Read-only view allowed
                          permission views        
                          Caregiver Profile       

  CG-013                  Administrator attempts  Denied
                          to edit Caregiver       
                          Profile                 

  CG-014                  Owner edits Personal    Caregiver Profile
                          Profile data            record remains
                                                  unchanged

  CG-015                  User attempts to delete Denied in MVP
                          Caregiver Profile       
  -----------------------------------------------------------------------

------------------------------------------------------------------------

## 9. Authorization and Privacy Test Coverage

### 9.1 Authorization Matrix Tests

Tests MUST cover every actor/resource/action combination in the approved
Authorization and Privacy document.

At minimum:

-   Own Personal Profile: owner allowed.
-   Other Personal Profile: denied.
-   Creator's Patient Profile: creator allowed.
-   Another creator's Patient Profile: denied.
-   Caregiver role alone: no patient access.
-   Own Caregiver Profile: owner allowed.
-   Another Caregiver Profile: denied.
-   Administrator profile search/view: permission-gated.
-   Administrator profile mutation: denied except phone deletion.
-   Audit History: authorized administrators only.

### 9.2 Direct-Request and IDOR Tests

The test suite MUST attempt access through:

-   Modified URL identifiers.
-   Modified API route parameters.
-   Submitted owner IDs.
-   Submitted creator IDs.
-   Submitted Patient Profile IDs.
-   Submitted phone-number IDs.
-   Guessed patient numbers.
-   Requests that bypass the normal UI navigation flow.

Every unauthorized request must be denied at the server boundary.

### 9.3 Field-Level Tests

Tests MUST verify that:

-   Patient list results omit phone numbers and addresses.
-   Unauthorized fields are not serialized in API responses.
-   Administrators cannot modify protected fields.
-   Users cannot modify creator attribution or generated patient
    numbers.
-   Profile-photo behavior is excluded from MVP and deferred to V2.
-   Error messages do not disclose protected profile details.

### 9.4 Consent and Clinical Boundary Tests

Tests MUST verify that:

-   On-behalf Patient Profile creation assigns the creator an active
    Care Network relationship and every existing patient-care permission.
-   The relationship and permissions are scoped to the created patient,
    and replay does not duplicate assignments.
-   `created_by_user_id` is not itself used by healthcare modules to
    authorize access; access is evaluated through Care Network contracts.
-   Other caregivers receive no automatic access and retain the existing
    invitation/approval workflow.
-   Caregiver role does not grant Monitoring access.
-   Patient Profile visibility does not expose diagnoses, medications,
    allergies, or readings.
-   UserManagement does not query private Care Network, Healthcare, or
    Monitoring tables to decide access.

------------------------------------------------------------------------

## 10. Audit and Integration Test Coverage

### 10.1 Audit Events

Verify that:

-   Significant Personal Profile changes generate the required audit
    event.
-   Relevant patient personal-data changes are audited.
-   Administrative phone-number deletion is always audited.
-   Audit records identify the actual actor and affected resource.
-   MVP records contain actor identity, action, affected resource, and
    timestamp only; no old/new personal-data values, per-field tracking,
    Before/After values, or advanced metadata are expected. Verify any
    missing basic contract capability as a compatibility gap.
-   Audit History is not visible to ordinary users or Patient Profile
    creators.

### 10.2 Audit Failure

Simulate Audit persistence failure and verify the existing Fail-Open AuditRecorder behavior: the authorized primary operation proceeds, the failure is reported through the approved operational log, and authorization/validation remain enforced. Verify the approved actor/action/resource/timestamp facts use the existing Audit contract; do not introduce metadata keys or value details beyond the MVP tuple.

### 10.3 Identity Event Integration

Verify:

-   Valid event processing.
-   Invalid event rejection.
-   Duplicate delivery.
-   Existing Personal Profile handling.
-   Temporary post-commit listener failure preserves the account; safely re-invoking the idempotent handler creates exactly one profile. Advanced automatic retry/Outbox behavior is deferred.
-   No account rollback or deletion.
-   No direct Identity-table mutation by UserManagement.

### 10.4 AccessControl Integration

Verify:

-   Required permission is checked for administrative search.
-   Required permission is checked for administrative detail.
-   Required permission is checked for phone deletion.
-   Permission denial is respected.
-   Permission service failure fails closed.
-   View permission does not imply edit permission.

------------------------------------------------------------------------

## 11. Database Integrity and Transaction Tests

### 11.1 Constraints

Verify the final approved schema enforces:

-   Unique `personal_profiles.user_id` when non-null.
-   Nullable `personal_profiles.user_id`.
-   Unique `patient_profiles.personal_profile_id`.
-   Unique `caregiver_profiles.personal_profile_id`.
-   Unique `patient_number`.
-   Required `created_by_user_id`.
-   Valid foreign-key relationships.
-   Allowed multiple phone records per Personal Profile.
-   No uniqueness rule on full name plus date of birth.
-   No `status` column on Patient Profiles or Caregiver Profiles in MVP.

### 11.2 Transaction Atomicity

Verify Patient Profile creation is atomic and Caregiver Profile creation
is atomic independently.

A failure in one role-profile creation must not create a partially
persisted role profile.

The test suite must also verify that changing optional Personal Profile
fields does not delete or alter role profiles.

### 11.3 Delete Behavior

Verify that ordinary SP-003 operations do not hard-delete Personal
Profiles, Patient Profiles, or Caregiver Profiles.

Verify that deleting an optional phone number affects only the selected
phone record and does not cascade-delete the owning profile.

No lifecycle transition or profile archive behavior is to be introduced
in MVP.

### 11.4 Schema Conformance

Tests MUST be updated to the final approved Data Model decisions. Any
unresolved data-model item that affects executable expectations must be
settled before its related implementation test is treated as a release
gate.

------------------------------------------------------------------------

## 12. Regression Testing

### 12.1 Regression Scope

Before SP-003 acceptance, run the relevant existing test suites for:

-   Identity and SP-002.
-   Audit and SP-001.
-   AccessControl integration.
-   Existing application authentication and route behavior.
-   Shared layouts, navigation, and API behavior affected by profile
    completion restrictions.

### 12.2 Baseline

The implementation team must record the pre-SP-003 test baseline before
changing code. The known historical SP-002 test result is not a
substitute for rerunning the current project suite.

### 12.3 Failure Handling

A regression failure MUST be investigated. It must not be dismissed as
unrelated without evidence.

Any intentional behavior change must be documented and approved through
the relevant project decision process.

------------------------------------------------------------------------

## 13. Non-Functional and Exploratory Testing

### 13.1 Performance

Test representative profile-list and search workloads with realistic
synthetic data.

At minimum, inspect:

-   Creator-scoped patient search.
-   Pagination.
-   Patient number lookup.
-   Query behavior for large creator-owned profile sets.
-   Index use for approved search predicates.

Performance thresholds are not invented here; they must be established
by project-level non-functional requirements or the implementation plan.

### 13.2 Concurrency

Test concurrent Patient Profile creation to validate patient-number
uniqueness and role-profile uniqueness.

Test concurrent duplicate requests for the same Patient Profile or
Caregiver Profile to verify the database constraints and idempotent
application behavior.

### 13.3 Accessibility and Usability

Verify that validation errors are understandable, forms identify
required fields, and authorization failures do not expose sensitive
information.

Detailed accessibility standards and UI acceptance criteria may be
defined in the UI design or implementation plan.

### 13.4 Exploratory Testing

Perform focused exploratory testing for:

-   Switching between own profile and patient profile contexts.
-   Repeated submissions.
-   Browser refresh and back navigation.
-   Direct route access.
-   Empty optional fields.
-   Multiple phone records.
-   Search edge cases.
-   Session expiry during profile completion.
-   Unexpected dependency failures.

------------------------------------------------------------------------

## 14. Test Execution, Defect Management, and Evidence

### 14.1 Execution Sequence

Recommended execution sequence:

1.  Verify test environment and database target.
2.  Run unit tests for isolated rules.
3.  Run database constraint and transaction tests.
4.  Run feature tests for Personal Profile.
5.  Run feature tests for Patient Profile.
6.  Run feature tests for Caregiver Profile.
7.  Run authorization and privacy tests.
8.  Run Identity, AccessControl, and Audit integration tests.
9.  Run concurrency tests.
10. Run regression suite.
11. Perform exploratory acceptance testing.
12. Record results and unresolved defects.

### 14.2 Defect Classification

Defects SHOULD be classified as:

-   **Critical:** unauthorized disclosure or mutation, cross-account
    access, consent/clinical boundary violation, account/profile
    integrity corruption.
-   **High:** core profile creation/completion failure, duplicate
    profile creation, patient-number collision, administrative privilege
    violation, missing mandatory audit event.
-   **Medium:** incorrect validation, search, pagination, or
    non-critical integration behavior.
-   **Low:** minor presentation or usability defect without security or
    data-integrity impact.

### 14.3 Evidence

For each test run, record:

-   Test identifier or suite.
-   Execution date.
-   Environment and database target.
-   Result (pass/fail/blocked).
-   Relevant failure output.
-   Defect reference, if any.
-   Evidence location where applicable.

Do not include real patient data, credentials, tokens, or secrets in
test evidence.

### 14.4 Blocked Tests

A test is blocked when a required contract, decision, or dependency is
not available. A blocked test MUST NOT be counted as passed.

------------------------------------------------------------------------

## 15. Entry and Exit Criteria

### 15.1 Entry Criteria

SP-003 implementation testing may begin when:

-   The SP-003 scope and relevant design documents are approved.
-   The Data Model decisions needed by the tested feature are resolved.
-   Required Identity, AccessControl, and Audit contracts are available
    or have approved test doubles for the relevant test level.
-   A safe test database is configured.
-   Test data strategy is established.
-   The implementation is available in the target test
    branch/environment.

### 15.2 Exit Criteria

SP-003 testing may be recommended for closure when:

1.  All mandatory acceptance tests pass.
2.  All critical and high-severity defects are resolved or explicitly
    deferred with owner approval and documented risk.
3.  Authorization and privacy negative tests pass.
4.  Identity registration-event integration tests pass.
5.  Audit behavior meets the approved contract.
6.  Database constraints and transaction tests pass.
7.  Patient-number uniqueness and concurrency tests pass.
8.  Relevant regression suites pass.
9.  No unapproved V2 or out-of-scope functionality has been introduced.
10. Test evidence and known limitations are documented.
11. The project owner explicitly accepts the implementation result.

A test suite passing alone does not constitute project-owner acceptance.

------------------------------------------------------------------------

## 16. Deferred and Excluded Test Areas

The following are intentionally excluded from SP-003 MVP acceptance:

-   Patient-account linking and identity matching.
-   Care Network invitation, consent, and delegation workflows.
-   Post-completion role changes.
-   Adding role profiles for roles not selected initially.
-   Profile deactivation, reactivation, archival, and hard deletion.
-   Duplicate-person detection using name and date of birth.
-   Administrative general-purpose profile editing.
-   Patient Profile status lifecycle.
-   Caregiver Profile status lifecycle.
-   Phone labels and primary-phone designation.
-   Advanced automatic retry/Outbox/dead-letter infrastructure. MVP verifies account preservation and safe idempotent re-invocation.
-   Clinical and monitoring authorization workflows owned by their
    respective modules.

The absence of these tests is not a claim that the corresponding future
functionality is unnecessary; it reflects the approved MVP boundary.

------------------------------------------------------------------------

## 17. Traceability

  -----------------------------------------------------------------------
  Test Area                           Related SP-003 Requirement /
                                      Decision
  ----------------------------------- -----------------------------------
  Registration event and Personal     Identity emits
  Profile creation                    `UserRegistrationCompleted`;
                                      UserManagement creates one
                                      incomplete Personal Profile

  Profile completion                  Required full name, DOB, gender,
                                      and initial role selection

  Optional personal data              Phone and address are optional; photos are
                                      deferred to V2

  Multiple phone records              Child table allows zero or many
                                      phone numbers

  Role selection                      Multiple initial roles allowed;
                                      selection does not create role
                                      profiles

  Patient Profile creation            Explicit creation; one Patient
                                      Profile per Personal Profile

  Unlinked patient                    Patient Profile may exist without a
                                      user account

  Creator attribution                 `created_by_user_id` is required
                                      and server-assigned

  Patient number                      Generated, unique, stable, readable
                                      identifier

  Creator access                      Creator can view/edit only Patient
                                      Profiles they created

  Caregiver Profile                   Explicit self-creation for eligible
                                      account; one per Personal Profile

  Administrator                       Search/view under AccessControl;
                                      read-only except phone deletion

  Privacy                             Patient list excludes phone numbers
                                      and addresses

  V1 primary caregiver               Creator receives an active, patient-
                                      scoped relationship and full existing
                                      permission set; other caregivers do
                                      not receive automatic access

  Clinical boundary                   Profile access does not grant
                                      Healthcare or Monitoring access

  Audit                               Significant changes and
                                      administrative phone deletion
                                      audited

  Lifecycle                           No deactivation, archival, or hard
                                      deletion in MVP

  Integration                         No direct access to private tables
                                      owned by other modules
  -----------------------------------------------------------------------

### 17.1 Related Documents

-   `00-SP003-SCOPE.md`
-   `01-SP003-SRS.md`
-   `02-SP003-ARCHITECTURE.md`
-   `03-SP003-DATA-MODEL.md`
-   `04-SP003-AUTHORIZATION-AND-PRIVACY.md`
-   `05-SP003-INTEGRATION-CONTRACTS.md`
-   `07-SP003-IMPLEMENTATION-PLAN.md`
-   `08-SP003-DECISION-LOG.md`

### 17.2 Traceability Note

Exact SRS requirement identifiers should be added after the identifier
scheme is reconciled across the approved SP-003 documentation set. This
document does not invent requirement IDs.

------------------------------------------------------------------------

## Approval

  Role                  Name   Status           Date
  --------------------- ------ ---------------- ------
  Project Owner                Approved 2026-11-16   
  QA / Test Review             Pending review   
  Architecture Review          Pending review   

**End of Document**
