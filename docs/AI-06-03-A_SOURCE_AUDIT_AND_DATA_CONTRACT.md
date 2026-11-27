# AI06-03-A — Source Audit & Data Contract Design

## Executive summary

Verified: Laravel has an authorization-aware active medication schedule reader and an authorization-aware, paginated dose occurrence reader. Caregivers require distinct permissions for schedules and adherence. Medication reminders are stored separately from general notifications and linked to dose occurrences; reminder delivery does not establish ingestion.

The approved assistant default timezone is Asia/Aden, but adherence generation and date sections use config medication_adherence.timezone = Asia/Riyadh. Schedule definitions also retain per-schedule IANA timezones. Do not forward raw snapshots or occurrence models to Python. A dedicated bounded read contract and Laravel fact minimization are needed for assistant history and reminder queries.

## Inspected files

- app/Modules/MedicationManagement/Application/MedicationScheduleReader.php
- app/Modules/MedicationManagement/Data/MedicationScheduleSnapshot.php
- app/Modules/MedicationManagement/Contracts/MedicationScheduleReadContract.php
- app/Modules/MedicationManagement/Models/PatientMedication.php
- app/Modules/MedicationManagement/Models/MedicationSchedule.php
- app/Modules/MedicationManagement/Application/MedicationManager.php
- app/Modules/MedicationManagement/Application/MedicationScheduleRules.php
- app/Modules/MedicationManagement/Routes/api.php
- app/Modules/MedicationAdherence/Application/DoseOccurrenceManager.php
- app/Modules/MedicationAdherence/Models/DoseOccurrence.php
- app/Modules/MedicationAdherence/Models/DoseReminder.php
- app/Modules/MedicationAdherence/Models/DoseAdherenceEvent.php
- app/Modules/MedicationAdherence/Http/Controllers/DoseOccurrenceController.php
- app/Modules/MedicationAdherence/Http/Resources/DoseOccurrenceResource.php
- app/Modules/MedicationAdherence/Routes/api.php
- app/Modules/CareNetwork/Domain/PermissionGroup.php
- config/medication_adherence.php
- database/migrations/2026_11_19_000002_create_medication_management_tables.php
- database/migrations/2026_11_19_000003_create_medication_adherence_tables.php
- tests/Feature/MedicationManagement/MedicationManagementTest.php
- tests/Feature/MedicationManagement/MySqlMedicationManagementIntegrationTest.php
- tests/Feature/MedicationAdherence/MedicationAdherenceTest.php
- tests/Feature/MedicationAdherence/MySqlMedicationAdherenceIntegrationTest.php
- tests/Feature/CareNetwork/CareRelationshipAccessAuthorizationTest.php
- AI06 conversation service/fact builder/plan validator and Python assistant schemas, planner, service, and related tests.

## Medication model — verified

PatientMedication (app/Modules/MedicationManagement/Models/PatientMedication.php) is scoped through patient_id and has medication_name, nullable strength, dosage_value (decimal:4), dosage_unit, route, status, start_date, end_date. start_date/end_date are immutable_date casts. It hasOne MedicationSchedule and a change history relation. No soft-delete behavior was found in the model.

MedicationSchedule (app/Modules/MedicationManagement/Models/MedicationSchedule.php) belongs to PatientMedication. It has frequency_type, nullable frequency_interval, scheduled_times (array), scheduled_days (array), timezone, effective_start_date, and nullable effective_end_date. Snapshot documentation says times are local HH:mm values; arrays permit multiple daily times. Exact accepted frequency values are validated in MedicationScheduleRules.php and must be treated as an allowlist du
ring implementation.

The reader selects status ACTIVE only and excludes schedules not currently effective in the schedule timezone. A missing schedule is filtered out. It does not return inactive/history records. The lifecycle's complete set of medication statuses should be taken from MedicationManager validation and migration constraints; do not infer additional states from UI labels.

## Reader and snapshot — verified

MedicationScheduleReadContract defines:
- activeSchedulesForPatient(Authenticatable $principal, int $patientProfileId): list<MedicationScheduleSnapshot>
- activeSchedulesForGeneration(int $afterMedicationId = 0, int $limit = 500): list<MedicationScheduleSnapshot>

MedicationScheduleReader::activeSchedulesForPatient checks allowsPatientSelfAccess OR allowsCaregiverPermission(..., MedicationsManage) before querying. Exceptions fail closed. It scopes PatientMedication by patient_id and status ACTIVE, eager loads schedule, and orders by medication id. The currently-effective filtering uses now($schedule->timezone) and both medication/schedule start and end dates.

Snapshot fields (MedicationScheduleSnapshot): medicationId, patientProfileId, medicationName, strength, dosageValue, dosageUnit, route, frequencyType, frequencyInterval, scheduledTimes, scheduledDays, timezone, effectiveStartDate, effectiveEndDate, scheduleId, medicationStatus, medicationStartDate, medicationEndDate. It contains identifiers and extra medication details; it must be minimized before Python. The patient read returns all matching rows, with no assistant date filtering or bound.

## DoseOccurrenceManager — verified

Read methods:
- list(actor, patientId, perPage) authorizes then queries occurrences scoped by patient_profile_id, eager-loads events, orders scheduled_at descending, and paginates with perPage clamped to 1..100.
- listSections(actor, patientId, perPage) authorizes then partitions by local today/upcoming/history and paginates each section.
The read does not offer a caller-supplied date range, exact total across an assistant window, or a dedicated result/truncation contract.

Authorization is in DoseOccurrenceManager::authorize (near line 266): patient self-access OR caregiver MedicationAdherenceManage; access-service exceptions deny. list/listSections perform authorization before their patient-scoped query.

Mutating operations include generate(), process(), and act(); these must never be invoked by assistant reads. act() records user actions and audit events; process() updates statuses and dispatches reminders.

DoseOccurrence model fields include medication_id, medication_schedule_id, patient_profile_id, scheduled_at, timezone, grace_period_minutes, medication name/strength/dosage/route snapshots, status, actual_intake_at, taken_recorded_at, skipped_at, missed_at, and event relation. Its date casts are immutable_datetime. Migration 2026_11_19_000003_create_medication_adherence_tables.php declares scheduled_at as timestamp (no fractional precision specified), timezone string(64), and patient/time/status indexes.

Observed stored occurrence statuses in manager/tests: SCHEDULED, DUE, MISSED, TAKEN, TAKEN_LATE, SKIPPED. Treat these exact values as the observed allowlist; verify schema constraints before final enforcement. User actions are TAKEN and SKIPPED; system process promotes SCHEDULED to DUE and later MISSED. No occurrence row is not a status and conveys no adherence outcome.

## Authorization matrix — verified

| Case | Requirement | C
heck before query |
|---|---|---|
| Patient reads own schedules | patient self-access | Yes, MedicationScheduleReader::activeSchedulesForPatient |
| Caregiver reads schedules | active relationship and MedicationsManage | Yes, same reader |
| Patient reads own occurrence history | patient self-access | Yes, DoseOccurrenceManager::list/listSections |
| Caregiver reads occurrence history | active relationship and MedicationAdherenceManage | Yes, same manager |

PermissionGroup.php declares MedicationsManage = medications.manage and MedicationAdherenceManage = medication_adherence.manage. CareRelationshipAccessAuthorizationTest explicitly verifies they do not imply each other. Relationship validity and permission resolution live in PatientDataAccessContract implementation. AI06's generic patient access check alone must not authorize medication or adherence facts. Recheck the relevant module authorization before retrieval after remote planning.

## Reminder source and lifecycle — verified

DoseReminder (app/Modules/MedicationAdherence/Models/DoseReminder.php) is associated with a dose occurrence via dose_occurrence_id. Fields used by the manager include reminder_type, scheduled_for, status, attempts, next_attempt_at, sent_at, last_error, recipient_account_id, and recipient snapshot state. Migration 2026_11_19_000003_create_medication_adherence_tables.php is the schema source; inspect exact types/constraints when coding.

Reminder types observed in manager: BEFORE_DOSE, DOSE_DUE, DOSE_MISSED. Reminder statuses assigned/checked: PENDING, SENT, FAILED, EXHAUSTED, SUPPRESSED. They are stored strings, not PHP enum cases. DoseOccurrenceManager::process selects due pending/eligible failed reminders; deliverReminder verifies relevance against occurrence status, dispatches through InAppNotificationDispatcher with InAppNotificationType::MedicationBeforeDose/MedicationDoseDue/MedicationDoseMissed, then records delivery outcome. General account notifications must not be queried by the assistant.

A scheduled occurrence is a planned dose record. A reminder row is a reminder attempt/state. SENT means the dispatcher reported delivery; it does not prove intake. Dose status is a separate recorded occurrence state. Absence of an occurrence says nothing about taken/missed.

## Timezone and UTC — verified and unresolved

- config/app.php defaults PHP app timezone to UTC.
- config/medication_adherence.php sets medication_adherence.timezone to Asia/Riyadh.
- DoseOccurrenceManager::generate()/generateForSchedule use this config timezone for generation windows and cadence calculations. Schedule wall-clock time and days are interpreted in this configured zone during occurrence generation, even though MedicationScheduleSnapshot carries a per-schedule timezone. The generated occurrence snapshots the configured timezone.
- insertOccurrence writes scheduled_at formatted as Y-m-d H:i:s after conversion to UTC, and stores timezone separately. DoseOccurrenceResource serializes scheduled_at in UTC while returning timezone. UI dose-card converts scheduled_at/actual_intake_at to the occurrence timezone.
- listSections constructs today/tomorrow boundaries in the adherence config timezone and converts to UTC before filtering scheduled_at.
- DoseOccurrenceManager::act normalizes supplied local/offset intake timestamps to UTC using the configured adherence timezone for naïve values.

The Asia/Aden assistant policy belongs at the Laravel assistant boundary. Pass an explicit UTC ha
lf-open date range to a new read operation; do not change adherence config or let listSections pick its own timezone boundaries. For inclusive local dates, construct local start-of-day and day-after-end start-of-day in Asia/Aden, convert both instants to UTC, then query scheduled_at >= startUtc and < endUtc. Convert returned timestamps for display in Laravel. Existing list() can return records, but it cannot express a date range; do not assume it can safely serve the assistant contract without adding a dedicated bounded read method. Preserve each occurrence's original timezone as separate metadata when the question concerns the schedule’s local wall time. Asia/Aden and Asia/Riyadh must not be treated as interchangeable identifiers. DST behavior follows PHP timezone-database rules; no custom DST policy was found.

Medication schedules retain their own timezone and local HH:mm definitions. Occurrence timestamps are UTC instants; no timezone conversion is required to filter stored timestamps once Laravel has computed UTC boundaries.

## Existing test coverage

MedicationManagementTest and its MySQL integration suite cover medication operations and caregiver MedicationsManage scenarios. MedicationAdherenceTest and its MySQL integration suite cover generation/idempotency, status transitions, UTC normalization, configured timezone, reminder retries/delivery/suppression, and relevant caregiver authorization. CareRelationshipAccessAuthorizationTest verifies permission separation. Tests include synthetic fixtures.

No assistant-specific tests were found for medication facts, explicit Asia/Aden occurrence ranges, result truncation, reminder-specific reads, absence semantics, or enforcing both permissions independently through assistant planning/retrieval. MySQL integration test files exist, but were not executed for this audit.

## Proposed typed assistant facts — design only

All facts are constructed in Laravel with request-scoped fact_id values. Never pass models, snapshots, primary keys, patient/account IDs, notes/reasons, event histories, recipient identity, or raw notification payloads.

Medication schedule fact:
- fact_id: string, request-scoped opaque reference.
- fact_type: medication_schedule.
- value.medication_name: string.
- value.status: exact verified medication state (initially ACTIVE for reader output).
- value.frequency_type: string from validated schedule values.
- value.frequency_interval: integer|null.
- value.scheduled_times: string[] in local HH:mm.
- value.scheduled_days: string[].
- value.timezone: IANA string from schedule.
- value.medication_start_date/effective_start_date: YYYY-MM-DD.
- value.medication_end_date/effective_end_date: YYYY-MM-DD|null.
Only send separate dates; do not collapse two intervals. Omit strength, dosage, route unless separately approved as necessary.

Dose occurrence fact:
- fact_id: string.
- fact_type: dose_occurrence.
- value.medication_name: string from occurrence snapshot, nullable if absent in legacy data.
- value.scheduled_at: UTC RFC3339 string.
- value.timezone: stored zone.
- value.status: one of observed occurrence statuses.
- value.actual_intake_at: UTC RFC3339|null.
- value.taken_recorded_at/skipped_at/missed_at: UTC RFC3339|null only when appropriate.
Use Laravel to construct UTC range, local display values if needed, stable ordering and truncation. Omit all IDs, reason text, dosage snapshots, and event payload.

Medication reminder fact (only if delivery status questions remain in 
scope):
- fact_id, fact_type medication_reminder.
- value.type: BEFORE_DOSE|DOSE_DUE|DOSE_MISSED.
- value.status: PENDING|SENT|FAILED|EXHAUSTED|SUPPRESSED.
- value.scheduled_for/sent_at: UTC RFC3339|null.
- value.related_occurrence_status: allowlisted dose status, if safely joined.
Read only DoseReminder joined to patient-scoped DoseOccurrence, after MedicationAdherenceManage authorization. Never infer dose status from reminder status.

Empty findings should be typed separately: no_medications, no_schedules, no_occurrences_in_period, unavailable. A missing row is not encoded as an occurrence fact. Error categories should distinguish forbidden, invalid/unsupported, and unavailable.

## Query-planner extension — proposal, not implemented

Small allowlist proposals:
- medication_list: medication names/statuses; MedicationsManage; no date range; clarify whether user means current or historical medications.
- medication_schedule: schedule/times/effective dates; MedicationsManage; clarify ambiguous medication or unspecified schedule intent.
- dose_occurrence_history: statuses recorded in range; MedicationAdherenceManage; explicit range or previous seven local calendar days in Asia/Aden.
- medication_reminder_status: delivery state only, if product confirms this query; MedicationAdherenceManage; bounded period and reminder-specific read.

Plan fields should be strict: status, query_type, optional paired start_date/end_date, optional medication name phrase for Laravel-side deterministic resolution, and timezone limited to approved client context. Planner does not authorize. Reject unknown fields/types/metrics/dates. Avoid unconstrained natural-language-to-database predicates. Upcoming occurrences can only use already-generated DoseOccurrence rows; never call generate() from a query. Clarify ambiguous medication names/date ranges before retrieval.

Result policy (proposal): cap individual facts at 50; return exact total_count and truncated boolean, stable timestamp order with internal ID tie-breaker before stripping IDs. Confirm cap with product/API owners.

## Empty, unavailable, and failure semantics — proposal

- No medication records: say no matching medication records were found.
- No active schedule: say schedule details are unavailable; do not invent times.
- No occurrences in range: say no occurrence records were found; do not characterize as taken or missed.
- Missing occurrence medication snapshot: name unavailable, not fabricated.
- Incomplete schedule fields: expose only present fields and state what is unavailable.
- Unauthorized: stop before retrieval/planning transmission where possible; return existing application authorization response.
- Service/query failure: safe unavailable response, no raw exception/data in Python.
- Unsupported or ambiguous query: explain briefly and ask for needed clarification; no retrieval.
- Truncated: disclose that only a limited subset is shown.

## Gaps, risks, and AI06-03-B sequence

Gaps: no dedicated assistant bounded date-range occurrence reader; no reminder-specific read contract; active schedule reader is unbounded and excludes inactive/history; Python fact schemas/planner need typed medication additions; assistant's general patient authorization is not the module-specific permission check. Confirm migration status constraints, frequency type allowlist, reminder schema types, and effective policies before implementation.

Recommended sequence:
1. Verify exact migration constraints and lifecycl
e allowlists; resolve whether assistant schedule facts are only current active schedules.
2. Design/implement authorized bounded schedule and occurrence read contracts in Laravel; patient authorization and module-specific permission before query.
3. Add reminder reads only if delivery-state questions are approved; scope strictly through patient occurrences.
4. Add Laravel fact builders with opaque request-scoped IDs, field minimization, limits, stable order, and partial-data semantics.
5. Extend planner and Python schemas/prompts using current provider/model; no patient identity or DB access in Python.
6. Add tests for distinct permissions, patient scope, Asia/Aden UTC boundaries, empty/unavailable, truncation, missing occurrence, reminders versus dose status, planner invalidity, and Smart Summary regression.
7. Verify synthetic SQLite and configured MySQL integration suites separately.

## Unknowns

- Exact SQL enum/check constraints for medication, occurrence, and reminder status values were not exhaustively confirmed; observed stored values above come from model/service branches and tests.
- No DST-specific tests were identified.
- The assistant reminder query is not implemented; only delivery infrastructure was inspected.
- MySQL integration suites were not run.
- Proposed 50-fact cap and planner fields require review.

This is an audit/design report only; no implementation was performed.

