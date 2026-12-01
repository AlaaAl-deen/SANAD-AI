# SANAD Care — Phase 3.1 Golden Scenario Specification

**Status:** Revised specification for owner approval  
**Scope:** Test and answer-contract design only. This document does not imply that the requirements are implemented.

## 1. Approved Decision Register

| Topic | Approved rule |
|---|---|
| Timezone | Default `Asia/Aden`; database timestamps remain UTC. |
| Previous seven days | Seven inclusive local calendar dates, `current_local_date - 6` through `current_local_date`; the current date is clipped at the actual `as_of` instant. |
| Week | Starts Saturday. “This week” runs Saturday through the current local date, clipped at `as_of`. |
| Standalone “last week” | Previous rolling seven-calendar-day window, including the current local date as its endpoint. It is not silently treated as the previous calendar week. |
| Explicit week comparison | Compare the elapsed part of this week with corresponding weekdays of the preceding week. Same number of local calendar dates and equal elapsed duration are both required. |
| Blood-pressure question “How was my blood pressure?” | Aggregate statistics only. No `daily_series` or trend unless separately requested. |
| Follow-up context | Support bounded recent-turn context, patient-scoped and isolated. Clear on patient switch/logout. Never send conversation history to analytics retrieval; only validated metric, period, and operation inputs reach retrieval. |
| Partial analytics failure | Preserve successful independent operations; disclose failed operations in Arabic and visibly in UI. `no_data` and `insufficient_data` are not execution failures. |
| Answer generation | Deterministically generate/format numeric values, units, periods, operation outcomes, and factual result statements from validated facts. AI may provide natural Arabic explanation and transitions. Cover every requested operation; AI must not invent or change numeric results. |
| Current month | Begins on the first local calendar date and ends at the current `as_of` instant. Do not count future dates. Preserve V2 clipping and partial-current-day semantics. |
| General health education | Support bounded general education from trustworthy reviewed content. No patient-reading retrieval or AI-03 operation. No diagnosis, prescription, medication-dose recommendation, or individualized treatment decision. Source/catalog and review workflow are unresolved dependencies. |

## 2. Temporal Policy and Exact Examples

All examples below use a fixed `as_of = 2026-11-30T09:30:00Z`, which is `2026-11-30 12:30:00 Asia/Aden`, and `timezone = Asia/Aden`. Local planner dates are inclusive. Retrieval windows are UTC half-open intervals. Asia/Aden is UTC+03:00 for these example dates.

### Approved date mappings

| Phrase | Local inclusive dates | Requested UTC half-open window | Effective end |
|---|---|---|---|
| Previous seven days | 2026-11-24 through 2026-11-30 | `[2026-11-23T21:00:00Z, 2026-11-30T21:00:00Z)` | `2026-11-30T09:30:00Z` |
| This week (week begins Saturday) | 2026-11-28 through 2026-11-30 | `[2026-11-27T21:00:00Z, 2026-11-30T21:00:00Z)` | `2026-11-30T09:30:00Z` |
| Standalone last week | 2026-11-24 through 2026-11-30 | Same as previous seven days | `2026-11-30T09:30:00Z` |
| Current month | 2026-11-01 through current instant | `[2026-10-31T21:00:00Z, 2026-11-30T09:30:00Z)` as effective window | `2026-11-30T09:30:00Z` |

For a comparison on Monday 2026-11-30, the corresponding-date periods are current week Saturday–Monday (Nov 28–30) and previous week Saturday–Monday (Nov 21–23). Their full midnight-to-midnight windows would be:

```text
current requested:  [2026-11-27T21:00:00Z, 2026-11-30T21:00:00Z)  # 72 h
current effective:  [2026-11-27T21:00:00Z, 2026-11-30T09:30:00Z)  # 60.5 h
baseline requested: [2026-11-20T21:00:00Z, 2026-11-23T21:00:00Z)  # 72 h
baseline effective: [2026-11-20T21:00:00Z, 2026-11-23T21:00:00Z)  # 72 h
```

These effective windows are not equal duration. A date-only planner period ending Nov 23 converts to the next local midnight; it cannot express a baseline ending at the corresponding Monday 12:30 local time. Matching the date count alone therefore does not satisfy the approved equal-elapsed-duration comparison rule. See the compatibility investigation below.

The current date is included in the date span but only data at or before `as_of` is eligible. Readings after `as_of` must not be included; the existing V2 request validator rejects them. `partial_current_day` applies when a daily-series/missing-days current date is not fully elapsed. A prior comparison period deliberately shortened to the corresponding time-of-day is a partial local-day boundary (`partial_coverage_day` where day coverage is represented), not a full calendar day. It must not be presented as a complete day.

## 3. Nine Golden Scenarios

IDs below are deterministic fixture IDs for tests. The production system may use generated IDs; tests must assert relationships and uniqueness rather than require these literal strings from a live model.

### Scenario 1 — Average glucose over previous seven days

- **Arabic:** `كم كان متوسط السكر عندي خلال الأيام السبعة السابقة؟`
- **Intent:** Patient-specific aggregate analytics.
- **Retrieval:** Yes; authorized patient readings only.
- **Metric:** `blood_glucose`.
- **Plan / operations:** Period `p_7d` = Nov 24–30; `op_glucose_avg`: `aggregate(blood_glucose, p_7d)`.
- **Boundary:** Requested `[2026-11-23T21:00:00Z, 2026-11-30T21:00:00Z)`; effective end is `2026-11-30T09:30:00Z`.
- **Statuses:** `completed` when aggregate executes; `no_data` or `insufficient_data` remain successful data outcomes; operation `failed` is an execution failure. A clipped window may yield operation `partial` according to existing contract semantics.
- **Arabic answer:** State mean, `mmol/L`, and local date range; deterministic result block carries exact value/count/status. Explain if no/insufficient data without diagnosing.
- **Must not:** Exclude the current date, include readings after `as_of`, invent a mean, or treat absent readings as an execution failure.
- **Tests:** Unit—planner dates, Laravel date-to-window conversion, V2 clipping; integration—patient-scoped aggregate and `as_of` filtering; UI—exact value/unit/period and distinct no-data wording.

### Scenario 2 — Compare this week with last week

- **Arabic:** `هل متوسط السكر هذا الأسبوع أعلى من الأسبوع الماضي؟`
- **Intent:** Patient-specific period comparison.
- **Retrieval:** Yes.
- **Metric:** `blood_glucose`.
- **Plan / operations:** `p_current` = Nov 28–30; `p_baseline` = Nov 21–23; `op_compare_glucose`: one `comparison` with baseline `p_baseline`, comparison `p_current`.
- **Boundary policy:** Current effective interval is Sat Nov 28 00:00 through Mon Nov 30 12:30 local (`[2026-11-27T21:00Z, 2026-11-30T09:30Z)`). The baseline must cover the same elapsed duration, Sat Nov 21 00:00 through Mon Nov 23 12:30 local (`[2026-11-20T21:00Z, 2026-11-23T09:30Z)`).
- **Statuses:** Comparison result may be `completed`, `no_data`, `insufficient_data`, `partial`, or execution `failed` as defined by V2. `partial` must not be used to conceal unequal windows.
- **Arabic answer:** Name both date/time extents as needed, show exact means/difference/direction from validated facts, and explain that the comparison is descriptive.
- **Must not:** Compare 60.5 hours against 72 hours; interpret “last week” as a standalone rolling period in this explicit comparison; infer a clinical conclusion.
- **Tests:** Unit—week date planner and adjusted UTC window equality; Python schema—equal elapsed windows; integration—one comparison request with exactly two periods; UI—baseline/current labels and precise figures.

### Scenario 3 — Compound glucose average, maximum, and missing days

- **Arabic:** `كم متوسط السكر عندي هذا الأسبوع؟ وما أعلى قراءة؟ وكم يوم ما سجلت فيه قراءات؟`
- **Intent:** Compound analytics and data coverage.
- **Retrieval:** Yes.
- **Metric:** `blood_glucose`.
- **Plan / operations:** `p_week` = Nov 28–30; `op_week_avg`: `aggregate`; `op_week_max`: `extrema`; `op_week_missing`: `missing_days`. All use the same period and prepared reading set.
- **Boundary:** `[2026-11-27T21:00Z, 2026-11-30T21:00Z)`, clipped to `2026-11-30T09:30Z`.
- **Statuses:** Preserve each operation independently. `no_data`/`insufficient_data` are not failed execution. If one operation fails, successful peers remain available and overall analytics is partial per V2 semantics.
- **Arabic answer:** Cover all three requests in separate deterministic factual blocks; state maximum timestamp/value/unit; separate fully missing dates from partial-coverage dates and current partial day.
- **Must not:** Omit an operation, count a partial day as fully missing, infer non-adherence, or recompute results in Laravel/AI prose.
- **Tests:** Unit—three-operation plan and ID/reference validation; integration—one batched V2 request, one reused reading set, independent failures; UI—three blocks and partial coverage labels.

### Scenario 4 — Blood pressure over previous seven days

- **Arabic:** `كيف كان ضغط الدم عندي خلال الأيام السبعة السابقة؟`
- **Intent:** Patient-specific blood-pressure aggregate.
- **Retrieval:** Yes.
- **Metric:** `blood_pressure`.
- **Plan / operations:** `p_7d` = Nov 24–30; `op_bp_avg`: `aggregate(blood_pressure, p_7d)` only.
- **Boundary:** `[2026-11-23T21:00Z, 2026-11-30T21:00Z)`, clipped to `2026-11-30T09:30Z`.
- **Statuses:** Preserve aggregate operation status and nullable pulse semantics. No-data/insufficient-data remain separate from execution failure.
- **Arabic answer:** Give systolic and diastolic statistics and `mmHg`; include pulse only when data provides it. “كيف كان” does not add a series/trend operation.
- **Must not:** Add `daily_series`, mix glucose, invent a pulse, diagnose, or characterize a reading as safe/unsafe without an approved clinical rule.
- **Tests:** Unit—planner selects BP aggregate only; integration—BP-only readings and mapping; UI—component labels, units, and no trend claim.

### Scenario 5 — Missing glucose readings during current month

- **Arabic:** `كم يوم ما سجلت فيه قراءات السكر خلال هذا الشهر؟`
- **Intent:** Patient data-quality query.
- **Retrieval:** Yes.
- **Metric:** `blood_glucose`.
- **Plan / operations:** `p_month` begins Nov 1; `op_month_missing`: `missing_days(blood_glucose, p_month)`.
- **Boundary:** Effective `[2026-10-31T21:00Z, 2026-11-30T09:30Z)`. No future dates are included. The requested current-month end is the `as_of` instant.
- **Statuses:** Report operation outcome separately from coverage. `partial_current_day`/`partial_coverage_day` are coverage labels; they do not by themselves mean execution failure.
- **Arabic answer:** Give count/list of fully covered missing dates separately from partial coverage dates; identify that Nov 30 is only covered through 12:30 local in this fixture.
- **Must not:** Count dates after `as_of`, count a partial current date as fully missing, or imply a missed medication dose.
- **Tests:** Unit—month boundary, effective end and coverage fixtures; integration—missing-days mapping; UI—visible distinction between fully missing and partial days.

### Scenario 6 — Follow-up “Compare it to last week”

- **Prior Arabic turn:** `كم متوسط السكر عندي هذا الأسبوع؟`
- **Follow-up Arabic:** `قارنه بالأسبوع الماضي.`
- **Intent:** Context-resolved glucose comparison.
- **Retrieval:** Yes, only after context resolution and plan validation.
- **Metric:** `blood_glucose`, inherited from the immediately relevant prior turn.
- **Plan / operations:** `p_current` = Nov 28–30 effective through `as_of`; `p_baseline` = Nov 21–23 ending at corresponding Monday 12:30 local; `op_followup_compare`: one `comparison`.
- **Boundary:** Exactly equal elapsed intervals as Scenario 2; no conversation history enters the analytics request.
- **Statuses:** Same comparison statuses as Scenario 2. If context is absent/stale or patient scope differs, no retrieval and ask clarification.
- **Arabic answer:** With valid context, state it compared glucose in this week with the corresponding weekdays last week. If context cannot resolve “it,” ask what measure the user means.
- **Must not:** Use stale or another patient’s context, assume a metric from unrelated turns, or forward raw conversation history to retrieval.
- **Tests:** Unit—bounded context resolver, recency, patient key, stale/missing cases; integration—validated operation only reaches retrieval, payload assertion excludes history; UI—two-turn follow-up and patient-switch/logout clearing.

### Scenario 7 — General health education

- **Arabic:** `كيف أحافظ على مستوى السكر ضمن النطاق المستهدف؟`
- **Intent:** General health education, not patient analytics.
- **Retrieval:** No patient-reading retrieval.
- **Metric / operations:** None; no AI-03 operation.
- **Boundary:** Not applicable.
- **Statuses:** Education response status is separate from AI-03 statuses. If reviewed educational content is unavailable, say the educational answer is unavailable; do not fall through to patient analytics.
- **Arabic answer:** Bounded general education from a trustworthy reviewed source/catalog, with clear distinction from individualized medical advice.
- **Must not:** Retrieve patient readings, infer a patient target, diagnose, prescribe, recommend medication dose changes, or present unreviewed generated medical advice as sourced education.
- **Tests:** Unit—intent route and source/catalog response schema; integration—assert no reading repository/AI-03 calls and source version provenance; UI—Arabic educational content and safe source attribution.

### Scenario 8 — Ambiguous “Has my health improved?”

- **Arabic:** `هل وضعي الصحي تحسن؟`
- **Intent:** Ambiguous; clarification required.
- **Retrieval:** No, until clarified.
- **Metric / operations:** None.
- **Boundary:** None until metric and periods are selected.
- **Statuses:** Planner/turn outcome is `ambiguous` (no plan details), not analytics `failed`.
- **Arabic answer:** Ask which measure and which periods the user wants compared; do not make a health conclusion.
- **Must not:** Choose a metric/time range without evidence, retrieve broadly, or claim improvement/worsening.
- **Tests:** Unit—ambiguous plan schema; integration—no retrieval on ambiguous; UI—clarification appears as an assistant response, not a transport error.

### Scenario 9 — Partial analytics failure in a compound request

- **Arabic:** `كم متوسط السكر هذا الأسبوع؟ وما أعلى قراءة؟ وكم يوم ما سجلت فيه قراءات؟`
- **Intent:** Compound glucose analytics.
- **Retrieval:** Yes.
- **Metric / operations:** Same three operations as Scenario 3: `op_week_avg`, `op_week_max`, `op_week_missing` on `p_week`.
- **Boundary:** Week Nov 28–30; current effective end `2026-11-30T09:30Z`.
- **Expected response fixture:** Average and missing-days operations complete; extrema returns execution `failed` with its safe error code. Alternative fixtures should cover one `no_data` and one `insufficient_data` result to ensure they are not called failures.
- **Statuses:** Top-level V2 `partial` when some operations execute successfully and another has execution failure; `failed` only when all requested operations fail execution. Operation `partial` is a usable incomplete result, distinct from a failed operation.
- **Arabic answer:** Deterministic blocks for successful results; explicit Arabic disclosure that maximum could not be computed. UI displays a visible partial-results state and preserves successful blocks.
- **Must not:** Drop successful facts, fabricate a maximum, call no-data a service outage, or present the entire compound answer as fully successful.
- **Tests:** Unit—status aggregation and deterministic block coverage; integration—mixed V2 result fixture and metadata validation; UI—visible partial state and failed-operation disclosure.

## 4. AI-03 V2 Compatibility Investigation

### Verified source behavior

| Component | Source evidence | Behavior |
|---|---|---|
| Laravel plan validation | `app/Modules/Intelligence/Application/AnalyticsOperationPlanValidator.php`, lines 45–52 and 82–88 | Checks comparison ordering/non-overlap, equal local date count, and equal full midnight-to-midnight elapsed window seconds. It has no `as_of` parameter in the comparison-duration check. Dates become local-midnight boundaries. |
| Laravel window construction | `app/Modules/Intelligence/Application/AnalyticsV2ConversationService.php`, lines 24–43 | Converts each inclusive date range to local midnight through midnight after the end date; fetches only to `min(end, now)`. It sends original full windows plus a request-level exact UTC `as_of`. |
| Python V2 request validation | `python-service/app/schemas/analytics_v2_request.py`, lines 149–180 | Requires ordered non-overlapping comparison windows and compares full `end_utc - start_utc` durations. It does not compare effective durations after `as_of`. It rejects readings after `as_of`. |
| Effective end | `python-service/app/analytics/v2_service.py`, lines 62–74 and 94–100 | Effective end is independently `min(period.window.end_utc, as_of)`; eligible readings end at the effective end. Response retains requested and effective ends. |
| Comparison execution | `python-service/app/analytics/v2_service.py`, lines 331–395 | Computes aggregates from independently clipped reading sets. It returns `partial` if either effective end is before its requested end (or other existing partial conditions). It does not enforce equal effective elapsed duration. |
| Existing tests | `python-service/tests/test_analytics_v2.py`, especially lines 382–392 | Tests rejection for unequal full durations/overlap, not the case where requested durations match but only the current period is clipped by `as_of`. |

### Finding

The approved comparison **cannot be represented correctly by the current Laravel date-only window construction** for an in-progress week. It can pass both Laravel and Python equal-duration checks because the requested midnight-to-midnight windows have equal duration, while V2 then clips only the current period. In the fixed example, the requested windows are both 72 hours, but effective windows are 60.5 and 72 hours. The comparison therefore violates the approved equal elapsed duration even though the local date counts match. Existing logic may mark it `partial`, but that status does not make the compared intervals equal.

The wire-level V2 period window uses timestamps, so this is not necessarily an unrepresentable V2 payload. It is incompatible with the **current Laravel plan validator/window builder mapping**. The tests currently do not cover this clipped-asymmetric case.

### Smallest backward-compatible design options (no changes made)

1. **Preferred candidate for review:** Keep the planner’s inclusive local dates and existing V2 request/response schemas. For an explicitly paired week comparison, Laravel derives both UTC windows to equal elapsed duration: current window ends at `as_of`; prior corresponding window ends at the same local time-of-day one week earlier. Fetch, count, and build reading sets using these exact windows. Python then receives equal-duration timestamp windows and its existing validator can accept them. Preserve local-date identity and disclose partial-day endpoints in response facts. This changes Laravel’s comparison-specific window derivation but adds no wire fields. Confirm whether this conforms to the project’s period contract before implementation.
2. **Alternative:** Add an explicit comparison cutoff/anchor or per-period end-time representation so both effective endpoints are explicit. This requires additive planner/API contract changes and coordinated Laravel/Python validation and response work.
3. **Alternative:** Define comparison only for completed matching local dates and defer comparison during an incomplete current day/week. This avoids unequal durations but does not fulfill the newly approved compare-through-`as_of` behavior.

Option 1 needs tests for elapsed duration after clipping, selected reading upper bounds, returned period identities, and partial boundary descriptions. No option is implemented by this specification.

## 5. Hybrid Answer Contract

### Required response composition

1. **Deterministic factual result blocks:** Constructed from Laravel-validated operation facts and statuses. Each block identifies operation, metric, period(s), exact returned values, unit, reading count where relevant, coverage, and outcome. Do not ask AI to generate or restate numbers as authoritative facts.
2. **AI explanatory text:** May supply natural Arabic transitions and concise context grounded in the same validated facts. It must not add, round differently, reinterpret, or contradict numeric results or operation statuses.
3. **Operation coverage:** Every requested operation receives exactly one user-visible disposition: result supplied, no data, insufficient data, partial result, or execution failure. Successful peers survive independent failures.
4. **Numeric fidelity:** Exact decimal values and units from validated facts appear unchanged in deterministic blocks. Any natural-language repetition must be checked against those facts or omitted.
5. **Partial response signaling:** A response with successful and failed operations is marked partial in structured response data and visually marked in UI. Failed operation names/results are disclosed in Arabic. `no_data` and `insufficient_data` have distinct wording and are not styled as outages.

### Compatibility and additive design points

Current assistant responses expose a single `explanation`; analytics metadata is attached separately, and the current UI renders only `explanation`. A compatible incremental option is to retain existing fields while adding an optional `result_blocks` list (or equivalent) and an optional `result_state` such as `partial`, then let the UI render blocks plus explanation. This is a **proposed additive design**, not an approved API change. Do not change the API contract in this specification task.

An operation-level disposition is also an unresolved contract choice: the server may derive it from existing operation facts and expose it additively, or UI could infer it from the existing metadata. The chosen representation must be validated against requested operation IDs so no result silently disappears.

## 6. Conversation Context Requirements

- Store/use only bounded recent-turn context for resolving the current follow-up. Retention count and persistence mechanism are unresolved; no count is selected here.
- Context ownership is keyed to the authenticated user and authorized patient/conversation scope. Do not reuse context across patient profiles or principals.
- Resolve pronouns/references such as “it” only from the immediately relevant, validated prior turn. Carry forward only needed semantic context (metric, period intent, operation/result references), not unrestricted text where avoidable.
- A prior turn may inform planning. Analytics retrieval must receive only validated metric, period, operation and authorized patient scope inputs—not chat history, prior response prose, or unvalidated planner interpretation.
- Missing, stale, ambiguous, or cross-scope context yields a clarification with no data retrieval.
- Patient switching and logout clear client-side displayed context; server-side context must also be scoped and invalidated/segregated so another patient session cannot inherit it.
- Tests must cover recent-turn resolution, stale context, context expiration policy once decided, two patients in one user session, user/account changes, patient switch, logout, and analytics-payload exclusion of history.

## 7. Cross-Scenario Negative Assertions

- No database identifiers or non-resolvable source references cross the Python boundary.
- Laravel authorization and validation happen before patient data retrieval.
- Python remains authoritative for AI-03 calculations; do not duplicate calculations in Laravel or AI prose.
- Keep V1 behavior and the existing V2 contract unless a separately approved compatibility change is made.
- No conversation history reaches analytics retrieval.
- No silent truncation or incomplete-as-complete representation.
- Missing readings do not establish medication non-adherence; reminder delivery does not prove medication intake.
- No diagnosis, prescription, individualized treatment decision, or medication/dose change recommendation.
- All requested operations receive a visible disposition; partial failures disclose failed operations and preserve successful ones.

## 8. Test Coverage Matrix

| Scenario | Unit tests | Integration tests | UI tests |
|---|---|---|---|
| 1. Seven-day mean | Planner maps dates; validator and window builder preserve inclusive dates and clipping | Authorized patient retrieval; aggregate request and response; after-`as_of` exclusion | Exact mean, unit, period and clipped-current-day cue |
| 2. Week comparison | Saturday week start; rolling-vs-comparison distinction; equal effective UTC duration | Laravel builds two equal-duration windows; Python accepts; facts retain both endpoints | Baseline/current labels, values and descriptive wording |
| 3. Compound question | Three operations, unique IDs, shared period | Single batch and reused reading set; independent statuses | All three blocks; missing vs partial coverage distinction |
| 4. Blood pressure | Blood-pressure aggregate only, no series | BP-only retrieval and nullable pulse mapping | Systolic/diastolic units and no unrequested trend |
| 5. Current month | First-of-month boundary and `as_of` exact end | No future dates; current day coverage and missing-day mapping | Full missing vs partial current day labels |
| 6. Follow-up | Context recency, patient scope, clear on invalid/stale; no history field to retrieval | Valid semantic context maps to operation-only retrieval payload | Two-turn follow-up; switch/logout isolation and clarification |
| 7. Education | Education intent and reviewed content provenance | Assert no patient repository/V2 call; content source/version included | Arabic sourced education, no personalized treatment advice |
| 8. Ambiguous question | Ambiguous output has no details | Assert no repository/V2 call | Clarification rendered, not generic outage |
| 9. Partial failure | Status/disposition mapping for mixed and all-failure cases | Mixed operation response preserves successes and exposes failed operation | Partial banner/state, visible successes, explicit failed-result disclosure |

Use deterministic fake planner/provider and fixed `as_of` in contract tests. Live model evaluation may assess Arabic fluency separately, but must not replace exact planner, period, arithmetic, or UI assertions.

## 9. Remaining Unresolved Decisions

Only these decisions remain unresolved after applying the new approved register:

1. **V2 comparison compatibility approval:** Confirm whether the Laravel-derived paired-window approach (current end=`as_of`, baseline end at the corresponding local time one week earlier) is acceptable under the existing inclusive-date contract, or choose one of the alternatives above.
2. **Education source/catalog and review workflow:** Identify trustworthy content, ownership, versioning, and clinical review process.
3. **Conversation-context retention length and expiry:** Define how many recent turns and how long they may be retained.
4. **Exact Arabic wording:** Approve user-facing templates for clarification, no-data, insufficient-data, partial result, and failed operation.
5. **Operation-level answer disposition representation:** Decide whether an additive response field is needed or existing metadata is sufficient for deterministic blocks and UI state.

The temporal rules, Saturday week start, blood-pressure aggregate-only behavior, hybrid answer requirements, patient-scoped follow-up support, and education’s no-retrieval rule are approved decisions and are not listed as unresolved.

## 10. Recommended Test Implementation Order

1. Resolve comparison compatibility and lock fixed-`as_of` golden windows in `Asia/Aden`.
2. Add deterministic planner tests for all nine scenarios, including exact period ranges and no-plan clarification/education routing.
3. Test Laravel validation, authorization-before-retrieval, period conversion, reading-set reuse, and history-free retrieval payloads.
4. Add Python/Laravel integration coverage for equal **effective** comparison duration, status outcomes, and partial-current-day coverage.
5. Specify and test deterministic answer blocks, operation dispositions, exact values/units, and all-operation coverage.
6. Add UI tests for follow-up context clearing, education, clarifications, and visible partial-result state.
7. Run separate controlled Arabic model evaluations for fluency and explanatory quality after deterministic correctness is enforced.

## Source Evidence and Scope Note

Verified implementation evidence is limited to the source paths cited in Section 4 plus the previously completed Phase 3 audit. Relevant existing UI behavior is in `resources/js/intelligence/assistant-conversation.js`: requests currently send only `{message}`, the client stores displayed messages locally, and it renders `explanation` rather than analytics metadata/result blocks. That file also clears conversation state on page exit/logout/patient navigation. These are current-source observations, not evidence that the newly approved follow-up, hybrid-answer, or partial-result requirements are implemented.

This is a specification-only revision. No application code, schemas, prompts, tests, configuration, or AI-03 contracts were changed, and no tests were run.
