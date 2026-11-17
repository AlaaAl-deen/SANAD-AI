# SP-003 --- Authorization and Privacy

## UserManagement Module

**Document ID:** SP003-AUTH-PRIVACY\
**File:** `04-SP003-AUTHORIZATION-AND-PRIVACY.md`\
**Version:** 1.2\
**Status:** Approved — documentation baseline; implementation authorization not granted\
**Project:** SANAD AI\
**Module:** UserManagement\
**Related Work Package:** SP-003 --- UserManagement (Manage Profiles)\
**Document Type:** Authorization, Privacy, and Security Policy

------------------------------------------------------------------------

## Document Control

  Field         Value
  ------------- ------------------------------------------
  Document ID   SP003-AUTH-PRIVACY
  Version       1.2
  Status        Approved — documentation baseline; implementation authorization not granted
  Owner         SANAD AI Project Owner
  Scope         SP-003 UserManagement profile operations
  Supersedes    None
  Approval      Project Owner approved the documentation baseline; implementation authorization not granted

### Revision History

  -----------------------------------------------------------------------
  Version                 Date                    Description
  ----------------------- ----------------------- -----------------------
  1.0                     2026-11-16              Initial authorization
                                                  and privacy policy for
                                                  SP-003
  1.1                     2026-11-16              Consolidated approved SP-003 decisions O-001 through O-012 and D-097 through D-101.
  1.2                     2026-11-16              Aligned relevant authorization, phone, audit, and incomplete-profile rules with owner-approved WP04 decisions D-109 through D-113.

  -----------------------------------------------------------------------

------------------------------------------------------------------------

**Revision 1.1 (2026-11-16):** Owner-approved decisions O-001 through O-012 reconciled. This documentation approval does not authorize implementation.

**Revision 1.2 (2026-11-16):** Recorded owner-approved WP04 decisions D-109 through D-113 for completion semantics, phone self-service, incomplete-profile authorization, and the simplified audit policy. This update does not authorize implementation.

## 1. Purpose and Scope

### 1.1 Purpose

This document defines the authorization and privacy rules governing
access to personal profiles, patient profiles, and caregiver profiles
managed by the UserManagement module in SP-003.

It translates the approved SP-003 scope and business decisions into
enforceable access policies. It is intended to guide architecture,
implementation, testing, and security review.

### 1.2 In Scope

This policy covers:

-   Viewing and editing a user's own Personal Profile.
-   Viewing and editing Patient Profile data by the account that created
    that profile.
-   Viewing one's own Caregiver Profile.
-   Administrative search and read-only viewing of profiles, subject to
    AccessControl permissions.
-   The explicitly approved administrative exception for deleting a
    profile phone number, with audit logging.
-   Field-level visibility and mutation restrictions.
-   Server-side enforcement, privacy safeguards, and unauthorized-access
    handling.
-   Boundaries between UserManagement and other SANAD AI modules.

### 1.3 Out of Scope

The following are not implemented or authorized by this SP-003 policy:

-   Caregiver invitations, care relationships, consent, delegation, or
    authorization to access a patient's healthcare information.
-   Linking an existing unlinked Patient Profile to a newly registered
    account.
-   Clinical records, diagnoses, medications, allergies, treatment
    plans, or medical documents.
-   Blood glucose or blood pressure readings and monitoring data.
-   Account authentication, password management, sessions, or account
    lifecycle administration.
-   Granting or changing user roles after initial profile completion.
-   Deactivation, reactivation, archival, or deletion lifecycle
    operations for profiles.
-   General administrative editing of profile data.
-   Any assumption that profile creation, profile ownership, or
    `created_by_user_id` constitutes patient identity verification,
    consent, or clinical authorization.

### 1.4 Policy Interpretation

The requirements in this document are normative for SP-003. Terms such
as **MUST**, **MUST NOT**, **SHOULD**, and **MAY** express requirement
strength:

-   **MUST / MUST NOT:** mandatory.
-   **SHOULD / SHOULD NOT:** recommended unless a documented reason
    justifies an exception.
-   **MAY:** permitted but optional.

Where this document refers to AccessControl, it means the separate
module responsible for roles and permissions. Administrative permissions are `usermanagement.personal_profiles.view_any`, `usermanagement.patient_profiles.view_any`, `usermanagement.caregiver_profiles.view_any`, and `usermanagement.profile_phone_numbers.delete`. UserManagement must
enforce its own resource-level rules in addition to applicable
AccessControl permissions.

------------------------------------------------------------------------

## 2. Authorization Principles

### 2.1 Deny by Default

Access is denied unless the authenticated actor satisfies every
applicable authorization condition. The existence of a route, UI
control, profile identifier, role, or database relationship is not by
itself permission.

### 2.2 Server-Side Enforcement

All access restrictions MUST be enforced on the server for every
relevant request, including web requests and API requests. Hiding a
button or page element is not an authorization control.

### 2.3 Least Privilege

An actor receives only the minimum access required for the specific
operation and resource. A permission to search or view profiles does not
imply permission to edit them or access clinical information.

### 2.4 Resource-Level Authorization

Authorization MUST be evaluated against the specific profile being
accessed. Possessing a general role such as Caregiver or Administrator
does not automatically grant access to every profile.

### 2.5 Separation of Authentication, Authorization, and Consent

These concepts MUST remain distinct:

1.  **Authentication:** establishes which account is making the request.
    It is owned by Identity.
2.  **Authorization:** determines whether that authenticated actor may
    perform the requested operation on the target resource.
3.  **Consent and Care Relationship:** establishes whether a care
    relationship and the required patient/authorized-representative
    consent exist. This is owned by SANAD Care Network and is outside
    SP-003 implementation.

A successful authentication does not imply authorization. Profile
authorization does not imply consent. Consent or care relationships must
not be inferred from profile creator attribution.

### 2.6 Module Ownership

UserManagement owns profile data and profile-level access enforcement.
It MUST NOT take ownership of account authentication, roles and
permissions, care relationships, consent, clinical records, monitoring
readings, or audit-log storage.

### 2.7 No Implicit Privilege Escalation

The following do not independently grant access:

-   Selecting the Caregiver role.
-   Having a Caregiver Profile.
-   Creating a Patient Profile.
-   Knowing or guessing a profile ID or patient number.
-   Being the creator of a profile for purposes beyond the explicitly
    approved SP-003 creator access.
-   Being another user's family member, unless a future authorized Care
    Network policy establishes the relevant relationship.
-   Having access to one patient's profile when requesting another
    patient's profile.

------------------------------------------------------------------------

## 3. Actors and Roles

Authorization decisions distinguish the following actors. These labels
describe policy actors; actual role and permission identifiers remain
governed by AccessControl.

### 3.1 Authenticated User

A user with a valid authenticated session or API authentication context,
as established by Identity.

An authenticated user may access their own Personal Profile. Access to
other resources requires additional resource-level authorization.

### 3.2 Patient Profile Creator

The account recorded in `patient_profiles.created_by_user_id` when the
Patient Profile is created.

For MVP, this actor may view and edit the patient personal data
associated with the Patient Profile they created, subject to the rules
in this document.

This attribution is historical and scoped to the approved SP-003
profile-management behavior. It is not a Care Network relationship,
legal guardianship record, consent record, or authorization to access
healthcare data.

### 3.3 Patient

A person represented by a Patient Profile. In MVP, a Patient Profile may
exist without a linked user account. Account linking is deferred to V2.

A person represented by an unlinked Patient Profile cannot authenticate
as that profile or exercise account-based self-service access through
it.

### 3.4 Caregiver

An authenticated user who selected the Caregiver role and explicitly
created their own Caregiver Profile.

The Caregiver role and Caregiver Profile do not grant access to other
patients' profiles. A caregiver can access a Patient Profile only when
they are the recorded creator under the SP-003 MVP rule.

### 3.5 Administrator

An administrative actor whose ability to search and view profiles is
granted by AccessControl permissions.

Administrative access is read-only for profile data, except for the
specifically approved ability to delete a profile phone number with an
audit record. Administrator status does not grant unrestricted access to
healthcare or monitoring data.

### 3.6 System / Internal Module Actor

A trusted internal application component operating through an explicitly
defined module integration or application service. Internal execution
does not justify bypassing module boundaries, validation, or audit
requirements.

------------------------------------------------------------------------

## 4. Personal Profile Access Policy

### 4.1 Owner Access

An authenticated user MUST be able to view their own Personal Profile.

An authenticated user MUST be able to edit their own Personal Profile,
subject to:

-   Required-field and data-validation rules defined by the SP-003 SRS
    and Data Model.
-   The profile completion rules.
-   The field-level restrictions in Section 8.
-   Audit requirements for significant personal-data changes.

A user MUST NOT access another user's Personal Profile merely by
supplying that profile's identifier.

### 4.2 Profile Completion

When a user's Personal Profile is incomplete, the server-side allowlist
permits only: logout; the Personal Profile completion page; viewing and
editing that user's own Personal Profile; and managing that user's own
phone numbers and address. Dashboard, healthcare, Care Network
management, and administrative functions are blocked. Exact route names,
HTTP methods, and endpoint mappings are implementation-design details
for WP04 detailed design; the allowlist must not be expanded implicitly.

The restriction MUST be enforced server-side for both web and API
access. A blocked web request redirects to the profile completion page.
A blocked API request returns HTTP 403 with error code
`PROFILE_INCOMPLETE`. A client-side redirect alone is insufficient.

`profile_completion_status` is a completion indicator with only
`incomplete` and `complete`; it is not account status or Patient/Caregiver
Profile lifecycle state. Transitions between these two values as required
data changes are completion recalculations, not Personal Profile
lifecycle transitions. (WP04-D01; D-109.)

### 4.3 Optional Data

A user may add, update, or remove optional Personal Profile data that
they own, including phone numbers and address, subject to the approved MVP rules.

Removing optional data MUST NOT delete or modify an associated Patient
Profile or Caregiver Profile.

### 4.4 No Contact Email in Personal Profile

The Personal Profile does not own or store the login/verification email
as a profile contact field. Authentication and verified email remain
within Identity.

### 4.5 Multiple Roles

A user may have both Patient and Caregiver role selections in the
initial profile-completion process. Role selection alone does not create
either role profile and does not grant access to role-specific
resources.

Changing or adding roles after profile completion is deferred to V2.

------------------------------------------------------------------------

## 5. Patient Profile Access Policy

### 5.1 Creator Access

The account identified by `patient_profiles.created_by_user_id` MAY:

-   View the Patient Profile they created.
-   View the associated patient personal data needed for the Patient
    Profile detail view.
-   Edit the associated patient personal data within the approved MVP
    scope.

The creator MUST NOT edit a Patient Profile created by another account
unless a future approved policy explicitly grants that access.

### 5.2 No General Caregiver Access

A user MUST NOT gain access to a Patient Profile merely because:

-   They selected the Caregiver role.
-   They have a Caregiver Profile.
-   They know the patient's name, patient number, or profile identifier.
-   They claim to be a family member or caregiver.
-   Another caregiver created the Patient Profile.

### 5.3 Unlinked Patient Profiles

A Patient Profile may represent a person who has no account, email
address, phone number, or device.

For such a profile:

-   `personal_profiles.user_id` remains NULL.
-   The creator's account remains recorded in `created_by_user_id`.
-   The creator's access is governed by Section 5.1.
-   The absence of a linked account MUST NOT be treated as a technical
    error or as permission to create an account on the patient's behalf.
-   Linking an existing Patient Profile to a later-created account is
    deferred to V2.

### 5.4 Patient Self-Access

The future possibility of a patient accessing a previously created
Patient Profile after account linking is recognized but is not
implemented in MVP. No automatic matching or linking is permitted under
SP-003.

### 5.5 Administrative Access

Administrators may search and view Patient Profiles within their
AccessControl permissions. They MUST NOT edit patient personal data or
Patient Profile data, except for the phone-number deletion exception in
Section 7.3.

### 5.6 Clinical Data Boundary

Access to a Patient Profile does not grant access to:

-   Diagnoses or medical history.
-   Medications or allergies.
-   Clinical documents or treatment plans.
-   Glucose or blood pressure readings.
-   Other healthcare or monitoring records.

Those resources require authorization from their owning modules and,
where applicable, a valid Care Network relationship and consent.

------------------------------------------------------------------------

## 6. Caregiver Profile Access Policy

### 6.1 Owner Access

A user may view their own Caregiver Profile after explicitly creating
it, provided they selected the Caregiver role during initial profile
completion.

### 6.2 Creation Preconditions

A Caregiver Profile:

-   Is created only for an account-linked user.
-   Is created by the owner after authentication and Personal Profile
    completion.
-   Requires the Caregiver role to have been selected during initial
    profile completion.
-   Is created only upon an explicit request.
-   Is not created automatically by role selection.
-   Cannot be created by an administrator on behalf of another user in
    MVP.

### 6.3 Other Users

A user MUST NOT view another user's Caregiver Profile merely because
both users have the Caregiver role.

### 6.4 Administrative Access

An administrator may view a Caregiver Profile when permitted by
AccessControl. Administrative access is read-only.

### 6.5 Editing

There is no separate Caregiver Profile editing interface in MVP. The
owner edits their own shared Personal Profile data. Such edits do not
create, delete, or otherwise modify the Caregiver Profile record.

------------------------------------------------------------------------

## 7. Administrative Access

### 7.1 Permission-Gated Search and Viewing

Administrative search and viewing MUST require the relevant
AccessControl permission. Administrative status alone is not a
substitute for checking the specific permission.

Search results and detail views MUST be limited to the profile data
required for the administrative task.

### 7.2 Read-Only Default

Administrators MUST NOT create, edit, or delete Personal Profiles,
Patient Profiles, or Caregiver Profiles through SP-003 administrative
interfaces.

Administrators MUST NOT change a profile owner's full name, date of
birth, gender, address, patient number, creator
attribution, or role-profile associations.

### 7.3 Approved Exception: Phone Number Deletion

An administrator MAY delete a phone number from a profile only as the
explicitly approved administrative exception.

This operation MUST:

-   Be exposed only to an appropriately authorized administrative actor.
-   Identify the exact phone-number record being deleted.
-   Record an Audit Log event.
-   Record the actor identity, timestamp, affected Personal
    Profile/resource, and action. MVP audit does not retain the phone
    value, old/new personal-data values, per-field change details,
    Before/After values, or advanced metadata. (WP04-D04; D-112.)
-   Record the action as an administrative phone-number deletion.
-   Avoid granting the administrator permission to add or edit phone
    numbers.
-   Avoid granting permission to edit any other profile field.

The operation MUST NOT silently delete all phone numbers unless each
affected record is explicitly within the authorized operation and
correctly audited.

### 7.4 Administrative Search Boundaries

Administrators may search and view profiles according to AccessControl.
This does not imply unrestricted access to all application data, nor
does it grant access to clinical or monitoring modules.

### 7.5 Audit History Visibility

Audit History is visible only to authorized administrators. It is not
visible to the profile creator or patient under the SP-003 MVP policy.

------------------------------------------------------------------------

## 8. Field-Level Permissions

The following matrix defines the MVP field-level policy. "Owner" means
the owner of the Personal Profile. "Creator" means the account recorded
in `created_by_user_id` for the relevant Patient Profile. "Admin" means
an administrator with the applicable AccessControl permission.

  ----------------------------------------------------------------------------
  Resource / Field       Owner             Patient Profile   Admin
                                           Creator           
  ---------------------- ----------------- ----------------- -----------------
  Own Personal Profile:  Allow             Not applicable    Allow if
  view                                     unless same actor permitted

  Own Personal Profile:  Allow             Not applicable    Deny
  edit                                     unless same actor 

  Other person's         Deny by default   Only through      Allow if
  Personal Profile: view                   creator-scoped    permitted
                                           Patient Profile   
                                           access            

  Other person's         Deny              Only associated   Deny
  Personal Profile: edit                   patient data for  
                                           a Patient Profile 
                                           they created      

  Patient Profile: view  If it is the      Allow for         Allow if
                         actor's own       profiles created  permitted
                         linked profile,   by actor          
                         linking is V2; no                   
                         MVP link path                       

  Patient Profile: edit  No MVP            Allow for         Deny
                         account-linking   profiles created  
                         path              by actor          

  Patient Profile:       Deny              Deny              Deny
  delete                                                     

  Caregiver Profile:     Own profile only  Not applicable    Allow if
  view                                                       permitted

  Caregiver Profile:     No separate edit  Deny              Deny
  edit                   interface                           

  Caregiver Profile:     Deny              Deny              Deny
  delete                                                     

  Phone number:          Own Personal      Within patient    Deny
  add/update             Profile only      personal data for 
                                           profiles created  
                                           by actor, subject 
                                           to approved       
                                           profile editing   
                                           rules             

  Phone number: delete   Own Personal      Within patient    Allow only under
                         Profile only      personal data for Section 7.3
                                           profiles created  
                                           by actor          

  Address:               Own Personal      Within patient    Deny
  add/update/remove      Profile only      personal data for 
                                           profiles created  
                                           by actor          

  Patient number         Read own          Read for profiles Read if
                         accessible        created by actor  permitted; never
                         profile data                        edit

  `created_by_user_id`   Read only if      Read only         Read if
                         exposed in                          permitted; never
                         authorized detail                   edit
                         context                             
  ----------------------------------------------------------------------------

### 8.1 Interpretation Notes

1.  The creator's access is limited to the patient data associated with
    Patient Profiles they created. It does not grant access to the
    creator's unrelated Personal Profile or to other patients.
2.  The creator relationship is not a Care Network relationship and must
    not be reused as a clinical authorization predicate.
3.  The administrator phone-number deletion exception is narrow and does
    not create general administrative write access.
4.  If a field is not explicitly allowed by this matrix or another
    approved SP-003 requirement, it is denied by default.
5.  Profile-photo fields, upload, storage, delivery, and access are deferred to V2 and are excluded from MVP.

------------------------------------------------------------------------

## 9. Privacy and Data Minimization

### 9.1 Purpose Limitation

Profile data may be processed only for the profile-management purposes
defined in SP-003 and other explicitly authorized SANAD AI workflows.

UserManagement MUST NOT repurpose profile data for unrelated functions
without an approved requirement and appropriate governance.

### 9.2 Minimum Necessary Data

Each page, API response, search result, and internal module interaction
MUST return only the data needed for that operation.

In particular, Patient Profile list results are limited to:

-   Patient number.
-   Full name.
-   Date of birth.
-   Gender.
-   Creation timestamp.

Phone numbers and addresses MUST NOT appear in the Patient Profile list.
They may appear on the authorized detail page according to the access
rules.

### 9.3 Search Privacy

Patient search is restricted to profiles created by the requesting
creator account. Administrative search is subject to AccessControl.

Search MUST support the approved partial-name and patient-number
criteria without exposing records outside the actor's permitted scope.

### 9.4 Identifier Protection

Patient numbers and internal profile identifiers are identifiers, not
authentication credentials, identity proof, or authorization tokens.

Possession of a patient number MUST NOT grant access to a profile.

### 9.5 Sensitive Data in Responses and Logs

Application responses, exception messages, and routine logs SHOULD avoid
unnecessary exposure of personal data.

Audit records must preserve sufficient evidence for accountability while
following the project's approved data-protection and retention
decisions. This document does not define a new audit-retention period.

### 9.6 Profile Photos and File Exposure

Profile photos and their associated fields, upload, storage, delivery, and access are deferred to V2 and are excluded from MVP.

### 9.7 No Inference of Consent

The system MUST NOT represent any of the following as consent:

-   A caregiver creating a Patient Profile.
-   A caregiver entering a patient's personal information.
-   A creator being recorded in `created_by_user_id`.
-   A user selecting the Caregiver role.
-   A Caregiver Profile existing.
-   A user being able to view a Patient Profile under the creator-scoped
    MVP rule.

------------------------------------------------------------------------

## 10. Audit and Accountability

### 10.1 Audited Changes

Significant personal-data changes MUST be audited in accordance with the
approved SP-003 requirements and the Audit module contract.

For MVP, the audit record for a covered change must identify:

-   Actor.
-   Action.
-   Affected profile/resource.
-   Timestamp.
-   No old/new personal-data values or detailed per-field changes are
    required or stored. Advanced metadata is deferred. (WP04-D04; D-112.)

### 10.2 Administrative Phone Deletion

Every administrative phone-number deletion MUST be audited as described
in Section 7.3.

### 10.3 Access Denials

Unauthorized access attempts SHOULD be recorded using the established
security/audit logging approach where appropriate. Logging must not
expose unnecessary personal data or create an information leak through
error messages.

### 10.4 Audit Ownership

The Audit module owns audit-log persistence and retrieval.
UserManagement emits or invokes the defined audit integration; it MUST
NOT create a parallel audit-log store or bypass the Audit module's
contract.

### 10.5 Audit History Access

Audit History is restricted to authorized administrators. It is not
exposed to ordinary profile owners, Patient Profile creators, or
patients in SP-003 MVP.

------------------------------------------------------------------------

## 11. Unauthorized Access Handling

### 11.1 General Rule

When an actor requests a resource or operation they are not authorized
to access, the server MUST deny the operation.

### 11.2 No Data Leakage

The denial response MUST NOT reveal protected profile details, including
whether a specific person's profile exists, unless an approved workflow
explicitly requires that disclosure.

The application SHOULD use consistent responses for inaccessible
resources where needed to reduce resource enumeration.

### 11.3 Web and API Enforcement

Authorization MUST be applied consistently across:

-   Web routes and controllers.
-   API routes and controllers.
-   Application services.
-   Resource-specific queries and mutations.

A restriction applied only in the browser or only in a web controller is
insufficient.

### 11.4 Tampered Identifiers

Changing a profile ID, patient number, phone-number ID, or route
parameter MUST NOT allow access to another user's resource.

### 11.5 Invalid or Stale Authorization Context

If the actor is unauthenticated, Identity's authentication mechanisms
determine the appropriate authentication response.

If the actor is authenticated but lacks permission, UserManagement MUST
deny the operation. The system MUST NOT silently elevate permissions or
infer a care relationship.

### 11.6 Error Handling

Errors MUST be safe and actionable without disclosing protected data.
Internal exception details, SQL details, or sensitive field values MUST
NOT be returned to the client.

------------------------------------------------------------------------

## 12. Cross-Module Authorization Boundaries

### 12.1 Identity

Identity owns:

-   User accounts.
-   Authentication and verification.
-   Passwords and sessions.
-   Account lifecycle and account status.

UserManagement MUST rely on Identity for the authenticated account
context. It MUST NOT manage passwords, sessions, account status, or
Identity-owned records.

The `UserRegistrationCompleted` integration event may trigger Personal
Profile creation, but it does not authorize UserManagement to write
Identity tables.

### 12.2 AccessControl

AccessControl owns roles and permissions.

UserManagement MUST check applicable permissions through the established
AccessControl integration. It MUST NOT create an independent
role/permission system or treat a role label alone as sufficient
resource authorization.

### 12.3 SANAD Care Network

SANAD Care Network owns:

-   Caregiver invitations and requests.
-   Patient-caregiver relationships.
-   Consent and authorized-representative decisions.
-   Caregiver delegations and care-access permissions.

UserManagement MUST NOT read or write Care Network tables directly to
approximate relationship authorization. The creator attribution field is
not a substitute for a Care Network authorization decision.

Care Network and consent flows are outside SP-003 implementation.

### 12.4 Healthcare

Healthcare owns clinical information such as diagnoses, medications,
allergies, and medical records.

UserManagement profile access MUST NOT be reused as permission to access
Healthcare resources.

### 12.5 Monitoring

Monitoring owns glucose and blood pressure readings and related
monitoring data.

A successful Patient Profile lookup MUST NOT grant access to monitoring
readings.

### 12.6 Audit

Audit owns audit-log storage and authorized audit-history retrieval.
UserManagement must use the approved Audit contract for relevant events.

### 12.7 Notifications

Notifications owns message delivery. UserManagement may use the approved
notification integration where required, but it does not gain authority
to manage delivery infrastructure or authentication channels.

### 12.8 No Direct Cross-Module Data Access

Cross-module operations MUST use approved contracts, application
services, or events. UserManagement MUST NOT bypass module boundaries by
directly querying or mutating another module's private tables.

------------------------------------------------------------------------

## 13. Security Requirements

The following requirements are mandatory acceptance expectations for
SP-003.

### 13.1 Authentication Context

-   Every protected profile operation MUST require a valid authenticated
    context, except explicitly designed internal system operations.
-   The authenticated actor identifier MUST be derived from the trusted
    Identity context, not from a client-supplied owner or creator ID.
-   Client-supplied identifiers MUST be treated as resource selectors
    only, never as proof of authorization.

### 13.2 Resource Scoping

-   Creator-scoped Patient Profile queries MUST constrain results by the
    authenticated actor's `created_by_user_id`.
-   The same scope MUST be enforced for detail, edit, and mutation
    operations, not only list pages.
-   Administrative search and viewing MUST check the relevant
    AccessControl permissions.
-   Own-profile operations MUST constrain the resource to the
    authenticated user's own Personal Profile.

### 13.3 Mutation Safety

-   All mutations MUST validate field values and enforce field-level
    permissions.
-   Administrative profile mutation MUST be denied except for the
    approved phone-number deletion operation.
-   Role selection or role-profile existence MUST NOT be accepted as a
    substitute for a resource-level authorization check.
-   Profile completion restrictions MUST be enforced server-side.

### 13.4 Data Integrity

-   The system MUST preserve the separation between Personal Profile,
    Patient Profile, and Caregiver Profile.
-   UserManagement MUST NOT mutate Identity-owned account records.
-   Creator attribution MUST remain historical and MUST NOT be changed
    through ordinary profile editing.
-   No hard deletion or lifecycle transition may be introduced in SP-003
    contrary to the approved MVP scope.

### 13.5 Privacy in UI and API

-   UI controls MUST reflect the server-enforced permissions but are not
    a substitute for them.
-   API resources MUST omit fields the actor is not permitted to view.
-   Patient list results MUST omit phone numbers and addresses.
-   Unauthorized responses MUST avoid disclosing protected profile data.

### 13.6 Security Testing

Tests MUST cover, at minimum:

-   Owner access to own Personal Profile.
-   Denial of access to another user's Personal Profile.
-   Creator access to their own created Patient Profiles.
-   Denial of access to another creator's Patient Profiles.
-   Denial of access based solely on Caregiver role.
-   Administrator read-only behavior.
-   Administrative phone deletion with audit evidence.
-   Denial of all other administrative profile mutations.
-   Authorization parity between web and API.
-   Tampered identifiers and direct-request attempts.
-   Separation of profile access from clinical and monitoring access.
-   Profile completion enforcement.

------------------------------------------------------------------------

## 14. Acceptance Criteria

SP-003 authorization and privacy behavior is acceptable when all of the
following are demonstrated:

1.  An authenticated user can view and edit only their own Personal
    Profile.
2.  An authenticated user cannot access another user's Personal Profile
    by changing a URL, API parameter, or identifier.
3.  A Patient Profile creator can view and edit only the patient data
    associated with Patient Profiles they created.
4.  A creator cannot access another creator's Patient Profiles.
5.  A user with the Caregiver role cannot access patient profiles solely
    because of that role.
6.  A Caregiver Profile does not grant access to any Patient Profile.
7.  An administrator with the required AccessControl permission can
    search and view permitted profiles.
8.  An administrator cannot edit profile fields or role-profile records.
9.  The only administrative mutation allowed by this policy is deletion
    of a phone number, and that action creates the required audit
    record.
10. Patient Profile list responses contain only the approved list fields
    and do not expose phone numbers or addresses.
11. Profile completion restrictions are enforced on both web and API
    requests.
12. A patient number or profile identifier cannot be used as an access
    credential.
13. Creator attribution is not treated as consent, a Care Network
    relationship, or clinical authorization.
14. Profile access does not grant access to Healthcare or Monitoring
    resources.
15. UserManagement uses approved cross-module contracts and does not
    directly access other modules' private tables.
16. Unauthorized requests are denied without leaking protected profile
    information.
17. Audit History is visible only to authorized administrators.
18. No profile deactivation, reactivation, archival, or hard deletion is
    introduced in SP-003.

------------------------------------------------------------------------

## 15. Traceability

This policy operationalizes the approved SP-003 scope, SRS,
architecture, and data-model decisions. The table below maps policy
areas to the established decision groups.

  -----------------------------------------------------------------------
  Policy Area                         Related SP-003 Decision /
                                      Requirement
  ----------------------------------- -----------------------------------
  Own Personal Profile access         Personal Profile ownership and
                                      self-editing decisions

  Profile completion enforcement      Required fields, completion state,
                                      and restricted access until
                                      complete

  Creator-scoped Patient Profile      `created_by_user_id` historical
  access                              attribution and MVP creator access

  No general Caregiver access         Role selection does not create a
                                      Care Network relationship or access
                                      grant

  Unlinked Patient Profile behavior   Patient Profiles may exist without
                                      accounts; account linking deferred
                                      to V2

  Caregiver Profile access            Explicit self-creation and
                                      owner-only view

  Administrative read-only access     Admin search/view permissions and
                                      no general editing

  Phone-number deletion exception     Explicitly approved administrative
                                      exception with Audit Log

  Field-level restrictions            Approved Personal Profile and
                                      role-profile data boundaries

  Data minimization                   Approved Patient Profile list
                                      fields; no phone/address in list

  Consent boundary                    Care Network consent and
                                      relationship ownership

  Clinical-data boundary              Healthcare and Monitoring module
                                      ownership

  Audit accountability                Audit module ownership and
                                      significant-change auditing

  No lifecycle operations             Profile deactivation/archive/delete
                                      deferred to V2

  Cross-module contracts              Modular Monolith module boundaries
                                      and ownership
  -----------------------------------------------------------------------

### 15.1 Related Documents

-   `00-SP003-SCOPE.md`
-   `01-SP003-SRS.md`
-   `02-SP003-ARCHITECTURE.md`
-   `03-SP003-DATA-MODEL.md`
-   `05-SP003-INTEGRATION-CONTRACTS.md` (planned)
-   `06-SP003-TEST-STRATEGY.md` (planned)

### 15.2 Traceability Note

Where exact requirement identifiers are assigned in the SRS or later
documents, they should be added to this mapping during the documentation
consistency pass. This document does not invent requirement IDs.

------------------------------------------------------------------------

## Approval

  Role                  Name   Status           Date
  --------------------- ------ ---------------- ------
  Project Owner                Approved 2026-11-16   
  Architecture Review          Pending review   

**End of Document**
