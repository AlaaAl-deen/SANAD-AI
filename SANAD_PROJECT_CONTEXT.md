# SANAD AI
## Software Requirements Specification (SRS)

**Project Name:** SANAD AI  
**Tagline:** Real Problems. Smart Solutions.  
**Document Version:** 1.2  
**Previous Version:** 1.1  
**Document Type:** Software Requirements Specification  
**Release Scope:** Hackathon MVP  
**Development Duration:** 10 Days  
**Last Updated:** 14 November 2026  
**Status:** Updated — Pending Project Owner Final Review (Master Context Revision 1.2)

---

# Document Control

| Field | Description |
|---|---|
| Project Name | SANAD AI |
| Document | Software Requirements Specification |
| Version | 1.2 |
| Last Updated | 14 November 2026 |
| Architecture | Modular Monolith |
| Backend | Laravel 13 |
| Frontend | Laravel Blade |
| UI Styling | Tailwind CSS |
| Frontend Interactivity | JavaScript / Alpine.js |
| Database | MySQL |
| Authentication | Laravel Session + Sanctum |
| API Architecture | REST API |
| Intelligence Service | Python + FastAPI |
| AI Strategy | Data Analytics + Rule-Based Engine + AI Summary Agent |
| Machine Learning | Explicitly excluded from MVP |
| Workflow Automation | n8n – Optional |

## 1. Document Revision History

| Version | Changes |
|---|---|
| 1.0 | Initial SRS with React frontend |
| 1.1 | Replaced React with Laravel Blade, introduced module-based views, unified business logic, and retained REST API for future clients |
| 1.2 | Updated master architecture and authentication/security policies to reflect owner-approved Identity review decisions; introduced AccessControl ownership and clarified cross-module boundaries |

## 1.1 Documentation Amendment Record

| Date | Baseline | Change |
|---|---|---|
| 14 November 2026 | 1.2 | Incorporated Project Owner approved architecture decisions C-01 through C-10: email-normalization policy, resend-policy clarification, logout-from-all-devices, authentication security event ownership, `users.status` ownership, Shared UI location, Notifications integration, AccessControl boundaries, and Laravel Scheduler/Queue requirements. Updated Sections 5.4, 6.1.1, 6.11, 7.2, 7.4, 7.6, 8.1, 10.1, 14, 16.2, 18 and 19. |
| 14 November 2026 | 1.2 | Incorporated Project Owner approved refinements: separation of Notifications technical delivery retries from Identity user-initiated resends, Remember Me exclusion from MVP, password-reset eligibility limited to `active` accounts, and the account suspension/reactivation integration contract. Documented password-boundary test expectations, Sprint 3 scope distinctions, and repository gaps as verification prerequisites. Updated Sections 2.7, 6.1.1, 14.1, 15, 16.2, 16.5, 17.4 and 19. |
| 14 November 2026 | 1.2 | Recorded the completed SP-00 API and Sanctum foundation, verified database migration and table state, corrected API rate-limiter behavior, approved the API response envelope (global application still pending), and updated repository verification prerequisites. Added Section 22 (SP-00 Implementation Status); renumbered Final Project Definition to Section 23. Updated Sections 1.1, 9.3, 16.5 and 22. |
| 14 November 2026 | 1.2 | Recorded Project Owner approved SP-01 engineering decisions N-01 through N-14 covering Audit persistence failure policy, failed-login identity HMAC, account security event retention and retention holds, notification delivery tracking and in-app deferral, technical email delivery retries, local and production mail configuration, Audit data at rest and access, correlation identifiers, and Shared UI scope. Added Section 23 (SP-01 Approved Engineering Decisions); renumbered Final Project Definition to Section 24. Recorded legacy in-app notification text conflicts for Project Owner resolution. Updated Sections 1.1, 10.1, 16.5 and 23. |
| 14 November 2026 | 1.2 | Reconciled the documentation with approved decision N-05: marked FR-082 and FR-085 as `Deferred — Future Release`, marked the Section 17.2 in-app notifications item as deferred, documented the Section 10.1 `notifications` entity as future-release only and not required in the MVP, marked the Section 7.6 `Notification access` layout element as deferred, and added the email-only MVP notification scope note to Identity SRS Section 10.1. Authentication email delivery, OPEN-01, N-08, and module ownership boundaries are unchanged. Updated Sections 1.1, 6.11, 7.6, 10.1, 17.2, 23 and Identity SRS Section 10.1. |

The document version remains 1.2 as the approved baseline reference. Any numeric version increment requires Project Owner approval.

---

# 2. Introduction

## 2.1 Purpose

This document defines the functional and non-functional requirements, architecture, interfaces, data structures, security requirements, and acceptance criteria of SANAD AI.

It serves as the primary technical reference for developers, testers, project managers, and AI-assisted development tools.

## 2.2 Project Overview

SANAD AI is an intelligent home healthcare management and monitoring platform designed to support elderly individuals and people living with chronic conditions, initially focusing on diabetes and hypertension.

The platform enables patients and authorized caregivers to manage health records, monitor measurements, organize medications, track adherence, receive informational health alerts, and understand health trends through data analytics and AI-generated summaries.

SANAD AI does not replace physicians, provide medical diagnoses, or independently prescribe or modify treatments.

## 2.3 Problem Statement

Patients with chronic conditions often face:

1. Scattered health information.
2. Inconsistent recording of blood glucose and blood pressure.
3. Difficulty managing medication schedules.
4. Forgotten medication doses.
5. Weak coordination between caregivers.
6. Difficulty understanding health measurement changes.
7. Limited transparency about who recorded or modified information.
8. Difficulty managing multiple patients from one caregiver account.

SANAD AI addresses these challenges through centralized health records, caregiver coordination, medication management, descriptive analytics, rule-based alerts, and AI-assisted health summaries.

## 2.4 Product Vision

To provide an accessible and intelligent home healthcare platform that helps patients and caregivers organize health information, monitor important measurements, and make better-informed decisions in coordination with qualified healthcare professionals.

## 2.5 Project Objectives

- Centralize patient health information.
- Enable authorized caregivers to support multiple patients.
- Record and monitor blood glucose and blood pressure.
- Organize medication schedules and adherence records.
- Identify measurements requiring attention through documented rules.
- Analyze historical health measurements.
- Generate understandable AI-assisted health summaries.
- Maintain secure patient-level access control.
- Provide an accessible and responsive web interface.

## 2.6 MVP Scope

The first release includes:

- User authentication and account management.
- Patient profile management.
- Caregiver profiles and relationships.
- Basic consent and authorization management.
- Blood glucose recording.
- Blood pressure recording.
- Historical measurement records.
- Health dashboards and charts.
- Medication management.
- Medication adherence logging.
- Rule-based informational alerts.
- Descriptive analytics.
- AI Health Summary Agent.
- Laravel–FastAPI integration.
- Responsive Blade web interface.
- REST API for core system operations.
- Audit logging.

## 2.7 Out of Scope

The following capabilities are excluded from the MVP:

- Machine Learning model training and deployment.
- Predictive disease diagnosis.
- Automated clinical risk prediction.
- Automated medication or dosage modification.
- Direct integration with medical devices.
- Hospital and electronic health record integration.
- Native Android or iOS applications.
- Multiple AI agents.
- Telemedicine and video consultation.
- Production-grade clinical decision support certification.
- Remember Me and persistent login cookies (excluded from the MVP; may be reconsidered in V2).

React and Flutter are potential future clients and are not required for the current release.

---

# 3. Definitions and Acronyms

| Term | Definition |
|---|---|
| SANAD AI | Home healthcare management platform |
| MVP | Minimum Viable Product |
| Patient | Individual whose health information is managed |
| Caregiver | Authorized individual supporting a patient |
| Primary Caregiver | Main caregiver associated with a patient |
| Secondary Caregiver | Additional authorized caregiver |
| Temporary Caregiver | Caregiver with time-limited access |
| Patient Representative | Authorized individual acting on behalf of a patient |
| Consent | Recorded authorization for specific actions or access |
| Health Measurement | Recorded health value |
| Data Analytics | Descriptive and statistical analysis |
| Rule-Based Engine | Component evaluating documented conditions |
| AI Agent | Component generating explanations from structured results |
| Blade | Laravel server-side templating engine |
| REST API | HTTP-based application interface |
| FastAPI | Python framework for the intelligence service |
| RBAC | Role-Based Access Control |
| ABAC | Attribute-Based Access Control |
| PWA | Progressive Web Application |

---

# 4. Stakeholders and User Classes

## 4.1 System Administrator

Responsible for technical and general system administration.

Responsibilities:

- Manage user accounts.
- Manage general configuration.
- Manage system-level settings.
- Monitor application activity.
- Review authorized system records.

Administrator privileges must not automatically provide unrestricted access to private health records.

## 4.2 Patient

The individual receiving care.

Responsibilities:

- View personal health information.
- Record measurements.
- Review medication information.
- View alerts and AI summaries.
- Approve or revoke caregiver access when authorized.

A patient may have a profile without an independent login account.

## 4.3 Authorized Patient Representative

An individual with an appropriate recorded authorization to act on behalf of a patient.

Responsibilities:

- Manage permitted patient information.
- Approve caregiver relationships within their authority.
- Manage delegated permissions within the recorded authorization scope.

## 4.4 Primary Caregiver

The main caregiver associated with a patient.

Responsibilities:

- View authorized patient information.
- Record health measurements.
- Manage permitted medication information.
- Review adherence records.
- View alerts and summaries.
- Coordinate care with other authorized caregivers.

Primary Caregiver status does not automatically grant legal authority to consent on behalf of the patient.

## 4.5 Secondary Caregiver

An additional caregiver with explicitly assigned patient-level permissions.

## 4.6 Temporary Caregiver

A caregiver with time-limited access that expires automatically.

---

# 5. System Overview and Architecture

## 5.1 Product Perspective

SANAD AI consists of two principal application environments:

1. Laravel application: Backend, web interface, and REST API.
2. Independent Python intelligence service: Analytics, rule evaluation, and AI summaries.

MySQL is the primary database managed by Laravel.

## 5.2 Architectural Style

The system shall adopt a Modular Monolith architecture.

All core business modules reside in one Laravel application while maintaining separation of responsibilities.

Each module shall contain its own relevant business logic, routes, controllers, models, services, and views.

## 5.3 Presentation Architecture

Laravel Blade shall be the primary frontend technology for the MVP.

The web interface shall use:

- Blade templates.
- Tailwind CSS.
- JavaScript.
- Alpine.js where useful.
- A suitable charting library.

The interface shall communicate with Laravel through standard web routes and server-rendered responses.

For asynchronous interactions, JavaScript may consume the Laravel REST API.

## 5.4 Backend Architecture

Laravel shall provide:

- Web controllers.
- API controllers.
- Business services.
- Models and relationships.
- Validation requests.
- Authorization policies.
- Database migrations.
- API resources and responses.
- Integration clients.
- Audit services.
- Scheduled tasks through the Laravel Scheduler.
- Queued background jobs through the Laravel Queue using the database driver.

## 5.5 Intelligence Architecture

Python/FastAPI shall provide:

- Data validation.
- Data quality assessment.
- Data preprocessing.
- Descriptive analytics.
- Trend analysis.
- Medication adherence analytics.
- Rule-based evaluation support.
- AI Health Summary Agent.

The intelligence service shall not directly connect to the Laravel MySQL database.

## 5.6 High-Level Architecture

```text
                   USERS
                     |
                     v
              LARAVEL BLADE UI
            Tailwind + JavaScript
                     |
                     v
              LARAVEL APPLICATION
                     |
       +-------------+-------------+
       |             |             |
       v             v             v
    WEB LAYER     API LAYER    BUSINESS LOGIC
       |             |             |
       +-------------+-------------+
                     |
                     v
                  MySQL
                     |
                     |
             Laravel HTTP Client
                     |
                     v
              PYTHON FASTAPI
                     |
          +----------+----------+
          |          |          |
          v          v          v
      Analytics   Rule Engine  AI Agent
          |          |          |
          +----------+----------+
                     |
                     v
             STRUCTURED RESPONSE
                     |
                     v
                  LARAVEL
                     |
                     v
               BLADE INTERFACE
```

## 5.7 Single Source of Truth

Laravel shall remain the single source of truth for:

- Users.
- Patient profiles.
- Caregiver relationships.
- Consent.
- Health records.
- Medication records.
- Authorization.
- Audit records.

The intelligence service shall process only the data explicitly submitted to it through authorized requests.

---

# 6. Functional Requirements

The following requirements retain the identifiers and scope established in version 1.0.

## 6.1 Identity and Authentication

### FR-001: User Registration

The system shall allow any person to initiate public self-registration through the approved verify-first flow. Public registration shall not grant administrative privileges or patient-data access.

### FR-002: User Login

The system shall allow registered users to authenticate.

### FR-003: Web Authentication

The Blade web interface shall use Laravel session-based authentication.

### FR-004: API Authentication

Protected REST API endpoints shall use Laravel Sanctum authentication.

### FR-005: Logout

Users shall be able to terminate their authenticated session.

### FR-006: User Profile

User profile information shall be managed by UserManagement. Identity shall not require a name during registration; `users.name` shall be nullable. Users may authenticate before completing their general profile, with profile completion requirements enforced by UserManagement.

### FR-007: Account Status

The system shall support exactly these account states: `active`, `inactive`, and `suspended`. UserManagement owns status administration; Identity enforces authentication eligibility.

### 6.1.1 Approved Identity Authentication and Security Policies

The following policies are approved project-owner decisions for the initial release. They also incorporate approved architecture decisions C-01 through C-10; decision traceability is maintained in the Identity Module SRS, Section 22.5.

**Public registration and verification-first lifecycle**

- Registration is public; any person may initiate registration without an invitation or prior administrator approval.
- The user first submits an email address. The system sends a verification link. After successful verification, the user proceeds with the remaining registration steps, including password creation. A permanent account is created only after the approved flow is completed.
- Public registration never grants administrative privileges. Authentication does not imply authorization to access patient health information.
- A verification token is bound to exactly one `pending_registration` and the email address used to initiate it. It must be cryptographically secure, unpredictable, single-use, and expire after 10 minutes.
- A pending registration remains valid for 24 hours. Expiration of the verification link does not immediately delete the pending registration. After the pending registration expires, the user must initiate a new registration.
- Expired pending registrations must be cleaned up periodically by a Laravel Scheduler task (C-10). The scheduler must be configured and running in the target environment; defining the task does not execute it automatically.
- Email already associated with a verified account must not create another account; guide the user toward login or password recovery without revealing sensitive account-existence information. An existing incomplete pending registration must be handled using the approved resend policy. Prevent duplicate permanent accounts.
- Email normalization (C-02): do not introduce an independent Identity normalization policy, and do not impose a separate lowercase conversion or whitespace-removal rule. Preserve existing Laravel and database behavior. Email uniqueness must still be enforced consistently with the selected framework and database behavior; database-collation implications require review before implementation.

**Email verification resend policy**

| Resend request | Approved policy |
|---|---|
| First request | Allowed |
| Second request | Allowed |
| Third request | 6-hour cooldown |
| Fourth request | 12-hour cooldown |
| Fifth request | 24-hour cooldown |
| Sixth and subsequent requests | Blocked until the pending registration expires |

Resend counters and cooldown timestamps must be persisted server-side. Refreshing the page, opening another browser, or changing devices must not bypass the policy. Issuing a new verification token invalidates the previous token.

**Approved clarification (C-03):** the 24-hour pending-registration lifetime is retained together with the resend waiting periods above. The fifth request is not practically reachable before the pending registration expires. The pending-registration lifetime must not be extended to make the fifth request reachable, the cooldown periods must not be changed, and the pending-registration expiration must not be reset or extended after a resend. This limitation is approved and must not be reinterpreted.

After pending-registration expiration, the user starts a new registration and a new resend cycle. The implementation must prevent abuse through multiple temporary registrations.

**Email delivery retry versus user-initiated resend (approved)**

Technical delivery retries and user-initiated verification resends are separate mechanisms with different owners and different effects:

| Aspect | Technical delivery retry (Notifications) | User-initiated resend (Identity) |
|---|---|---|
| Owner | Notifications delivery infrastructure | Identity verification-token and resend policy |
| Resend counter | Does not count toward the approved resend counter | Counts toward the approved resend counter |
| Token | Reuses the previously generated verification message and token | Generates a new token; the previous token is invalidated |
| Pending-registration lifetime | Must not reset or extend the 24-hour lifetime | Must not reset or extend the 24-hour lifetime |
| Cooldowns | Must not bypass the approved resend cooldowns | Governed by the approved resend cooldowns |
| Expired link | Must not be delivered as a usable verification link | A new link is issued only within the approved policy |

Only an allowed user-initiated resend request creates a new verification token. The approved cooldowns and the 24-hour pending-registration lifetime remain unchanged, and technical retries never restore usability to an expired verification link.

**Credentials and password policy**

- Use Laravel bcrypt password hashing for the initial release.
- Minimum password length: 8 characters.
- Maximum password length: 72 bytes, measured as UTF-8 byte length, not character count.
- UTF-8/Unicode characters, spaces, symbols, letters, and numbers are allowed.
- Do not impose artificial character-composition requirements.
- Reject passwords exceeding 72 bytes; never silently truncate.
- Do not reinterpret the byte limit as a 72-character limit.
- Password confirmation must follow the same validation rules as password entry.

**Password reset and sensitive operations**

- Password reset links expire after 60 minutes.
- Reset tokens must be cryptographically secure, unpredictable, single-use, and invalidated immediately after a successful reset.
- Only `active` accounts are eligible to receive a usable password-reset link or to complete a password reset. For `inactive` or `suspended` accounts, no usable link is issued and completion is refused.
- Public password-reset responses must be generic and must not disclose account existence or account status.
- A password reset must never change account status. Reactivation is performed only through the authorized UserManagement workflow.
- No administrator password-recovery interface is authorized for the MVP.
- Require the current password before changing the password, logging out from all devices, or performing future sensitive security operations.
- Do not require current-password confirmation for ordinary profile viewing or editing.
- Current-password confirmation is distinct from Laravel's password-confirmation middleware and from the configured `password_timeout`. The repository's configured value must not be changed, and the existing configuration must not be treated as satisfying every sensitive-action requirement without verification.

**Logout From All Devices (C-04)**

- `Logout From All Devices` is an independent security option available in the user's account security settings.
- The option must not be confused with ordinary logout or with password change.
- The user must provide their current password before the operation.
- All web sessions must be revoked, including the current session.
- All Sanctum Personal Access Tokens must be revoked.
- The user must authenticate again afterward.

**Web sessions and API tokens**

- Web authentication uses Laravel Session Authentication. Session lifetime is 120 minutes of inactivity; after expiration, the user must authenticate again.
- External API clients use Sanctum Personal Access Tokens only when needed. Tokens expire after 30 days and are revocable. Future Flutter clients may use this mechanism.
- Do not make Stateful SPA Authentication the default for the Blade application.
- Remember Me is excluded from the MVP. Persistent login cookies must not be implemented. Laravel's `remember_token` column is retained in the existing migration; its presence does not enable the feature. Remember Me may be reconsidered in V2.
- No external API consumer is confirmed for the MVP. Sanctum support is architecture readiness for approved future clients, not an implemented or tested MVP surface, and Personal Access Tokens must not be issued to ordinary Blade users.

**Session and token invalidation**

- When an authenticated user changes their password: revoke all other active web sessions and all existing Personal Access Tokens, but keep the current web session active.
- When a user resets a forgotten password: revoke all web sessions, including the current session, and all Personal Access Tokens; require authentication again.
- When an account changes from `active` to `suspended`: revoke all active web sessions and Personal Access Tokens, block future login, and prevent further authenticated access. After reactivation, the user must authenticate again.
- When a user performs Logout From All Devices: revoke all web sessions including the current session and all Personal Access Tokens, and require authentication again.
- Every authenticated request must check that account status is `active`. Reject requests for `inactive` or `suspended` accounts even if a session or token otherwise appears valid.
- Immediate session and token revocation must not depend on a delayed queue job. A failed event delivery must not allow a suspended account to continue accessing protected resources; the per-request status check remains mandatory regardless of event handling.

**Account suspension and reactivation integration contract (approved)**

SANAD AI is a Laravel Modular Monolith. The conceptual integration mechanism is internal Laravel application events, not a distributed event bus.

- UserManagement performs an authorized account-status change inside a database transaction.
- After the transaction commits successfully, UserManagement dispatches an internal account-status event, such as `AccountSuspended`.
- Identity consumes the suspension event and revokes all web sessions and Sanctum Personal Access Tokens for the account.
- Audit consumes the event and records the status transition through its own storage infrastructure; these records remain logically distinguishable from other audit events.
- On reactivation, UserManagement changes the status to `active` through its authorized workflow and dispatches the corresponding event, such as `AccountReactivated`, after a successful commit. Audit records the reactivation, and Identity does not restore previously revoked sessions or tokens; the user must authenticate again.
- Status ownership remains exclusively with UserManagement. Identity never writes `users.status`, and Audit never modifies account status.
- The exact Laravel class names, listener implementation, session-store-specific revocation technique, and test implementation remain implementation details.

**Account status and profile completion**

- Account status values are exactly `active`, `inactive`, and `suspended`.
- The `status` field belongs to the shared `users` table. Identity owns the `users` table as the authentication principal. UserManagement is the sole authority permitted to modify account status. Identity reads status and enforces authentication eligibility but must not modify it directly. No separate account-status table is required (C-06).
- UserManagement owns account status administration and changes. Identity checks status and enforces authentication eligibility. AccessControl does not manage account status.
- Only `active` accounts are eligible for authentication and authenticated access; `inactive` and `suspended` accounts must be rejected, including on every authenticated request.
- A user may authenticate after completing registration and verifying email even if their general profile is incomplete. Redirect to profile completion when required; UserManagement determines completion requirements and functionality requiring a complete profile remains restricted as appropriate. Identity remains responsible for authentication only.

**Login protection**

- Allow 3 failed login attempts, then block further attempts for 15 minutes.
- Apply protection using both email identity and IP address, while avoiding easy denial of service against a targeted user and considering legitimate users who share an IP.
- Error messages must not disclose whether an email address is registered.

**Email delivery and notification ownership**

- SMTP is the approved email transport for MVP verification and password reset.
- Mail configuration is environment-driven through `.env`; Identity must not depend on a specific SMTP provider, and Identity must not communicate directly with SMTP providers.
- The SMTP provider is undecided. Architecture should permit a future Mail API provider without redesigning Identity business logic.
- Identity determines when an authentication email is required, defines its purpose and type, prepares the required message payload, and triggers the appropriate notification workflow.
- Notifications owns email delivery infrastructure, the delivery process, delivery-failure handling, and technical delivery retries. Identity must not implement a parallel email delivery system (C-08).
- Failed email delivery must not destroy the pending registration and must not create an unverified permanent account. Delivery failures and technical retries are handled by Notifications under the approved delivery policy; a retry reuses the same message and token, does not count toward the Identity resend counter, does not create a new token, and does not reset or extend the pending-registration lifetime.

**Initial administrator provisioning**

- The initial administrator must be provisioned through either a dedicated Seeder or a dedicated Artisan Command. The exact mechanism is not finalized.
- Public users cannot register as administrators. Registration must never grant administrator privileges or administrative permissions by default.

**Deferred capabilities**

- Multi-factor authentication (MFA) is deferred to V2; keep the architecture extensible without implementing MFA in the initial release.
- Email address changes are not permitted in the initial release; reconsider in V2.
- Self-service account deletion is deferred to V2. Future deletion must consider relationships, consent, medical records, and audit obligations.

**Authentication security log retention**

- Identity owns the definition of authentication security event types, determines when authentication events occur, produces and emits the event data, and provides the relevant event context.
- Audit owns general audit storage infrastructure, storage and retrieval mechanisms, audit record querying, and general audit infrastructure responsibilities (C-05).
- Authentication security events must use the Audit infrastructure rather than a separate parallel storage system inside Identity. Authentication business logic must not be transferred from Identity to Audit.
- Authentication security events have a 60-day retention period, after which they are automatically deleted. Records associated with an active security investigation may be retained exceptionally when the reason is documented.
- Passwords, verification tokens, access tokens, and secrets must never be written into logs.
- Authentication security events must remain logically distinguishable from medical and general operational audit records.
- This retention policy applies only to authentication security events, not to medical records or other modules' audit logs.


## 6.2 Patient Management

### FR-008: Create Patient Profile

Authorized users shall be able to create patient profiles.

Information may include:

- Full name.
- Date of birth.
- Gender, where required.
- Contact information.
- Relevant health information.
- Emergency contact.
- Profile status.

### FR-009: Update Patient Profile

Authorized users shall be able to update patient information.

### FR-010: View Patient Profile

The system shall display patient information according to permissions.

### FR-011: Multiple Patient Management

An authorized caregiver shall be able to manage multiple patients.

### FR-012: Patient Without Login

The system shall support patient profiles without independent user accounts.

### FR-013: Patient Record Status

The system shall support active and archived patient records.

## 6.3 Care Network Management

### FR-014: Caregiver Profile

Users shall be able to maintain caregiver-related information.

### FR-015: Caregiver Invitation

Authorized users shall be able to invite caregivers to a patient's care network.

### FR-016: Caregiver Access Request

Caregivers shall be able to submit access requests where permitted.

### FR-017: Approval Process

Relationships shall not become active until the required authorization and acceptance steps are completed.

### FR-018: Caregiver Roles

The system shall support Primary, Secondary, and Temporary Caregiver roles.

### FR-019: Relationship-Based Permissions

Permissions shall be assigned separately for each patient-caregiver relationship.

### FR-020: Multiple Caregivers

A patient may have multiple authorized caregivers.

### FR-021: Multiple Patients

A caregiver may be associated with multiple patients.

### FR-022: Temporary Access Expiration

Temporary access shall expire automatically according to the configured date.

### FR-023: Revoke Access

Authorized users shall be able to revoke caregiver access.

### FR-024: Care Network History

Important relationship changes shall be recorded.

## 6.4 Consent Management

### FR-025: Record Consent

The system shall record patient-related authorization.

### FR-026: Consent Scope

Consent shall specify the permitted data categories and actions.

### FR-027: Consent Actor

The system shall record who granted the authorization.

### FR-028: Consent Revocation

Authorized individuals shall be able to revoke applicable consent.

### FR-029: Consent History

Consent creation and revocation history shall be preserved.

### FR-030: Authorization Validation

The backend shall validate authorization before granting protected access.

## 6.5 Health Records and Monitoring

### FR-031: Blood Glucose Recording

Authorized users shall be able to record glucose measurements.

### FR-032: Blood Pressure Recording

Authorized users shall be able to record systolic and diastolic measurements.

### FR-033: Additional Measurements

The architecture should support future heart rate and weight measurements.

### FR-034: Measurement Validation

The system shall validate data types, formats, units, and required fields.

### FR-035: Measurement Timestamp

The system shall distinguish measurement time from recording time.

### FR-036: Measurement History

Authorized users shall be able to view historical measurements.

### FR-037: Measurement Filtering

Measurements shall be filterable by type and date range.

### FR-038: Measurement Modification

Authorized users may correct measurements while preserving audit information.

### FR-039: Measurement Deletion

Deletion shall follow appropriate authorization and retention policies.

## 6.6 Dashboard and Visualization

### FR-040: Patient Dashboard

The system shall provide a patient-specific dashboard.

### FR-041: Latest Measurements

The dashboard shall display the latest available measurements.

### FR-042: Historical Charts

The system shall display historical measurement charts.

### FR-043: Date Range Selection

Users shall be able to select an analysis period.

### FR-044: Health Overview

The dashboard shall show available descriptive summaries and indicate insufficient data where applicable.

## 6.7 Medication Management

### FR-045: Add Medication

Authorized users shall be able to add medication records.

### FR-046: Update Medication

Authorized users shall be able to update permitted medication information.

### FR-047: Medication Schedule

The system shall support medication schedules.

### FR-048: Medication Status

The system shall support Active, Paused, and Completed states.

### FR-049: Medication Adherence Log

The system shall support Taken, Skipped, and Unconfirmed events.

### FR-050: Adherence History

Authorized users shall be able to review medication adherence history.

### FR-051: Adherence Calculation

The system shall calculate descriptive adherence indicators using available schedule and event records.

### FR-052: Medication Reminders

The system shall support basic reminders.

### FR-053: Medication Safety

The system shall not automatically change medication instructions or dosage.

## 6.8 Rule-Based Health Alerts

### FR-054: Rule-Based Evaluation

The system shall evaluate eligible measurements against documented rules.

### FR-055: Alert Generation

The system shall generate informational alerts when applicable conditions are met.

### FR-056: Alert Severity

Alerts shall support Informational, Warning, and High Priority classifications.

### FR-057: Alert Explanation

Each alert shall identify the evaluated measurement, rule, time, and reason.

### FR-058: Alert History

The system shall preserve alert history.

### FR-059: Alert Acknowledgment

Authorized users shall be able to acknowledge alerts.

### FR-060: Rule Configuration

Rules shall be configurable and versioned.

### FR-061: Rule Source

Each clinical rule shall have a documented source and review status.

## 6.9 Data Engineering and Analytics

### FR-062: Data Validation

FastAPI shall validate incoming analytical payloads.

### FR-063: Data Quality Assessment

The service shall identify missing values, duplicates, invalid formats, and inconsistent units.

### FR-064: Data Cleaning

The service may perform documented analytical preprocessing without modifying original records.

### FR-065: Descriptive Statistics

The service shall calculate appropriate statistical indicators.

### FR-066: Trend Analysis

The service shall analyze measurement changes over time.

### FR-067: Measurement Comparison

The service shall support comparison between selected periods where data is sufficient.

### FR-068: Medication Adherence Analytics

The service shall calculate adherence indicators.

### FR-069: Data Quality Reporting

The service shall return data quality information.

### FR-070: Analytical Reproducibility

Analytical operations shall be documented and reproducible.

### FR-071: No Machine Learning

The MVP shall not train, deploy, or rely on Machine Learning models.

## 6.10 AI Health Summary Agent

### FR-072: Generate Health Summary

Authorized users shall be able to request AI-assisted health summaries.

### FR-073: Structured Input

The AI Agent shall receive structured, authorized analytical results.

### FR-074: Summary Content

The summary may explain measurement trends, descriptive changes, adherence, alerts, and data limitations.

### FR-075: Evidence-Based Generation

The AI Agent shall not invent measurements or patient history.

### FR-076: Non-Diagnostic Behavior

The AI Agent shall not diagnose, prescribe, or modify treatments.

### FR-077: Uncertainty Communication

The AI Agent shall clearly communicate missing information and uncertainty.

### FR-078: Structured Response

The Agent shall return structured results containing summary text, observations, data quality, and limitations.

### FR-079: AI Failure Handling

AI provider failure shall not prevent core health record operations.

### FR-080: Summary History

The backend shall store generated summaries with patient, requester, and period references.

### FR-081: Summary Access Control

Only authorized users shall access patient summaries.

## 6.11 Notifications

Identity determines when an authentication-related notification is required, defines the notification purpose and type, prepares the required payload, and triggers the appropriate notification workflow. The Notifications module owns email delivery infrastructure, the delivery process, delivery-failure handling, and retry mechanisms. Identity shall not communicate directly with SMTP providers or implement a separate parallel email delivery system. SMTP is the approved MVP email transport for verification and password reset; the SMTP provider remains undecided.

In-app notifications are deferred to a future release (N-05). The MVP notification scope is email-only. Authentication-related emails, including verification and password-reset emails, remain in the MVP and are not affected by this deferral.

### FR-082: In-App Notifications

**Status:** Deferred — Future Release (N-05). Not an MVP implementation requirement; the original functional intent is preserved for future reconsideration.

The system shall provide relevant in-app notifications.

### FR-083: Medication Notifications

The system shall support configured medication reminders.

### FR-084: Alert Notifications

The system shall notify authorized users of relevant informational alerts.

### FR-085: Notification Status

**Status:** Deferred — Future Release (N-05). Read/unread notification state management and in-app notification persistence are not included in the MVP; authentication email delivery is unaffected.

Notifications shall support read and unread states.

## 6.12 Reports

### FR-086: Patient Health Report

The system should support basic patient health reports.

### FR-087: Report Contents

Reports may include measurements, statistics, adherence, alerts, and AI summaries.

### FR-088: Report Export

The system should support printing or PDF export when implementation time permits.

## 6.13 Audit and Activity Logging

### FR-089: Audit Events

Important activities shall be recorded.

### FR-090: Actor Identification

Audit records shall identify the responsible user or system component.

### FR-091: Timestamp

Audit records shall include timestamps.

### FR-092: Activity Types

Audit events shall include important patient, consent, caregiver, measurement, medication, alert, and AI activities. Identity defines the authentication security event types, determines when they occur, and emits the event data with its context to the Audit infrastructure: successful login, failed login, logout, logout from all devices, successful email verification, password reset request, successful password reset, password change, and account suspension/reactivation when performed through an authentication-related workflow. Authentication event metadata should include timestamp, user ID when available, event type, IP address, and User-Agent when available. Never log plaintext passwords, reset or verification tokens, authentication secrets, or sensitive credentials. Authentication security events are stored through the Audit infrastructure and must remain logically distinguishable from medical and general operational audit records. Retain authentication security events for 60 days and automatically delete expired records. Records associated with an ongoing security investigation may be retained exceptionally when the reason is documented. This retention policy does not automatically apply to medical records or other modules' audit logs.

### FR-093: Audit Protection

Ordinary users shall not be able to modify or delete audit records.

---

# 7. Frontend Requirements – Laravel Blade

## 7.1 Frontend Technology

The MVP frontend shall be implemented using:

- Laravel Blade.
- Tailwind CSS.
- JavaScript.
- Alpine.js where necessary.
- A charting library for measurement visualization.

React is not required for the MVP.

## 7.2 Frontend Architecture

The frontend shall follow a module-oriented view structure.

Each business module shall maintain its own presentation resources.

Shared layouts and reusable UI components shall remain in the shared application area `app/Shared/UI`, owned by Shared UI (C-07). Shared is a shared application area, not an independent business module.

## 7.3 Module View Organization

Each module shall contain a `Resources/views` directory.

Example:

```text
app/
└── Modules/
    ├── Identity/
    │   ├── Controllers/
    │   │   ├── Web/
    │   │   └── Api/
    │   ├── Models/
    │   ├── Services/
    │   ├── Policies/
    │   ├── Requests/
    │   ├── Routes/
    │   │   ├── web.php
    │   │   └── api.php
    │   └── Resources/
    │       └── views/
    │           └── auth/
    │
    ├── AccessControl/
    │   └── Resources/views/
    │
    ├── PatientManagement/
    │   └── Resources/
    │       └── views/
    │           ├── index.blade.php
    │           ├── show.blade.php
    │           ├── create.blade.php
    │           └── edit.blade.php
    │
    ├── CareNetwork/
    │   └── Resources/views/
    │
    ├── Consent/
    │   └── Resources/views/
    │
    ├── HealthMonitoring/
    │   └── Resources/views/
    │
    ├── MedicationManagement/
    │   └── Resources/views/
    │
    ├── Alerts/
    │   └── Resources/views/
    │
    ├── AIIntegration/
    │   └── Resources/views/
    │
    ├── Reports/
    │   └── Resources/views/
    │
    └── Notifications/
        └── Resources/views/
```

## 7.4 Shared Views

Shared layouts and UI components shall be maintained centrally by the Shared UI / Application Shell, not by Identity or UserManagement.

The approved location of the shared application area is `app/Shared/UI` (C-07). Shared is a shared application area, not an independent business module. Identity owns authentication-specific views only: login, registration, email verification, forgot password, password reset, and related authentication views. UserManagement owns general user profile pages and profile data management. Shared UI owns the common Guest Layout, header, footer, and reusable application layout components. Identity and UserManagement must not independently duplicate shared layouts.

```text
app/
└── Shared/
    └── UI/
        └── Resources/
            └── views/
                ├── layouts/
                │   ├── app.blade.php
                │   ├── auth.blade.php
                │   └── guest.blade.php
                │
                ├── components/
                │   ├── sidebar.blade.php
                │   ├── navbar.blade.php
                │   ├── page-header.blade.php
                │   ├── stat-card.blade.php
                │   ├── alert-card.blade.php
                │   ├── data-table.blade.php
                │   ├── form-input.blade.php
                │   └── confirmation-modal.blade.php
                │
                └── errors/
```

## 7.5 View Namespace Registration

Laravel shall register module-specific view namespaces using Service Providers or an equivalent module-loading mechanism.

Example:

```php
$this->loadViewsFrom(
    app_path('Modules/PatientManagement/Resources/views'),
    'patients'
);
```

A module view may then be referenced as:

```php
return view('patients::index');
```

The implementation shall follow one consistent naming convention across all modules.

## 7.6 Shared Layout Requirements

The Shared UI / Application Shell owns the common Guest Layout, authenticated application layout, header, footer, and shared layout components. Shared UI is located at `app/Shared/UI` (C-07). Identity consumes the shared Guest Layout for authentication views; it does not own the application's shared visual structure.

The authenticated application shall use a shared layout containing:

- Sidebar navigation.
- Top navigation bar.
- Main content area.
- Notification access — deferred with in-app notifications (N-05); not part of the MVP application shell.
- User profile menu.
- Responsive navigation.
- Consistent page headers.

## 7.7 Dashboard Requirements

The dashboard shall include:

- Patient selector where multiple patients are available.
- Latest measurements.
- Measurement statistics.
- Measurement charts.
- Medication overview.
- Recent alerts.
- AI health summary access.

Displayed information shall always reflect the currently selected and authorized patient.

## 7.8 Frontend Interaction Requirements

Blade shall handle standard page rendering.

JavaScript or Alpine.js may be used for:

- Modals.
- Dropdowns.
- Tabs.
- Date filters.
- Chart interactions.
- Asynchronous form submission where useful.
- Dynamic dashboard components.

Business logic and authorization must remain on the backend.

## 7.9 Frontend Validation

Frontend validation may improve usability but shall not replace server-side validation.

Every protected operation must be validated by Laravel.

## 7.10 Responsive Design

The interface shall support:

- Desktop browsers.
- Tablet screens.
- Mobile browsers.

The design shall prioritize clear measurement presentation, accessible controls, and readable alerts.

---

# 8. Backend Architecture Requirements

## 8.1 Modular Monolith

The Laravel application shall separate business modules by responsibility.

`AccessControl` is a separate module adjacent to Identity. It owns roles, permissions, role-permission assignments, RBAC management, and integration with `spatie/laravel-permission` (C-09). Identity owns authentication and account eligibility checks only. UserManagement owns general user profile information and account status administration.

CareNetwork owns caregiver relationships; Consent owns consent records and scopes. Business modules are responsible for defining and enforcing the authorization rules for their own resources.

Having a role such as `caregiver` does not automatically authorize access to a patient's health information. Access must also be validated against the relevant caregiver-patient relationship, consent, relationship status, and domain-specific authorization rules. A role alone is insufficient to grant access to patient health records.

Suggested modules:

```text
app/Modules/
    Identity/
    UserManagement/
    AccessControl/
    PatientManagement/
    CareNetwork/
    Consent/
    HealthRecords/
    HealthMonitoring/
    MedicationManagement/
    Alerts/
    Notifications/
    AIIntegration/
    Reports/
    Audit/
```

`app/Shared/UI` is a shared application area outside the business modules. It owns shared UI components and shared layouts, including the Guest Layout, and is not an independent business module (C-07). It is intentionally not listed among the business modules above.

## 8.2 Separation of Presentation and Business Logic

The same business service shall be reusable by Web Controllers and API Controllers.

Example:

```text
HealthMonitoring Module
          |
          v
HealthMeasurementService
          |
          v
       MySQL
        /  \
       /    \
      v      v
Web Controller   API Controller
      |              |
      v              v
Blade View       JSON Response
```

## 8.3 Controller Responsibilities

Web Controllers shall:

- Receive browser requests.
- Validate input.
- Invoke business services.
- Return Blade views or redirects.
- Provide appropriate success and error messages.

API Controllers shall:

- Receive REST requests.
- Validate input.
- Invoke the same business services.
- Return structured JSON responses.
- Use appropriate HTTP status codes.

## 8.4 Service Responsibilities

Services shall contain reusable business logic.

Business rules shall not be duplicated across Web and API Controllers.

## 8.5 Policy Responsibilities

Policies shall enforce patient-level and relationship-level access control.

Blade directives may hide unauthorized interface elements, but actual authorization must always be enforced on the server.

---

# 9. API Requirements

## 9.1 API Design

Laravel shall expose versioned REST endpoints.

Suggested API groups:

```text
/api/v1/auth
/api/v1/users
/api/v1/patients
/api/v1/caregivers
/api/v1/care-relationships
/api/v1/consents
/api/v1/measurements
/api/v1/medications
/api/v1/medication-logs
/api/v1/alerts
/api/v1/analytics
/api/v1/ai-summaries
/api/v1/notifications
/api/v1/reports
```

The Web interface may use standard Laravel routes and may consume selected REST endpoints for asynchronous interactions.

## 9.2 API Authentication

Laravel Sanctum shall protect API routes when an external API client requires token-based authentication. Use Personal Access Tokens only when needed; do not issue unnecessary tokens.

The Blade web application shall use Laravel Session Authentication. Stateful SPA Authentication is not the default model for the current Blade application.

Personal Access Tokens shall be revocable and expire after 30 days. Web sessions shall expire after 120 minutes of inactivity. These are separate authentication mechanisms and lifetimes.

## 9.3 API Response Format

**Approval status:** The following envelope is the Project Owner-approved API response standard (approved 14 November 2026). It is the required convention for API responses. Global application across all API endpoints and framework-generated error responses remains pending implementation; the existing health endpoint and current framework error handling must not be treated as evidence that this convention is already applied everywhere.

Success response:

```json
{
  "success": true,
  "message": "Operation completed successfully.",
  "data": {},
  "errors": null
}
```

Failure response:

```json
{
  "success": false,
  "message": "The given data was invalid.",
  "data": null,
  "errors": {
    "email": [
      "The email field is required."
    ]
  }
}
```

HTTP status codes remain authoritative. Error responses shall include appropriate validation or error information in `errors` without exposing sensitive implementation details. Each endpoint or shared response layer must adopt this envelope only through separately authorized implementation work.

---

# 10. Data Requirements

## 10.1 Main Entities

### Identity

- `users` as the shared authentication principal, subject to the existing project model boundary.
- `pending_registrations`.
- Authentication credentials and token records as appropriate to the existing architecture.

The `users.name` field shall be nullable. Identity does not own general profile information.

The `users` table includes the `status` account-eligibility column. Identity owns the shared `users` table as the authentication principal; UserManagement is the sole authority permitted to modify account status; Identity reads status and enforces eligibility and must not modify it. No separate account-status table is required (C-06).

### UserManagement

- General user profile information.
- Account status administration and status changes (sole write authority for `users.status`).

### AccessControl

- `roles`.
- `permissions`.
- Role-permission relationships and related RBAC entities.

### Patient Management

- patients
- patient_profiles

### Care Network

- caregiver_profiles
- care_relationships
- care_invitations
- care_access_requests

### Consent

- consents
- consent_scopes
- consent_history

### Health Monitoring

- health_measurements
- measurement_types

### Medication

- medications
- medication_schedules
- medication_logs

### Alerts

- alert_rules
- health_alerts
- alert_acknowledgments

### Analytics and AI

- analysis_requests
- analysis_results
- ai_summaries

### Notifications and Audit

- `notifications` — future-release entity for persistent in-app notifications and read/unread state. Not required in the MVP; no in-app notifications table or read/unread persistence is implemented in SP-01 (N-05). This entity is not used for authentication-related email delivery.
- audit_logs (general audit storage owned by Audit; authentication security events are stored through the Audit infrastructure and remain logically distinguishable from other audit records)
- audit_retention_holds (retention exceptions for Audit records; creating or releasing a hold does not alter original `audit_logs` records — N-06)

## 10.2 Measurement Structure

A measurement shall preserve:

- Patient identifier.
- Measurement type.
- Value or values.
- Unit.
- Measurement time.
- Recording time.
- Recording user.
- Entry method.
- Notes.

Original health measurements shall remain unchanged by analytical preprocessing.

## 10.3 Data Integrity

The system shall use:

- Appropriate primary and foreign keys.
- Database constraints.
- Server-side validation.
- Consistent units.
- Appropriate timestamp handling.
- Audit records for important modifications.

---

# 11. Intelligence Design

## 11.1 Intelligence Strategy

The MVP shall use:

1. Data Engineering.
2. Descriptive Analytics.
3. Rule-Based Engine.
4. AI Health Summary Agent.

Machine Learning is explicitly excluded.

## 11.2 Data Engineering

The service shall perform validation, missing-value identification, duplicate detection, unit checks, and documented analytical preprocessing.

## 11.3 Descriptive Analytics

The service shall calculate:

- Count.
- Mean.
- Median.
- Minimum.
- Maximum.
- Standard deviation where appropriate.
- Historical trends.
- Period comparisons.
- Medication adherence indicators.

Results shall identify their observation count and analysis period.

## 11.4 Rule-Based Engine

Each rule shall include:

- Rule identifier.
- Name.
- Measurement type.
- Conditions.
- Severity.
- Explanation.
- Source.
- Version.
- Clinical review status.

Clinical thresholds must be reviewed by a qualified healthcare professional before being used as clinical alerts.

## 11.5 AI Health Summary Agent

The Agent shall:

- Receive structured analytical results.
- Explain observed trends.
- Describe recorded adherence patterns.
- Identify missing information.
- Explain relevant informational alerts.
- Communicate limitations and uncertainty.
- Return a structured response.

It shall not diagnose or prescribe.

## 11.6 AI Safety

AI-generated summaries must be clearly identified as informational.

AI provider failure must not prevent core system operations.

---

# 12. Laravel–FastAPI Integration

## 12.1 Integration Flow

1. The user requests a summary through Blade.
2. Laravel authenticates the user.
3. Laravel checks patient-level authorization.
4. Laravel retrieves the required records.
5. Laravel creates a minimal authorized payload.
6. Laravel sends the payload to FastAPI.
7. FastAPI validates the request.
8. Analytics components calculate descriptive results.
9. The rule engine evaluates applicable rules.
10. The AI Agent generates a summary when requested.
11. FastAPI returns a structured response.
12. Laravel validates and stores the result.
13. Laravel returns the summary to the authorized Blade view.

## 12.2 FastAPI Endpoints

```text
GET  /health
POST /api/v1/analytics/health-summary
POST /api/v1/analytics/measurements
POST /api/v1/analytics/adherence
POST /api/v1/alerts/evaluate
```

The initial implementation may consolidate operations into fewer endpoints where appropriate.

## 12.3 Integration Security

- Service-to-service authentication is required.
- HTTPS shall be used in deployed environments.
- Requests shall contain correlation identifiers.
- Timeouts shall be configured.
- Payloads shall be validated.
- Sensitive information shall be minimized.
- AI failure shall not interrupt health record operations.

## 12.4 Failure Handling

The system shall handle unavailable services, timeouts, invalid payloads, and invalid responses safely.

---

# 13. Non-Functional Requirements

## 13.1 Performance

- Normal web requests shall respond within an acceptable time under MVP workloads.
- Historical records shall support pagination.
- Analytics shall process only the requested data.
- AI requests shall have configurable timeouts.

## 13.2 Security

- Protected routes shall require authentication.
- Every authenticated request shall verify account status is `active`.
- `inactive` and `suspended` accounts shall be denied authenticated access.
- Patient-level authorization shall be enforced.
- Caregiver permissions shall be checked per patient.
- Passwords shall use secure hashing.
- Input validation shall occur on the backend.
- Secrets shall not be committed to Git.
- Sensitive information shall not be exposed in logs.

## 13.3 Privacy

- Collect only necessary patient information.
- Restrict access to authorized users.
- Use synthetic data in development and demonstrations.
- Minimize patient-identifying information sent to external AI providers.
- Do not send real patient information externally without appropriate authorization and legal basis.

## 13.4 Reliability

- FastAPI failure shall not prevent basic Laravel operations.
- Important database operations shall use transactions.
- Critical workflows shall have automated tests.
- The system shall provide understandable error messages.

## 13.5 Maintainability

- Modules shall have clear responsibilities.
- Business logic shall be separated from Blade views.
- Web and API Controllers shall reuse business services.
- The intelligence service shall separate analytics, rules, and AI components.
- Each project shall include setup documentation.

## 13.6 Usability

- Responsive layouts.
- Clear validation feedback.
- Readable measurement values and units.
- Understandable alerts.
- Consistent navigation.
- Appropriate Arabic and English support where feasible.

## 13.7 Extensibility

The backend shall maintain REST APIs and reusable services to support future React or Flutter clients without rebuilding core business logic.

---

# 14. Security and Authorization

## 14.1 Authentication

- Laravel Session Authentication for Blade.
- Laravel Sanctum Personal Access Tokens for external API clients when needed.
- Web session inactivity lifetime: 120 minutes.
- Personal Access Token lifetime: 30 days; tokens are revocable.
- Password reset links expire after 60 minutes.
- Email verification links expire after 10 minutes; pending registrations expire after 24 hours.
- Login rate limiting: 3 failed attempts followed by a 15-minute block, protecting by email identity and IP address.
- bcrypt hashing with a minimum of 8 characters and maximum of 72 UTF-8 bytes.
- Authentication and account eligibility are separate from RBAC authorization.
- Password changes, password resets, account suspension, and Logout From All Devices follow the distinct session/token invalidation rules in Section 6.1.1.
- Logout From All Devices requires the current password, revokes all web sessions including the current session and all Personal Access Tokens, and requires the user to authenticate again (C-04).
- Authentication security events are emitted by Identity and stored through the Audit infrastructure with 60-day retention (C-05).
- Remember Me and persistent login cookies are excluded from the MVP. The `remember_token` column is retained but the feature is not enabled.
- Password reset is available only for `active` accounts. `inactive` and `suspended` accounts receive generic responses, cannot complete a reset, and a reset never changes account status.
- Technical email delivery retries belong to Notifications and do not consume the user resend counter. Only a user-initiated resend creates a new verification token, and no retry may deliver an expired link as usable.
- Account suspension and reactivation are integrated through internal Laravel events dispatched after the UserManagement transaction commits. Revocation is immediate, must not depend on a delayed queue job, and every authenticated request still checks current account status.

## 14.2 Authorization Model

The system shall combine:

- RBAC owned by the AccessControl module, integrated with `spatie/laravel-permission`, for general role and permission management.
- Relationship-based authorization for patient-caregiver access, owned by CareNetwork.
- Attribute-based checks for consent, scope, relationship status, and expiration, enforced by the relevant business modules.

Possessing a role or permission shall not independently grant access to patient health records. Identity authenticates the user and enforces account eligibility; it does not own RBAC or business relationship authorization.

## 14.3 Authorization Rules

1. Users may access only authorized patient records.
2. Caregiver access shall follow patient-specific permissions.
3. Temporary access shall expire automatically.
4. Revoked relationships shall no longer authorize new requests.
5. Caregiver roles shall not automatically grant consent authority.
6. Administrative access shall follow explicit policies.
7. All protected backend requests shall verify authorization.

## 14.4 Blade Security

- CSRF protection shall remain enabled for web forms.
- Blade escaping shall be used for untrusted content.
- Sensitive actions shall require server-side authorization.
- Hiding a button shall not be considered authorization.
- Session cookies shall use appropriate security settings in deployed environments.

## 14.5 Security Testing

Tests shall cover cross-patient access, expired relationships, revoked access, consent scope, unauthorized modifications, and API authentication.

---

# 15. Testing Requirements

## 15.1 Unit Testing

Test:

- Services.
- Policies.
- Validation.
- Consent.
- Care relationship expiration.
- Measurement operations.
- Medication adherence.
- Analytics calculations.
- Rule evaluation.
- AI response validation.

## 15.2 Feature Testing

Test:

- Web authentication.
- API authentication.
- Patient CRUD.
- Caregiver workflows.
- Blade rendering.
- Measurement forms.
- Medication operations.
- Alerts.
- AI summary requests.

## 15.3 Integration Testing

Test:

- Laravel–FastAPI requests.
- Structured responses.
- Invalid payload handling.
- Timeouts.
- AI provider failures.
- Persistence of generated summaries.

## 15.4 End-to-End Testing

Main workflow:

1. User logs in.
2. User selects an authorized patient.
3. User records a measurement through Blade.
4. Laravel stores the measurement.
5. The dashboard displays the record.
6. Laravel requests analytics.
7. The rule engine evaluates applicable conditions.
8. User requests a health summary.
9. FastAPI generates the structured result.
10. Laravel stores the result.
11. Blade displays the summary.

## 15.5 Frontend Testing

Verify:

- Login.
- Navigation.
- Dashboard.
- Patient profiles.
- Caregiver management.
- Measurement forms.
- Historical charts.
- Medication management.
- Alerts.
- AI summaries.
- Mobile responsiveness.
- Validation messages.

## 15.6 Identity and Authentication Test Expectations

The following expectations are mandatory where the corresponding functionality is implemented.

**Password byte-boundary tests**

- An ASCII password exactly at the 72-byte boundary is accepted.
- An ASCII password exceeding the 72-byte boundary is rejected.
- A multibyte Unicode password at the byte boundary is accepted.
- A password below 72 characters but exceeding 72 UTF-8 bytes is rejected.
- Password confirmation follows the same validation rules as password entry.
- Over-limit input is rejected and never truncated.

**Password confirmation distinctions**

- Current-password confirmation for sensitive actions.
- Laravel's password-confirmation middleware behavior.
- The configured `password_timeout`, whose repository value must not be changed.

These three mechanisms are distinct. The existing configuration must not be treated as automatically satisfying every sensitive-action requirement without verification.

**Email retry and resend tests**

- A technical delivery retry reuses the same message and token and creates no new token.
- A technical retry does not increment the user resend counter and does not bypass cooldowns.
- A technical retry does not reset or extend the 24-hour pending-registration lifetime.
- An expired link is never delivered as a usable verification link.
- A user-initiated resend creates a new token and invalidates the previous token.

**Account status and revocation tests**

- An `active` account can authenticate; `inactive` and `suspended` accounts cannot.
- Every authenticated request re-checks current account status.
- Suspension revokes all web sessions and all Personal Access Tokens without depending on a delayed queue job.
- Reactivation does not restore previously revoked sessions or tokens.
- A reset for an `inactive` or `suspended` account does not issue a usable link, cannot complete, and does not change account status.

---

# 16. Deployment and Environment Requirements

## 16.1 Development Environment

- Windows 11.
- Visual Studio Code.
- OpenCode.
- WampServer.
- PHP 8.3 or later.
- Composer.
- Laravel 13.
- MySQL.
- Node.js and npm.
- Python and pip.
- Git.

## 16.2 Runtime Services

| Service | Technology | Example Port |
|---|---|---|
| Laravel Web/API | Laravel | 8000 |
| MySQL | MySQL | 3306 |
| Intelligence | FastAPI | 8001 |
| Laravel Scheduler | Laravel Scheduler | — |
| Queue Worker | Laravel Queue (database driver) | — |

The frontend is rendered by Laravel and does not require a separate React/Vite runtime in production. Node/npm may still be used during development to compile frontend assets.

**Scheduler and Queue (C-10)**

- Laravel Scheduler is the approved mechanism for scheduled tasks, and the Laravel Queue is the approved mechanism for background processing.
- The database queue driver (`database`) is approved. Redis is not an MVP dependency.
- Scheduled and background tasks include: deleting expired pending registrations; deleting authentication security records after 60 days while respecting documented investigation exceptions; processing email delivery; and retrying failed email delivery through Notifications under the approved delivery policy. A technical retry reuses the same message and token, creates no new token, and does not reset or extend the 24-hour pending-registration lifetime.
- The scheduler must be configured and running in the production environment, and queue workers must be configured and running in the production environment.
- Defining scheduled tasks or queued jobs in application code does not automatically execute them. The required production operating configuration must be documented.

## 16.3 Environment Variables

Each application shall provide an `.env.example` file.

Secrets shall remain in local environment files.

## 16.4 Demonstration Environment

The hackathon demonstration shall use synthetic data, configured service credentials, prepared user accounts, and a backup demonstration video.

## 16.5 Repository Gaps and Verification Prerequisites

Approved architecture is not the same as implemented or verified functionality. As of 14 November 2026, the SP-00 API and Sanctum foundation is implemented and verified (Section 22), but the approved Identity module is not yet implemented. The following remain verification prerequisites and must not be treated as working features:

- `MAIL_MAILER=log` is configured in the local `.env`. Mailpit is the approved local email-testing tool (N-09), and environment-driven, provider-agnostic SMTP remains the approved MVP transport for verification and password-reset email. The availability of the log mailer does not mean Mailpit or SMTP delivery works, and email delivery must be configured and tested before end-to-end verification.
- `.env.example` targets SQLite, while MySQL is the documented target database.
- `phpunit.xml` configures in-memory SQLite for tests. MySQL and SQLite may differ in email uniqueness and collation behavior, which matters because no custom email-normalization layer is approved (C-02).
- The existing `users.name` migration defines the column as NOT NULL, while D-02 requires it to be nullable. The migration strategy remains unresolved.
- The default `users` migration includes `remember_token`. Its presence does not enable Remember Me, which is excluded from the MVP.
- Sanctum is installed and configured (`laravel/sanctum` v4.4.0), the personal access tokens migration has been executed against `sanad_ai_dev`, and the `personal_access_tokens` table has been verified through Laravel database inspection. This is foundation readiness only: no token issuance or token management endpoints exist, and no external API consumer is approved. `spatie/laravel-permission` remains absent.
- The repository does not yet contain an Identity module structure (`app/Modules`), a `users.status` column, `pending_registrations`, or authentication routes and views.
- The approved API response envelope in Section 9.3 is not yet applied globally.
- No production API rate-limit threshold is active. The named `api` limiter remains unlimited until the Project Owner approves a policy.
- Automated tests use in-memory SQLite. MySQL-backed integration tests for the Sanctum token lifecycle remain pending.

No repository change is authorized by this document.

---

# 17. MVP Prioritization

## 17.1 Must Have

- Authentication.
- Patient profiles.
- Basic caregiver relationships and consent.
- Blood glucose recording.
- Blood pressure recording.
- Measurement history.
- Blade dashboard and charts.
- Basic medication management.
- Medication adherence logging.
- Documented rule-based informational alerts.
- Descriptive analytics.
- One AI Health Summary Agent.
- Laravel–FastAPI integration.
- Patient-level authorization.
- Basic audit logging.
- Main end-to-end workflow.

## 17.2 Should Have

- Invitation management.
- Richer consent scopes.
- In-app notifications — deferred from the MVP to a future release (N-05); retained for future-release planning, not an MVP implementation requirement.
- Printable patient reports.
- More advanced analytics.
- Additional measurement types.
- PDF report export.

## 17.3 Could Have

- n8n workflow.
- PWA enhancements.
- Email notifications.
- Additional dashboard features.
- More advanced caregiver coordination.

## 17.4 Won't Have

- Machine Learning.
- Disease prediction.
- Multiple AI agents.
- React frontend in MVP.
- Flutter application.
- Remember Me and persistent login cookies in the MVP.
- Medical device integration.
- Hospital integration.
- Automated clinical decision-making.

---

# 18. Development Plan – 10 Days

## Day 1 – Foundation

- Create repositories.
- Configure Laravel and MySQL.
- Configure Python and FastAPI.
- Establish the integration contract.
- Configure modular structure.
- Configure Blade layout and Tailwind.
- Configure the Laravel Scheduler and the database queue driver.
- Run all services.

## Day 2 – Identity and Patient Management

- Authentication.
- User management.
- Patient profiles.
- Login and dashboard views.

## Day 3 – Care Network and Consent

- Caregiver profiles.
- Patient-caregiver relationships.
- Invitations and approval basics.
- Consent management.
- Caregiver views.

## Day 4 – Health Monitoring

- Blood glucose API and web forms.
- Blood pressure API and web forms.
- Measurement history.
- Charts and validation.

## Day 5 – Medication Management

- Medication records.
- Schedules.
- Adherence logs.
- Medication views and reminders.

## Day 6 – Analytics and Alerts

- Data validation.
- Data quality assessment.
- Descriptive statistics.
- Trend analysis.
- Rule-based alerts.
- Analytics and alert views.

## Day 7 – AI Agent

- Health Summary Agent.
- Structured response.
- Safety validation.
- Laravel–FastAPI integration.
- AI summary interface.

## Day 8 – System Integration

- Complete web and API integration.
- Complete Laravel–FastAPI integration.
- Test the main end-to-end workflow.
- Add n8n only if core functionality is stable.

## Day 9 – Testing

- Security testing.
- Authorization tests.
- Functional tests.
- Integration tests.
- Responsive UI testing.
- Critical defect fixes.

## Day 10 – Final Release

- Regression testing.
- Synthetic demo data.
- Final UI improvements.
- Presentation.
- Backup video.
- README and release preparation.

---

# 19. Acceptance Criteria

The MVP shall be considered ready when:

1. Users can authenticate through the Blade interface.
2. Authorized users can create and manage patient profiles.
3. Caregiver relationships follow the required authorization process.
4. Patient-level permissions work correctly.
5. Blood glucose and blood pressure measurements can be recorded.
6. Historical measurements appear correctly.
7. Dashboard charts display available trends.
8. Medication schedules and records can be managed.
9. Medication adherence can be recorded and summarized.
10. The rule engine produces documented informational alerts.
11. FastAPI returns valid descriptive analytics.
12. The AI Agent generates structured informational summaries.
13. AI does not invent measurements or prescribe treatment.
14. Laravel communicates successfully with FastAPI.
15. Core functionality continues when AI is unavailable.
16. Important audit events are recorded.
17. Critical security tests pass.
18. The main end-to-end demonstration works.
19. The Blade interface works on desktop and mobile browsers.
20. Logout From All Devices revokes all web sessions and all Personal Access Tokens and requires re-authentication.
21. Authentication security events are emitted by Identity, stored through the Audit infrastructure, and retained for 60 days.
22. Password reset issues a usable link and completes only for `active` accounts; `inactive` and `suspended` accounts receive generic responses and cannot complete a reset, and no reset changes account status.
23. Suspension revokes all web sessions and all Personal Access Tokens through the approved event contract without depending on a delayed queue job, and every authenticated request re-checks current account status.
24. Technical email delivery retries do not consume the user resend counter, do not create a new token, do not extend the pending-registration lifetime, and never deliver an expired link as usable.
25. Remember Me and persistent login cookies are absent from the MVP implementation.

---

# 20. Risks and Mitigation

| Risk | Impact | Mitigation |
|---|---|---|
| Limited development time | High | Prioritize Must Have |
| Integration delays | High | Define API contracts on Day 1 |
| Blade UI complexity | Medium | Use shared layouts and components |
| Business logic duplication | High | Shared services for Web and API |
| AI provider failure | Medium | Mock and deterministic fallback |
| Incorrect clinical thresholds | High | Require professional review |
| Unauthorized patient access | High | Policies and authorization tests |
| Insufficient demo data | Medium | Synthetic demo dataset |
| Excessive feature expansion | High | Freeze MVP scope |

---

# 21. Future Enhancements

Future versions may include:

- React frontend consuming the existing REST API.
- Flutter mobile application.
- Medical device integration.
- Additional chronic disease support.
- More advanced health analytics.
- Additional notification channels.
- Healthcare professional portal.
- Hospital integration.
- Additional AI-assisted educational capabilities.
- Optional Machine Learning research after suitable data and validation become available.

## 21.1 React Migration Strategy

If React is adopted in a future release:

1. Preserve existing Laravel business services.
2. Preserve database schema where appropriate.
3. Continue using versioned REST APIs.
4. Replace or supplement Blade presentation.
5. Implement the required API authentication flow.
6. Reuse existing authorization and validation logic.
7. Avoid duplicating business rules in the frontend.

The transition to React shall be a presentation-layer change rather than a complete system rewrite.

---

# 22. SP-00 Implementation Status (14 November 2026)

**Sprint scope:** SP-00 covers the API and Sanctum foundation only. Completing SP-00 does not complete the Identity module, the global API response convention, or any later sprint. The master document version remains 1.2.

## 22.1 Completed and Verified

### API Foundation

- Laravel API routing is registered through `routes/api.php`.
- Application API endpoints are registered under the `/api/v1` prefix.
- `GET /api/v1/health` returns the versioned health response.
- Unknown `/api/*` routes return JSON `404` responses.
- API-specific JSON error negotiation is implemented by the path-scoped `ForceJsonResponse` middleware for `api` and `api/*` paths.
- JSON `401`, `403`, `404`, `405`, and `422` responses are covered by tests; unexpected server errors are sanitized and do not expose internal details.
- Existing Blade web routes and Laravel Session authentication remain separate and unchanged.

### Sanctum Integration

- `laravel/sanctum` v4.4.0 is installed.
- `Laravel\Sanctum\HasApiTokens` is applied to `App\Models\User`.
- Personal Access Token expiration is 30 days (`60 * 24 * 30` = 43,200 minutes).
- Individual token revocation is supported through Sanctum token deletion.
- Revoke-all token operations are supported through Sanctum's token relationship.
- Laravel Session authentication remains the web authentication mechanism.
- Stateful SPA authentication remains disabled.
- The `sanctum/csrf-cookie` route remains disabled.
- No token issuance or token management endpoints have been implemented.
- No external API consumer is approved for the MVP.

### Database

- Sanctum migration: `2026_11_14_185553_create_personal_access_tokens_table.php`.
- The migration was executed against `sanad_ai_dev` and is recorded as `Ran` in batch 2.
- The `personal_access_tokens` table was verified through Laravel database inspection (`php artisan db:table personal_access_tokens`), including its columns, indexes, InnoDB engine, and `utf8mb4_unicode_ci` collation.
- Migration file creation and migration execution are distinct events; the executed state above is the verified state.

### API Rate Limiting

- A named `api` limiter is registered in `AppServiceProvider`.
- Rate limiting is configurable through `config/api.php` and the existing environment variables.
- `max_attempts` is validated as a positive integer; missing, non-numeric, decimal, zero, or negative values preserve unlimited behavior through `Limit::none()`.
- The rate-limit window is explicitly represented in seconds through `decay_seconds`.
- IP-based keying and Sanctum authenticated-user keying are supported.
- Unauthenticated user-keyed requests fall back to IP keying.
- Invalid or non-positive `decay_seconds` falls back to the default 60-second window when a valid limit is configured.
- The default API threshold remains unlimited until the Project Owner explicitly approves a policy.
- Authentication/login throttling remains governed separately by the approved Identity decisions.

### Automated Tests

- `ApiFoundationTest`: API routing, JSON error handling, middleware foundation, Sanctum expiration, and web session separation.
- `SanctumTokenTest`: PAT creation, authentication, individual revocation, expiration, and revoke-all behavior.
- `ApiRateLimiterTest`: unlimited default, at-limit and over-limit behavior, decay window, IP keying, user keying, unauthenticated fallback, and invalid configuration handling.
- SP-00 closure verification: `php artisan test` passed 38 tests with 318 assertions; `php vendor/bin/pint --test` passed.

## 22.2 Approved API Response Convention

The Project Owner approved the API response envelope documented in Section 9.3 on 14 November 2026. The convention is approved as the standard but is **not yet implemented globally**. Applying it to all API endpoints, resources, and framework exception responses remains pending and requires separate implementation authorization.

## 22.3 Sprint Status Summary

| Area | Status |
|---|---|
| API routing foundation | Completed |
| Sanctum integration | Completed (foundation only) |
| 30-day PAT configuration | Completed |
| Sanctum database migration | Completed and executed |
| API JSON error handling foundation | Completed |
| API rate-limiter implementation and correction | Completed |
| Automated tests for API and Sanctum infrastructure | Completed |

## 22.4 Explicitly Pending

The following are not complete and must not be reported as implemented:

- Global implementation of the approved API response convention.
- Production API rate-limit threshold approval and configuration; the default remains unlimited.
- MySQL-backed automated integration tests for the Sanctum token lifecycle; current automated tests use in-memory SQLite.
- Identity integration for token revocation during password change, password reset, account suspension, and Logout From All Devices.
- Token issuance and token management endpoints, because no approved external API consumer exists.
- The Identity module itself, including registration, login, password reset, account-status enforcement, session revocation, and authentication security events.
- Any other SP-00 task not explicitly listed as completed above.

## 22.5 Preserved Boundaries

- No global API response convention implementation was performed in SP-00.
- No production API rate-limit threshold is enabled.
- No token issuance or management endpoint was created.
- Stateful SPA authentication remains disabled.
- Laravel Session authentication remains the web authentication mechanism.
- The Sanctum Personal Access Token lifetime remains 30 days.
- Login throttling remains separate from API rate limiting.
- SP-01 and later sprints have not been started.

---

# 23. SP-01 Approved Engineering Decisions (14 November 2026)

**Sprint scope:** SP-01 covers Shared UI, Notifications, and Audit for the MVP.  
**Approval date:** 2026-11-14 (14 November 2026).  
**Authority:** The decisions below were approved by the Project Owner and are requirements for SP-01. Their documentation does not authorize implementation, a sprint task, or any schema, configuration, or code change. The master document version remains 1.2 (C-01).

## 23.1 Authority and Ownership Boundaries

- Decisions N-01 through N-14 are approved decisions, not proposals, recommendations, or implementation choices.
- Existing ownership boundaries remain unchanged. Identity owns authentication event semantics, occurrence, emission, and context (D-11, C-05). Notifications owns email delivery infrastructure, delivery processing, failure handling, and technical delivery retries (D-12, C-08). Audit owns general audit storage, retrieval, and querying (C-05). Shared UI owns shared layouts and reusable components at `app/Shared/UI` (C-07, D-13). UserManagement remains the sole write authority for `users.status` (C-06, D-20).
- Approved decisions D-01 through D-20, OPEN-01 through OPEN-13, and C-01 through C-10 remain in force and are not modified by these decisions.
- Recording these decisions does not start SP-01 implementation or change the status of any prior sprint.

## 23.2 Approved Decisions N-01–N-14

| ID | Status | Approved decision | Owner / affected area |
|---|---|---|---|
| N-01 | Approved | **Audit persistence failure policy: fail-open.** If an Audit persistence operation fails, the primary business operation must not be blocked solely because of that failure. A successful login must not be rejected merely because an Audit record could not be persisted. The failure must be recorded through an appropriate operational logging mechanism without creating recursive Audit failures or exposing sensitive information. Fail-open applies only to Audit persistence; it does not weaken authentication, authorization, session or token revocation, or the mandatory per-request account-status check. | Audit; all audit-emitting modules |
| N-02 | Approved | **Failed-login identity representation: HMAC.** The attempted email identity in failed-login Audit events is represented using an HMAC. The raw attempted email address must never be stored in Audit records. A dedicated HMAC secret key is held in environment configuration and must never be exposed in logs, events, or application responses. Key separation and rotation considerations must be documented. | Identity event semantics; Audit storage |
| N-03 | Approved | **Account security event retention: 60 days.** Relevant authentication and account security events are retained for 60 days, consistent with the existing Identity security-event retention policy. Active-investigation exceptions are supported through the approved retention-hold mechanism in N-06. The policy does not change the retention of medical or other general operational audit records. | Identity; Audit |
| N-04 | Approved | **No dedicated `notification_deliveries` table in the MVP.** Notification delivery tracking uses Laravel Mail, Queue, and appropriate operational logging. No additional persistence infrastructure is introduced without a future approved requirement. | Notifications |
| N-05 | Approved | **In-app notifications deferred.** In-app notifications are deferred to a future release. The MVP focuses on email notifications; authentication-related emails, including verification and password-reset emails, remain in scope. The conflicting legacy requirement text in this document has been reconciled with N-05 (Section 23.4). | Notifications; MVP scope |
| N-06 | Approved | **Audit investigation retention holds.** Retention exceptions are managed through a separate `audit_retention_holds` table. Original `audit_logs` records remain append-only and must not be modified when a hold is created or released. The table stores the hold reason and relevant timestamps, and a hold may be released without altering the original Audit event. The implementation remains minimal for the MVP. | Audit |
| N-07 | Approved | **No future module event classes in SP-01.** Future Identity or UserManagement event classes must not be created as part of SP-01 documentation or implementation preparation. Audit defines its own event-recording contract. Identity and UserManagement will define and emit their respective domain events when those modules are implemented. Module ownership boundaries are preserved. | Audit; Identity; UserManagement |
| N-08 | Approved | **Technical email delivery retries: four total attempts.** One initial delivery attempt plus three retry attempts, with approved retry delays of 30 seconds, 120 seconds, and 300 seconds for the first, second, and third retry respectively. Technical retries reuse the original message and verification token, never generate a new verification token, never extend verification-link expiration, never reset or bypass user resend limits, and must prevent an expired verification link from being delivered as a usable link. This decision concerns technical delivery retries only and does not change the user-initiated verification resend policy (OPEN-01). | Notifications; Identity policy unchanged |
| N-09 | Approved | **Local and production mail configuration.** Mailpit is used for local email testing. Production email uses environment-driven, provider-agnostic SMTP configuration. No specific production email provider is hardcoded; production SMTP provider selection remains configurable. | Notifications; environment configuration |
| N-10 | Approved | **Audit data at rest.** Audit metadata is stored in plaintext in the database, subject to strict database access controls. Passwords, tokens, secrets, and other authentication credentials must never be stored. Metadata is subject to allowlisting. Database access is appropriately restricted. Field-level encryption is not an MVP requirement. | Audit |
| N-11 | Approved | **Audit access interface.** No Audit administration or user-facing Audit interface is provided in the MVP. Audit is accessed through internal application services and authorized internal mechanisms only. No Audit dashboard or user-facing Audit interface is built. | Audit |
| N-12 | Approved | **Correlation ID.** Correlation IDs are generated internally by the application. Client-provided correlation IDs are not blindly trusted. The application generates its own correlation identifier and uses it consistently across relevant internal operations. | All modules; integration operations |
| N-13 | Approved | **Final email delivery failure recording.** Final email delivery failures are recorded through operational logging. No separate Audit event is created for every failed email delivery in the MVP. Operational delivery failures are not duplicated in the general Audit history without a concrete requirement. | Notifications; Audit |
| N-14 | Approved | **Shared UI scope.** Only the minimum reusable UI components and layouts required by the MVP are implemented. Shared UI is located at `app/Shared/UI`. Reusable Guest and App layouts are included where needed, together with minimal reusable Blade components. Alpine.js is introduced only when an actual interface requirement needs it. No speculative component library, unnecessary frontend dependency, premature design system, or extensive styleguide is created. | Shared UI |

## 23.3 Decision-Specific Requirements

### 23.3.1 HMAC Key Management (N-02)

- The HMAC secret is a dedicated secret supplied through environment configuration. It must not be committed to the repository or included in documentation examples, logs, events, or application responses.
- Key separation: the HMAC secret must be distinct from `APP_KEY`, database credentials, SMTP and mail credentials, and any other signing or encryption secret.
- The HMAC input must not introduce a custom email-normalization layer; C-02 remains in force.
- Rotation considerations: HMAC values are key-dependent, so changing the secret changes the representation of the same attempted email and affects the ability to match previously stored failed-login identities. Raw attempted email addresses must not be retained to support rotation. Any rotation procedure, including a bounded dual-key window, is implementation-delegated and requires separate approval before adoption.
- The HMAC algorithm, encoding, and stored representation are implementation-delegated, provided the raw attempted email is never stored and the secret is never exposed.

### 23.3.2 Retention and Retention Holds (N-03, N-06)

- Authentication and account security events are retained for 60 days and deleted automatically by the approved scheduled task (C-10, OPEN-08).
- `audit_retention_holds` stores the hold reason and relevant timestamps. Creating or releasing a hold must not update, delete, or rewrite the original `audit_logs` record. Releasing a hold must not alter the original Audit event.
- The exact columns, indexes, hold lifecycle representation, and authorization mechanism are implementation-delegated. Access to hold management remains internal and authorized under N-11.
- The retention-hold mechanism does not change the retention policy for medical records or other modules' audit logs.

### 23.3.3 Technical Email Delivery Retries (N-08)

| Delivery attempt | Approved retry delay |
|---|---|
| Initial attempt | On dispatch |
| First retry | 30 seconds |
| Second retry | 120 seconds |
| Third retry | 300 seconds |
| After the fourth total attempt | No further automatic technical retry; the final failure is recorded through operational logging (N-13) |

- A technical retry reuses the same message and verification token and never generates a new token.
- A technical retry must not extend verification-link expiration or deliver an expired verification link as usable.
- A technical retry must not count toward, reset, or bypass the approved user-initiated resend limits and cooldowns.
- The exact scheduling basis, queue mechanics, and backoff implementation remain implementation-delegated, provided the approved attempt count and delays are preserved.

### 23.3.4 Shared UI Implementation Boundary (N-14)

- Shared layouts and reusable components belong at `app/Shared/UI` and remain a shared application area, not a business module (C-07).
- Only layouts and components with an actual MVP interface consumer are implemented. The illustrative component list in Section 7.4 is retained as the documented shared structure but is not by itself a requirement to build every listed component in SP-01. Section 23.4 records this scope relationship.
- Alpine.js and any charting or frontend dependency are introduced only for a concrete interface requirement.

## 23.4 Recorded Conflicts, Resolutions, and Documentation Limitations

The following items were identified during documentation review. Resolved items record the reconciliation; unresolved items remain documented without being silently rewritten.

1. **In-app notifications (N-05) — reconciled on 2026-11-14.** The master-context text that described in-app notifications as MVP functionality has been reconciled with N-05:
   - FR-082 and FR-085 in Section 6.11 retain their identifiers and original functional intent and now carry a `Deferred — Future Release` status.
   - The `In-app notifications` item under Should Have in Section 17.2 is explicitly marked deferred.
   - The `notifications` entity in Section 10.1 is documented as a future-release entity that is not required in the MVP.
   - The `Notification access` element in the Section 7.6 shared layout is marked deferred with in-app notifications and is not part of the MVP application shell.

   The Identity SRS contained no in-app notification requirement and required no requirement change; its Section 10.1 now records the email-only MVP notification scope for cross-document consistency. Authentication-related email delivery remains unaffected. No in-app notification implementation is authorized.
2. **Shared UI component scope (N-14).** Section 7.4 lists an illustrative shared component set. N-14 limits SP-01 implementation to components and layouts required by an actual MVP interface. The Section 7.4 list is retained as documented structure and is not removed by N-14; whether any listed component must be built in SP-01 is an implementation scope question, not an approved decision.
3. **Audit access wording (N-11).** Section 4.1 describes administrators as able to review authorized system records. N-11 permits Audit access only through internal application services and authorized internal mechanisms, with no Audit administration UI. These can coexist; N-11 confirms that any such review is not delivered as an MVP Audit interface.
4. **Local mail state (N-09).** The local `.env` is configured with `MAIL_MAILER=log`, while Mailpit is the approved local testing tool. This is an environment-verification gap, not a documentation conflict, and this update does not change configuration.
5. **No other conflicts.** N-04 introduces no conflict because no `notification_deliveries` entity is documented. N-01, N-02, N-03, N-06, N-07, N-08, N-10, N-12, and N-13 do not change Identity, UserManagement, AccessControl, Notifications, Audit, or Shared UI ownership boundaries.

## 23.5 Implementation-Delegated Details

The following are not approved values and remain delegated to separately authorized implementation planning: the HMAC algorithm, encoding, stored representation, and rotation procedure; the `audit_retention_holds` columns, indexes, lifecycle representation, and authorization mechanism; queue, scheduling, and backoff mechanics for technical retries; the exact Shared UI component inventory and any Alpine.js introduction; the correlation-ID format and propagation points; the operational log format and retention for N-01 and N-13 failures; and Mailpit and SMTP environment settings. None of these may contradict the approved decisions in Section 23.2.

---

# 24. Final Project Definition

SANAD AI is a modular home healthcare management platform that combines centralized patient records, caregiver coordination, medication management, descriptive health analytics, documented rule-based alerts, and an AI Health Summary Agent.

The MVP uses Laravel 13 as its modular backend and server-rendered web application, Laravel Blade as its frontend, MySQL as its primary database, and Python/FastAPI as an independent intelligence service.

The architecture separates presentation, business logic, APIs, and intelligence operations to support maintainability and future frontend evolution.

The MVP deliberately excludes Machine Learning and focuses on transparent analytical methods, documented rules, and AI-assisted explanations based on structured and authorized information.

SANAD AI aims to improve the organization and understanding of home healthcare information while respecting patient privacy, caregiver authorization, and the role of qualified healthcare professionals.

**SANAD AI – Real Problems. Smart Solutions.**

**Document Version:** 1.2

**End of Document**