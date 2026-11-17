# SANAD AI
# IDENTITY MODULE – SOFTWARE REQUIREMENTS SPECIFICATION (SRS)

**Document Name:** IDENTITY_MODULE_SRS.md  
**Project:** SANAD AI  
**Module:** Identity  
**Version:** 3.0  
**Last Updated:** 14 November 2026  
**Status:** Updated — Pending Project Owner Final Review (incorporates approved architecture decisions C-01–C-10 and the 14 November 2026 refinements)  
**Architecture:** Modular Monolith  
**Backend:** Laravel 13  
**Database:** MySQL  
**Authentication:** Laravel Session + Laravel Sanctum  
**Frontend:** Laravel Blade  
**Document Type:** Software Requirements Specification (SRS)

## Document Revision History

| Version | Changes |
|---|---|
| 1.0 | Initial Identity Module specification; several onboarding and security decisions remained open |
| 2.0 | Converted the revised Identity Module requirements into an SRS structure; established the SRS structure and separated approved decisions, proposed choices, and unresolved items |
| 3.0 | Incorporated owner-approved Identity architecture and operational decisions; corrected ownership, authentication policies, registration lifecycle, security controls, testing, decision governance, and cross-references |

### Documentation Amendment Record

| Date | Baseline | Change |
|---|---|---|
| 14 November 2026 | 3.0 | Incorporated Project Owner approved architecture decisions C-01 through C-10: email-normalization policy, resend-policy limitation, logout-from-all-devices, authentication security event and Audit ownership, `users.status` ownership, Shared UI location, Notifications integration, AccessControl boundaries, and Laravel Scheduler/Queue requirements. Updated Sections 2, 3, 4, 5, 6, 10, 11, 12, 13, 14, 15, 17, 18, 19, 20, 21, 22 and 23. |
| 14 November 2026 | 3.0 | Incorporated approved refinements: technical email delivery retries separated from user-initiated resends, Remember Me excluded from MVP, password-reset eligibility restricted to `active` accounts, and the account suspension/reactivation integration contract. Corrected the email-normalization workflow wording, added password-boundary and retry test expectations, clarified Sprint 2 and Sprint 3 acceptance scope, and consolidated remaining technical unresolved matters. Updated Sections 4, 5, 6, 7, 8, 9, 10, 11, 12, 15, 17, 18, 19, 20, 21, 22 and 23. |
| 14 November 2026 | 3.0 | Recorded the approved N-05 in-app notification deferral for cross-document consistency: Section 10.1 now states that the MVP notification scope is email-only and that in-app notifications are deferred. No Identity requirement, authentication email capability, ownership boundary, or document version was changed. |

The document version remains 3.0 as the approved baseline reference. Any numeric version increment requires Project Owner approval.

---


# 1. Introduction

## 1.1 Purpose of This Document

This Software Requirements Specification (SRS) defines the functional and non-functional requirements, system boundaries, external interfaces, data requirements, workflows, constraints, dependencies, and acceptance expectations of the Identity Module in SANAD AI.

It serves as the requirements baseline for analysis, design, implementation planning, verification, and project-owner acceptance. It must be read together with `SANAD_PROJECT_CONTEXT.md` Version 1.2.

This SRS distinguishes approved MVP decisions, deferred V2 features, recommendations, and unresolved implementation matters. None of these classifications grants implementation authorization.

This document must be read together with:

`SANAD_PROJECT_CONTEXT.md` Version 1.2

The master project context Version 1.2 defines the overall architecture and approved technology stack, while this document defines the specific responsibilities and expected behavior of the Identity Module.

This document is intended to guide:

- Requirements analysis.
- Technical design.
- Database design.
- Authentication workflow design.
- API and web authentication.
- Security engineering.
- Sprint planning.
- Task decomposition.
- Implementation review.
- Testing and acceptance.

It does not authorize OpenCode to implement the entire module automatically.

Implementation must be performed through explicitly approved tasks.

## 1.1.1 Intended Audience

This SRS is intended for:

- Project owner.
- Software architect and technical lead.
- Laravel developers.
- Quality assurance and testing contributors.
- OpenCode or other AI-assisted development tools operating only under explicit task authorization.

## 1.1.2 Requirement Language

- **Shall** indicates a mandatory requirement when the requirement is marked approved and its stated dependencies are satisfied.
- **Should** indicates a recommendation.
- **Proposed** indicates a design recommendation that is not yet approved and must not be implemented as a requirement.
- **Unresolved** indicates that no implementation value or behavior may be assumed.
- **Approved decision** indicates a decision explicitly recorded in the approved decision register in Section 22.

## 1.1.3 References

- `SANAD_PROJECT_CONTEXT.md` Version 1.2 – approved master project context and system-level architecture.
- Laravel 13 application conventions and existing repository implementation.
- Laravel Session authentication and Laravel Sanctum, according to the approved client authentication model.

## 1.2 Module Purpose

The Identity Module is responsible for establishing, authenticating, and managing the authentication identity of individuals who access the SANAD AI platform.

Its primary responsibility is to answer:

**Who is attempting to access the system, and can their identity be authenticated?**

The module provides the authentication foundation required by all other modules.

It manages authentication credentials, authentication sessions, API authentication, password-related workflows, and authentication-related account security.

It does not own all information about a user and does not determine every permission that an authenticated user possesses.

## 1.3 Primary Objectives

The Identity Module must provide:

1. Secure user authentication.
2. Public self-registration using the approved Verify-First lifecycle.
3. Mandatory email verification before permanent account creation.
4. Web login and logout using Laravel sessions.
5. API authentication using the approved Laravel Sanctum model.
6. Secure password storage and the approved MVP password policy.
7. Password change and recovery workflows.
8. Authentication state and account eligibility checks.
9. Protection against automated abuse and unauthorized authentication attempts.
10. Clear integration boundaries with UserManagement and AccessControl.
11. A reusable authentication foundation for future approved clients.

---

# 2. Scope and Boundaries

## 2.1 Included Responsibilities

The Identity Module owns the following responsibilities:

- Authentication mechanisms.
- Credential verification.
- Login operations.
- Logout operations.
- Authentication sessions.
- API token authentication where approved.
- Password hashing.
- Password changes.
- Password reset workflows.
- Authentication-related validation.
- Authentication eligibility checks.
- Authentication middleware integration.
- Authentication-specific security controls.
- Authentication configuration.
- Authentication notification decisions, verification state, and password-reset workflows; delivery infrastructure is owned by Notifications.
- Consuming internal account-status events to revoke sessions and tokens.
- Logout from all devices.
- Emitting authentication security events through the Audit infrastructure.
- Consuming shared UI layouts and components owned by Shared UI.

## 2.2 Excluded Responsibilities

The following responsibilities belong to other modules.

| Responsibility | Owning Module |
|---|---|
| General user profile information | UserManagement |
| Full name and contact profile | UserManagement |
| Account status administration and general user administration | UserManagement |
| Roles, permissions, role-permission relationships, and RBAC management | AccessControl |
| Patient profiles | PatientManagement |
| Caregiver profiles and relationships | CareNetwork |
| Consent and representative authorization | Consent |
| Health measurements | HealthRecords |
| Health analytics and monitoring | HealthMonitoring |
| Medication schedules | MedicationManagement |
| Health alerts | Alerts |
| General notification delivery infrastructure and channels | Notifications |
| AI service integration | AIIntegration |
| General audit infrastructure | Audit |

Identity may consume approved information from these modules but must not duplicate their business responsibilities. Identity may emit authentication security events through the approved Audit integration; it does not own or implement general Audit infrastructure.

## 2.3 Authentication Versus Authorization

Authentication and authorization are separate security concepts.

### Authentication

Determines:

- Who is the user?
- Are their credentials valid?
- Is their session authenticated?
- Is their API token valid?

### Authorization

Determines:

- What can this user access?
- Can this caregiver access a specific patient?
- Can this user create a measurement?
- Can this user modify a medication record?
- Does this user have a required role or permission?

Identity handles authentication.

AccessControl and relationship-aware Laravel Policies handle authorization.

**A successful login does not automatically grant access to patient health information.**

---

# 2.4 User Classes and External Actors

The Identity Module may interact with the following actors:

| Actor | Interaction with Identity |
|---|---|
| Visitor | May initiate public self-registration using the approved Verify-First lifecycle |
| Registered user | Logs in, logs out, and uses approved credential lifecycle operations |
| Email recipient | Receives an email verification link and explicitly confirms the verification action |
| Blade browser client | Uses Laravel Session Authentication; Stateful SPA Authentication is not the default MVP model |
| External API client | Uses Sanctum Personal Access Tokens when an external client requires token-based API access |
| UserManagement | Receives the authenticated user identity and owns profile completion |
| AccessControl | Owns roles and permissions; Identity must not assign business privileges |
| Notifications | Owns general notification delivery infrastructure; SMTP is the initial email channel |
| Audit | Owns general audit storage and retrieval; receives authentication security events emitted by Identity |

## 2.5 Operating Environment

The Identity Module operates inside the SANAD AI Laravel 13 Modular Monolith, using PHP 8.3 or newer (subject to compatibility), MySQL, Eloquent, Laravel Blade, Laravel Session, and Laravel Sanctum. Scheduled tasks run through the Laravel Scheduler and background work through the Laravel Queue using the database driver; Redis is not an MVP dependency. The exact repository structure and installed configuration must be inspected before any separately authorized implementation task.

# 3. Technology and Architectural Requirements

The Identity Module must follow the approved SANAD architecture.

| Area | Technology / Decision |
|---|---|
| Backend Framework | Laravel 13 |
| Programming Language | PHP 8.3 or newer, subject to compatibility |
| Architecture | Modular Monolith |
| Database | MySQL |
| ORM | Laravel Eloquent |
| Web Authentication | Laravel Session |
| API Authentication | Laravel Sanctum |
| Web Interface | Laravel Blade |
| Validation | Laravel Validation / Form Requests |
| Authorization | Laravel Policies and AccessControl |
| API Style | REST |
| Testing | Laravel-supported testing tools |
| Scheduled Tasks | Laravel Scheduler |
| Background Processing | Laravel Queue (database driver) |
| Version Control | Git |

## 3.1 Architectural Principles

- Use Laravel's supported authentication mechanisms.
- Do not implement custom password hashing.
- Do not create a separate authentication framework.
- Keep controllers thin.
- Keep business logic out of Blade views.
- Use dependency injection where appropriate.
- Use Laravel validation mechanisms.
- Avoid unnecessary abstractions.
- Maintain clear module boundaries.
- Avoid duplicated authentication logic between Web and API layers.
- Use the Laravel Scheduler and Queue for scheduled and background work; do not rely on implicit execution.
- Preserve compatibility with future React and Flutter clients.

## 3.2 Existing Laravel Foundation

Before implementation, inspect the existing Laravel project.

Verify:

- Laravel framework version.
- Existing User model.
- Existing authentication configuration.
- Existing authentication routes.
- Existing migrations.
- Existing password reset configuration.
- Existing Sanctum installation and configuration.
- Existing middleware.
- Existing scheduler and queue configuration.
- Existing modular registration conventions.
- Existing testing infrastructure.

Do not recreate existing infrastructure without a demonstrated reason.

Do not overwrite existing Laravel authentication components blindly.

---

# 4. Authentication Identity and Data Ownership

## 4.1 Authentication User

The Laravel user principal represents a permanent authenticated system identity.

The implementation must reuse the existing Laravel `User` model and `users` table where appropriate, after inspecting the repository.

Identity owns authentication credentials and authentication lifecycle operations. UserManagement owns general profile data.

The `users.name` field must be nullable. Registration must not request a name or create a placeholder value. General profile data is owned by UserManagement. The exact migration strategy is unresolved.

Potential authentication-related fields include:

| Field | Purpose |
|---|---|
| id | Unique user identity |
| email | Unique authentication identifier |
| password | Securely hashed password |
| email_verified_at | Successful email verification timestamp |
| remember_token | Laravel default column retained in the existing migration; Remember Me and persistent login cookies are excluded from the MVP, so the column's presence does not enable the feature |
| status | Account eligibility column on the shared `users` table; UserManagement is the sole write authority; Identity reads and enforces |
| created_at | Account creation timestamp |
| updated_at | Last update timestamp |

The list is conceptual and is not a final migration specification. Email uniqueness must prevent duplicate permanent accounts. Do not introduce a custom email-normalization layer in MVP, and do not impose a separate lowercase conversion or whitespace-removal rule; preserve existing framework and database behavior. Email uniqueness must be enforced consistently with that behavior. Database-collation behavior that may affect uniqueness is an open technical issue.

The `status` field belongs to the shared `users` table. Identity owns the `users` table as the authentication principal. UserManagement is the sole authority allowed to modify account status. Identity reads status and enforces authentication eligibility and must not directly modify it. Only `active` accounts are eligible. No separate account-status table is required (C-06).

Remember Me is excluded from the MVP. Persistent login cookies must not be implemented. The `remember_token` column is retained because it belongs to the existing Laravel migration; its presence does not enable the feature. The approved web session inactivity lifetime remains 120 minutes. Remember Me may be reconsidered in V2.

### 4.1.1 Pending Registration

The Verify-First flow uses a temporary pending-registration record before creating a permanent user account.

The conceptual `pending_registrations` record may contain:

- Unique email address (no custom normalization; uniqueness enforced per the selected framework/database behavior).
- Secure verification-token hash (never the raw token).
- Token creation and expiration timestamps.
- Verification completion timestamp.
- Resend-attempt counter and cooldown state.
- Pending-registration creation and lifecycle timestamps.

It must not contain a password because the user sets a password only after successful email verification.

The pending-registration lifetime is 24 hours. The verification link itself expires after 10 minutes; link expiry does not expire or delete the pending registration. The exact schema remains an implementation detail; expired records are cleaned up by a Laravel Scheduler task (C-10).

Technical delivery retries are owned by Notifications and reuse the existing message and token. A technical retry does not create a new token, does not reset or extend the 24-hour pending-registration lifetime, and never makes an expired link usable. Only a user-initiated resend request generates a new token.

A pending registration is not a permanent `User` and must not be treated as an authenticated account.

## 4.2 UserManagement Relationship

UserManagement owns the general user profile.

Possible profile information includes:

- Full name.
- Phone number.
- Profile information.
- Contact information.
- Other approved personal attributes.

Identity must not become the owner of general profile information simply because it is associated with the authenticated user.

## 4.3 Patient Identity Separation

A patient profile is not necessarily a login identity.

The system must support:

- A patient with an independent login account.
- A patient profile without an account.
- A caregiver who manages multiple patient profiles.
- A user who has more than one relationship to the platform, subject to approved business rules.

Identity must not force every patient to register or authenticate.

## 4.4 Account Status

Authentication eligibility may depend on account status.

The approved status values are exactly:

- `active`
- `inactive`
- `suspended`

The `status` field is a column on the shared `users` table. Identity owns the `users` table as the authentication principal. UserManagement is the sole authority allowed to modify account status. Identity enforces authentication eligibility and must not directly modify account status. AccessControl does not own account status. No separate account-status table is required (C-06).

Only an `active` account may establish a new authenticated session. `inactive` and `suspended` accounts must be rejected. Every authenticated request must also re-check current account status.

When an account changes from `active` to `suspended`, all active web sessions and Personal Access Tokens must be revoked, future login must be blocked, and every subsequent authenticated request must be rejected. After reactivation, the user must authenticate again.

The approved integration contract is event-based within the Laravel Modular Monolith: UserManagement performs the authorized status change inside a transaction and dispatches an internal event such as `AccountSuspended` after the commit succeeds; Identity consumes the event and revokes sessions and tokens; Audit consumes the event and records the transition. Reactivation dispatches `AccountReactivated` after commit, and Identity does not restore revoked sessions or tokens. Revocation must not depend on a delayed queue job. A failed event delivery must not allow a suspended account to keep accessing protected resources, because the per-request status check remains mandatory. The exact listener implementation and session-store-specific revocation technique remain implementation details.

Remember Me is excluded from the MVP; no persistent login cookie may be issued, and the presence of the `remember_token` column does not enable the feature.

---

# 5. Functional Requirements

## 5.1 User Authentication

**FR-ID-001: Authenticate User**

The system shall allow an eligible user to authenticate using the approved login identifier and password.

**FR-ID-002: Validate Credentials**

The system shall verify credentials using Laravel-supported authentication mechanisms.

**FR-ID-003: Reject Invalid Credentials**

The system shall reject invalid authentication attempts without unnecessarily exposing sensitive account information.

**FR-ID-004: Account Eligibility**

The system shall prevent accounts that are not eligible to authenticate from establishing new authenticated sessions.

**FR-ID-005: Session Creation**

The system shall establish a secure authenticated session after successful web authentication.

**FR-ID-006: Session Regeneration**

The system shall regenerate the session identifier after successful authentication to mitigate session fixation.

**FR-ID-007: Logout**

The system shall allow authenticated users to terminate their current web session.

**FR-ID-008: Session Invalidation**

The system shall invalidate the current session during logout.

**FR-ID-009: Protected Web Routes**

The system shall prevent unauthenticated users from accessing protected web routes.

**FR-ID-010: Guest Route Protection**

The system should prevent authenticated users from unnecessarily accessing guest-only authentication pages.

## 5.2 Password Management

**FR-ID-011: Secure Password Storage**

The system shall store passwords using Laravel's supported secure password hashing mechanism.

**FR-ID-012: Password Change**

Authenticated users shall be able to change their passwords after confirming their current password and satisfying the approved password policy. The current session remains active; all other web sessions and all Personal Access Tokens are revoked.

**FR-ID-013: Password Reset Request**

Users shall be able to request a password reset through the approved recovery mechanism. The reset link lifetime is 60 minutes. A usable reset link shall be issued only for accounts whose current status is `active`. For `inactive` or `suspended` accounts, no usable link shall be issued, and the public response shall remain generic so that neither account existence nor account status is disclosed.

**FR-ID-014: Password Reset Validation**

The system shall validate password reset tokens and their expiration, and shall confirm that the associated account is still `active` before presenting or completing a reset.

**FR-ID-015: Password Reset Completion**

The system shall securely update the password and invalidate the consumed reset token. Completion shall be refused for `inactive` or `suspended` accounts. A password reset shall never change account status; reactivation remains the responsibility of the authorized UserManagement workflow.

**FR-ID-016: Credential Protection**

The system shall never expose plaintext passwords or password hashes through ordinary application responses.

## 5.3 API Authentication

**FR-ID-017: API Authentication**

The system shall support the approved API authentication strategy using Laravel Sanctum.

**FR-ID-018: Token Issuance**

The system shall issue Sanctum Personal Access Tokens only to successfully authenticated users when an external API client actually requires token-based access. Ordinary Blade users shall not receive unnecessary API tokens.

**FR-ID-019: Token Validation**

Protected API endpoints shall validate authentication using the approved Sanctum mechanism.

**FR-ID-020: Token Revocation**

The system shall support token revocation. All Personal Access Tokens shall be revoked after password change, password reset, or account suspension.

**FR-ID-021: Token Expiration**

Sanctum Personal Access Tokens shall expire after 30 days. This policy does not affect web session lifetime.

**FR-ID-022: API Identity Resolution**

The API layer shall be able to resolve the authenticated user through Laravel's supported authentication mechanisms.

**FR-ID-023: Authentication Does Not Grant Authorization**

A valid API token shall not automatically grant access to protected patient resources.

## 5.4 Registration and Account Provisioning

**Approval status:** Public self-registration and the Verify-First lifecycle are approved MVP requirements. Implementation still requires explicit task authorization.

**FR-ID-024: Public Self-Registration**

The system shall allow any person to initiate public self-registration without an invitation or prior administrator approval, using the approved Verify-First workflow.

**FR-ID-025: Unique Email Identifier**

The system shall use email as the registration and login identifier and prevent duplicate permanent accounts using a database-enforced unique constraint.

**FR-ID-026: No Permanent Account Before Verification**

The system shall not create a permanent `users` record until the submitted email address has been verified and the user has successfully set and confirmed a password.

**FR-ID-027: No Automatic Privilege Escalation**

A newly created account shall not receive administrative or elevated permissions automatically. Role and permission assignment remains outside Identity and belongs to AccessControl or an explicitly approved provisioning workflow.

**FR-ID-028: Profile Handoff**

After successful account creation and authentication, the system shall direct the user to UserManagement profile completion when required. Profile completion is not a prerequisite for authentication; UserManagement determines which features require a completed profile. Identity shall not create or own the user's business profile.

## 5.5 Email Verification

**FR-ID-029: Mandatory Email Verification**

Email verification shall be mandatory for public self-registration.

**FR-ID-030: Short-Lived Verification Link**

Each verification link shall expire 10 minutes after issuance and shall be single-use.

**FR-ID-031: Secure Verification Token Storage**

The system shall store only a secure hash of the verification token in the pending-registration record. The raw token shall never be stored in plaintext or logged.

**FR-ID-032: Explicit Verification Confirmation**

Opening a verification URL shall not by itself complete verification. The flow shall require an explicit user confirmation step to reduce accidental token consumption by email security scanners and link-preview systems.

**FR-ID-033: Resend Verification**

The system shall apply the approved resend policy: first and second resend requests are allowed; the third requires a 6-hour cooldown; the fourth requires a 12-hour cooldown; the fifth requires a 24-hour cooldown; sixth and subsequent requests are blocked until the pending registration expires. Issuing a new verification link shall invalidate the previously issued link. The fifth request is not practically reachable before the pending registration expires; this is an approved limitation. The pending-registration lifetime and the cooldown periods must not be changed to make the fifth request reachable, and resending shall not reset or extend the original 24-hour pending-registration expiration (C-03).

Technical delivery retries are distinct from this resend policy: they are owned by Notifications, do not count toward the resend counter, reuse the same message and token, never create a new token, never reset or extend the pending-registration lifetime, never bypass these cooldowns, and never deliver an expired link as usable. Only an allowed user-initiated resend creates a new token.

**FR-ID-034: Pending Registration State**

The system shall preserve pending-registration state for 24 hours from its creation, or until successful completion. The 10-minute verification-link expiry shall not be interpreted as the pending-registration lifetime. Resending a verification link shall not reset or extend the original 24-hour pending-registration expiration. After 24 hours, the record is expired and cannot complete registration; the user must start a new registration.

**FR-ID-035: Email Address Change Boundary**

Email address changes are not permitted after permanent account creation in MVP. Before account creation, any correction to a pending registration must invalidate the old token and bind a new token to the replacement email and the same pending-registration lifecycle, subject to anti-abuse controls. No custom email normalization policy shall be introduced.

**FR-ID-036: Verification Completion**

After successful email verification, the user shall be asked to set and confirm a password. A permanent user account shall be created only after the password has passed the approved policy and account creation succeeds transactionally.

**FR-ID-037: Post-Registration Authentication**

After successful permanent account creation, the system shall establish the authenticated state and direct the user to UserManagement profile completion when required. A user may authenticate while the general profile is incomplete; UserManagement restricts functions requiring profile completion.

Email delivery infrastructure, delivery-failure handling, and retry mechanisms belong to Notifications. Identity owns the verification workflow, the decision to send, and verification state (C-08).

**FR-ID-038: Pending Registration Expiration**

The system shall expire pending registrations after 24 hours. Expired pending registrations shall not be usable to complete registration and shall require the user to start a new registration. Expired records shall be removed by a Laravel Scheduler task (C-10).

**FR-ID-039: Existing Email Handling**

For an existing verified account, the system shall guide the user toward login or password recovery without disclosing account existence through sensitive public responses. For an incomplete pending registration, the system shall continue the existing pending lifecycle and apply the approved resend policy. Duplicate permanent accounts shall be prevented.

**FR-ID-040: Account Status Enforcement**

Identity shall allow authentication and continued authenticated requests only while the current account status is `active`. It shall reject `inactive` and `suspended` accounts, including on every authenticated request.

**FR-ID-041: Authentication Security Events**

Identity shall define the authentication security event types, determine when authentication events occur, produce and emit the event data with its context to the Audit infrastructure, and cover successful login, failed login, logout, logout from all devices, successful email verification, password reset request, successful password reset, password change, and account suspension/reactivation when performed through an authentication-related workflow. Event metadata shall include timestamp, user ID when available, event type, IP address, and User-Agent when available. Identity shall not create a separate parallel storage system for authentication security events. Secrets shall never be logged.

**FR-ID-042: Authentication Security Event Retention**

Authentication security events stored through the Audit infrastructure shall be retained for 60 days and deleted automatically after that period, except records associated with an ongoing security investigation where the reason for exceptional retention is documented. They shall remain logically distinguishable from medical and general operational audit records.

**FR-ID-043: Login Rate Limiting**

The system shall allow three failed login attempts and then block further attempts for 15 minutes. Protection shall consider both email identity and source IP, while mitigating targeted account lockout and shared-IP impact. Error messages shall not reveal whether an email is registered.

**FR-ID-044: Administrator Provisioning Boundary**

The initial administrator shall be provisioned only through a dedicated Seeder or a dedicated Artisan Command. The exact choice remains open for implementation planning. Public registration shall never grant administrator privileges or allow the user to select an administrator role.

**FR-ID-045: SMTP Delivery**

The initial release shall use SMTP as the approved email transport for verification and password reset. Configuration shall be environment-driven through `.env`; Identity shall not depend on a specific SMTP provider and shall not communicate directly with SMTP providers. Identity determines when an authentication email is required, defines its purpose and type, prepares the required payload, and triggers the notification workflow. Notifications owns email delivery infrastructure, the delivery process, delivery-failure handling, and technical retry mechanisms. A failed delivery must not destroy the pending registration and must not create an unverified permanent account. Technical retries reuse the previously generated message and token, create no new token, and do not reset or extend the pending-registration lifetime. The provider remains unresolved; the architecture should permit a future Mail API provider (C-08).

**FR-ID-046: Sensitive Operation Reauthentication**

The system shall require the current password before a password change, logging out from all devices, or another sensitive security operation explicitly introduced later. Current-password confirmation shall not be required for ordinary profile viewing or editing.

## 5.6 Account Security Operations

**FR-ID-047: Logout From All Devices**

The system shall provide an independent `Logout From All Devices` security option in the user's account security settings. The operation requires the user's current password, revokes all web sessions including the current session, revokes all Sanctum Personal Access Tokens, and requires the user to authenticate again afterward. It is distinct from ordinary logout and from password change (C-04).

**FR-ID-048: Account Status Change Integration**

Identity shall consume internal account-status events emitted by UserManagement and revoke all web sessions and Sanctum Personal Access Tokens for a suspended account. UserManagement shall perform the authorized status change in a transaction and dispatch the event, such as `AccountSuspended` or `AccountReactivated`, only after the transaction commits successfully. Identity shall not write `users.status`, shall not restore revoked sessions or tokens on reactivation, and shall continue checking current status on every authenticated request. Revocation shall not depend on a delayed queue job.

Remember Me is excluded from the MVP. No persistent login cookie shall be issued, and the retained `remember_token` column does not enable the feature.

# 6. Web Authentication Workflow

## 6.1 Login Workflow

The expected workflow is:

```text
Unauthenticated User
        |
        v
Open Login Page
        |
        v
Submit Credentials
        |
        v
Validate Request
        |
        v
Verify Credentials
        |
        v
Check Account Eligibility
        |
        v
Authentication Successful?
        |
      /   \
    Yes    No
     |      |
     v      v
Regenerate  Return Safe
Session     Authentication Error
     |
     v
Establish Authenticated State
     |
     v
Redirect to Approved Destination
```

## 6.2 Login Requirements

- Validate submitted credentials.
- Never store plaintext passwords.
- Do not log submitted passwords.
- Avoid detailed account enumeration.
- Regenerate the session identifier after successful authentication.
- Check account eligibility.
- Apply login rate limiting.
- Prevent open redirect vulnerabilities.
- Use appropriate Laravel authentication mechanisms.

## 6.3 Logout Workflow

The expected logout process:

1. Identify the authenticated session.
2. Terminate the authentication state.
3. Invalidate the session.
4. Regenerate the CSRF token where appropriate.
5. Redirect to an approved public page.
6. Verify that protected resources are no longer accessible through the terminated session.

### Logout From All Devices

`Logout From All Devices` is a separate security operation, not ordinary logout (C-04):

1. Require the authenticated user's current password.
2. Revoke all active web sessions, including the current session.
3. Revoke all Sanctum Personal Access Tokens.
4. Record the authentication security event.
5. Require the user to authenticate again before further access.

The option is presented in account security settings. It must not be merged with ordinary logout or password change.

## 6.4 Session Security

The implementation must consider:

- Session driver.
- Session lifetime.
- Session regeneration.
- Session invalidation.
- Cookie security.
- HTTP-only cookies.
- SameSite policy.
- Secure cookie flag when HTTPS is used.
- CSRF protection.

The approved web session inactivity lifetime is 120 minutes. After inactivity expiry, the user must authenticate again. The final configuration must account for local development and intended deployment environments.

Remember Me is excluded from the MVP. Persistent login cookies (Laravel's "remember me" cookie) must not be implemented. The `remember_token` column remains in the existing migration but does not enable the feature.

---

# 7. API Authentication – Laravel Sanctum

## 7.1 Purpose

Sanctum provides the approved API authentication foundation.

It supports future external applications such as:

- React web clients.
- Flutter mobile applications.
- Other approved API consumers.

The current MVP uses Blade as its primary frontend.

No external API consumer is confirmed for the MVP. Sanctum is therefore approved architectural readiness, not an implemented or tested MVP authentication surface. Dependency installation, configuration, and tested functionality are separate states, and none may be assumed from the other.

## 7.2 Authentication Models

The approved MVP model is:

- Blade web application: Laravel Session Authentication.
- External API clients: Sanctum Personal Access Tokens only when token-based authentication is actually required.
- Future Flutter clients may use Sanctum Personal Access Tokens.

Stateful SPA Authentication is not the default authentication model for the current Blade application. Do not issue Personal Access Tokens to ordinary Blade users.

Do not issue permanent API tokens to every Blade user automatically.

Do not assume every API request must use personal access tokens.

## 7.3 Token Security Requirements

Where personal access tokens are approved:

- Associate each token with its user.
- Apply suitable token abilities.
- Define token naming conventions where useful.
- Define expiration.
- Support revocation.
- Avoid exposing token secrets in logs.
- Never commit token secrets.
- Avoid unnecessary long-lived tokens.
- Review token behavior after password changes and account suspension.

The approved Personal Access Token lifetime is 30 days. Tokens are revocable. Exact abilities and naming conventions remain technical design details subject to least privilege.

## 7.4 Protected API Endpoints

Protected API endpoints must use the appropriate authentication middleware.

Authentication alone is insufficient.

Patient-specific resource access must still be authorized through AccessControl and the relevant Policies.

---

# 8. Password Management Requirements

## 8.1 Password Hashing

Use Laravel-supported password hashing.

Never:

- Store plaintext passwords.
- Use reversible encryption instead of password hashing.
- Create a custom hashing algorithm.
- Return password hashes in API responses.
- Write passwords into logs.

## 8.2 Password Policy

The following policy is approved for the initial MVP release:

| Setting | MVP Policy |
|---|---|
| Minimum length | 8 characters (approved for MVP) |
| Maximum length | 72 bytes measured against UTF-8 encoded bytes |
| Character support | Allow letters, numbers, spaces, symbols, and supported Unicode characters |
| Composition rules | Do not require artificial combinations of uppercase, lowercase, digits, or symbols |
| Password confirmation | Required when setting or changing a password |
| Common/compromised passwords | Common/compromised-password screening is not an approved mandatory MVP requirement; any optional mechanism requires separate approval |
| Periodic password changes | Not required solely because time has passed |
| Compromise response | Require a password change when compromise is suspected or confirmed |

The 8-character minimum and 72-byte maximum are approved MVP decisions. The minimum must be reassessed in V2. MFA is deferred to V2 and is not part of MVP implementation.

The application must accept spaces and supported Unicode characters. The maximum is 72 bytes measured after UTF-8 encoding, not 72 Unicode characters. Reject passwords exceeding 72 bytes; never silently truncate them. Use Laravel-supported bcrypt hashing.

This policy does not authorize custom password hashing or plaintext storage.
## 8.3 Password Change Workflow

1. Receive the authenticated user's request.
2. Verify the current password where required.
3. Validate the new password.
4. Hash the new password securely.
5. Update the credential.
6. Apply the approved session invalidation policy.
7. Apply the approved API token invalidation policy.
8. Record the relevant security event where required.

Password confirmation must follow the same validation rules as password entry. The maximum remains 72 UTF-8 bytes, over-limit input is rejected, and no value is silently truncated.

## 8.4 Password Reset Workflow

```text
User
 |
 v
Request Password Reset
 |
 v
Validate Request
 |
 v
Check Account Status Is Active
 |
 v
Eligible?
 |
+-- No --> Return Generic Response (No Usable Link)
|
+-- Yes
     |
     v
Generate Secure Reset Token
     |
     v
Send Reset Notification
     |
     v
User Opens Reset Link
     |
     v
Validate Token, Expiration and Active Status
     |
     v
Validate New Password
     |
     v
Update Hashed Password
     |
     v
Invalidate Consumed Token
     |
     v
Revoke All Sessions and All PATs
     |
     v
Return Confirmation
```

Use Laravel's supported password broker and reset mechanisms. Password reset links expire after 60 minutes and are single-use.

Only `active` accounts are eligible to receive a usable reset link or to complete a reset. For `inactive` or `suspended` accounts, the public response must remain generic, no usable link may be issued, and completion must be refused. A reset must never change account status; reactivation is performed only through the authorized UserManagement workflow. No administrator password-recovery interface is authorized for the MVP.

Do not build a custom reset-token implementation without an approved architectural reason.

Email delivery must be configured before end-to-end testing.

## 8.5 Password Validation and Confirmation Distinctions

The 72-byte maximum is measured as UTF-8 byte length, not character count. Validation must be verified at the boundary rather than assumed from the rule definition.

Required test expectations:

- An ASCII password exactly at the 72-byte boundary is accepted.
- An ASCII password exceeding the 72-byte boundary is rejected.
- A multibyte Unicode password at the byte boundary is accepted.
- A password below 72 characters but exceeding 72 UTF-8 bytes is rejected.
- Password confirmation follows the same validation rules as password entry.
- Over-limit input is rejected and never truncated.

The following mechanisms are distinct and must not be treated as interchangeable:

| Mechanism | Purpose |
|---|---|
| Current-password confirmation for sensitive actions | Re-authenticates the user for password change, Logout From All Devices, and future approved sensitive security operations |
| Laravel password-confirmation middleware | Framework mechanism that redirects to a confirmation screen for password-confirmed routes |
| Configured `password_timeout` | Duration for which a prior password confirmation is considered recent |

The repository's configured `password_timeout` value must not be changed. The existing configuration must not be treated as automatically satisfying every sensitive-action requirement without verification. The exact validator and confirmation implementation remain unresolved technical matters listed in Section 23.

---

# 9. Account Registration and Provisioning

**Approval status:** This chapter documents the owner-approved public Verify-First registration lifecycle. Implementation still requires explicit task authorization.

## 9.1 Approved Registration Model

The approved initial public onboarding model is public self-registration using the Verify-First approach.

The user proves control of an email address before setting a password and before a permanent account is created.

This approach is intended to avoid creating permanent unverified accounts and to avoid storing passwords for unverified email addresses.

## 9.2 Verify-First Registration Workflow

The required workflow is:

```text
Visitor
   |
   v
Open Registration Page
   |
   v
Submit Email Address Only
   |
   v
Verify Email Syntax Only (No Normalization)
   |
   v
Create/Update Temporary Pending Registration
   |
   v
Send 10-Minute Verification Link
   |
   v
User Opens Link
   |
   v
Show Verification Confirmation Page
   |
   v
User Explicitly Confirms
   |
   v
Validate Token, Expiry and Pending State
   |
   v
Mark Email as Verified for Pending Registration
   |
   v
Show Set-Password Form
   |
   v
Validate Password and Confirmation
   |
   v
Create Permanent User Transactionally
   |
   v
Establish Authenticated State
   |
   v
Redirect to UserManagement Profile Completion
```

### Stage A – Email Submission

- The registration form initially requests only an email address.
- Validate the email syntax for correctness. Do not apply a custom normalization layer, including forced lowercase conversion or whitespace removal; preserve the behavior provided by Laravel and the database (C-02).
- Check for an existing permanent account without exposing unnecessary account-enumeration details.
- Create or update a temporary pending-registration record.
- Do not request or store a password at this stage.
- Send a verification link using the approved notification delivery mechanism.
- Delivery retries are handled by Notifications and must not create a new token or extend the pending-registration lifetime.

### Stage B – Email Verification

- The verification link is valid for 10 minutes from issuance.
- The link is single-use.
- Store only a cryptographic hash of the token.
- Opening the link displays a confirmation page; it must not automatically consume the token.
- Explicit confirmation validates the token, its expiration, and the pending-registration state.
- On success, mark the pending registration as email-verified and allow password setup.
- An expired or invalid token must be rejected safely and provide a route to request a new link, subject to cooldown rules.

### Stage C – Password Setup and Permanent Account Creation

- Ask the verified user to set and confirm a password.
- Validate the approved MVP password policy.
- Create the permanent `users` record only after successful verification and password validation.
- Create the account and consume/complete the pending-registration record within a database transaction.
- Enforce the unique email constraint at database level to handle concurrent registration attempts.
- Never copy a raw verification token or password into logs.
- After successful account creation, establish the approved authenticated state and redirect to UserManagement profile completion.

### Stage D – Pending Registration Cleanup

Pending registrations expire after 24 hours. The 10-minute verification-link lifetime is separate and does not delete the pending-registration record. Expired records are deleted by a Laravel Scheduler task in the target environment (C-10). The scheduler must be configured and running; defining the task does not execute it automatically.

Do not delete or expire pending registrations merely because the 10-minute verification link expires.

## 9.3 Email Correction

If a user needs to correct the email address before completing registration:

1. Validate the replacement email.
2. Invalidate the previous verification token.
3. Update the pending registration to the new email, subject to uniqueness checks.
4. Reset the verification state.
5. Issue a new verification link subject to resend and anti-abuse controls.

The old email address must not remain eligible to complete the same pending registration.

## 9.4 Administrative and Invitation-Based Provisioning

Administrator-created accounts and invitation-based account provisioning are separate from public self-registration. Initial administrator provisioning is restricted to a dedicated Seeder or dedicated Artisan Command; the exact choice remains open. No other administrator or invitation provisioning workflow is authorized by this SRS.

They require separate project-owner approval and must not be introduced implicitly.

Caregiver relationship invitations belong to CareNetwork and must not be duplicated inside Identity.

## 9.5 Account and Profile Separation

Identity creates and authenticates the system account. UserManagement owns the general user profile.

A successful registration does not itself create a patient profile, caregiver relationship, consent record, or role assignment.

A patient may continue to exist without an independent login account, as defined by the master project context.

---

# 10. Email Verification and Notification Integration

## 10.1 Ownership

Identity owns:

- Pending-registration authentication state.
- Verification-token lifecycle.
- Verification-token validation.
- Resend eligibility and cooldown decisions.
- The transition from verified pending registration to permanent account creation.
- Determining when an authentication email is required, its purpose and type, the required message payload, and triggering the notification workflow.

Notifications owns email delivery infrastructure, the delivery process, delivery-failure handling, and technical delivery retries. SMTP is the approved MVP email transport.

Technical retries reuse the same previously generated message and token. They do not count toward the Identity resend counter, do not create a new token, do not reset or extend the 24-hour pending-registration lifetime, do not bypass resend cooldowns, and must not deliver an expired link as usable. Identity owns verification-token lifecycle and the user resend policy; only an allowed user-initiated resend generates a new token.

Identity must not communicate directly with SMTP providers and must not create a separate general notification platform or a parallel email delivery system (C-08).

In-app notifications are deferred to a future release and are not part of the MVP (N-05; `SANAD_PROJECT_CONTEXT.md` Section 23). The MVP notification scope is email-only and covers authentication-related emails, including verification and password-reset emails, together with the technical delivery behavior in this section. Deferring in-app notifications does not remove or weaken any authentication email requirement, and Notifications ownership of email delivery remains unchanged.

Audit owns general audit storage infrastructure, storage and retrieval mechanisms, and audit record querying. Identity defines and emits authentication security events through the Audit infrastructure and must not create a parallel storage system (C-05).

## 10.2 Verification Link Policy

| Setting | Approved MVP Value |
|---|---|
| Verification link lifetime | 10 minutes |
| Token use | Single-use |
| Token storage | Store token hash only |
| Token replacement | A newly issued token invalidates the previous token |
| Confirmation | Explicit confirmation required after opening the link |
| Expiration behavior | Expired link is rejected; pending registration is not automatically deleted solely because the link expired |
| Technical delivery retry | Reuses the same message and token; creates no new token; does not reset or extend the pending-registration lifetime; never delivers an expired link as usable |

## 10.3 Progressive Resend Cooldown Policy

The resend counter applies to resend requests for the same pending registration. The initial verification email is not counted as a resend request. The approved cooldowns are measured from the timestamp of the immediately preceding successful resend; the request becomes eligible only after the full cooldown has elapsed. The 24-hour pending-registration lifetime is retained together with these cooldowns. The fifth request is not practically reachable before the pending registration expires; this limitation is approved (C-03). The pending-registration lifetime must not be extended to make the fifth request reachable, the cooldown periods must not be changed, and the pending-registration expiration must not be reset or extended after a resend.

| Resend request number | Behavior |
|---|---|
| 1st resend | Allowed |
| 2nd resend | Allowed |
| 3rd resend | Allowed only after a 6-hour cooldown |
| 4th resend | Allowed only after a 12-hour cooldown |
| 5th resend | Allowed only after a 24-hour cooldown |
| 6th and later | Blocked until the pending registration expires (24 hours) |

The cooldown must be calculated and enforced server-side. Refreshing the page, opening another browser, or changing devices must not bypass it.

Additional anti-abuse controls:

- Apply appropriate rate limits by email identity and source IP, using the existing framework/database email behavior without a custom normalization layer (C-02).
- Avoid disclosing whether an email belongs to an existing permanent account.
- Persist resend counters and cooldown timestamps; do not rely on browser state.
- Invalidate the previous verification token when a new token is issued.
- Do not reset the resend counter merely because the user refreshes the page or a token expires.
- Do not reset or extend the original 24-hour pending-registration expiration after a resend.
- Reset or close the resend lifecycle only after successful registration completion or after the 24-hour pending-registration lifecycle ends.
- Return a clear, non-sensitive message indicating when another resend may be requested.

The sixth-and-later behavior is approved: block further resend requests until the pending registration expires.

Technical delivery retries are not resend requests. They do not increment the resend counter, do not restart or shorten a cooldown, do not change the token, and do not affect the pending-registration expiration.

## 10.4 Email Delivery Failure

A delivery failure must not mark an email as verified or create a permanent account. A failed delivery must not destroy the pending registration.

Delivery-failure handling and technical retry mechanisms belong to Notifications under the approved delivery policy; Identity must not implement a parallel delivery system (C-08).

Approved technical retry rules:

1. Technical delivery retries do not count toward the Identity resend counter.
2. A technical retry reuses the previously generated verification message and token.
3. A technical retry must not generate a new token.
4. A technical retry must not reset or extend the 24-hour pending-registration lifetime.
5. A technical retry must not bypass the approved resend cooldowns.
6. If the verification link has expired, the retry must not deliver it as a usable link.
7. A new verification token is generated only through an allowed user-initiated resend request.
8. User-initiated resends continue to follow the approved cooldown policy.
9. A new token invalidates the previous token.

Notifications owns delivery retries. Identity owns verification-token lifecycle and the user resend policy. The repository's mail transport configuration is a verification prerequisite: the local log mailer does not demonstrate that SMTP delivery works.

## 10.5 Email Verification Testing

Tests must cover:

- Valid token within 10 minutes.
- Expired token after 10 minutes.
- Token reuse rejection.
- Old token invalidation after resend.
- Explicit confirmation requirement.
- Email correction invalidating the previous token.
- First and second resend behavior.
- Third and fourth cooldown enforcement; the fifth resend is documented as not practically reachable within the 24-hour pending-registration lifetime.
- Resending does not reset or extend the pending-registration expiration.
- Rate-limit enforcement by email and IP.
- No permanent user creation before verification and password setup.
- No password stored in pending-registration records.
- Transactional permanent account creation.
- Delivery failure does not complete verification.
- A technical retry reuses the same message and token and creates no new token.
- A technical retry does not increment the resend counter and does not bypass cooldowns.
- A technical retry does not reset or extend the pending-registration expiration.
- An expired link is never delivered as a usable verification link by a retry.

# 11. Account Eligibility and Lifecycle

## 11.1 Approved Account Status Values and Ownership

The system shall use exactly these account status values:

| Status | Meaning |
|---|---|
| `active` | Account is active and eligible to authenticate, subject to other security controls |
| `inactive` | Account is inactive and not eligible to authenticate |
| `suspended` | Account is temporarily suspended due to an administrative or security decision |

The `status` field is a column on the shared `users` table. Identity owns the `users` table as the authentication principal. UserManagement is the sole authority allowed to modify account status. Identity enforces eligibility and must not directly modify account status. AccessControl does not own account status. No separate account-status table is required (C-06). Do not use `disabled` as a status value.

## 11.2 Eligibility Rules

- Only `active` accounts may establish a new authenticated session.
- Every authenticated web request and protected API request must verify the current account status.
- Requests by `inactive` or `suspended` accounts must be rejected even if an otherwise valid session or token is presented.
- Authentication success does not grant authorization to patient health information or other protected resources.

## 11.3 Session and Token Effects

SANAD AI is a Laravel Modular Monolith. The approved integration mechanism is internal Laravel application events, not a distributed event bus.

Suspension flow:

1. UserManagement performs an authorized status change inside a database transaction.
2. After the transaction commits successfully, UserManagement dispatches an internal event, such as `AccountSuspended`.
3. Identity handles the event and revokes all web sessions and Sanctum Personal Access Tokens for the account.
4. Audit handles the event and records the status transition through its own storage infrastructure.
5. Identity continues checking current `users.status` on every authenticated request.

Reactivation flow:

1. UserManagement changes the status to `active` through its authorized workflow.
2. After a successful commit, it dispatches the corresponding event, such as `AccountReactivated`.
3. Audit records the reactivation.
4. Identity does not restore previously revoked sessions or tokens.
5. The user must authenticate again.

Security and failure behavior:

- Status ownership remains exclusively with UserManagement.
- Identity never writes `users.status`.
- Audit never modifies account status.
- Event dispatch occurs only after a successful database commit.
- Session and token revocation must not depend on a delayed queue job.
- Every authenticated request must still check the current status.
- A failed event delivery must not allow a suspended account to continue accessing protected resources.
- Audit records for status transitions remain logically distinguishable from other audit events.

The exact Laravel class names, listener implementation, session-store-specific revocation technique, and test implementation remain implementation details listed in Section 23.

# 12. Security Requirements

## 12.1 Credential Security

- Use bcrypt through Laravel-supported hashing.
- Enforce a minimum of 8 characters and maximum of 72 UTF-8 bytes.
- Accept spaces, symbols, letters, numbers, and supported Unicode.
- Do not impose artificial composition rules.
- Reject overlong passwords; never silently truncate.
- Never store plaintext passwords or log credentials.
- Store verification and password-reset tokens only as secure hashes where persisted; never log raw tokens.

## 12.2 Session Security

- Use Laravel Session Authentication for Blade.
- Set session inactivity lifetime to 120 minutes.
- Regenerate the session identifier after successful login.
- Invalidate the current session on logout and regenerate the CSRF token where appropriate.
- On password change, revoke all other web sessions while keeping the current session active.
- On forgotten-password reset, revoke all web sessions, including the current session, and require login again.
- On suspension, revoke all active web sessions immediately through the approved internal event contract; revocation must not depend on a delayed queue job.
- Do not implement Remember Me or persistent login cookies. The `remember_token` column is retained but does not enable the feature.
- On Logout From All Devices, require the current password and revoke all web sessions including the current session.
- Preserve CSRF, HttpOnly, SameSite, and HTTPS-dependent Secure cookie protections.

## 12.3 API Token Security

- Use Sanctum Personal Access Tokens only for external API clients when needed.
- Set token lifetime to 30 days.
- Support token revocation.
- Revoke all tokens after password change, password reset, Logout From All Devices, and account suspension. Suspension revocation is triggered by the approved internal event and must not depend on a delayed queue job.
- Protect token secrets and apply least-privilege abilities where appropriate.
- Do not issue unnecessary tokens to Blade users.

## 12.4 Account and Abuse Security

- Only `active` accounts may authenticate or continue authenticated requests.
- Check current account status on every authenticated request.
- Enforce three failed login attempts followed by a 15-minute block, with protection using email identity and source IP.
- Design rate limiting to reduce targeted account lockout and account-wide denial of service, and account for legitimate shared-IP users.
- Do not disclose whether an email address is registered.
- Public registration must not assign administrative privileges.
- Require current-password confirmation for password change and for the `Logout From All Devices` option available in account security settings.
- Issue a usable password-reset link and allow reset completion only for `active` accounts; use generic public responses for `inactive` and `suspended` accounts; never change account status through a reset.
- MFA is deferred to V2 and is not an MVP requirement.

## 12.5 Authentication Security Events and Retention

Identity defines the authentication security event types, determines when authentication events occur, produces and emits the event data, and provides the relevant event context. The required events are successful login, failed login, logout, logout from all devices, successful email verification, password reset request, successful password reset, password change, and account suspension/reactivation when performed through an authentication-related workflow.

Authentication security events must use the Audit infrastructure rather than a separate parallel storage system inside Identity. Audit owns general audit storage infrastructure, storage and retrieval mechanisms, and audit record querying. Authentication business logic must not be transferred from Identity to Audit (C-05).

Metadata shall include timestamp, user ID when available, event type, IP address, and User-Agent when available.

Never log plaintext passwords, password hashes, verification tokens, reset tokens, access tokens, authentication secrets, or other sensitive credentials.

Authentication security events have a 60-day retention period and are deleted automatically thereafter. Records associated with an ongoing security investigation may be retained exceptionally when the reason is documented. This policy applies only to authentication security events and must remain logically distinguishable from medical and general operational audit records.

## 12.6 Healthcare Privacy and Authorization Boundary

A successful login or valid API token does not grant access to patient health information. AccessControl owns roles, permissions, role-permission assignments, RBAC management, and integration with `spatie/laravel-permission` (C-09). AccessControl roles and permissions do not independently replace patient-specific relationship, consent, and policy checks. Business modules are responsible for defining and enforcing the authorization rules for their own resources, and Laravel Policies remain responsible for those decisions.

Having a role such as `caregiver` does not by itself authorize access to a patient's health information. Access must also be validated against the caregiver-patient relationship, consent, relationship status, and domain-specific authorization rules.

# 13. Database and Entity Design Considerations

## 13.1 Core Identity Entity

The initial identity implementation should inspect and reuse Laravel's existing User model and users table if appropriate.

Do not create a duplicate users table or another competing authentication model.

The `users` table carries the `status` account-eligibility column. Identity owns the table as the shared authentication principal; UserManagement is the sole authority allowed to modify account status, and Identity reads and enforces it (C-06). No separate account-status table is required.

Remember Me is excluded from the MVP. The `remember_token` column is retained in the existing Laravel migration and must not be removed solely because the feature is excluded; its presence does not enable persistent login.

## 13.2 Potential Tables

Depending on the approved scope and existing Laravel infrastructure, the Identity domain may use:

- `users`
- `password_reset_tokens`
- `personal_access_tokens` (Sanctum)
- `pending_registrations` (temporary registration state for the approved Verify-First lifecycle; conceptual only)
- Existing session storage where database sessions are selected.

These are potential existing or required infrastructure tables, not an instruction to recreate them.

Account status is stored as the `status` column on `users`; no separate account-status table is required (C-06).

Authentication security events are not stored in a separate Identity table. They use the Audit infrastructure and remain logically distinguishable within it (C-05).

## 13.3 Database Integrity

- Preserve unique authentication identifiers.
- Use appropriate indexes.
- Avoid storing sensitive credentials in plain text.
- Use framework-supported token storage.
- Avoid duplicate user identity records.
- Use migrations for approved schema changes.

## 13.4 Relationship Boundaries

The authenticated User may be associated with a UserProfile in UserManagement.

PatientProfile may optionally reference a User where the business model requires it.

Identity must not own patient-caregiver relationship tables.

---

# 14. Proposed Internal Module Structure

The actual structure must follow the existing repository conventions.

Suggested conceptual structure:

```text
app/
└── Modules/
    └── Identity/
        ├── Providers/
        ├── Controllers/
        │   ├── Web/
        │   └── Api/
        ├── Requests/
        │   ├── Web/
        │   └── Api/
        ├── Services/
        ├── Actions/
        ├── Models/
        ├── Notifications/
        ├── Routes/
        │   ├── web.php
        │   └── api.php
        ├── Resources/
        │   └── views/
        └── Tests/
            ├── Feature/
            └── Unit/
```

Do not create every directory automatically.

Create only the structure required by approved tasks.

The approved Shared UI location is outside the business modules (C-07):

```text
app/
└── Shared/
    └── UI/
        └── Resources/
            └── views/
                ├── layouts/
                └── components/
```

Shared is a shared application area, not an independent business module. Identity and UserManagement consume its layouts and components and must not duplicate them.

## 14.1 Controllers

Controllers should:

- Receive requests.
- Delegate validation.
- Invoke the appropriate authentication operations.
- Return suitable web or API responses.
- Avoid containing complex business logic.

## 14.2 Services and Actions

Use services or focused actions where they add meaningful separation.

Do not introduce generic abstractions around simple Laravel functionality without justification.

## 14.3 Requests

Potential request classes:

- LoginRequest.
- RegisterRequest, if approved.
- ChangePasswordRequest.
- ForgotPasswordRequest.
- ResetPasswordRequest.
- LogoutAllDevicesRequest.
- TokenRequest, if required.

## 14.4 Views

Potential Blade views:

```text
identity::auth.login
identity::auth.forgot-password
identity::auth.reset-password
identity::auth.verify-email
```

Only implement approved views.

Shared layouts and components belong to the common application view layer at `app/Shared/UI`, owned by Shared UI (C-07). Identity must not duplicate them.

---

# 15. Proposed Routes

The exact route names and prefixes must be confirmed before implementation.

## 15.1 Web Routes

| Method | Path | Purpose |
|---|---|---|
| GET | /register | Display email-only registration form (proposed) |
| POST | /register | Create/update pending registration and send verification (proposed) |
| GET | /email/verify/{token} | Display verification confirmation page (proposed) |
| POST | /email/verify/confirm | Confirm email verification (proposed) |
| POST | /email/verification-notification | Request a new verification link under cooldown rules (proposed) |
| GET | /register/password | Display password setup after verification (proposed) |
| POST | /register/password | Complete password setup and permanent account creation (proposed) |
| GET | /login | Display login form |
| POST | /login | Authenticate user |
| POST | /logout | Terminate authenticated session |
| POST | /account/logout-all | Log out from all devices (proposed; requires current password) |
| GET | /forgot-password | Display password reset request |
| POST | /forgot-password | Request password reset |
| GET | /reset-password/{token} | Display reset form |
| POST | /reset-password | Complete password reset |

These paths are conceptual proposals. Confirm route names, middleware, and URL structure against the existing Laravel repository before implementation.

## 15.2 API Routes

Potential API capabilities:

- Authenticate an approved API client.
- Resolve the authenticated user.
- Revoke an approved personal access token.
- Validate API authentication state.

Do not duplicate all web authentication endpoints as API endpoints automatically.

The exact API contract must be agreed upon before implementation.

---

# 16. Validation and Error Handling

Potential authentication errors:

- Invalid credentials.
- Account not eligible to authenticate.
- Invalid or expired reset token.
- Validation failure.
- Unauthenticated request.
- Rate limit exceeded.
- External notification failure.
- Unexpected internal failure.

Requirements:

- Use predictable Laravel responses.
- Keep API error formats consistent.
- Do not expose stack traces.
- Do not expose password hashes.
- Do not expose reset tokens.
- Do not expose internal authentication implementation details.
- Avoid unnecessarily revealing account existence.

---

# 17. Non-Functional Requirements

## 17.1 Security

**NFR-ID-001 – Password Hashing:** Passwords shall be hashed using Laravel-supported bcrypt. Plaintext storage and reversible encryption are prohibited.

**NFR-ID-002 – Password Length:** Passwords shall be at least 8 characters and no more than 72 UTF-8 bytes. Overlong passwords shall be rejected without truncation.

**NFR-ID-003 – Credential Confidentiality:** Passwords, password hashes, raw verification tokens, reset tokens, and API token secrets shall not be exposed in ordinary responses or application logs.

**NFR-ID-004 – Session Fixation Protection:** The session identifier shall be regenerated after successful authentication.

**NFR-ID-005 – Session Termination:** Logout shall invalidate the current authenticated session and regenerate the CSRF token where appropriate.

**NFR-ID-006 – Session Lifetime:** Web sessions shall expire after 120 minutes of inactivity.

**NFR-ID-007 – Token Protection:** Sanctum Personal Access Tokens shall expire after 30 days, be revocable, and be protected from exposure.

**NFR-ID-008 – Abuse Resistance:** Login shall enforce three failed attempts followed by a 15-minute block, using email identity and source IP while mitigating denial-of-service and shared-IP effects. Verification and registration endpoints shall apply appropriate server-side anti-abuse controls.

**NFR-ID-009 – Safe Error Disclosure:** Authentication and registration errors shall not reveal whether an account or email address exists.

**NFR-ID-010 – Account Eligibility:** Current account status shall be checked on every authenticated request; only `active` accounts may proceed.

**NFR-ID-011 – Security Event Logging:** Identity shall define and emit the required authentication security events and metadata to the Audit infrastructure without logging credentials or secrets.

**NFR-ID-012 – Security Log Retention:** Authentication security events stored through the Audit infrastructure shall be retained for 60 days, automatically deleted thereafter, subject to documented investigation exceptions, and remain logically distinguishable from medical and general operational audit records.

## 17.2 Privacy and Authorization Boundaries

**NFR-ID-013 – Authentication/Authorization Separation:** Successful authentication shall not grant unrestricted access to patient data.

**NFR-ID-014 – Least Privilege:** New public accounts shall not receive administrative or elevated permissions automatically.

**NFR-ID-015 – Data Ownership:** Identity shall not duplicate profile, account status administration, role, permission, patient, caregiver relationship, consent, health record, medication, or general audit responsibilities owned by other modules.

## 17.3 Data Integrity

**NFR-ID-016 – Unique Identifier Integrity:** Permanent email identifiers shall be protected by a database-level uniqueness constraint. No custom email normalization layer shall be introduced in MVP; database collation implications must be reviewed.

**NFR-ID-017 – Transactional Account Creation:** Permanent user creation and pending-registration completion shall occur transactionally after email verification and password setup.

**NFR-ID-018 – Verification Token Binding:** Verification tokens shall be bound to one pending-registration record and its initiating email address, stored as hashes, expire after 10 minutes, and be single-use.

**NFR-ID-019 – Pending Registration Lifetime:** Pending registrations shall expire after 24 hours. Expired records shall not complete registration and shall be deleted by a Laravel Scheduler task (C-10).

## 17.4 Maintainability and Compatibility

**NFR-ID-020 – Framework Compatibility:** The module shall use supported Laravel 13 authentication, validation, hashing, session, and Sanctum capabilities rather than introducing a separate authentication framework.

**NFR-ID-021 – Modular Boundaries:** The module shall preserve SANAD AI Modular Monolith boundaries and avoid modifying unrelated modules.

**NFR-ID-022 – Testability:** Authentication, registration, session, token, account eligibility, and security behavior shall be covered by automated tests appropriate to the implemented feature.

## 17.5 Configuration and Deployment

**NFR-ID-023 – Environment-Aware Security:** Session cookies and HTTPS-dependent security settings shall be configured appropriately for local development and deployment.

**NFR-ID-024 – SMTP Configuration:** Initial verification and password-reset email delivery shall use SMTP configured through environment variables. Identity shall not depend on a specific SMTP provider and shall not communicate directly with SMTP providers.

**NFR-ID-025 – Scheduled Task Execution:** Scheduled tasks, including expired pending-registration cleanup and 60-day authentication security event deletion, shall be defined through the Laravel Scheduler and must be configured and running in the target environment. Defining a task does not execute it.

**NFR-ID-026 – Background Processing:** Email delivery processing and failed-delivery retries shall use the Laravel Queue with the database driver. Queue workers must be configured and running in the target environment. Redis is not an MVP dependency.

## 17.6 Approved Refinement Requirements

**NFR-ID-027 – Password Reset Eligibility:** Password reset shall issue a usable link and permit completion only for `active` accounts. `inactive` and `suspended` accounts shall receive generic public responses, shall not receive a usable link, and shall not be able to complete a reset. Password reset shall never change account status.

**NFR-ID-028 – Retry and Resend Separation:** Technical delivery retries shall not count toward the user resend counter, shall reuse the same message and token, shall not create a new token, shall not reset or extend the pending-registration lifetime, shall not bypass cooldowns, and shall not deliver an expired link as usable. Only an allowed user-initiated resend shall generate a new token.

**NFR-ID-029 – Immediate Suspension Revocation:** Session and token revocation after suspension shall be triggered by the approved internal account-status event after the UserManagement transaction commits, and shall not depend on a delayed queue job. Identity shall continue checking current account status on every authenticated request, so failed event delivery cannot preserve suspended access.

**NFR-ID-030 – No Persistent Login:** Remember Me and persistent login cookies shall not be implemented in the MVP. The retained `remember_token` column does not enable the feature.

# 18. Testing Requirements

## 18.1 Web Authentication Tests

Test:

- Guest can view login.
- Valid credentials authenticate.
- Invalid credentials are rejected.
- Session identifier is regenerated.
- Authenticated users access protected routes.
- Guests cannot access protected routes.
- Logout invalidates the session.
- Logout from all devices requires the current password, revokes all web sessions including the current one, and revokes all Personal Access Tokens.
- Logged-out users cannot access protected routes.

## 18.2 Account Eligibility Tests

Account status enforcement is mandatory:

- Active users can authenticate.
- Suspended users cannot establish new sessions.
- `inactive` and `suspended` users cannot establish new sessions.
- Status changes follow the approved session and token policy.
- Suspension revokes all web sessions and all Personal Access Tokens without depending on a delayed queue job.
- Reactivation does not restore previously revoked sessions or tokens; the user must authenticate again.
- Every authenticated request rejects a session or token whose account is no longer `active`.
- A failed status-event delivery does not allow continued access, because the per-request check remains mandatory.
- Audit records the status transitions and keeps them logically distinguishable from other audit events.

## 18.3 Password Tests

For the approved password change and reset workflows:

- Passwords are securely hashed.
- Password changes validate the required information.
- Reset tokens are validated.
- Expired reset tokens are rejected.
- Consumed reset tokens cannot be reused.
- The approved MVP password length and character policy are enforced.
- An ASCII password exactly at the 72-byte boundary is accepted.
- An ASCII password exceeding the 72-byte boundary is rejected.
- A multibyte Unicode password at the byte boundary is accepted.
- A password below 72 characters but exceeding 72 UTF-8 bytes is rejected.
- Password confirmation follows the same validation rules as password entry.
- Passwords are not silently truncated.
- Credential information is not exposed.
- Current-password confirmation for sensitive actions is verified separately from Laravel's password-confirmation middleware and from the configured `password_timeout`.
- The repository's `password_timeout` value is not changed.

## 18.4 API Authentication Tests

For external clients using Sanctum Personal Access Tokens:

- Valid tokens authenticate.
- Invalid tokens are rejected.
- Revoked tokens are rejected.
- Expired tokens are rejected under the approved 30-day expiration policy.
- Token abilities are enforced where applicable.
- Protected endpoints reject unauthenticated requests.

## 18.5 Security Tests

- Login rate limiting works.
- Session fixation protection works.
- CSRF protections are preserved.
- Tokens are not exposed.
- Authentication does not bypass authorization.
- Account enumeration is minimized.

## 18.6 Integration Tests

Verify:

- Authenticated user identity is available through approved Laravel mechanisms.
- UserManagement remains responsible for profiles.
- AccessControl remains responsible for roles and permissions.
- Patient-specific authorization is not granted by authentication alone.

Additional mandatory test coverage:

**Registration and verification**
- Public self-registration without invitation.
- Verify-First sequence and no permanent user before email verification plus password setup.
- `users.name` may be null and registration does not ask for a name.
- Verification link expires after 10 minutes; pending registration remains valid for 24 hours.
- Pending registration expires after 24 hours and cannot complete registration.
- Token is bound to one pending registration and its initiating email; it is single-use and stored only as a hash.
- Opening a link alone does not complete verification; explicit confirmation is required.
- Resend requests 1 and 2 are allowed, the third and fourth cooldown boundaries are enforced, and the fifth is documented as not practically reachable within the 24-hour pending-registration lifetime; sixth and later are blocked until pending-registration expiry.
- Resending does not reset or extend the pending-registration expiration.
- A newly issued token invalidates the previous token.
- Existing verified account and existing pending-registration cases do not disclose account existence.
- Email correction invalidates the old token.
- Delivery failure does not verify an address or create a permanent account.
- A technical retry reuses the same message and token, creates no new token, does not increment the resend counter, does not bypass cooldowns, and does not extend the pending-registration lifetime.
- An expired verification link is never delivered as usable by a retry.
- Duplicate permanent accounts are prevented.
- No custom email normalization is applied.

**Password and reset**
- bcrypt hashing.
- Minimum 8 characters.
- Maximum 72 UTF-8 bytes, including multi-byte Unicode boundary cases.
- ASCII boundary acceptance and over-boundary rejection.
- Passwords below 72 characters but above 72 UTF-8 bytes are rejected.
- Password confirmation follows the same rules as password entry.
- Overlong passwords are rejected and never truncated.
- Spaces, symbols, and supported Unicode are accepted.
- Password reset link expires after 60 minutes and is single-use.
- Password reset issues a usable link and completes only for `active` accounts.
- `inactive` and `suspended` accounts receive generic responses, receive no usable link, and cannot complete a reset.
- Password reset never changes account status.
- Password change requires current password; current session remains active, other sessions and all PATs are revoked.
- Forgotten-password reset revokes all web sessions and all PATs.

**Session and API token**
- Web session expires after 120 minutes of inactivity.
- Login regenerates session identifier; logout invalidates current session.
- PAT expires after 30 days and can be revoked.
- No unnecessary PAT is issued to Blade users.
- Logout from all devices revokes all web sessions and all PATs and requires re-authentication.
- Suspension revokes sessions and PATs through the approved event contract without a delayed queue job; reactivation requires login again.
- Remember Me and persistent login cookies are absent; the `remember_token` column remains but does not enable them.

**Eligibility, rate limiting, events**
- `active` may authenticate; `inactive` and `suspended` may not.
- Every authenticated request checks current account status.
- Three failed logins trigger a 15-minute block with email and IP protections.
- Safe error disclosure and shared-IP behavior are tested.
- All required authentication security event types and metadata are recorded.
- Authentication security events are stored through the Audit infrastructure and remain logically distinguishable.
- Secrets are absent from logs.
- 60-day retention, investigation exception behavior, and scheduled deletion are verified.
- Expired pending registrations are removed by a scheduled task; the scheduler and queue workers are configured in the target environment.

**Integration and provisioning**
- UserManagement owns profile completion and account status administration.
- AccessControl owns RBAC; public registration grants no roles or elevated permissions.
- A `caregiver` role alone does not authorize access to patient health information.
- Notifications owns delivery infrastructure; SMTP is configured through environment variables.
- Technical delivery retries remain distinct from user-initiated resends in tests.
- Repository prerequisites are verified before feature completion: mail transport, DB driver alignment, installed dependencies, and the scheduler/queue runtime.
- Audit owns general audit infrastructure and stores authentication security events emitted by Identity.
- Shared UI owns shared layouts; Identity consumes them without duplication.
- Initial administrator provisioning is limited to a dedicated Seeder or Artisan Command.


---

# 19. Integration Requirements

## 19.1 Identity and UserManagement

Identity establishes the authenticated user.

UserManagement manages general user profile information.

```text
Identity
   |
   v
Authenticated User ID
   |
   v
UserManagement
   |
   v
User Profile
```

Do not duplicate profile information.

### Account Status Integration

UserManagement owns account status. Identity reads status and enforces eligibility; it never writes `users.status`.

```text
UserManagement
   |
   v
Status Change in Transaction
   |
   v
Commit
   |
   v
Dispatch AccountSuspended / AccountReactivated
   |                    |
   v                    v
Identity               Audit
(revoke sessions       (record transition)
 and PATs; per-request
 status check remains)
```

Event dispatch occurs only after a successful commit. Revocation must be immediate and must not depend on a delayed queue job. Reactivation does not restore revoked sessions or tokens; the user authenticates again. A failed event delivery cannot preserve access because every authenticated request re-checks status.

The exact class names, listeners, and session-store-specific revocation technique remain implementation details.

## 19.2 Identity and AccessControl

```text
Authentication
      |
      v
Authenticated User
      |
      v
AccessControl
      |
      v
Roles and Permissions
```

Identity must not implement the role and permission business domain.

AccessControl owns roles, permissions, role-permission assignments, RBAC management, and integration with `spatie/laravel-permission` (C-09).

Business modules define and enforce authorization rules for their own resources. A role such as `caregiver` does not by itself authorize access to a patient's health information; the caregiver-patient relationship, consent, relationship status, and domain-specific rules must also be validated.

## 19.3 Identity and PatientManagement

A patient may or may not have an authentication account.

Identity must support the separation.

## 19.4 Identity and CareNetwork

CareNetwork owns caregiver relationships.

Identity provides the authenticated user identity required for caregiver operations.

An authenticated user is not automatically an authorized caregiver.

---

# 20. Sprint Planning

The following Sprint structure is a planning reference only. It does not authorize any Sprint or task.

No Sprint is automatically authorized by reading this document.

## Sprint 0 – Foundation Inspection and Identity Readiness

### Objective

Understand the existing Laravel project and verify that the required foundation exists.

### Tasks

**Task 0.1 – Inspect Laravel Application**

- Verify Laravel version.
- Inspect project structure.
- Inspect application bootstrap.
- Inspect service providers.

**Task 0.2 – Inspect Authentication Foundation**

- Inspect the existing User model.
- Inspect authentication configuration.
- Inspect existing routes.
- Inspect authentication middleware.
- Identify existing authentication behavior.

**Task 0.3 – Inspect Database**

- Inspect existing users migration.
- Inspect password reset infrastructure.
- Inspect sessions configuration.
- Inspect Sanctum tables and migrations if present.
- Identify possible duplicate schema risks.

**Task 0.4 – Inspect Dependencies**

- Verify Sanctum.
- Verify `spatie/laravel-permission` availability; it is approved architecture for AccessControl and may not yet be installed.
- Verify existing authentication packages.
- Identify unnecessary or conflicting dependencies.

**Task 0.5 – Document Readiness**

- Summarize findings.
- Identify missing components.
- Identify architectural conflicts.
- Recommend the first implementation task.

**Task 0.6 – Inspect Scheduler and Queue Foundation**

- Verify Laravel Scheduler availability and entry point.
- Verify the configured queue driver.
- Confirm that scheduler and queue workers are required in the target environment.
- Record operating configuration requirements.

**Task 0.7 – Record Repository Gaps and Verification Prerequisites**

- Record the configured mail transport and confirm that SMTP delivery is not yet demonstrated.
- Compare the documented MySQL target with `.env.example` and `phpunit.xml` database settings.
- Note collation and email-uniqueness differences between MySQL and SQLite test runs.
- Note the `users.name` NOT NULL versus nullable requirement.
- Confirm whether Sanctum and `spatie/laravel-permission` are installed, merely listed as approved architecture, or absent.
- Confirm the configured `password_timeout` value without changing it.

### Acceptance Criteria

- The existing foundation is understood.
- Existing Laravel components are identified.
- No duplicate authentication infrastructure is introduced.
- Missing prerequisites are documented.
- Repository gaps are recorded as verification prerequisites rather than assumed capabilities.
- Project owner approves the implementation approach.

---

## Sprint 1 – Registration Lifecycle and Core Web Authentication

**Prerequisite:** The approved Verify-First requirements are documented in this SRS; each implementation task still requires separate explicit Project Owner authorization.

### Objective

Establish the approved Verify-First registration lifecycle and secure session-based authentication for the Blade application.

### Tasks

**Task 1.1 – Define Authentication Model Integration**

- Confirm the Laravel User model.
- Confirm authentication identifier.
- Confirm authentication configuration.
- Avoid duplicate identity models.

**Task 1.2 – Implement Login Validation**

- Define login input validation.
- Validate the approved authentication identifier.
- Define safe error behavior.

**Task 1.3 – Implement Login Operation**

- Verify credentials.
- Check account eligibility.
- Establish authenticated session.
- Regenerate session identifier.

**Task 1.4 – Implement Logout**

- Terminate authentication.
- Invalidate session.
- Regenerate CSRF token where appropriate.

**Task 1.5 – Protect Web Routes**

- Apply authentication middleware.
- Protect relevant routes.
- Configure guest-only access.

**Task 1.6 – Implement Verify-First Registration Stages**

- Implement email-only registration submission.
- Create and maintain temporary pending-registration state.
- Implement secure verification-token issuance and hashed storage.
- Implement the explicit verification confirmation step.
- Implement the approved 10-minute link expiry.
- Implement resend requests 1–5 and block sixth and later requests until pending-registration expiry. The fifth request is documented as not practically reachable within the 24-hour lifetime; do not extend the lifetime, change the cooldowns, or reset the pending expiration after a resend.
- Keep Notifications technical delivery retries distinct from user-initiated resends; retries must not create tokens or affect counters, cooldowns, or the pending-registration lifetime.
- Implement password setup after successful verification.
- Create the permanent user transactionally only after verification and password setup.
- Hand off profile completion to UserManagement without duplicating its responsibilities.

**Task 1.7 – Implement Login and Registration Interfaces**

- Create approved Blade login and registration views.
- Display safe validation and cooldown feedback.
- Use shared layouts.
- Do not expose account existence or token secrets.

**Task 1.8 – Implement Authentication and Registration Tests**

- Test successful and failed login.
- Test session regeneration.
- Test protected routes and logout.
- Test the full Verify-First lifecycle.
- Test expired, reused, and replaced verification tokens.
- Test resend cooldown boundaries.
- Test that no permanent account is created prematurely.

### Acceptance Criteria

- Valid users can authenticate.
- Invalid credentials are rejected.
- The approved Verify-First registration flow works end to end.
- No permanent user exists before email verification and password setup.
- Verification links expire after 10 minutes and cannot be reused.
- Resend cooldowns are enforced server-side.
- Sessions are handled securely.
- Protected routes reject guests.
- Logout invalidates the session.
- Relevant tests pass.

---

## Sprint 2 – Password Management and Account Lifecycle

### Objective

Implement approved password and account lifecycle functionality.

### Tasks

**Task 2.1 – Implement Approved MVP Password Policy**

- Enforce bcrypt, a minimum of 8 characters, and a maximum of 72 UTF-8 bytes; reject rather than truncate.
- Allow spaces, symbols, letters, numbers, and supported Unicode.
- Do not impose artificial character-class composition rules.
- Require password confirmation.
- Apply the same validation rules to password confirmation, including the 72-byte limit.
- Do not treat compromised-password screening as a mandatory MVP requirement without separate approval.
- Document the V2 reassessment item.

**Task 2.2 – Implement Password Change**

- Require the current password.
- Keep the current session active.
- Revoke all other web sessions and all Personal Access Tokens.

**Task 2.3 – Configure Password Reset**

- Inspect Laravel password broker.
- Configure required infrastructure.
- Configure the approved 60-minute password-reset token lifetime.
- Issue usable reset links only for `active` accounts.

**Task 2.4 – Implement Reset Request**

- Validate request.
- Trigger approved notification for eligible accounts.
- Return generic public responses that do not disclose account existence or status.

**Task 2.5 – Implement Password Reset**

- Validate token.
- Validate new password.
- Confirm the account is still `active` before completion.
- Update hashed password.
- Invalidate consumed token.
- Revoke all sessions and all PATs.
- Never change account status through the reset.

**Task 2.6 – Account Eligibility and Status Event Integration**

- Implement approved account status checks.
- Enforce `active`, `inactive`, and `suspended` status values and the approved revocation behavior.
- Consume `AccountSuspended` and `AccountReactivated` events dispatched by UserManagement only after commit.
- Revoke sessions and PATs without relying on a delayed queue job.
- Never write `users.status` from Identity.

**Task 2.7 – Password and Lifecycle Tests**

- Test password boundary cases at and beyond 72 UTF-8 bytes.
- Test password confirmation parity.
- Test reset eligibility for `active`, `inactive`, and `suspended` accounts.
- Test suspension revocation and per-request status enforcement.
- Test that no password or reset flow changes account status.
- Test that Remember Me and persistent login cookies are absent.

**Task 2.8 – Implement Logout From All Devices**

- Provide the option in account security settings.
- Require the current password.
- Revoke all web sessions including the current session.
- Revoke all Sanctum Personal Access Tokens.
- Require re-authentication.
- Keep the operation distinct from ordinary logout and password change.

**Task 2.9 – Configure Scheduled Tasks and Queue Processing**

- Define the expired pending-registration cleanup task through the Laravel Scheduler.
- Define deletion of authentication security events after 60 days, respecting documented investigation exceptions.
- Configure database queue processing and failed-delivery retries.
- Document the required scheduler and queue-worker operating configuration.

### Acceptance Criteria

- Password operations use Laravel-supported mechanisms.
- Reset tokens are secure.
- Account eligibility is enforced.
- Password reset issues usable links and completes only for `active` accounts; `inactive` and `suspended` accounts receive generic responses, and no reset changes account status.
- Suspension revocation follows the approved event contract and does not depend on a delayed queue job.
- Logout from all devices works and is distinct from ordinary logout and password change.
- Scheduled tasks and queue processing are configured and documented.
- Sensitive credential data is not exposed.
- Tests pass.

---

## Sprint 3 – API Authentication with Sanctum

### Objective

Establish the approved API authentication mechanism only to the extent an approved external API consumer requires it.

### Scope Note

Architecture readiness is not implemented API authentication. Dependency installation is not configuration, and configuration is not tested functionality. Sanctum support does not by itself authorize issuing tokens, and no external API consumer is confirmed for the MVP. Where no approved consumer exists, do not invent one and do not issue Personal Access Tokens to ordinary Blade users.

### Tasks

**Task 3.1 – Inspect Sanctum Installation and Configuration**

- Confirm whether Sanctum is installed, merely approved as architecture, or absent.
- Record the gap without installing or configuring dependencies.

**Task 3.2 – Confirm API Authentication Model and Consumer**

- Confirm whether an approved external API consumer exists for the MVP.
- Use Sanctum Personal Access Tokens only when token-based authentication is actually required.
- Do not make Stateful SPA Authentication the default for the Blade application.
- Configure the approved 30-day token lifetime only where token issuance is authorized.

**Task 3.3 – Configure Middleware**

Only where an approved consumer requires protected API routes.

**Task 3.4 – Implement Token Issuance**

For approved external API clients only, using the approved Sanctum Personal Access Token model.

**Task 3.5 – Implement Token Revocation**

Only where token issuance is included. Confirm revocation behavior for password change, password reset, Logout From All Devices, and suspension.

**Task 3.6 – Verify Token Expiration and Abilities**

Where applicable, with least-privilege abilities.

**Task 3.7 – Implement API Authentication Tests**

Only for implemented capability. Do not report architecture readiness as tested functionality.

### Acceptance Criteria

- An approved external API consumer is explicitly identified before implementation.
- If no approved consumer exists, the Sprint scope is limited to documented architecture readiness and no API authentication is claimed as implemented.
- Sanctum installation status, configuration status, and tested status are reported separately and accurately.
- If implemented, approved API clients authenticate, invalid API authentication is rejected, revoked tokens are rejected, and appropriate abilities are enforced.
- Authentication remains separate from authorization.
- No Personal Access Token is issued to an ordinary Blade user.

### Owner Review Item

The Sprint 3 acceptance boundary remains ambiguous while no external API consumer is approved: the Sprint may either be deferred or limited to verified architecture readiness. This is a scope decision for the Project Owner and must not be resolved by inventing a consumer or expanding MVP scope.

---

## Sprint 4 – Security Hardening and Integration

### Objective

Verify security and integration boundaries.

### Tasks

**Task 4.1 – Authentication Rate Limiting**

**Task 4.2 – Session Security Review**

**Task 4.3 – Credential Exposure Review**

**Task 4.4 – Token Security Review**

**Task 4.5 – Account Eligibility Review**

**Task 4.6 – UserManagement Integration Verification**

**Task 4.7 – AccessControl Integration Verification**

**Task 4.8 – Authentication Security Event Review**

**Task 4.9 – Regression Testing**

**Task 4.10 – Technical Documentation**

### Acceptance Criteria

- Security controls are verified.
- Integration boundaries are respected.
- No unrelated modules are modified.
- Relevant tests pass.
- Project owner accepts the module.

---

# 21. Definition of Done

The Identity Module is complete only when:

1. All approved requirements are implemented.
2. Core web authentication works.
3. Approved API authentication works where an approved external API consumer exists; otherwise only documented architecture readiness is claimed, never implemented functionality.
4. Password handling is secure.
5. Account eligibility is enforced where applicable.
6. Authentication endpoints are validated.
7. Protected routes are tested.
8. Security requirements are reviewed.
9. Integration boundaries are preserved.
10. Tests pass.
11. Known limitations are documented.
12. The project owner reviews and accepts the implementation.
13. Accepted changes are committed to Git.
14. Logout From All Devices is implemented and distinct from ordinary logout and password change.
15. Authentication security events are emitted by Identity, stored through the Audit infrastructure, and retained for 60 days.
16. Expired pending registrations and expired authentication security events are removed by scheduled tasks.
17. Scheduler and queue-worker operating configuration is documented and verified in the target environment.
18. Password reset issues a usable link and completes only for `active` accounts; `inactive` and `suspended` accounts receive generic responses, and no reset changes account status.
19. Suspension revokes all web sessions and all Personal Access Tokens through the approved internal event contract without depending on a delayed queue job, and every authenticated request re-checks current status.
20. Remember Me and persistent login cookies are not implemented; the retained `remember_token` column is documented as inactive.
21. Technical delivery retries are verified as distinct from user-initiated resends and never deliver an expired link as usable.

Generated code alone does not establish completion.

---

# 22. Decision Register

This register is the authoritative Identity Module decision record for this SRS. The decisions below are approved for MVP unless explicitly marked as deferred or open. Their documentation does not authorize implementation.

## 22.1 Approved Owner Decisions

| ID | Approved decision | Requirements / sections |
|---|---|---|
| D-01 | Public self-registration using Verify-First; no invitation or prior administrator approval required; no automatic admin privileges | 5.4–5.5; 9; 10 |
| D-02 | `users.name` is nullable; registration does not request a name; UserManagement owns profile data; migration strategy remains open | 4; 9; 13; 19 |
| D-03 | AccessControl is a separate module owning roles, permissions, role-permission relationships, RBAC, and `spatie/laravel-permission` integration; a role alone does not grant access to patient health records (C-09) | 2; 4; 12; 13; 19 |
| D-04 | Exact statuses are `active`, `inactive`, `suspended`; `status` is a column on the shared `users` table; UserManagement is the sole write authority and Identity enforces eligibility (C-06) | 4.4; 11; 12; 19 |
| D-05 | bcrypt; minimum 8 characters; maximum 72 UTF-8 bytes; spaces and supported Unicode allowed; no artificial composition rules; reject over-limit values | 8; 12; 17; 18 |
| D-06 | Blade uses Laravel Session Authentication; external API clients use Sanctum PATs when needed; no default Stateful SPA model for Blade | 3; 6; 7 |
| D-07 | SMTP is the approved MVP email transport; configuration is environment-driven; provider remains open; Identity decides and triggers, Notifications owns delivery and retries (C-08) | 5; 10; 17 |
| D-08 | Pending registration lifetime is 24 hours; expired records cannot complete registration and require a new registration | 4; 9; 10; 17 |
| D-09 | Web session lifetime is 120 minutes of inactivity | 6; 12; 17; 18 |
| D-10 | Password-reset link lifetime is 60 minutes; reset token is secure, single-use, and invalidated after use | 5; 8; 12; 18 |
| D-11 | Identity defines and emits the approved authentication security events and metadata; events are stored through the Audit infrastructure; never log secrets (C-05) | 5; 12; 17; 18 |
| D-12 | Notifications owns general notification infrastructure and delivery; Identity owns authentication notification decisions and workflow; failed delivery preserves the pending registration (C-08) | 2; 5; 10; 19 |
| D-13 | Shared UI / Application Shell owns shared layouts and reusable visual components at `app/Shared/UI`; Identity owns authentication views; UserManagement owns profile views (C-07) | 2; 14; 19 |
| D-14 | Verification token is cryptographically secure, single-use, hashed at rest, bound to one pending registration and its initiating email, expires after 10 minutes, and requires explicit confirmation | 4; 5; 9; 10; 12; 18 |
| D-15 | No custom email normalization layer in MVP; preserve existing framework/database behavior and separately enforce uniqueness (C-02) | 4; 5; 9; 13; 18 |
| D-16 | Initial administrator provisioned through either a dedicated Seeder or dedicated Artisan Command; exact choice remains open | 5; 9; 18; 23 |
| D-17 | Technical email delivery retries are owned by Notifications and are distinct from user-initiated resends: they do not affect the resend counter, reuse the same message and token, create no new token, do not reset or extend the 24-hour pending-registration lifetime, do not bypass cooldowns, and never deliver an expired link as usable; only an allowed user resend creates a new token (C-03; C-08) | 5.5; 10; 17.6; 18 |
| D-18 | Remember Me and persistent login cookies are excluded from the MVP; the `remember_token` column is retained and its presence does not enable the feature; may be reconsidered in V2 | 4.1; 4.4; 6.4; 12.2; 13.1; 22.3 |
| D-19 | Password reset eligibility is limited to `active` accounts: no usable link or completion for `inactive` or `suspended` accounts, generic public responses, reset never changes account status, reactivation only through UserManagement, 60-minute link lifetime unchanged, no administrator recovery interface | 5.2; 8.4; 12.4; 17.6; 18.3 |
| D-20 | Account suspension/reactivation integrates through internal Laravel events dispatched only after a committed UserManagement transaction; Identity revokes all sessions and PATs, Audit records transitions, Identity never writes `users.status`, revocation is not queue-dependent, per-request status checks remain mandatory, and no event bus is introduced | 4.4; 5.6; 11.3; 12.2; 18.2; 19.1 |

## 22.2 Approved Operational and Security Decisions

The original OPEN identifiers are retained for traceability only. The following decisions are approved, not unresolved.

| ID | Approved decision | Requirements / sections |
|---|---|---|
| OPEN-01 | Resend requests 1 and 2 allowed; third after 6 hours; fourth after 12 hours; fifth after 24 hours; sixth and later blocked until pending registration expires. The fifth request is not practically reachable within the 24-hour pending lifetime; the lifetime and cooldowns must not be changed (C-03) | 10.3; 18; 23 |
| OPEN-02 | Sanctum Personal Access Tokens expire after 30 days and are revocable | 7; 12; 18 |
| OPEN-03 | Password change: require current password, revoke all other sessions and all PATs, keep current session. Forgotten-password reset: revoke all sessions including current and all PATs | 8; 12; 18 |
| OPEN-04 | Transition from active to suspended revokes all web sessions and PATs, blocks login and further access; reactivation requires login | 11; 12; 18 |
| OPEN-05 | Every authenticated request checks current status; only active accounts proceed | 11; 12; 17; 18 |
| OPEN-06 | Authentication is allowed after registration even if profile incomplete; redirect to UserManagement profile completion when required; UserManagement restricts profile-dependent features | 5; 9; 19 |
| OPEN-07 | MFA deferred to V2; excluded from MVP | 12; 22.3 |
| OPEN-08 | Authentication security events are stored through the Audit infrastructure and retained 60 days, then deleted; documented exception for ongoing investigation; deletion is performed by a scheduled task (C-05, C-10) | 12; 17; 18 |
| OPEN-09 | Three failed login attempts trigger 15-minute block using email identity and IP, with safeguards against targeted lockout and shared-IP impact | 5; 12; 17; 18 |
| OPEN-10 | Email address changes after permanent account creation are excluded from MVP; reconsider in V2 | 9; 22.3 |
| OPEN-11 | Self-service account deletion deferred to V2; excluded from MVP | 22.3 |
| OPEN-12 | Current password required for password change, logout from all devices, and future sensitive security operations; not required for ordinary profile viewing/editing | 8; 12; 18 |
| OPEN-13 | Existing verified accounts are guided to login/password recovery; incomplete pending registrations continue under resend policy; no account enumeration; duplicates prevented | 5; 9; 10; 18 |

## 22.3 Deferred V2 Decisions and Features

| Item | Status | MVP treatment |
|---|---|---|
| Multi-factor authentication (MFA) | Deferred to V2 | Do not implement in MVP; preserve architectural extensibility |
| Email address change after permanent account creation | Deferred to V2 | Not permitted in MVP |
| Self-service account deletion | Deferred to V2 | Not included in MVP; future design must consider caregiver/patient relationships, consent, medical records, and audit obligations |
| Reassessment of 8-character password minimum | Deferred to V2 | 8-character minimum remains approved for MVP |
| Remember Me and persistent login cookies | Excluded from MVP; reconsideration deferred to V2 | Not implemented; `remember_token` column retained but inactive (D-18) |

## 22.4 Decision Governance

- Approved decisions are requirements and must not be relabeled as proposals.
- Deferred V2 features are outside MVP scope.
- Unresolved implementation details must not be assigned invented values.
- Recommendations are not approvals.
- A change to an approved decision requires explicit Project Owner approval and corresponding document revision.
- SRS approval does not authorize implementation, a Sprint, or an individual task.
- Do not invent decision dates or approval authorities.

## 22.5 Approved Architecture Decisions C-01–C-10

The following Project Owner approved architecture and engineering decisions were incorporated into this SRS and into `SANAD_PROJECT_CONTEXT.md`. Their identifiers are retained for traceability and are linked to the existing decision register where applicable.

| ID | Approved decision | Related decisions | Requirements / sections |
|---|---|---|---|
| C-01 | Documentation version management: `SANAD_PROJECT_CONTEXT.md` remains Version 1.2 and this SRS remains Version 3.0; documentation changes are recorded with the actual modification date; versions are not incremented without owner approval | — | Document headers; revision histories |
| C-02 | No custom email-normalization layer and no separate lowercase or whitespace rule; preserve Laravel/database behavior; uniqueness enforced consistently with that behavior | D-15 | 4.1; 4.1.1; 5.5; 9.2; 13; 17.3; 18.6 |
| C-03 | Pending registration remains 24 hours and the link remains 10 minutes; the resend schedule is unchanged; the fifth resend is not practically reachable; the lifetime and cooldowns must not be changed; resending does not reset or extend expiration | D-08; OPEN-01 | 4.1.1; 5.5; 9.2; 10.3; 10.5; 18.6 |
| C-04 | Independent `Logout From All Devices` option in account security settings: current password required, all web sessions including current revoked, all PATs revoked, re-authentication required | OPEN-03; OPEN-12 | 2.1; 5.6; 6.3; 12.2; 12.3; 12.4; 15.1; 18.6 |
| C-05 | Identity owns authentication event types, occurrence, emission, and context; Audit owns general audit storage and retrieval; events use the Audit infrastructure with no parallel Identity storage; 60-day retention with documented investigation exception; no secrets logged; events remain logically distinguishable | D-11; OPEN-08 | 2.2; 5.5; 10.1; 12.5; 17.1; 18.6 |
| C-06 | `status` belongs to the shared `users` table; Identity owns `users` as the authentication principal; UserManagement is the sole write authority; Identity reads and enforces on every authenticated request; no separate account-status table | D-04; OPEN-04; OPEN-05 | 4.1; 4.4; 11; 12.4; 13; 18.6 |
| C-07 | Approved Shared UI location `app/Shared/UI`; Shared is a shared application area, not a business module; owns shared layouts and components including the Guest Layout; Identity and UserManagement consume and do not duplicate them | D-13 | 2.1; 14; 14.4; 18.6 |
| C-08 | Identity determines when an authentication email is required, its purpose and type, the payload, and the trigger; Notifications owns delivery infrastructure, delivery process, failures, and retries; SMTP is the MVP transport; Identity must not contact SMTP providers directly or build a parallel system; failed delivery preserves the pending registration and never creates an unverified permanent account | D-07; D-12 | 2.1; 5.5; 10; 17.5; 18.6 |
| C-09 | AccessControl owns roles, permissions, role-permission assignments, RBAC management, and `spatie/laravel-permission` integration; business modules define and enforce their own authorization; a role alone does not grant access to patient health records | D-03 | 2; 12.6; 19.2 |
| C-10 | Laravel Scheduler and Laravel Queue with the database driver are the approved MVP infrastructure; scheduled tasks cover expired pending-registration deletion, 60-day authentication event deletion, email processing, and failed-delivery retry; scheduler and queue workers must run in production; Redis is not required | D-08; OPEN-08 | 2.5; 3; 3.1; 4.1.1; 10.4; 17.5; 20; 21 |

# 23. Unresolved Matters and Owner Clarifications

The following matters remain unresolved. They are implementation details or genuine ambiguities; they do not negate the approved product decisions elsewhere in this SRS. Each item must be resolved before the affected implementation task is authorized.

| ID | Unresolved matter | Why it matters / affected requirements | Recommendation |
|---|---|---|---|
| U-01 | Exact SMTP provider | Affects verification and password-reset delivery configuration (FR-ID-045; Sections 10 and 17). | Select a provider based on availability, deliverability, and deployment constraints; keep provider configuration outside Identity business logic. |
| U-02 | Initial administrator provisioning: dedicated Seeder or dedicated Artisan Command | Both approaches are approved; the exact one is not (FR-ID-044; D-16). | Choose one during implementation planning after considering deployment and secret-management needs. |
| U-03 | Exact database migration strategy for nullable `users.name` | Affects the existing users schema and data compatibility (D-02; Section 13). | Inspect existing schema and records before proposing a reversible migration; no migration is authorized by this SRS. |
| U-05 | Exact mechanism for revoking all other web sessions and all PATs | Required outcomes are approved, but session storage and revocation implementation are not (OPEN-03, OPEN-04, C-04, D-20). | Inspect the configured session driver and Sanctum storage before selecting an implementation. |
| U-06 | Exact mechanism for per-request account eligibility checks | Every authenticated request must check status; middleware/policy placement is not specified (FR-ID-040; OPEN-05). | Use a centralized Laravel middleware or equivalent shared enforcement point, avoiding duplicated checks. |
| U-08 | Anti-abuse strategy for multiple pending registrations | The system must prevent bypassing resend limits through creating multiple pending registrations, but exact strategy is not specified (FR-ID-043; Sections 9–10). | Evaluate email/IP-based controls and persistence after repository/security review; do not invent a new normalization policy. |
| U-09 | Exact API route names, request/response contracts, and token abilities | REST API style and Sanctum PAT model are approved, but exact route contracts are not (Sections 7 and 15). | Define route contracts in a separately approved technical design/task. |
| U-11 | MySQL and SQLite test-environment alignment, including email uniqueness and collation behavior | Tests run on in-memory SQLite while MySQL is the target database; collation may change uniqueness semantics under the no-normalization policy (C-02; D-15). | Align the test environment or add collation-specific tests before relying on uniqueness results; do not introduce a normalization workaround. |
| U-12 | Exact rate-limiter key composition for the three-attempt, 15-minute login block | The approved values and the email-plus-IP requirement are fixed, but key composition and shared-IP mitigation are not (FR-ID-043; NFR-ID-008). | Determine key composition during implementation planning while preserving the approved values and avoiding targeted lockout amplification. |
| U-13 | Exact password validator and password-confirmation implementation | The 72-byte rule, current-password confirmation, Laravel password-confirmation middleware, and `password_timeout` must be reconciled without changing the configured timeout (D-05; Section 8.5). | Choose supported validation and confirmation mechanisms during implementation planning. |
| U-14 | Actual dependency and runtime configuration status | Sanctum, `spatie/laravel-permission`, SMTP delivery, and scheduler/queue workers are approved architecture but may be absent, unconfigured, or untested (C-08; C-09; C-10; master context Section 16.5). | Inspect and report installation, configuration, and test status separately before any dependent task is authorized. |
| U-15 | Sprint 3 API acceptance scope when no external consumer is approved | The Sprint may be deferred or limited to verified architecture readiness; the boundary is a Project Owner scope decision (Section 20, Sprint 3). | Keep the Sprint unauthorized until the owner confirms the boundary; do not invent an API consumer. |

### Resolved by Approved Architecture Decisions

| ID | Formerly unresolved matter | Resolution |
|---|---|---|
| U-04 | Periodic pending-registration cleanup mechanism | Resolved by C-10: expired pending registrations are deleted by a Laravel Scheduler task. |
| U-07 | Implementation and integration of 60-day security-log retention | Resolved by C-05 and C-10: authentication security events use the Audit infrastructure, and expired events are deleted by a scheduled task with documented investigation exceptions. |
| U-10 | Fifth resend cooldown versus 24-hour pending-registration lifetime | Resolved by C-03: the 24-hour lifetime and the cooldown schedule are both retained; the fifth request is documented as not practically reachable; neither value may be changed, and resending does not extend the pending expiration. |

Cross-document review against `SANAD_PROJECT_CONTEXT.md` Version 1.2 is updated for approved architecture decisions C-01 through C-10 and the 14 November 2026 refinements. Both documents now align on public Verify-First registration, ownership boundaries, account statuses, `users.status` ownership, bcrypt and the 72-byte password limit, session and token lifetimes, revocation behavior including Logout From All Devices and event-based suspension, the resend-policy limitation, the separation of technical delivery retries from user-initiated resends, Remember Me exclusion, password-reset eligibility limited to `active` accounts, SMTP with Notifications ownership, authentication security event ownership and retention, AccessControl boundaries, Shared UI location, Laravel Scheduler and Queue infrastructure, repository gaps, and deferred V2 scope. This finding does not replace the required final owner review.

Additional unresolved technical details are consolidated in U-09, U-11, U-13 and U-14: exact session store, token abilities, API response contracts, deployment-specific cookie settings, database collation behavior, validator implementation, and actual dependency/runtime configuration status must be confirmed before implementation.

## 23.1 OpenCode Implementation Rules

OpenCode must:

1. Read `SANAD_PROJECT_CONTEXT.md` Version 1.2 and this complete specification.
2. Inspect the current repository before making any separately authorized changes.
3. Work only on explicitly authorized Identity tasks.
4. Treat Sections 22.1, 22.2 and 22.5 as approved requirements, Section 22.3 as deferred V2 scope, and Section 23 as unresolved matters.
5. Treat technical delivery retry separation, Remember Me exclusion, password-reset eligibility, and the account suspension integration contract as approved decisions, not unresolved matters or implementation choices.
6. Avoid modifying unrelated modules or the master project context.
7. Preserve existing Laravel implementations and avoid duplicating authentication infrastructure.
8. Follow Laravel conventions and use bcrypt through supported framework functionality.
9. Implement relevant automated tests for each authorized task.
10. Report actual changed files, actual test results, assumptions, and limitations.
11. Stop after completing the specifically authorized task.

OpenCode must never:

- Implement the entire Identity Module from this SRS alone.
- Start a Sprint or another task automatically.
- Modify `SANAD_PROJECT_CONTEXT.md` or unrelated project documents.
- Modify database migrations, install dependencies, or execute development commands unless a specific implementation task explicitly authorizes those actions.
- Duplicate UserManagement, AccessControl, Notifications, Shared UI, or Audit responsibilities.
- Create unnecessary authentication models or custom password hashing.
- Bypass authorization or claim tests passed without running them.
- Commit or push without approval.

# 24. Final Implementation Workflow

The required workflow is:

```text
Master Project Context
          |
          v
Identity Module Specification
          |
          v
Requirements Analysis
          |
          v
Owner Clarification of Open Matters
          |
          v
Sprint Planning
          |
          v
Project Owner Approval
          |
          v
Atomic Task Definition
          |
          v
OpenCode Prompt
          |
          v
Implementation
          |
          v
Code Review
          |
          v
Test Verification
          |
          v
Task Acceptance
          |
          v
Sprint Acceptance
          |
          v
Next Approved Sprint
```

The project owner retains full control over task authorization, Sprint progression, architectural decisions, and final acceptance.

**END OF IDENTITY MODULE SRS — VERSION 3.0**

**Document Control Note:** Version 3.0 incorporates the owner-approved decisions listed in Sections 22.1, 22.2 and 22.5, including the 14 November 2026 refinements: separation of technical delivery retries from user-initiated resends (D-17), Remember Me exclusion (D-18), password-reset eligibility limited to `active` accounts (D-19), and the account suspension/reactivation integration contract (D-20). Deferred V2 features are listed in Section 22.3, and unresolved implementation matters are listed in Section 23. This document is an updated requirements baseline pending independent Senior Software Architect review and Project Owner final acceptance; it is not blanket authorization to implement the module or any Sprint.