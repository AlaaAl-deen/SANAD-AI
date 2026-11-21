# SP-002 Identity Operations

This runbook covers the Identity infrastructure introduced by SP-002. It does
not authorize production deployment or replace the unified requirements.

## Required environment

Keep credentials and keys outside source control.

| Setting | Local development | Hosted MVP |
|---|---|---|
| `APP_URL` | `http://localhost` | Verified HTTPS application origin |
| `DB_CONNECTION` | `mysql` for target-behavior checks | `mysql` |
| `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD` | Dedicated development database | Least-privilege MySQL account and database |
| `DB_CHARSET`, `DB_COLLATION` | `utf8mb4`, target collation | Match the tested deployment collation |
| `SESSION_DRIVER` | `database` | `database` |
| `SESSION_LIFETIME` | `120` | `120` |
| `QUEUE_CONNECTION` | `database` | `database` |
| `MAIL_MAILER` | `smtp` | `smtp` |
| `MAIL_HOST`, `MAIL_PORT` | Mailpit at `127.0.0.1:1025` | Brevo SMTP relay, port `587`, after sender verification |
| `MAIL_SCHEME` | Blank for local Mailpit | `tls` |
| `MAIL_USERNAME`, `MAIL_PASSWORD` | Blank for Mailpit | Brevo SMTP login and SMTP key; never an API key |
| `MAIL_FROM_ADDRESS` | `no-reply@sanad.local` | Verified sender address |
| `AUDIT_IDENTITY_HMAC_KEY` | Dedicated test/development key, 32+ characters | Secret-store value, 32+ characters and distinct from `APP_KEY` |

`APP_KEY` must also be set through the deployment secret store. Do not reuse
the Audit HMAC key as the application key.

Application startup validates that `AUDIT_IDENTITY_HMAC_KEY` is present, at
least 32 characters, and distinct from `APP_KEY`. The local `.env` must contain
a locally generated value; `.env.example` intentionally contains no usable key.
Production must provision the value through its secret store before starting
web or worker processes. The key is never printed by readiness checks.

## Database preparation

1. Take and verify a database backup before schema deployment.
2. Review migration status. This repository's active development database had
   the two SP-001 Audit migrations pending during SP-002 preparation; do not
   assume an environment has the same migration history.
3. The nullable-name migration preserves values. Its rollback refuses to make
   `users.name` required while a null value exists.
4. The status migration adds `active` as the default for new accounts. It stops
   before changing the schema if existing users are present without an approved
   status backfill. Inspect and approve a backfill before retrying in a populated
   environment.
5. Run `php artisan migrate --force` only against the reviewed deployment
   database. Confirm every migration result before enabling Identity routes.

## Queue and scheduler

### Medication adherence reminder recovery

Medication adherence processing must run at the top level, outside any
caller-owned database transaction. Legacy reminders marked
`LEGACY_UNKNOWN` are handled conservatively: one historical notification with
the expected event key and type can recover its recipient; multiple possible
recipients or no historical notification leave the reminder preserved and
suppressed. Operator review is required for these suppressed legacy reminders;
the system does not select a replacement recipient automatically. New
`UNRESOLVED` reminders may resolve the current patient owner once before
dispatch and then persist that recipient snapshot. A `SNAPSHOTTED` reminder
with no recipient ID is inconsistent and is preserved in `SUPPRESSED` state
for operator review. None of these cases should be redirected automatically.

Run a persistent worker under the deployment process manager:

```text
php artisan queue:work database --tries=4 --timeout=30
```

Configure the Laravel Scheduler to run `php artisan schedule:run` every minute.
The Identity pending-registration cleanup runs daily; Audit security retention
purge remains scheduled by the Audit module. A registered schedule does not
prove the process is running.

Failed-job pruning remains a manual weekly operation under the SP-001 deferral:

```text
php artisan queue:prune-failed --hours=336
```

Inspect failed-job counts and confirm that retries do not expose recipients,
passwords, reset tokens, or verification tokens.

## Token-bearing URL logging

Verification and password-reset tokens are carried in route path segments so
Laravel can validate them on GET. Application code does not intentionally log
these values, but default request/error logging and infrastructure access logs
may record full paths. `Referrer-Policy: no-referrer` and `Cache-Control:
no-store, private` are set on token-bearing pages to reduce browser-side
leakage; these headers do not redact server logs.

Before deployment, configure the web server, load balancer, CDN, WAF, reverse
proxy, and centralized request-log pipeline to replace the token segment in
`/verify-email/{token}` and `/reset-password/{token}` with a fixed marker before
recording or forwarding request paths. Do not log query strings or request
bodies for these endpoints. Verify redaction with a synthetic token in a
staging environment and ensure exception-reporting context uses the redacted
route template. Do not use a real account token for this check.

## Login timing verification

Login performs one password-hash verification whether the submitted identity
matches an account or not. For a missing account it checks against a fixed,
public dummy bcrypt hash; this reduces the direct hash-work difference but does
not guarantee equal end-to-end response times. Before launch, compare randomized
request-time samples for a synthetic existing account with a wrong password and
a synthetic nonexistent address, using the same network path and rate-limit
conditions. Review the distributions, not only one request or identical error
text. Do not report timing enumeration as eliminated from code inspection alone.

## Email verification

For local development, start Mailpit and confirm the configured SMTP host and
port. Exercise a complete registration and reset flow; inspect the captured
message and verify that GET of the verification link does not confirm the
address. The explicit confirmation POST must be required.

Before public launch, activate the Brevo account, verify sender/domain records,
configure the SMTP key in the secret store, send a real delivery to a controlled
mailbox, and verify delivery and link expiry. The current repository environment
uses the log mailer; hosted SMTP delivery has not been demonstrated by this
implementation task.

## Release checks

- HTTPS and secure cookie settings are configured.
- Scheduler and database queue worker are running and monitored.
- MySQL integration tests pass against the deployment collation.
- Backup and restore are tested.
- Suspension is integrated with the future UserManagement status writer, which
  must dispatch `AccountSuspended` after the status transaction commits.
- AccessControl provides its role mechanism before an administrator account is
  provisioned; public registration never grants a role.
- Initial administrator provisioning is deferred until AccessControl exposes
  its role-assignment mechanism. No temporary/public provisioning path is
  authorized. Once the mechanism exists, the approved dedicated Artisan
  command must be explicitly invoked, securely credentialed, and duplicate-safe.
- UserManagement owns status writes and must dispatch Identity's
  `AccountSuspended` event after commit. Identity handles that event
  synchronously to revoke sessions and PATs; status eligibility is also checked
  on each authenticated request. Reactivation emits `AccountReactivated` for
  Audit and does not restore revoked credentials.
- Patient-level authorization and clinical modules are separately tested before
  real patient data is introduced.

## Change-count reconciliation

The original implementation report's 44-file count corresponds to 43 code,
migration, and test paths plus this operations runbook. The independent review
snapshot showed 48 total Git paths because it also included four project-owner
or planning artifacts: the modified `SANAD_PROJECT_CONTEXT.md` and the
pre-existing untracked `IDENTITY_MODULE_SRS.md`, unified Rev 1.1 requirements,
and historical SP-002 draft. The original report did not count those four as
implementation files. Remediation adds the login timing verifier and tests,
the MySQL resend-lock fixture/test, and an additional changed Audit test path;
the post-remediation Git status count is reported in the remediation report.
