# WP-07 — Implementation Plan and Completion

## Ordered work

1. **Repository and architecture audit** — inspect the existing Notifications email-only module, module providers, CareNetwork operations/events, Identity and UserManagement contracts, routes/layouts, migrations, PHPUnit setup, and working tree. Completed before implementation; no `.env` content was inspected.
2. **Requirements and architecture** — record BR-001–BR-016, event recipients, privacy, status policy, synchronous after-commit integration, schema, routes, and the no-outbox limitation in the companion WP-07 requirements and architecture records.
3. **Consistency check** — preserve WP-02 invitation-selected groups, WP-03's exact `health_data.view` plus `health_data.record` set, WP-04 immediate termination/history behavior, WP-06 checks, and UserManagement ownership of patient/representative data. No new CareNetwork permission or data-access authority is added.
4. **Persistence and application layer** — add the InnoDB migration, notification model/type/catalogs, recipient status check, unique event/recipient insert, and scalar event listener.
5. **Workflow integration** — add recipient-bearing after-commit events to WP-02 and WP-03 operations, and publish a termination event after WP-04's committed state and audit record.
6. **Authenticated interface** — add list, single-read and bulk-read routes/controller, Arabic RTL view, pagination, empty state, safe fixed route links, and home navigation unread count.
7. **Automated verification** — add SQLite feature coverage, MySQL after-commit/rollback tests, independent-worker idempotency verification, and one guarded end-to-end test across WP-02, WP-03 and WP-04.
8. **Final review and quality checks** — run relevant regression suites, inspect module boundaries and Git status, run Pint, PHP syntax checks, and `git diff --check`.

## Files introduced or extended

### Notifications module

- Added `Application/InAppNotificationWriter.php`, `Domain/InAppNotificationType.php`, `Models/InAppNotification.php`, `Listeners/HandleCareNetworkNotifications.php`, and `Http/Controllers/InAppNotificationController.php`.
- Extended `Providers/NotificationsServiceProvider.php` to register CareNetwork listeners, catalogs, views, and the home unread count.
- Added `Resources/lang/ar/in_app.php`, `Resources/lang/en/in_app.php`, and `Resources/views/in-app/index.blade.php`.
- Added migration `database/migrations/2026_11_18_000005_create_in_app_notifications_table.php`.

### Integration and tests

- Extended CareNetwork invitation and request event payloads with scalar recipient and direction fields; added the relationship-terminated event and dispatch points.
- Added authenticated notification routes in `routes/web.php` and a navigation link/count in the Identity home view.
- Added `tests/Feature/Notifications/InAppNotificationsTest.php` and updated Notifications and contract-boundary tests.
- Added guarded MySQL tests under `tests/MySql/Notifications/` and the independent process worker `tests/Fixtures/in_app_notification_worker.php`.
- Added those MySQL tests to `phpunit.mysql.xml`.

## Database change

One migration creates `in_app_notifications`. It uses the unique `(recipient_account_id, event_key)` constraint and recipient/read/created index described in the architecture record. `down()` drops only the new table. No manual migration command was run; migrations executed by tests were guarded by `MySqlTestDatabaseGuard` and used `mysql_testing`.

## Verification results

- SQLite CareNetwork/UserManagement/Identity/Notifications regression suite: **132 tests, 2,561 assertions, passed** using a temporary PHPUnit configuration explicitly forcing SQLite in-memory.
- Full `phpunit.mysql.xml` suite: **112 tests, 1,092 assertions, passed; 2 skipped**.
- Guarded WP-07 MySQL unit of work: **7 tests, 32 assertions, passed**.
- Guarded MySQL after-commit/rollback suite: **4 tests, 9 assertions, passed**.
- Guarded MySQL concurrent duplicate-event test: **1 test, 11 assertions, passed**; two independent workers processed the same event and one persisted record remained.
- Guarded MySQL end-to-end WP-02/WP-03/WP-04 notification test: **1 test, 39 assertions, passed**.
- Pint check, PHP syntax checks, and `git diff --check`: passed.

## Risks and outstanding work

- Synchronous after-commit processing has a crash window after the CareNetwork commit. A transactional outbox or dependable queued retry is a future reliability decision; no queue infrastructure was introduced.
- The two skipped tests are reported by the full PHPUnit suite; all non-skipped tests passed. (The suite summary did not print skip names.)
- Existing unrelated working-tree modifications and untracked files were present before WP-07. They are preserved and not claimed as WP-07 changes.
- No WP-07 owner acceptance or closure is implied by this report.
