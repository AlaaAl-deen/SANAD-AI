# SP-003 --- Decision Log

## UserManagement Module

**Document ID:** SP003-DECISION-LOG\
**File:** `08-SP003-DECISION-LOG.md`\
**Version:** 1.10\
**Status:** Approved decisions retained — WP03–WP05 Owner Accepted & Closed; WP06 implementation authorized and pending acceptance\
**Project:** SANAD AI\
**Module:** UserManagement\
**Related Work Package:** SP-003 --- UserManagement (Manage Profiles)\
**Document Type:** Architecture and Business Decision Register

------------------------------------------------------------------------

## Document Control

  Field         Value
  ------------- -------------------------------------------
  Document ID   SP003-DECISION-LOG
  Version       1.10
  Status        Approved decisions retained — WP03–WP05 Owner Accepted & Closed; WP06 implementation authorized and pending acceptance
  Owner         SANAD AI Project Owner
  Scope         Decisions governing SP-003 UserManagement
  Supersedes    None
  Approval      Project Owner approved SP-003 Revision 1.1, D-102, WP03 decisions D-103 through D-108, WP04 decisions D-109 through D-113, and WP06 decision D-114; WP01/WP02 accepted; WP03–WP05 accepted and closed; WP06 implementation authorized on 2026-11-17 and pending acceptance

### Revision History

  Version   Date         Description
  --------- ------------ ----------------------------------------------
  1.0       2026-11-16   Initial consolidated decision log for SP-003
  1.1       2026-11-16   Consolidated and aligned approved decisions O-001 through O-012 and D-097 through D-101.
  1.2       2026-11-16   Recorded Project Owner-approved decision D-102 approving `personal_profiles.full_name` as `VARCHAR(255)` (255-character maximum) for SP-003/WP02.
  1.3       2026-11-16   Recorded Project Owner-approved WP03 decisions D-103 through D-108 and authorized WP03 implementation; O-011 and D-102 remain unchanged.
  1.4       2026-11-16   Recorded WP03 implementation completion and linked verification evidence; no decision outcome or status was changed; Project Owner acceptance remains pending.
  1.5       2026-11-16   Recorded formal Project Owner acceptance and closure of WP03; no technical decision outcomes were changed.
  1.6       2026-11-16   Recorded owner-approved WP04 decisions D-109 through D-113 and reconciled WP04 baseline references; Phase 2 and implementation remain unauthorized.
  1.7       2026-11-17   Recorded explicit Project Owner acceptance and closure of WP04 Phase 1; D-109 through D-113 unchanged; Phase 2 remains under review and implementation has not started.
  1.8       2026-11-17   Recorded explicit Project Owner acceptance and closure of WP04 Phase 2; D-109 through D-113 unchanged; deferred details and WP05 prerequisite remain in force.
  1.9       2026-11-17   Recorded Project Owner acceptance and closure of WP05; preserved MySQL verification and contract transaction-boundary caveats; no approved decisions changed.
  1.10      2026-11-17   Recorded owner-approved WP06 patient-number decision D-114, closed the WP06 readiness gate, and recorded WP06 implementation authorization; acceptance remains pending.

------------------------------------------------------------------------

**Revision 1.1 (2026-11-16):** Owner-approved decisions O-001 through O-012 reconciled. This documentation approval does not authorize implementation.

**Revision 1.2 (2026-11-16):** Recorded owner-approved decision D-102. This decision-log revision records the approved field length and does not authorize work beyond WP02.

**Revision 1.3 (2026-11-16):** Recorded owner-approved WP03 decisions D-103 through D-108. O-011 and D-102 are unchanged. WP03 implementation is authorized; owner acceptance remains pending.

**Revision 1.4 (2026-11-16):** Recorded WP03 implementation completion and verification-report location. This administrative status update does not change any decision, authorize a later work package, or represent Project Owner acceptance.

**Revision 1.5 (2026-11-16):** Recorded the Project Owner's formal acceptance and closure of WP03. No approved technical decision was modified and no later work package was authorized.

**Revision 1.6 (2026-11-16):** Recorded owner-approved WP04 decisions D-109 through D-113. Phase 1 acceptance was pending at that time; WP04 implementation was not authorized.

**Revision 1.7 (2026-11-17):** Recorded the Project Owner's explicit acceptance and closure of WP04 Phase 1. D-109 through D-113 remain unchanged. Phase 2 is a separate revised draft pending owner review; Phase 3 and WP04 implementation have not started.

**Revision 1.8 (2026-11-17):** Recorded the Project Owner's explicit acceptance and closure of WP04 Phase 2 as sufficient for MVP implementation. D-109 through D-113 remain unchanged. Deferred engineering matters remain open; refinements may be considered when implementation demonstrates a concrete need. Phase 3 and implementation have not started, and WP05 remains a prerequisite wherever its integration is required. Closure does not permit bypassing module ownership or dependencies.

**Revision 1.9 (2026-11-17):** Recorded the Project Owner's acceptance and closure of WP05. MySQL-specific schema and row-locking behavior remain unverified; SQLite results do not establish MySQL concurrency guarantees. WP04 consumers must preserve the documented transaction boundary when using `InitialRoleSelectionContract`. No approved decision was changed.

**Revision 1.10 (2026-11-17):** Recorded Project Owner-approved D-114 defining the exact six-digit patient-number format and controlled overflow behavior. O-006 and D-101 remain unchanged. The WP06 readiness gate is closed and WP06 implementation is authorized; WP06 owner acceptance remains pending.

## Current SP-003 Work Package Status

| Work package | Current status |
|---|---|
| WP01 | Owner Accepted |
| WP02 | Owner Accepted |
| WP03 | Owner Accepted & Closed |
| WP04 | Owner Accepted & Closed |
| WP05 | Owner Accepted & Closed — WP04 must use its UserManagement-owned contract and preserve its documented transaction boundary |
| WP06 | Implementation Authorized / In Progress; Owner Acceptance Pending |
| WP07 | Not Started |

## 1. Purpose

This document consolidates the business, architectural, data,
authorization, privacy, and implementation decisions made for SP-003 ---
UserManagement (Manage Profiles).

Its purpose is to provide a traceable reference so that:

-   Approved decisions are not unintentionally reopened.
-   Proposed options are not mistaken for approved decisions.
-   Deferred features remain outside MVP implementation.
-   Implementation and testing use a consistent decision baseline.
-   Any future change is recorded with its rationale, impact, and
    approval.

This log consolidates decisions already made. It does not independently
approve unresolved proposals or override the governing SP-003 documents.

------------------------------------------------------------------------

## 2. Decision Status and Interpretation

  -----------------------------------------------------------------------
  Status                              Meaning
  ----------------------------------- -----------------------------------
  Approved                            Explicitly accepted by the project
                                      owner; implementation must follow
                                      it unless formally changed

  Approved Boundary                   Module ownership or scope boundary
                                      explicitly established

  Deferred                            Deliberately excluded from SP-003
                                      MVP and reserved for a future
                                      release or separate decision

  Open                                Not yet decided; must not be
                                      silently assumed

  Proposed                            A recommendation exists but has not
                                      been approved

  Superseded                          Replaced by a later explicitly
                                      approved decision
  -----------------------------------------------------------------------

### 2.1 Decision Rules

1.  An item is **Approved** only where the project owner explicitly
    accepted it.
2.  A recommendation in a design document is not an approved decision by
    itself.
3.  A deferred item is not a defect or an invitation to implement it
    opportunistically.
4.  Open decisions that block implementation must be resolved before the
    affected work package begins.
5.  Changes to approved decisions must be recorded with a new decision
    entry; do not silently rewrite history.
6.  If two approved documents appear inconsistent, pause the affected
    implementation and reconcile the documents with the owner.

------------------------------------------------------------------------

## 3. Scope and Module Ownership Decisions

  ---------------------------------------------------------------------------
  ID                Decision            Status            Rationale /
                                                          Consequence
  ----------------- ------------------- ----------------- -------------------
  D-001             SP-003 scope is     Approved          Identity remains
                    Manage Profiles,                      responsible for
                    not general account                   accounts and
                    management.                           authentication;
                                                          UserManagement
                                                          focuses on
                                                          profiles.

  D-002             Identity owns user  Approved Boundary UserManagement must
                    accounts,                             not take over
                    authentication,                       Identity
                    passwords,                            responsibilities.
                    sessions,                             
                    verification, and                     
                    account                               
                    lifecycle/status.                     

  D-003             UserManagement owns Approved Boundary Establishes the
                    Personal Profiles,                    module's data and
                    Patient Profiles,                     business
                    Caregiver Profiles,                   responsibility.
                    and profile                           
                    completion                            
                    behavior.                             

  D-004             AccessControl owns  Approved Boundary UserManagement
                    roles and                             consumes
                    permissions.                          authorization
                                                          decisions and does
                                                          not create a
                                                          parallel permission
                                                          system.

  D-005             SANAD Care Network  Approved Boundary Profile creation
                    owns invitations,                     and creator
                    care relationships,                   attribution must
                    consent,                              not be interpreted
                    delegation, and                       as a care
                    care-access                           relationship or
                    authorization.                        consent.

  D-006             Healthcare owns     Approved Boundary UserManagement
                    clinical records                      profile access does
                    and health                            not grant clinical
                    information.                          access.

  D-007             Monitoring owns     Approved Boundary Profile access does
                    glucose and blood                     not grant
                    pressure readings                     monitoring access.
                    and monitoring                        
                    workflows.                            

  D-008             Audit owns          Approved Boundary UserManagement
                    audit-log                             integrates with
                    persistence and                       Audit and must not
                    authorized                            create a parallel
                    audit-history                         audit store.
                    access.                               

  D-009             Notifications owns  Approved Boundary UserManagement may
                    message delivery                      use approved
                    and notification                      notification
                    infrastructure.                       contracts but does
                                                          not own delivery.

  D-010             Modules must        Approved Boundary Preserves Modular
                    communicate through                   Monolith boundaries
                    approved contracts,                   and reduces
                    events, or                            coupling.
                    application                           
                    services; direct                      
                    access to another                     
                    module's private                      
                    tables is                             
                    prohibited.                           

  D-011             Identity exclusively Approved        UserManagement must
                    owns account lifecycle                 never write account
                    and `users.status`;                    lifecycle data;
                    UserManagement never                   Identity remains the
                    writes `users.status`.                  sole owner and writer.
  ---------------------------------------------------------------------------

------------------------------------------------------------------------

## 4. Personal Profile Decisions

  -------------------------------------------------------------------------------------
  ID                Decision                       Status            Rationale /
                                                                     Consequence
  ----------------- ------------------------------ ----------------- ------------------
  D-012             Use a shared                   Approved          Avoids duplicating
                    `personal_profiles` table for                    common personal
                    common personal data.                            information across
                                                                     role profiles.

  D-013             Use separate                   Approved          Separates common
                    `patient_profiles` and                           identity data from
                    `caregiver_profiles` tables                      role-specific
                    for role-specific profile                        profile existence.
                    records.                                         

  D-014             A person may have both Patient Approved          Supports multiple
                    and Caregiver profiles, with                     initial roles
                    at most one of each.                             while preserving
                                                                     one-to-one
                                                                     role-profile
                                                                     relationships.

  D-015             `personal_profiles.user_id` is Approved          A Personal Profile
                    nullable and unique when                         may exist without
                    populated.                                       an account; an
                                                                     account may have
                                                                     at most one
                                                                     Personal Profile.

  D-016             Registration does not collect  Approved          Profile data is
                    the user's name or other                         completed after
                    required personal profile                        registration.
                    details.                                         

  D-017             Identity emits                 Approved Boundary Identity does not
                    `UserRegistrationCompleted`;                     write
                    UserManagement creates the                       UserManagement
                    associated Personal Profile.                     tables.

  D-018             Initial registration-triggered Approved          No dummy or
                    Personal Profile may have                        placeholder
                    `full_name = NULL`.                              personal data is
                                                                     allowed.

  D-019             If Personal Profile creation   Approved          A profile-creation
                    fails transiently, the                           failure must not
                    Identity account remains;                        invalidate
                    profile creation remains                         successful
                    pending until safe                               registration.
                    idempotent handler                                Advanced retry
                    re-invocation.                                   infrastructure
                                                                     remains deferred.

  D-020             Personal Profile does not      Approved          Login and
                    store a contact/login email.                     verification email
                                                                     remain
                                                                     Identity-owned.

  D-021             Personal data includes full    Superseded by     The O-005 owner
                    name, date of birth, gender,   O-005             decision explicitly
                    optional phone numbers,                          defers all photo
                    optional one address, and                       
                    optional profile photo.                          support to V2.                          

  D-022             Phone numbers are stored in a  Approved          Supports multiple
                    child table and may be zero or                   contact numbers
                    many per Personal Profile.                       without a fixed
                                                                     phone column.

  D-023             Phone numbers may repeat       Approved          No cross-profile
                    across different profiles.                       phone uniqueness
                                                                     rule.

  D-024             Phone label and primary-phone  Deferred          Reserved for V2.
                    designation are excluded from                    
                    MVP.                                             

  D-025             No unique constraint is        Approved          Duplicate-person
                    defined on full name plus date                   detection/review
                    of birth.                                        is deferred.

  D-026             `profile_completion_status`    Approved          VARCHAR with only
                    uses `incomplete` and                           `incomplete` and
                    `complete` using VARCHAR.                        `complete`; not an
                                                                     account lifecycle state.

  D-027             Required completion data       Approved          Phone and address
                    consists of full name, DOB,                      remain optional;
                    gender (`male` or `female`),                      photos are deferred
                    and selected initial role(s).                    to V2.                                 

  D-028             Incomplete users are           Approved          Restriction must
                    restricted from main                             be enforced
                    application functions until                      server-side for
                    completion; completion,                          web and API.
                    logout, and technically                          
                    necessary routes remain                          
                    available.                                       

  D-029             If required data is removed or Approved          Main functions
                    becomes invalid, completion                      remain blocked
                    returns to `incomplete`.                         until completion
                                                                     is restored.

  D-030             Initial role selection is      Approved          Selecting a role
                    required during profile                          does not create a
                    completion and may include                       role profile or
                    both Patient and Caregiver.                      grant
                                                                     care/clinical
                                                                     access.

  D-031             Role selection alone does not  Approved          Role-profile
                    automatically create Patient                     creation requires
                    or Caregiver Profile records.                    an explicit
                                                                     request.

  D-032             Roles cannot be added or       Deferred          Post-completion
                    removed after profile                            role changes are
                    completion in MVP.                               V2.

  D-033             A role profile may be created  Approved          Explicit creation
                    later, without a time limit,                     remains separate
                    if the role was selected                         from initial role
                    initially, the account is                        selection.
                    usable, and the profile does                     
                    not already exist.                               

  D-034             Changing or removing optional  Approved          Shared profile
                    Personal Profile fields does                     data and
                    not delete or alter role                         role-profile
                    profiles.                                        existence are
                                                                     independent.

  D-035             Changes to full name, DOB, and Approved          Maintains a single
                    gender are reflected through                     source of truth.
                    the shared Personal Profile                      
                    data; role-profile tables do                     
                    not duplicate these fields.                      

  D-036             User can view and edit their   Approved          Owner self-service
                    own Personal Profile.                            is supported.
  -------------------------------------------------------------------------------------

------------------------------------------------------------------------

## 5. Patient Profile Decisions

  ------------------------------------------------------------------------------------
  ID                Decision                      Status            Rationale /
                                                                    Consequence
  ----------------- ----------------------------- ----------------- ------------------
  D-037             Patient Profile is a separate Approved          A Personal Profile
                    role-specific record linked                     may have at most
                    one-to-one to a Personal                        one Patient
                    Profile.                                        Profile.

  D-038             Patient Profile includes a    Approved          Supports
                    generated unique patient                        identification and
                    number and required creator                     historical
                    attribution.                                    creation
                                                                    attribution.

  D-039             Patient Profile may exist for Approved          Supports
                    a person without an account;                    family-created
                    associated                                      patient profiles.
                    `personal_profiles.user_id`                     
                    may be NULL.                                    

  D-040             An account holder selecting   Approved          Role selection
                    Patient must explicitly                         does not create
                    request creation of their own                   the profile
                    Patient Profile.                                automatically.

  D-041             A caregiver account may       Approved          One creator may
                    create Patient Profiles for                     create multiple
                    multiple family members.                        patient records.

  D-042             When creating a Patient       Approved          Patient data is
                    Profile for another person,                     required even when
                    the creator enters the                          the patient has no
                    patient's required name, DOB,                   account.
                    and gender.                                     

  D-043             Patient Profile completion    Approved          Profile
                    may be `complete` even when                     completeness is
                    the patient has no account.                     independent of
                                                                    account
                                                                    association.

  D-044             `created_by_user_id` is       Approved          Historical
                    required and records the                        attribution; it
                    account that originally                         does not establish
                    created the Patient Profile.                    consent,
                                                                    guardianship, or
                                                                    clinical
                                                                    authority.

  D-045             The original creator          Approved          Preserves
                    attribution does not change                     historical
                    through ordinary profile                        attribution.
                    editing.                                        

  D-046             Initial Authorized Manager,   Deferred          These belong to
                    manager authority, consent,                     future Care
                    and Care Network permissions                    Network scope.
                    are excluded from MVP.                          

  D-047             Linking an existing           Deferred          Reserved for V2;
                    no-account Patient Profile to                   no automatic
                    a later-created account is                      matching or
                    excluded from MVP.                              linking.

  D-048             If a person with an existing  Approved          No identity
                    unlinked Patient Profile                        matching is
                    registers, a new Personal                       performed in MVP.
                    Profile is created; duplicate                   
                    detection is deferred.                          

  D-049             `patient_number` is           Approved          Patient number is
                    generated, globally unique,                     an identifier, not
                    readable in the form                            an authentication
                    `PAT-000001`, stable, and                       credential or
                    never reused.                                   identity proof.

  D-050             Patient-number allocation     Approved          O-006 specifies a
                    is concurrency-safe; gaps                       dedicated locked
                    are allowed after a number                       database counter
                    is reserved.                                    with committed
                                                                     reservations.                                    

  D-051             `created_by_user_id` exists   Approved          Attribution is
                    only on Patient Profile, not                    specific to
                    on Personal Profile or                          Patient Profile
                    Caregiver Profile.                              creation.

  D-052             Creator may view and edit     Approved          Creator-scoped MVP
                    patient data for Patient                        access.
                    Profiles they created.                          

  D-053             Another caregiver cannot      Approved          No implicit
                    access a Patient Profile                        role-based patient
                    merely because they have the                    access.
                    Caregiver role.                                 

  D-054             An administrator may search   Approved          Administrative
                    and view Patient Profiles                       profile access is
                    under AccessControl but may                     read-only by
                    not edit them, except for the                   default.
                    approved phone deletion                         
                    exception.                                      

  D-055             Patient required data is full Approved          Defines minimum
                    name, DOB, and gender;                          patient profile
                    contact information is                          data.
                    optional.                                       

  D-056             Patient Profile has no        Approved          No patient-profile
                    `status` field in MVP.                          lifecycle state is
                                                                    introduced.

  D-057             No hard deletion or lifecycle Deferred          Deactivation,
                    transition is implemented for                   archival, and
                    Patient Profile in MVP.                         deletion are V2.

  D-058             Creator search is limited to  Approved          Prevents
                    their own Patient Profiles                      cross-creator
                    and supports partial name or                    search disclosure.
                    patient number.                                 

  D-059             Patient lists are             Approved          Defines list
                    alphabetically sorted,                          behavior.
                    paginated, and show an                          
                    authorized result count.                        

  D-060             Patient list fields are       Approved          Phone numbers and
                    patient number, full name,                      address are not
                    DOB, gender, and created                        displayed in list
                    timestamp.                                      results.

  D-061             Patient detail may show basic Approved          Detail view is
                    personal data, phone/address                    more complete than
                    if present, patient number,                     list view.
                    creation time, and creator                      
                    data, subject to                                
                    authorization.                                  

  D-062             Audit History is visible only Approved          Separates audit
                    to authorized administrators,                   oversight from
                    not to the creator or                           profile ownership.
                    patient.                                        
  ------------------------------------------------------------------------------------

------------------------------------------------------------------------

## 6. Caregiver Profile Decisions

  -----------------------------------------------------------------------------
  ID                Decision          Status            Rationale / Consequence
  ----------------- ----------------- ----------------- -----------------------
  D-063             Caregiver Profile Approved          One Caregiver Profile
                    is a separate                       per Personal Profile.
                    role-specific                       
                    record linked                       
                    one-to-one to a                     
                    Personal Profile.                   

  D-064             Caregiver Profile Approved          Unlike Patient Profile,
                    can be created                      it cannot represent an
                    only for an                         unlinked person.
                    account-linked                      
                    user.                               

  D-065             Owner creates     Approved          No
                    their own                           administrator-created
                    Caregiver Profile                   profile on behalf of a
                    after login and                     user.
                    Personal Profile                    
                    completion.                         

  D-066             User must have    Approved          Adding the role later
                    selected                            is deferred to V2.
                    Caregiver during                    
                    initial profile                     
                    completion.                         

  D-067             Caregiver Profile Approved          Separates role
                    creation is                         selection from
                    explicit; role                      role-profile existence.
                    selection alone                     
                    does not create                     
                    it.                                 

  D-068             MVP Caregiver     Approved          No professional or
                    Profile contains                    specialty data in MVP.
                    only its                            
                    identifier,                         
                    Personal Profile                    
                    association, and                    
                    timestamps.                         

  D-069             No separate       Approved          Owner edits shared
                    Caregiver Profile                   Personal Profile data
                    edit interface is                   only.
                    provided.                           

  D-070             Owner may view    Approved          Enforces owner-based
                    their own                           visibility.
                    Caregiver                           
                    Profile;                            
                    administrator may                   
                    view under                          
                    AccessControl but                   
                    not edit; another                   
                    caregiver has no                    
                    automatic access.                   

  D-071             Caregiver Profile Approved          No caregiver-profile
                    has no `status`                     lifecycle state is
                    field in MVP.                       introduced.

  D-072             No hard deletion  Deferred          Deactivation, archival,
                    or lifecycle                        and deletion are V2.
                    transition is                       
                    implemented for                     
                    Caregiver Profile                   
                    in MVP.                             
  -----------------------------------------------------------------------------

------------------------------------------------------------------------

## 7. Authorization, Privacy, and Audit Decisions

  -------------------------------------------------------------------------------
  ID                Decision               Status            Rationale /
                                                             Consequence
  ----------------- ---------------------- ----------------- --------------------
  D-073             Authorization is       Approved          UI hiding alone is
                    deny-by-default and                      insufficient.
                    must be enforced                         
                    server-side for web                      
                    and API.                                 

  D-074             Authentication,        Approved          A logged-in user is
                    authorization, and                       not automatically
                    consent/Care                             authorized; profile
                    Relationship are                         access is not
                    separate concepts.                       consent.

  D-075             User may view/edit own Approved          Self-service scope.
                    Personal Profile.                        

  D-076             Patient Profile        Approved          Creator scope is
                    creator may view/edit                    restricted and
                    only the patient data                    resource-specific.
                    associated with                          
                    profiles they created.                   

  D-077             Caregiver role or      Approved          Prevents implicit
                    Caregiver Profile                        privilege
                    alone does not grant                     escalation.
                    access to other                          
                    patients.                                

  D-078             Administrators may     Approved          Least privilege.
                    search/view profiles                     
                    under AccessControl                      
                    permissions, but are                     
                    read-only by default.                    

  D-079             The only approved      Approved          No general
                    administrative profile                   administrative
                    mutation is deletion                     editing.
                    of a phone number with                   
                    Audit Log.                               

  D-080             Significant changes to Approved          Accountability and
                    personal data are                        traceability.
                    audited with actor,                      
                    timestamp, and                           
                    previous/new values as                   
                    applicable.                              

  D-081             UserManagement uses    Approved Boundary Avoids duplicate
                    Audit's approved                         audit
                    contract and does not                    infrastructure.
                    own audit persistence.                   

  D-082             Profile access does    Approved          Clinical and
                    not grant access to                      monitoring
                    Healthcare or                            authorization remain
                    Monitoring data.                         independent.

  D-083             `created_by_user_id`   Approved          Explicit privacy and
                    is historical                            authorization
                    attribution only, not                    boundary.
                    consent, guardianship,                   
                    or Care Network                          
                    authorization.                           

  D-084             Patient list responses Approved          Data minimization.
                    must not expose phone                    
                    numbers or addresses.                    

  D-085             Administrators may     Approved          Audit visibility is
                    view Audit History                       restricted.
                    only if authorized;                      
                    ordinary users and                       
                    creators cannot view                     
                    it in MVP.                               
  -------------------------------------------------------------------------------

------------------------------------------------------------------------

## 8. Integration and Consistency Decisions

  ------------------------------------------------------------------------------------
  ID                Decision                       Status            Rationale /
                                                                     Consequence
  ----------------- ------------------------------ ----------------- -----------------
  D-086             Identity emits                 Approved Boundary UserManagement
                    `UserRegistrationCompleted`                      creates the profile
                    after successful database                         idempotently after
                    commit via Laravel after-commit                   commit. Payload is
                    handling with `user_id` and                       `user_id`,
                    `occurred_at`. Profile failure                    `occurred_at`; no
                    cannot roll back the account.                      advanced Outbox/
                    Advanced retry/Outbox is deferred.                 retry infrastructure.

  D-087             UserManagement must not write  Approved Boundary Preserves module
                    Identity tables; Identity must                   ownership.
                    not write UserManagement                         
                    tables.                                          

  D-088             Registration-triggered         Approved          Duplicate event
                    Personal Profile creation is                     delivery must not
                    idempotent.                                      create duplicate
                                                                     profiles.

  D-089             Patient Profile and Caregiver  Approved          Failure in one
                    Profile creation are                             does not
                    independent atomic                               partially create
                    transactions.                                    the other.

  D-090             Duplicate role-profile create  Approved          Application
                    request returns a clear                          idempotency plus
                    existing-profile result and                      database
                    does not create a duplicate.                     uniqueness.

  D-091             Database unique constraints    Approved          Application
                    are the final concurrency                        checks alone are
                    protection for one-to-one role                   insufficient.
                    profiles.                                        

  D-092             Optional data removal does not Approved          Maintains
                    affect role-profile records.                     separation of
                                                                     shared and
                                                                     role-specific
                                                                     records.

  D-093             If required personal data      Approved          Completion and
                    becomes incomplete, role                         role-profile
                    profiles remain but main                         existence are
                    functions are blocked until                      independent.
                    completion is restored.                          

  D-094             Personal Profile can be        Approved          Role-profile
                    complete even if one or both                     creation is
                    selected role profiles have                      explicit and
                    not yet been created.                            independent.

  D-095             Role profile may be created    Approved          No time limit for
                    any time after completion if                     explicit
                    the role was selected                            creation.
                    initially, account is usable,                    
                    and profile does not exist.                      

  D-096             Advanced cross-module failure  Deferred          Avoids premature
                    handling details are deferred                    infrastructure
                    until implementation design,                     decisions.
                    where needed.                                    
  ------------------------------------------------------------------------------------

------------------------------------------------------------------------

## 9. Deferred Decisions and Features

The following are explicitly outside SP-003 MVP or remain deferred:

- Profile-photo fields, upload, storage, delivery, and access (O-005/O-012).

  ---------------------------------------------------------------------------------------------------------
  ID                Item                                       Status            Notes
  ----------------- ------------------------------------------ ----------------- --------------------------
  DF-001            Patient-account linking and identity       Deferred          Requires future Care
                    matching                                                     Network/identity-linking
                                                                                 design and consent rules

  DF-002            Caregiver invitations, care relationships, Deferred          Owned by SANAD Care
                    consent, and delegation                                      Network

  DF-003            Post-completion role additions/removals    Deferred          V2

  DF-004            Creating a role profile for a role not     Deferred          V2
                    selected initially                                           

  DF-005            Profile                                    Deferred          V2
                    deactivation/reactivation/archive/delete                     

  DF-006            Duplicate-person detection using name and  Deferred          V2
                    DOB                                                          

  DF-007            Administrative general-purpose profile     Deferred          Not allowed in MVP
                    editing                                                      

  DF-008            Phone labels and primary-phone designation Deferred          V2

  DF-009            Patient Profile administrative notes       Deferred          V2

  DF-010            Professional caregiver fields,             Deferred          Not in MVP
                    credentials, specialties, and experience                     

  DF-011            Patient Profile and Caregiver Profile      Deferred          No status fields in MVP
                    status lifecycle                                             

  DF-012            Advanced retry/outbox/dead-letter          Deferred          Retryable/idempotent
                    operational infrastructure                                   business behavior remains
                                                                                 required

  DF-013            Clinical records and monitoring workflows  Deferred / Other  Owned by Healthcare and
                                                               Modules           Monitoring

  DF-014            Initial Authorized Manager and manager     Deferred          Future Care Network scope
                    authority                                                    
  ---------------------------------------------------------------------------------------------------------

------------------------------------------------------------------------

## 10. Owner-Resolved Decisions O-001–O-012

The Project Owner resolved these items on 2026-11-16. Each original O-ID is preserved. All are **Approved**; profile-photo support is explicitly deferred to V2.

| ID | Status | Approved outcome | Rationale / consequence |
|---|---|---|---|
| O-001 | Approved | Store initial selections in UserManagement-owned `personal_profile_role_selections`. | Keeps profile intent separate from AccessControl; selection grants no permission and creates no role profile. |
| O-002 | Approved | Gender is VARCHAR and accepts only `male` and `female`. | Consistent validation and persistence values. |
| O-003 | Approved | One optional free-text address. | Explicit MVP shape; no structured address model. |
| O-004 | Approved | Phone numbers are text; no advanced normalization, specialized validation, SMS/OTP, or ownership verification. Duplicates are prohibited within one profile and allowed across profiles. | Keeps MVP phone handling minimal while preventing same-profile duplicate entries. |
| O-005 | Approved — V2 deferral | Profile photos are excluded from MVP; no photo fields or upload functionality. | Defers storage policy and photo processing. |
| O-006 | Approved | Use a dedicated database counter with transaction and locking; commit number reservations before profile persistence. Numbers are globally unique, stable, never reused; gaps are allowed after failed reservations. | Preserves concurrency safety and non-reuse. |
| O-007 | Approved | Foreign keys to `users.id` use its actual unsigned bigint type. | Matches Identity schema. |
| O-008 | Approved | `profile_completion_status` is VARCHAR with only `incomplete` and `complete`. | Fixed MVP representation. |
| O-009 | Approved | Use `usermanagement.personal_profiles.view_any`, `usermanagement.patient_profiles.view_any`, `usermanagement.caregiver_profiles.view_any`, and `usermanagement.profile_phone_numbers.delete`. | Aligns UserManagement checks with the approved AccessControl catalog identifiers. |
| O-010 | Approved | Use the existing AuditRecorder contract and Fail-Open behavior; no parallel audit system. Verify event names and metadata against the actual contract before finalizing their mapping. | Preserves Audit ownership and approved persistence-failure behavior. |
| O-011 | Approved | Identity emits `UserRegistrationCompleted` after successful database commit using Laravel after-commit handling, with `user_id` and `occurred_at`. UserManagement creates the profile idempotently; profile failure cannot roll back the account. Advanced Outbox/retry infrastructure is deferred. | Preserves account lifecycle and module ownership. |
| O-012 | Approved — V2 deferral | Photo delivery and access are deferred with photo support; no MVP photo fields or workflows. | Avoids introducing photo delivery before its V2 policy. |

No O-001 through O-012 item remains open. Remaining physical choices, such as non-semantic column lengths, date bounds, search collation, pagination defaults, and event-failure diagnostics, are implementation details within these decisions and do not reopen them.

## 10.1 Owner-Approved Database Implementation Design Decisions

The Project Owner approved the following five WP02 database design decisions on 2026-11-16. These stable `D-097`–`D-101` records supplement the approved O-001–O-012 decisions without reopening, renumbering, or replacing them. The table and allocator assignments below define future work-package scope; they do not authorize migrations.

| ID | Status | Approved implementation design | Work-package / boundary |
|---|---|---|---|
| D-097 | Owner-approved implementation design | `personal_profiles` and `profile_phone_numbers` are WP02; `personal_profile_role_selections` is WP05; `patient_number_counters` and `patient_profiles` are WP06; `caregiver_profiles` is WP07. Later-package schemas are forward design only until their package is authorized. | WP02 implementation is limited to its two assigned tables. |
| D-098 | Owner-approved implementation design | All relevant UserManagement tables use `created_at` and `updated_at`, both `TIMESTAMP NOT NULL`. The application supplies and maintains these values; Laravel `$table->timestamps()` must not be used unmodified when it creates nullable columns. | Applies to the tables in their assigned work packages. |
| D-099 | Owner-approved implementation design | `profile_phone_numbers.phone_number` is `VARCHAR(32) NOT NULL`. Enforce uniqueness only on `(personal_profile_id, phone_number)`; duplicate values across profiles are allowed. No advanced normalization, OTP or ownership verification, or specialized phone-validation library is required. | WP02 schema and integrity tests. |
| D-100 | Owner-approved implementation design | Keep `gender` and `profile_completion_status` as VARCHAR. Application validation and domain rules allow `male` / `female` and `incomplete` / `complete`, respectively. Do not introduce MySQL ENUM or database-specific CHECK constraints for these fields in MVP. | Enforce in application/domain logic; no DB-specific enum/check requirement. |
| D-101 | Owner-approved implementation design | WP06 uses a dedicated InnoDB counter and reservation transaction: lock the existing patient counter row using a locking read, increment and persist the counter, then commit the reservation. Create Patient Profile in a separate atomic transaction. A reserved number is never reused after later failure; gaps are allowed. | Document and implement this strategy in WP06 only; no counter migration or allocator in WP02. |

## 10.2 Owner-Approved Decision D-102 — Personal Profile Name Length

| Field | Decision |
|---|---|
| ID | D-102 |
| Status | Approved |
| Decision authority | Project Owner |
| Decision date | 2026-11-16 |
| Scope | SP-003 / WP02 |
| Field | `personal_profiles.full_name` |
| Approved database type and maximum | `VARCHAR(255)`; maximum length 255 characters. |
| Rationale | The Project Owner explicitly approved this implementation-level maximum after post-implementation verification identified it as unresolved. |

## 10.3 Owner-Approved WP03 Engineering Decisions

The Project Owner approved D-103 through D-108 on 2026-11-16 for SP-003/WP03. These decisions refine WP03 implementation and acceptance. They do not amend O-011 or D-102 and do not authorize later work packages.

### D-103 — Event Timestamp and Timezone

| Field | Decision |
|---|---|
| ID / Status | D-103 / Owner-approved implementation decision |
| Decision authority / date | Project Owner / 2026-11-16 |
| Scope | SP-003 / WP03 |
| Decision | `occurred_at` uses `DateTimeImmutable`; create and normalize the canonical internal timestamp to UTC. The default user-facing display timezone is `Asia/Riyadh`. Future user-specific timezone settings are deferred; no timezone preference or UI is included in WP03. |
| Rationale / consequence | Provides immutable, consistent event time while separating canonical internal time from display time. O-011's approved `occurred_at` payload field is unchanged. |

### D-104 — Post-Commit Failure Isolation

| Field | Decision |
|---|---|
| ID / Status | D-104 / Owner-approved implementation decision |
| Decision authority / date | Project Owner / 2026-11-16 |
| Scope | SP-003 / WP03 |
| Decision | Contain UserManagement event-listener resolution, execution, operations-logging, and fallback-logging failures at the event-subscription boundary after Identity commits. Return normally so registration succeeds when profile creation fails. Do not broadly catch Identity account-transaction failures. There must be no unguarded synchronous consumer of `UserRegistrationCompleted`; any additional MVP consumer follows this same isolation policy. |
| Rationale / consequence | Preserves the committed account and successful registration response without masking account-creation failures. Does not protect against process termination or fatal engine errors. |

### D-105 — Manual Profile-Recovery Command

| Field | Decision |
|---|---|
| ID / Status | D-105 / Owner-approved implementation decision |
| Decision authority / date | Project Owner / 2026-11-16 |
| Scope | SP-003 / WP03 |
| Decision | Add console-only `usermanagement:ensure-personal-profile {user_id}` and have it invoke the same idempotent UserManagement operation as the event consumer. Use the existing profile-to-user foreign key to validate account existence; do not query Identity models/tables, add a UI, or add an application permission. Existing profile data and timestamps remain unchanged. |
| Rationale / consequence | Enables an authorized operator to repair a known missing profile while preserving module ownership. It is manual recovery only and depends on existing authorized console access. |

### D-106 — Structured Operational Logging

| Field | Decision |
|---|---|
| ID / Status | D-106 / Owner-approved implementation decision |
| Decision authority / date | Project Owner / 2026-11-16 |
| Scope | SP-003 / WP03 |
| Decision | Use the configured operations channel and structured `ERROR`/`WARNING` records with the approved safe context: user ID, stable event name, source, `occurred_at`/existing correlation ID when available, exception class, bounded failure category, and recognized driver code/constraint identifier only when needed. Never log credentials, tokens/codes, email, names, profile values, session data, exception message/trace, SQL, bindings, or credentials. Keep fallback logging guarded and safe. |
| Rationale / consequence | Supports incident identification and recovery without unnecessary personal or secret data or a parallel logging system. |

### D-107 — Manual Compensation and Deferred Delivery

| Field | Decision |
|---|---|
| ID / Status | D-107 / Owner-approved implementation decision |
| Decision authority / date | Project Owner / 2026-11-16 |
| Scope | SP-003 / WP03 MVP |
| Decision | The manual recovery command is the accepted MVP compensation. Do not introduce Outbox, automatic retries, new queues, retry frameworks, scheduled reconciliation, durable event delivery, or guaranteed eventual delivery. The remaining process-death delivery gap is an accepted MVP limitation. |
| Rationale / consequence | Keeps MVP integration bounded. Manual recovery only works for a known missing profile/account ID and does not detect every lost after-commit callback. |

### D-108 — MySQL/InnoDB Acceptance Gate

| Field | Decision |
|---|---|
| ID / Status | D-108 / Owner-approved implementation/acceptance decision |
| Decision authority / date | Project Owner / 2026-11-16 |
| Scope | SP-003 / WP03 |
| Decision | MySQL/InnoDB concurrency and constraint-classification evidence is mandatory for final technical acceptance. SQLite-only evidence is insufficient. Use an isolated disposable MySQL test schema; if the gate cannot run, report the missing evidence and do not mark WP03 technically accepted. |
| Rationale / consequence | Verifies real MySQL after-commit, locking/concurrency, and driver-specific unique/FK classification behavior. |

## 10.4 Owner-Approved WP04 Requirements Decisions

These decisions record the Project Owner's explicit WP04 Phase 1 approvals dated 2026-11-16. They clarify the approved MVP requirements; they do not authorize WP04 detailed design or implementation.

### D-109 — Completion Status Is Not Profile Lifecycle

| Field | Decision |
|---|---|
| ID / Status | D-109 / Owner-approved WP04 requirements decision; resolves WP04-D01 |
| Decision authority / date | Project Owner / 2026-11-16 |
| Scope | SP-003 / WP04 |
| Decision | `profile_completion_status` represents Personal Profile data completion only and has only `incomplete` and `complete`. Required-data validity may cause transitions between these values. This is not a Personal Profile lifecycle transition, account status, or Patient/Caregiver Profile lifecycle behavior. WP04 introduces no new profile lifecycle transitions or states. |
| Rationale / consequence | Preserves completion regression requirements while excluding separate lifecycle behavior. Scope §8, SRS, and WP04 requirements shall distinguish the concepts. |

### D-110 — Owner Phone-Number Update

| Field | Decision |
|---|---|
| ID / Status | D-110 / Owner-approved WP04 requirements decision; resolves WP04-D02 |
| Decision authority / date | Project Owner / 2026-11-16 |
| Scope | SP-003 / WP04 MVP self-service |
| Decision | A Personal Profile owner may add, view, directly update, and delete their own phone numbers. Duplicate numbers are rejected within the same Personal Profile and allowed across different profiles. Self-service phone operations are owner-only. No advanced normalization, OTP/verification, primary-phone flag, or label is introduced. |
| Rationale / consequence | Direct update is an explicit MVP operation; SRS, authorization, implementation plan, and tests shall express matching ownership and duplicate rules. |

### D-111 — Incomplete-Profile Allowlist and Responses

| Field | Decision |
|---|---|
| ID / Status | D-111 / Owner-approved WP04 requirements decision; resolves WP04-D03 |
| Decision authority / date | Project Owner / 2026-11-16 |
| Scope | SP-003 / WP04 MVP |
| Decision | An authenticated user with an incomplete profile may only log out, access the Personal Profile completion page, view/edit their own Personal Profile, and manage their own phone numbers and address. Dashboard, healthcare, Care Network management, and administrative functions are blocked. Blocked web requests redirect to the completion page; blocked API requests return HTTP 403 with error code `PROFILE_INCOMPLETE`. Exact route names, HTTP methods, and endpoint mappings are implementation-design details for WP04 detailed design; no implicit allowlist expansion is permitted. |
| Rationale / consequence | Defines predictable server-side behavior across interfaces without inventing route names or endpoint mappings. |

### D-112 — Simplified MVP Audit Record

| Field | Decision |
|---|---|
| ID / Status | D-112 / Owner-approved WP04 requirements decision; resolves WP04-D04 |
| Decision authority / date | Project Owner / 2026-11-16 |
| Scope | SP-003 MVP / WP04 profile audit |
| Decision | The MVP audit record captures actor identity, operation/action type, affected Personal Profile/resource, and operation timestamp. MVP does not require or retain old/new personal-data values, detailed per-field change tracking, Before/After values, or advanced Audit metadata. These capabilities are deferred. This WP04 decision controls over earlier generic value-capture descriptions for MVP where inconsistent; prior decision records remain preserved as history. Continue using the existing Audit contract and Fail-Open behavior; do not introduce parallel audit storage or subsystem. If the current contract cannot represent any required basic audit fact, document the compatibility gap for review rather than changing Audit implementation. |
| Rationale / consequence | Provides basic accountability while minimizing retained personal data and preserving Audit ownership. |

### D-113 — WP05 Role-Selection Contract Dependency

| Field | Decision |
|---|---|
| ID / Status | D-113 / Owner-approved WP04 requirements decision; resolves WP04-D05 |
| Decision authority / date | Project Owner / 2026-11-16 |
| Scope | SP-003 / WP05 prerequisite for WP04 |
| Decision | WP05 owns initial role-selection persistence and management and must provide a UserManagement-owned application-level contract for WP04 to determine whether a valid initial selection exists when calculating completion. WP04 must not access WP05 tables or internal models, create duplicate role-selection representation, or implement role persistence. Exact operations, interfaces, validation, and persistence details are defined and approved during WP05 engineering planning. WP05 remains a hard prerequisite; dependency direction is `WP05 → WP04`. |
| Rationale / consequence | Preserves module ownership and prevents WP04 implementation from depending on unapproved internals. |

### D-114 — Patient Number Sequence Capacity and Overflow

| Field | Decision |
|---|---|
| ID / Status | D-114 / Owner-approved WP06 implementation decision |
| Decision authority / date | Project Owner / 2026-11-17 |
| Scope | SP-003 / WP06 |
| Decision | Patient numbers use prefix `PAT-` followed by exactly six numeric digits with mandatory leading zeros. The first number is `PAT-000001` and the maximum is `PAT-999999`. Once sequence value `999999` has been reached, no further number may be issued; allocation must stop and return a clear, controlled operational error. The sequence must never wrap around, reset, or reuse any previously committed reservation, including one whose Patient Profile was deleted. The format must never automatically expand to seven or more digits. Any future format or capacity change requires a separate Project Owner decision and an explicit versioned change. |
| Rationale / consequence | Fixes the MVP identifier capacity and exhaustion behavior. Preserve the dedicated InnoDB counter and committed reservation strategy in O-006 and D-101; exhaustion is terminal until a separately approved versioned change. Affected records: Data Model, Implementation Plan, and WP02 closure/tracking report. |

## 11. Decision Change Control

### 11.1 New Decision

Every new decision should record:

-   Decision ID.
-   Date.
-   Context/problem.
-   Options considered where relevant.
-   Chosen decision.
-   Rationale.
-   Consequences and affected documents.
-   Owner approval status.

### 11.2 Changing an Approved Decision

When an approved decision changes:

1.  Do not overwrite the historical record.
2.  Add a new decision entry with a new ID.
3.  Mark the previous decision as Superseded where appropriate.
4.  Identify affected SRS, architecture, data model, authorization,
    integration, test, and implementation documents.
5.  Update affected documents consistently.
6.  Obtain explicit owner approval before implementation.

### 11.3 Resolving an Open Item

When an open item is resolved:

1.  Record the selected option and rationale.
2.  Change the item status from Open to Approved or Deferred.
3.  Update the relevant governing document.
4.  Confirm that implementation and test plans reflect the decision.

------------------------------------------------------------------------

## 12. Document Traceability

  -----------------------------------------------------------------------------
  Document                                  Relationship to This Log
  ----------------------------------------- -----------------------------------
  `00-SP003-SCOPE.md`                       Governs approved scope and
                                            exclusions

  `01-SP003-SRS.md`                         Defines functional requirements and
                                            business rules

  `02-SP003-ARCHITECTURE.md`                Defines module boundaries and
                                            architectural design

  `03-SP003-DATA-MODEL.md`                  Defines schema and the resolved O-001–O-012 data decisions

  `04-SP003-AUTHORIZATION-AND-PRIVACY.md`   Defines access, privacy, and
                                            administrative policy

  `05-SP003-INTEGRATION-CONTRACTS.md`       Defines inter-module contracts and
                                            integration behavior

  `06-SP003-TEST-STRATEGY.md`               Defines verification and acceptance
                                            testing

  `07-SP003-IMPLEMENTATION-PLAN.md`         Defines implementation sequence,
                                            dependencies, and gates

  `09-SP003-CLOSURE-REPORT.md`              Will record final implementation
                                            outcome and accepted deferrals
  -----------------------------------------------------------------------------

------------------------------------------------------------------------

## Approval

  Role                  Name   Status           Date
  --------------------- ------ ---------------- ------
  Project Owner                Approved 2026-11-16   
  Architecture Review          Pending review   

**End of Document**
