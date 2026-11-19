# WP-07 — Notifications Architecture

## Module ownership and dependency direction

The existing `app/Modules/Notifications` module already owns authentication email dispatch. WP-07 extends that module with in-app persistence and UI while preserving the existing email dispatcher and mail views.

- **Notifications:** `InAppNotification`, `InAppNotificationWriter`, `InAppNotificationType`, the event listener, routes/controller, Arabic/English catalogs, and views.
- **CareNetwork:** publishes scalar integration events at successful workflow boundaries. It continues to own invitations, requests, relationships, permissions, and authorization.
- **Identity:** remains the source of account status, consumed through `AccountDirectoryContract::isActiveAccountId`.
- **UserManagement:** remains the owner of patient profiles and representative assignments. CareNetwork resolves the authoritative recipient through its existing published profile contract before publishing the event.
- **Audit:** keeps its existing audit records; Notifications does not duplicate them.

CareNetwork does not import Notifications models or query its table. Notifications does not query CareNetwork or UserManagement tables. The event contracts contain only scalar account/object identifiers, direction, and final status needed to choose a template and recipient.

## Event flow and transaction boundary

1. CareNetwork validates and persists the business transition in its existing transaction.
2. CareNetwork dispatches a `ShouldDispatchAfterCommit` event with the resolved recipient and minimal event facts.
3. If the transaction rolls back, Laravel discards the event callback.
4. After commit, `HandleCareNetworkNotifications` maps supported direction/status combinations to a closed `InAppNotificationType`.
5. `InAppNotificationWriter` checks account status through Identity, then performs an atomic database insert.

WP-02 creation/response and WP-03 creation/response events are dispatched inside the existing CareNetwork transaction and execute after commit. WP-04 dispatch occurs after its termination transaction and audit recording. Cancellation and expiry event statuses are ignored. Notification failure cannot roll back an already committed care operation; with the current synchronous approach, a persistence exception is surfaced to the request. There is no queue, outbox, or retry scheduler in this MVP.

## Persistence and idempotency

Migration `2026_11_18_000005_create_in_app_notifications_table.php` creates `in_app_notifications` with:

- auto-increment identifier;
- recipient account ID (no account foreign key, preserving notification history independently of account deletion);
- type string;
- deterministic event key;
- JSON payload, always `{}` in MVP;
- nullable `read_at` and timestamps.

The unique index `(recipient_account_id, event_key)` provides account-scoped idempotency, including multiple recipients for one event. Index `(recipient_account_id, read_at, created_at)` supports account listing and unread count. MySQL uses InnoDB. `insertOrIgnore` plus the unique constraint makes duplicate listener and worker execution safe.

Rendered text is not persisted. The stable event type maps to `Resources/lang/ar/in_app.php` and `Resources/lang/en/in_app.php` at read time. Action URLs are selected from a closed map of existing routes; no client-supplied URL or object identifier is trusted.

## Read API and UI

The authenticated route group exposes:

- `GET /notifications`: recipient-scoped, newest-first pagination (20 rows), unread count, and empty state;
- `POST /notifications/{notification}/read`: owner-scoped lookup and idempotent read timestamp;
- `POST /notifications/read-all`: recipient-scoped update of unread rows.

The Arabic RTL Blade view provides keyboard-focusable controls, accessible labels, date/time, read state, and only safe existing-list links. The identity home navigation displays an unread count for its authenticated account. The unread count uses SQL `COUNT` rather than loading records.

## Failure behavior and boundaries

- Missing/invalid account IDs and inactive recipients are ignored by the writer; the workflow's committed state remains authoritative.
- A stale or missing business record does not affect display because messages and routes do not dereference business records.
- A foreign notification identifier is queried within the authenticated recipient scope and returns 404.
- Reading a notification never calls CareNetwork or changes a relationship/request.
- Direct model/table access across module boundaries is not introduced.

## Verification evidence

SQLite tests cover localized content, persistence, isolation, read state, routes, and boundaries. Guarded MySQL tests cover the schema, after-commit/rollback behavior, two-process event deduplication, and real WP-02/WP-03/WP-04 workflow recipient resolution. The full configured MySQL suite and CareNetwork/UserManagement SQLite regression suite are part of the WP-07 verification record.
