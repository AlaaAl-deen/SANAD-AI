# SANAD Care — Version 1 Health Data Timezone UI Policy

**Status:** Owner-approved frontend policy specification  
**Scope:** Blood pressure readings, blood glucose readings, and their analytics UI in Version 1.

## 1. Approved frontend decisions

### Measurement controls

- Blood pressure and blood glucose forms use native HTML `datetime-local` inputs instead of free-text timestamp fields.
- Users see and enter the measurement wall time in `Asia/Aden`. The UI does not show a timezone selector or ask users to enter a timezone, UTC time, or UTC offset.
- Because `datetime-local` contains no timezone or offset, frontend code must convert/prepare its value to satisfy the existing Laravel request contract. It must not send the naive control value directly where the existing contract requires an offset-aware timestamp.
- The frontend submits the existing field names and request shape. It prepares `measured_at` as an ISO 8601 timestamp with seconds and an explicit offset consistent with `Asia/Aden` at that local date/time, and submits `measured_at_timezone` as `Asia/Aden` where the existing endpoint requires it.

### Analytics controls

- The analytics UI uses `Asia/Aden`, not the browser-detected timezone.
- The frontend submits `timezone: "Asia/Aden"` in the existing Laravel analytics request shape. Laravel and Python request contracts, routes, and processing remain unchanged.
- Analytics date controls continue to submit local calendar dates; the frontend does not calculate or replace the backend's authoritative UTC window boundaries.

### Display

- The frontend displays health-reading timestamps in `Asia/Aden`.
- Stored `measured_at` values remain UTC clock fields. When formatting an offset-free database `DATETIME` value in the browser, frontend code must first interpret those clock fields as UTC, then format that instant with the `Asia/Aden` IANA timezone.
- Do not change Laravel's global application timezone, medication scheduling timezone behavior, or unrelated application date/time behavior.

## 2. Existing backend contract and invariants

This policy changes frontend presentation and request preparation only. It does not introduce a backend timezone policy or change backend processing.

- Existing HealthData create and timestamp-correction requests use `measured_at` and `measured_at_timezone`. The current timestamp resolver requires a full ISO 8601 date/time with seconds and an explicit offset (`Z` or `±HH:MM`), validates the IANA timezone and offset consistency, and returns a UTC timestamp for persistence.
- Frontend code must produce values accepted by that existing contract; it must not require an API/schema change to accept naive local datetime strings.
- Existing analytics requests include the `timezone` field. The UI supplies `Asia/Aden` through that field; this document does not change which values the existing API accepts from other callers.
- UTC database storage, existing `measured_at_timezone` and `timestamp_status` behavior, resolved-only analytics filtering, and timestamp-correction restrictions/audit behavior remain unchanged.
- Existing resolved records are not rewritten. Existing unresolved legacy readings remain unresolved, unchanged, and excluded from analytics. No migration, backfill, or bulk update is part of this frontend policy.
- Laravel's global application timezone remains UTC. The Python analytics service and its request/response contract are unchanged.

## 3. Frontend conversion guidance

The browser's local timezone must not be used to interpret a `datetime-local` value. For a local wall-time value:

1. Parse the date and time components without applying the browser's timezone.
2. Resolve candidate instants using the `Asia/Aden` timezone rules (for example, with `Intl.DateTimeFormat` using an explicit `timeZone`), and verify that formatting each candidate back in `Asia/Aden` reproduces the submitted wall time.
3. For an ordinary unambiguous local time, serialize the matching instant with its `Asia/Aden` offset as `YYYY-MM-DDTHH:mm:ss±HH:MM`, and submit the existing IANA field as `Asia/Aden`.
4. Do not guess by appending a fixed `+03:00`, use the browser's default timezone, or silently normalize an invalid local time.

The API contract permits an explicit offset to identify an instant and its existing timezone validation checks consistency. The frontend conversion therefore adapts the control value to that contract; it does not change the contract.

## 4. Unresolved frontend behavior requiring owner approval

- **Transition overlaps and gaps:** If `Asia/Aden` rules ever produce an ambiguous local time or a nonexistent local time, decide whether the UI rejects it or how it chooses a valid occurrence. Do not silently select or normalize one. The emitted explicit offset must match the chosen instant and pass the existing backend resolver.
- **Browser timezone database compatibility:** Confirm the supported browser/runtime baseline for IANA `Intl` timezone support and how UI behavior is verified when its timezone data differs from PHP/Python timezone data. The frontend must not fall back to the browser's own timezone or a hardcoded offset.

## 5. Acceptance criteria

- Both HealthData creation forms and resolved timestamp-correction controls use `datetime-local`, with no timezone selector, free-text timestamp, or request for a UTC offset.
- Frontend request preparation sends the existing field names and produces an offset-bearing `measured_at` consistent with `Asia/Aden`, plus `measured_at_timezone = Asia/Aden` where required by the current request contract.
- Analytics UI uses and submits `Asia/Aden` rather than browser-detected timezone; request/response schemas and backend behavior are unchanged.
- Health-reading timestamps are displayed in `Asia/Aden`, with stored UTC clock fields interpreted as UTC before browser formatting.
- No backend, Python, database, migration, medication scheduling, or global timezone behavior changes.

## Revision history

- **Version 1 frontend timezone policy:** Limited the approved `Asia/Aden` change to HealthData and analytics UI/input preparation. Documented `datetime-local` conversion into existing request fields and explicit preservation of backend contracts and processing. Recorded unresolved local-time transition and browser timezone-data behavior without selecting a policy.
