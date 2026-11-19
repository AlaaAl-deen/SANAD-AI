# WP-07 — Notifications Requirements

## Business context and scope

WP-07 adds persistent, recipient-owned in-app notifications for CareNetwork events. Notifications are informational records; they do not establish, activate, or authorize a care relationship. CareNetwork remains the authority for invitation, request, relationship, permission, and access decisions.

The MVP includes persistent notification records, Arabic and English message catalogs, recipient isolation, read/unread management, unread counts, pagination, and CareNetwork event integration. Email remains the existing authentication channel only. SMS, WhatsApp, push, external providers, preferences, campaigns, analytics, AI-generated messages, and real-time delivery are outside this package.

## Business requirements

- **BR-001 Invitation created:** after a WP-02 invitation commits, notify the invited caregiver with a generic invitation message and a link to the authorized incoming-invitations list.
- **BR-002 Invitation accepted:** after acceptance commits, notify the original inviter.
- **BR-003 Invitation rejected:** after rejection commits, notify the original inviter without a reason or unnecessary personal details.
- **BR-004 Caregiver request created:** after a WP-03 request commits, notify the current authorized representative when one exists; otherwise notify the patient account. An inactive representative does not cause fallback to another recipient.
- **BR-005 Caregiver request approved:** after approval commits, notify the requesting caregiver. The message does not imply permissions beyond WP-03's assigned set.
- **BR-006 Caregiver request rejected:** after rejection commits, notify the requesting caregiver without a rejection reason.
- **BR-007 Relationship terminated:** after WP-04 termination commits, notify the patient-side account (patient account, or current representative for an accountless patient) and caregiver account. Include the actor if they are a party; the unique recipient/event key prevents duplicate notices.
- **BR-008 Ownership:** Notifications owns persistence, content rendering, recipient, read state, listing, retrieval, and idempotency. CareNetwork owns business state and authorization.
- **BR-009 Privacy:** no patient names, emails, diagnoses, measurements, medications, history, notes, or other health data are stored in a notification payload. MVP payload is the empty JSON object; type and event key carry the minimum required processing identity.
- **BR-010 Read state:** each record is unread until `read_at` is set. One-record and bulk read operations do not mutate CareNetwork state.
- **BR-011 Unread count:** count persisted unread rows for the authenticated account with a database `COUNT`, not by loading the collection.
- **BR-012 Recipient isolation:** list, single-read, and bulk-read queries are scoped server-side to the authenticated account. A foreign identifier returns not found.
- **BR-013 Duplicate prevention:** unique recipient/event-key index plus atomic `insertOrIgnore` prevents duplicate creation under retries and concurrent processing.
- **BR-014 Transaction safety:** CareNetwork events implement Laravel's after-commit dispatch contract. Notification listeners run synchronously only after a successful business commit; rollback suppresses notification creation.
- **BR-015 Account status:** recipient status is checked through Identity's published `AccountDirectoryContract`. Missing, invalid, or inactive recipients receive no notification; no fallback recipient is inferred from creator attribution.
- **BR-016 History:** notification rows are not deleted or rewritten when CareNetwork records change. Cancellation and expiry do not create notifications in this MVP.

## Event and recipient matrix

| Event | Owner and trigger | Recipient | Type and idempotency key | Action |
|---|---|---|---|---|
| WP-02 invitation created | CareNetwork `CareInvitationManager::create`, after commit | Invitee caregiver | `care.invitation.created`; type + invitation ID + `created` | `care-network.invitations.incoming` |
| WP-02 accepted/rejected | CareNetwork invitation response, after commit | Original inviter | `care.invitation.accepted` or `.rejected`; type + invitation ID + final status | No object link |
| WP-03 request created | CareNetwork `CaregiverRequestManager::create`, after commit | Current representative, else patient account | `care.request.created`; type + request ID + `created` | `care-network.requests.incoming` |
| WP-03 approved/rejected | CareNetwork request response, after commit | Requesting caregiver | `care.request.approved` or `.rejected`; type + request ID + final status | No object link |
| WP-04 terminated | CareNetwork `CareRelationshipManager::terminate`, after commit | Patient-side party and caregiver; unique recipients | `care.relationship.terminated`; type + relationship ID | `care-network.relationships.index` |

Listeners ignore cancellation and expiry statuses. Links target existing list routes that perform their normal authentication and authorization checks. A notification never grants access to a referenced record.

## Security and privacy requirements

- All three notification routes are inside the authenticated, active-account, complete-profile route group.
- Recipient IDs are taken from CareNetwork's server-side events and the authenticated user, never from request input.
- Payload data is not accepted from callers; presentation is derived from a closed notification type catalog.
- No Notifications code reads CareNetwork, UserManagement, or Identity private tables/models. Identity status is resolved through its published contract; CareNetwork state is conveyed through scalar event fields.
- CareNetwork access checks and existing WP-02, WP-03, WP-04, and WP-06 authorization rules remain unchanged.

## Notification lifecycle and acceptance criteria

Notifications are created only from committed supported events, start unread, remain historical, and can be marked read by their owner. Listing is paginated at 20 rows. An empty state and Arabic RTL controls are provided. The `/app` navigation displays an account-scoped unread count.

Acceptance requires the WP-02/WP-03/WP-04 recipient paths, inactive-recipient behavior, after-commit/rollback behavior, concurrent idempotency, privacy-safe payloads, user isolation, read state, pagination, module boundaries, and guarded MySQL verification to pass. WP-02 invitation-selected permissions, WP-03 canonical permissions, WP-04 termination semantics, and WP-06 authorization are regression-tested and must remain unchanged.

## Assumptions and remaining risk

- The current WP-03 workflow always targets a patient with an active account; it notifies a current representative when present, otherwise that patient account.
- Inactive recipients are skipped, with no fallback to a less authoritative party.
- Processing is synchronous after commit because no dependable in-app queue worker has been approved. A process or database failure after business commit can delay or lose a notification; an outbox/reconciliation mechanism is a future reliability decision, not part of this MVP.
- Message text is localized at read time, so changing the user's locale changes displayed wording without rewriting historical rows.
