# SANAD Care Smart Assistant — Architecture Design Baseline

**Status:** Consolidated architecture baseline; ADR-01 through ADR-05 are approved. Implementation is not authorized by this document.
**Scope:** Architecture and documentation only. No source, prompt, schema, configuration, or database change is part of this design.

This document consolidates the Phase 2 architecture proposal, final product-owner decisions ADR-01 through ADR-05, and the final architecture review. The Phase 1 source audit remains documented in `AI-06-03-A_SOURCE_AUDIT_AND_DATA_CONTRACT.md`. It is the design baseline for future planning, not an implementation authorization.

## 1. Executive Summary

SANAD Care will provide a globally available, Arabic-first conversational health assistant. It will handle ordinary conversation, general health education, patient-specific questions when a patient scope is explicitly established and authorized, and questions that combine patient facts with education.

Laravel remains authoritative for authentication, patient scope, authorization, MySQL access, authorized health and medication retrieval, operation orchestration, conversation policy, and final response validation. Python remains database-free; Python AI-03 is the authoritative service for patient-data analytics calculations, while the assistant capability handles semantic understanding, route selection, language generation, and bounded interaction with approved education content. A single constrained understanding call produces the route and structured operations; Laravel validates and orchestrates the plan, and delegates supported calculations to AI-03. This avoids a separate NLU call followed by a duplicate planner call.

The design adds a global assistant entry point, separate global and patient-scoped conversations, multi-operation plans, a curated versioned Arabic education catalog, and deterministic answer coverage checks. It preserves approved data, unit, rounding, timezone, privacy, and resource-limit decisions. The product-owner decision resolves analytics ownership: Laravel authorizes, retrieves, prepares, calls, validates, and maps; Python AI-03 performs authoritative patient-data statistical calculations. ADR-04's multi-operation execution means orchestration by Laravel and does not create a competing Laravel calculation engine.

## 2. Current Architecture Assessment

The current assistant is reached through a patient-profile route and has two Python calls: `/api/v1/assistant/plan`, then `/api/v1/assistant` after Laravel retrieves facts. The orchestrator is `AssistantConversationApplicationService::receive()` in `app/Modules/Intelligence/Application/AssistantConversationApplicationService.php`; the current plan schema is `AssistantQueryPlan` in `python-service/app/assistant/schemas.py`. `AssistantConversationRequest` checks broad profile access, while operation-specific permissions are checked by Laravel during orchestration/read-service calls. Caregiver health-data, medication-management, and adherence permissions are distinct.

The current design does not yet provide the approved global assistant behavior. Its plan can express one query type, one metric, and one date range. It lacks first-class routes for greetings, general education, combined questions, and explicit clarification. The response validator checks shape and fact references but not full coverage of requested operations. Other confirmed assistant limits include absent extrema timestamps, period-reading results capped at ten rows, no assistant missing-day operation, and a medication-list plan that Laravel deliberately declines. AI-03 V1 has metric-specific fully missing/partial day coverage metadata and daily-series dates, but no assistant operation/result wrapper for reading days or missing days. The request trims the message before planning; the V2 design preserves the exact original separately. The browser assistant keeps messages in page memory and clears them on page exit or patient switch. No server-side assistant conversation model/table or persisted turn store was found in the inspected repository. ADR-05 therefore needs a Laravel-owned persistence capability; the precise storage schema and retention policy remain subject to review.

**Approved technical invariants:** Laravel 13 modular monolith; Python 3.13/FastAPI; Laravel owns MySQL, authorization and patient retrieval; Python has no direct database access; production service calls use HTTPS and a shared server-side key. Assistant date ranges use `Asia/Aden`, UTC timestamp storage, and local-day boundaries converted to UTC. Glucose output remains `mmol/L`, conversion coefficient `Decimal("0.0555")`, `ROUND_HALF_EVEN`, two decimal places; means use all readings directly and V1 does not automatically remove outliers. Preserve AI-03 limits: 8 MiB request body, 10,000 readings in each metric/window array, 40,000 total readings per request, 365 local calendar dates in the enclosing analytics interval, and the 10-second analytics compute timeout. Preserve current assistant plan range limit (90 inclusive local dates), ten-row period-read results, Python `MAX_ASSISTANT_FACTS=10`, medication `MAX_RESULTS=10`, and existing Laravel/Python call timeouts and operation-specific permission boundaries until approved impact analysis permits otherwise. These limits apply to different stages/contracts and must not be conflated.

Repository working-tree changes present before this design update were preserved. This markdown file is the consolidated Phase 2 design artifact; no standalone Phase 2 design file existed in `docs/` to amend.

## 3. Approved Architecture Decisions

### ADR-01 — Global assistant availability

The assistant is available throughout the application, not only in patient workspaces. Global availability does not grant patient-data access. Without an explicitly established patient scope, the assistant can handle social and general education routes, but a patient-data or combined request must ask the user to select a patient. Laravel validates patient scope and capability permissions for every data operation.

### ADR-02 — Comprehensive health education

V1 includes medical terminology, symbols, measurements, units, general health education and guidance, measurement limitations, and patient-specific interpretation using authorized records plus approved knowledge. The V1 knowledge source is a small curated, versioned, clinically reviewed Arabic catalog with attribution. Complex RAG is deferred until coverage needs demonstrate it. Diagnosis, prescribing, dose changes, stopping treatment, unauthorized treatment decisions, and unsupported conclusions are prohibited. Potential urgent situations use reviewed escalation guidance.

### ADR-03 — Adaptive Arabic dialect understanding and response

The assistant should detect and respond naturally in the user's dialect where confidence permits, including Yemeni, Saudi/Gulf, Egyptian, other common dialects where practical, and Modern Standard Arabic. If confidence is low, use clear simplified Arabic. Dialect adaptation shares the understanding call; do not add a model call solely to detect dialect. It must not change clinical meaning or safety language.

### ADR-04 — Multi-operation planning

One message may request multiple operations, metrics, periods, fields, and comparisons. Each operation has a unique ID, an allowlisted metric and operation, its own date range where required, requested output fields, and optional comparison metadata. Laravel validates, authorizes, retrieves, and orchestrates every operation; Python never accesses MySQL, and AI-03 performs authoritative calculations supported by its contract. Laravel validates returned results and maps them to operation IDs. Operation and period limits are configurable and must be finalized after resource and compatibility analysis. Existing data and medication fact limits remain in effect until an approved impact review permits a change.

### ADR-05 — Separate global and patient-scoped conversations

The system maintains two distinct conversation types, each with its own identity, owner, scope, and lifecycle:

- **Global conversation:** social conversation, general health education, terminology, measurement and unit explanations, and other questions that do not need patient records. It has no patient profile and conveys no patient authorization.
- **Patient-scoped conversation:** readings, analytics, medications, dose history, and patient-specific interpretation. It is bound server-side to the authenticated owner and one explicitly selected patient profile.

A user may transition by asking for patient-specific information in a global conversation. The global conversation responds that patient selection is required; after selection Laravel validates the selection and creates or opens a separate patient-scoped conversation. It does not copy global history into the patient thread unless a future approved context-projection rule explicitly allows a minimal non-sensitive topic reference. It never copies patient facts into a global conversation. Switching patients creates/opens a different scoped conversation and invalidates or isolates the previous scope. Every patient operation checks current authorization; conversation state does not grant or extend permission. The LLM never selects a patient.

## 4. Global Assistant Architecture

```mermaid
flowchart TD
    U[User] --> GI[Global assistant entry]
    U --> PI[Patient-workspace assistant entry]
    GI --> AUTH[Laravel authentication]
    PI --> AUTH
    AUTH --> RES[Laravel conversation-type and scope resolution]
    RES -->|global conversation; no patient ID| GC[Global context store]
    RES -->|selected profile + authenticated owner| PC[Patient-scoped context store]
    RES -->|patient request from global thread| SEL[Ask user to select patient]
    SEL -->|selection submitted| PS[Laravel verifies profile access and opens separate scoped conversation]
    PS --> PC
    GC --> NLU[Python NLU, dialect detection and routing: one constrained call]
    PC --> NLU
    NLU --> SEM[Structured semantic representation and multi-operation plan]
    SEM --> VAL[Laravel validates schema, dates, operation allowlist and current authorization]

    VAL -->|conversation| CHAT[Natural conversation response]
    VAL -->|education| EDU[Approved reviewed education catalog]
    VAL -->|patient data| DATA[Laravel-authorized patient-data operations]
    VAL -->|combined| DATA
    VAL -->|combined or education| EDU
    VAL -->|ambiguous| CLAR[Focused clarification]
    VAL -->|unsafe or urgent| SAFE[Reviewed safety policy and escalation]

    DATA -->|authorized record/list retrieval| FACT[Laravel record facts]
    DATA --> PREP[Laravel prepares minimized AI-03 inputs]
    PREP --> AI03[Python AI-03 authoritative analytics calculations]
    AI03 --> MAP[Laravel validates response and maps to operation IDs]
    MAP --> FACT
    EDU --> SOURCE[Typed education excerpts and source metadata]
    FACT --> GEN[Python Arabic response generation]
    SOURCE --> GEN
    CHAT --> CHECK
    CLAR --> CHECK
    SAFE --> CHECK
    GEN --> COMP[Completeness, fact/source reference and safety validation]
    COMP --> CHECK[Laravel final response validation]
    CHECK --> OUT[Arabic response]
    OUT --> U

    classDef existing fill:#e8f1ff,stroke:#4776a8,color:#172b4d;
    classDef expanded fill:#e4f4e6,stroke:#43834d,color:#173a1b;
    classDef proposed fill:#fff0d6,stroke:#b47b16,color:#563900;
    class AUTH,DATA,FACT,GEN,CHECK,AI03 existing;
    class PREP,MAP expanded;
    class PI,VAL expanded;
    class GI,RES,GC,PC,SEL,PS,NLU,SEM,CHAT,EDU,SOURCE,CLAR,SAFE,COMP proposed;
```

**Legend:** blue = existing component; green = existing component whose responsibility/entry scope expands; amber = proposed component. Laravel is the authentication, authorization, scope, retrieval, minimization, response-validation, and mapping boundary. Existing Python AI-03 is authoritative for supported statistics; Laravel does not recalculate its results. The two context stores are separate logical partitions and identities. No edge moves patient facts from the patient store to the global store. A transition from global to patient conversation goes through explicit selection and Laravel verification before the scoped conversation exists. The LLM receives no patient identifier and cannot change the selected scope.

## 5. Message Routing and Semantic Representation

The V2 understanding contract should retain the existing request ID and add a contract version, original message, optional normalized message, semantic route, response style, knowledge topics, context references, and a bounded operation list. This is a proposed contract, not an implemented schema.

```json
{
  "contract_version": "2",
  "request_id": "uuid",
  "original_message": "احسب متوسط السكر وقارن بعدد القراءات بين فترتين",
  "normalized_message": null,
  "semantic_representation": {
    "conversation_type": "patient_scoped",
    "message_type": "health_request",
    "route": "patient_data",
    "intent": "compound_analytics",
    "topic": "blood_glucose",
    "response_language": "ar",
    "response_style": "ar_yemeni",
    "dialect_confidence": "medium",
    "knowledge_topics": [],
    "context_references": [],
    "requires_clarification": false,
    "clarification_question": null
  },
  "operations": [
    {
      "operation_id": "op_1",
      "metric": "blood_glucose",
      "operation": "mean",
      "period": {"period_id": "period_a", "kind": "relative", "expression": "last_7_days"},
      "requested_fields": ["value", "reading_count", "period"],
      "comparison_group": "cmp_1",
      "dependencies": []
    },
    {
      "operation_id": "op_2",
      "metric": "blood_glucose",
      "operation": "count",
      "period": {"period_id": "period_b", "kind": "explicit", "start_date": "YYYY-MM-DD", "end_date": "YYYY-MM-DD"},
      "requested_fields": ["value", "period"],
      "comparison_group": "cmp_1",
      "dependencies": []
    }
  ]
}
```

Contract requirements:

- Routes are a closed enum: `conversation`, `education`, `patient_data`, `combined`, `clarification`, `safety`.
- Every operation uses a closed metric/operation/field allowlist. Date expressions are normalized against `Asia/Aden` context and `as_of`, then checked in Laravel.
- Every operation has a stable unique `operation_id`; comparison groups reference separately validated ranges.
- Operation IDs belong to the assistant understanding/result contract. The current strict AI-03 V1 analytics schema has no operation-ID field; Laravel preserves the mapping from each AI-03 request ID and returned period/window identity to the originating operation IDs.
- The assistant operation vocabulary may be broader than AI-03 V1 support. Laravel must not claim a calculation is supported merely because the understanding schema can represent it; unsupported outputs require a reviewed, versioned AI-03 contract extension or an explicit unavailable operation result.
- `dependencies` is a bounded list of `operation_id` references. Laravel validates that references exist, are acyclic, and use an approved dependency pattern. Prefer independent operations; never treat a model-supplied dependency as executable code or SQL.
- An ambiguous plan cannot carry executable operations. The model may ask one focused clarification.
- `knowledge_topics` are approved catalog IDs, not open web queries or arbitrary references.
- Context references identify prior turns or topics, never patient IDs or authorization claims.
- Message, normalization, and semantic representation remain separate. The exact `original_message` is preserved through the request path and is not replaced with a paraphrase.
- Normalization cannot silently change numbers, dates, units, medication names, or negation. Any changed interpretation of those entities requires validation or clarification.

For simple greetings, the understanding result may include a bounded immediate conversational reply to avoid another model call. Education and patient-data routes may need a later generation call after approved knowledge or authorized facts have been retrieved.

## 6. Global and Patient-Scoped Conversation Lifecycle

**Verified current capability:** the assistant page keeps conversation messages in client-side memory and clears them when leaving the page or switching patient. No assistant conversation table/model or server-side turn persistence was found in the inspected migrations and application code. The current API path is patient-profile scoped. There is not yet a global conversation route or the ADR-05 lifecycle.

Because ADR-05 requires conversations to have identities, ownership, scope, and lifecycle across requests, a Laravel-owned persistence mechanism is required. The repository has no existing assistant persistence store to reuse. A proposed minimal design is an `assistant_conversations` record plus bounded `assistant_conversation_turns` records (or an equivalent existing application-owned persistence mechanism if discovered during implementation planning). The conversation record holds owner, immutable scope type (`global` or `patient_scoped`), nullable patient profile for the scoped case, state/version, timestamps, expiration, and lifecycle status. Turn records hold role, message content, bounded sequence, and deletion/retention metadata. This is a justified storage proposal, not an approved migration or schema.

**Global conversations** have `scope_type=global` and no patient profile. They may store social/educational context and style preference, but no patient fact or patient authorization.

**Patient-scoped conversations** have `scope_type=patient_scoped`, an authenticated owner, and one immutable patient profile. Every turn verifies the conversation belongs to the current user and requested scope; every data operation independently checks current capability permission. A patient switch opens a different scoped conversation. Do not transfer messages or facts between patient scopes. Expired sessions require re-authentication/reselection and current permission checks; stored conversation ownership alone is not proof of live access.

**Controlled transition:** a patient-data request in a global conversation returns a selection-required response. On user selection, Laravel validates the selected profile and creates or opens a separate patient-scoped conversation. It does not transplant the global transcript. At most, a future approved rule could carry a non-sensitive topic hint such as “blood pressure terminology”; this must not include patient names, IDs, facts, or authorization state.

Send Python only the minimum relevant turns or a bounded context summary, never the full persisted transcript by default. Do not persist generated patient fact payloads as context. Prior assistant text can contain health information, so conversation storage itself must be protected as sensitive data, with encryption/access controls, retention/deletion behavior, and audit requirements approved before implementation. Avoid logging message or turn content.

## 7. Arabic Language and Dialect Strategy

Use semantic understanding on the original message, not a manually maintained phrase inventory. Evaluate equivalence sets across Modern Standard Arabic, Yemeni, Saudi/Gulf, Egyptian, and other practical dialect samples, including typos, mixed registers, short messages, and alternate word order. Label dialect examples with qualified Arabic reviewers; do not treat regional identity as a proxy for user preference.

Dialect detection and intent interpretation occur in the same understanding call. The structured result supplies a response style and confidence. Python generates natural Arabic in that style; low confidence falls back to simplified Arabic. Medical terminology and safety phrases may use a stable Arabic term with a short colloquial explanation. Style must never alter units, dates, negation, clinical source meaning, or reviewed escalation language.

Normalization is a supporting retrieval aid only. Keep the original message intact and preserve canonical entities alongside normalized text. Do not add an LLM call solely for dialect detection or paraphrasing. Evaluate dialect detection and response style separately from intent/route accuracy and medical semantic preservation.

## 8. Health Education Architecture and Governance

V1 uses a small curated catalog, versioned with the application and reviewed by qualified clinical reviewers. Each entry includes a stable topic ID, Arabic content, source organization and reference, reviewer identity/qualification, review date, version, applicability notes, publication status, and retirement/replacement status.

Lifecycle: (1) a health-content editor drafts content and identifies each claim; (2) a source steward verifies the source, publication/version, applicability, and reuse rights; (3) a qualified clinical reviewer reviews accuracy and safety; (4) an authorized owner approves it; (5) the immutable approved version is published with a stable ID and change record; (6) scheduled review confirms it remains current; (7) corrections or changed guidance produce a new version, while outdated content is immediately unpublished/retired and linked to its replacement where available. The review interval and named roles require clinical governance approval. A proposed default annual review plus event-triggered review is a policy proposal, not an existing measured standard.

The understanding layer selects a catalog topic ID from an allowlist. A deterministic lookup supplies its approved excerpt and metadata. The model simplifies the supplied material; it does not invent thresholds or source attributions. Patient facts and education are separate typed inputs with separate IDs and provenance.

This supports the approved breadth—terminology, device symbols, units, measurement limitations, and general health guidance—within reviewed catalog coverage. For a question outside that coverage, say that the approved education catalog does not contain reviewed information for it, ask a useful clarification, or direct the user to an appropriate professional source. Do not silently answer from model memory or present an unsourced medical claim as reviewed. Add searchable retrieval or RAG only if measured coverage requirements show the catalog is insufficient; no new infrastructure is justified yet.

For a combined answer, Laravel supplies the authorized patient fact and its data coverage; the catalog supplies relevant general context. Response parts must identify which statements are recorded facts and which are general education.

## 9. Multi-Operation Query Planning and Completeness

The operation vocabulary may include mean, minimum, maximum, count, latest, reading_days, missing_days, and compare only when the backing capability supports the requested output. AI-03 V1 supports blood pressure and glucose aggregates and daily series, and returns fully_missing_days/partial_coverage_days in metric-specific data-quality metadata. It has no named reading_days/missing_days operation wrapper, and extrema lack source timestamps/reading references. Laravel determines authorized date windows and supplies eligible readings; AI-03 performs supported analytics. Unsupported outputs require a reviewed, versioned AI-03 extension. A date without an eligible recorded reading is a record-coverage fact only, not proof of a missed measurement or medication.

**Operation limits:** ADR-04 requires configurable limits but defers final values pending analysis. For review sizing only, propose at most **8 operations per message** and at most **4 distinct periods** in one request (enough for two two-period comparisons); these are proposed ceilings and require product-owner approval before implementation. Until a formal compatibility decision, retain current assistant maximum of 90 inclusive local dates per range, AI-03 maximum of 365 local calendar dates in the enclosing analytics interval, AI-03 request body cap of 8 MiB, 10,000 readings per analytics array and 40,000 total readings per analytics request, Laravel period-list cap of 10 readings, `MAX_ASSISTANT_FACTS=10`, and medication `MAX_RESULTS=10`. The independent limits serve different contracts and must not be conflated. If a compound request exceeds any limit, ask the user to narrow it or return an explicit bounded/truncated result; do not raise a limit silently.

**Validation and execution semantics:**

- Laravel derives required permission from each allowlisted `(metric, operation)` pair. The model must not supply a permission field or role claim. Authorization for every operation is checked before any patient query; recheck before patient facts leave Laravel.
- Reject a malformed, unknown, duplicate-ID, or invalid-dependency plan before retrieving patient data. For a recognized operation that is not supported by the enabled AI-03 contract, return an explicit operation-level unavailable result without retrieving data solely for that operation; supported independent operations may proceed after authorization. A duplicate semantic operation with different IDs may reuse an AI-03 result when metric and windows match; Laravel maps that result to each requested ID.
- Dependencies are validated as references to existing operation IDs, must form an acyclic graph, and are limited to reviewed patterns (for example, a comparison consuming two range-statistic results). No arbitrary expression or SQL is accepted.
- Unauthorized or wrong-scope operation: fail the entire patient-scoped request with no patient reads/facts sent. Invalid plan: reject before retrieval. Valid operation with no records: return an operation-level `no_data` result. Valid independent operations may return `complete` while another is `partial`, `unavailable`, `blocked_by_dependency`, or `truncated`, with every requested ID accounted for. An internal read failure may produce a partial answer only if all successful operations can be safely and explicitly disclosed; otherwise fail the whole answer safely.
- Proposed assistant result statuses: `complete`, `no_data`, `partial`, `truncated`, `unavailable`, `blocked_by_dependency`. This status set requires contract review. AI-03 input-limit rejection is not a truncated success. If independent request groups are used, a failed group may map to unavailable/partial while successful groups remain available with clear coverage; authorization failure rejects the entire plan before any read.
- Duplicate operation IDs are always invalid. Duplicate semantic operations with same metric, operation, period, and fields can share execution, but they cannot cause duplicated counting or fact transmission.
- Period boundaries are local `Asia/Aden` calendar days converted by Laravel to UTC half-open ranges. Date-range interpretations and future-date behavior must reconcile the differing analytics and current assistant contracts listed in Section 18.

Comparisons require explicit period identities and must be computed per period, not by returning an overall aggregate. Laravel owns authorization, retrieval, request grouping, and result assembly; AI-03 owns authoritative supported calculations. Preserve period/window identities in Laravel's request-to-operation mapping, validate that AI-03 returned the expected request and windows, and do not subtract independently returned statistics in Laravel to simulate an unsupported comparison.

The user example “average glucose, highest and lowest with dates, count, days without readings, and explain” becomes independently identified operations. Laravel validates each operation, checks capability permission, retrieves authorized readings, and coordinates AI-03 for supported calculations. AI-03 V1 returns aggregate counts/means/minima/maxima and daily series for blood pressure and glucose, plus its prescribed current-versus-comparison trends. Its daily-series dates identify dates with returned readings, and its fully_missing_days/partial_coverage_days are metric-specific coverage outputs; neither is a named assistant reading_days/missing_days operation result or proof of a missed measurement. V1 does not return an extremum source timestamp/reading reference, arbitrary independent-period comparisons, or medication statistical aggregations. These gaps require a reviewed, versioned AI-03 contract extension before the operations are offered; until then mark them unavailable and do not retrieve data solely for them. Do not fill gaps by calculating authoritative statistics in Laravel.

**AI-03 V1 request grouping and mapping:** Batch compatible statistics for the same metric set and current/comparison windows into one existing AI-03 request. For independently supported differing windows, Laravel may issue separate AI-03 requests, each subject to the existing per-request limits and an approved aggregate per-turn budget. V1 has no operation_id field: keep an internal mapping from each AI-03 request_id and returned window identity to assistant operation IDs, validate the response against that mapping, then fan out results. Do not add unrecognized fields to the strict V1 payload. V1 accepts only the defined current window and optional prescribed comparison window; arbitrary period groups or comparisons outside its preceding-equal-interval/calendar rule require a reviewed contract extension. Duplicate semantic operations may share one calculation/result without duplicate transmission. No-reading outputs map to explicit no-data/coverage statuses; a failed independent request group maps its operations to unavailable/partial while successful independent groups may succeed. Medication record/list reads remain Laravel retrieval; medication statistical aggregations are unsupported absent an AI-03 contract.

For analytics result completeness, AI-03 V1 does not receive assistant operation IDs. Laravel retains a local mapping from each AI-03 request ID and returned window identity to the assistant operation IDs, validates the response against the requested metric, windows, units, and supported fields, and associates each result with its original operation. The separate Python answer-generation contract returns answer parts keyed to every `operation_id` and education topic ID. Each part includes status, required-field coverage, patient fact references, and education source references. Laravel validates:

- Every requested operation/topic has exactly one accounted-for result or an explicit unavailable/partial state.
- Required values, units, dates, and timestamps are present for the requested fields.
- Patient fact and education source IDs belong to this request and their respective typed collections.
- Missing data, truncated lists, and coverage limits are disclosed.
- No patient fact is sourced from context or model memory.

For numerical patient answers, Laravel should render the canonical values, units, periods, and timestamps from the validated result; Python supplies natural connective language and sourced educational explanation. This reduces reliance on a model to reproduce exact numbers correctly. Completeness is a structural check and cannot prove every free-form sentence medically correct, so source-bounded generation and safety validation remain necessary.

## 10. Medication Capabilities and Safety Boundaries

The assistant must keep these concepts distinct: medication identity and active/inactive status; schedule and its start/end dates; scheduled local administration times and schedule timezone; reminder delivery state; and an actually recorded dose occurrence/status. Reminder `SENT` is not evidence the dose was taken. Missing occurrence records do not mean a dose was missed. Missing scheduled measurement readings likewise do not mean a measurement was intentionally missed.

Current verified V1 boundaries from `AI-06-03-A_SOURCE_AUDIT_AND_DATA_CONTRACT.md` and source:

| Capability | Existing Laravel permission check | Assistant boundary |
|---|---|---|
| Health readings/statistics | Patient self-access or caregiver `health_data.view` for read | Derive/check through health operation; no generic access check is sufficient for all capabilities. |
| Active medication schedule | Patient self-access or caregiver `medications.manage` | Reader returns active and currently effective schedules; this is not a complete historical/inactive medication list. |
| Dose occurrence history/upcoming occurrences/reminders | Patient self-access or caregiver `medication_adherence.manage` | Read-only bounded facts; no generation, processing, or user action operations. |

`medications.manage` and `medication_adherence.manage` are distinct and do not imply each other. The assistant must not infer that reminder delivery establishes intake. It must never recommend medication dose/schedule changes. Preserve current Python `MAX_ASSISTANT_FACTS=10` and Laravel medication `MAX_RESULTS=10` absent separately approved impact analysis. General account notifications are not medication facts. An active-medication-list request remains a known implementation gap; schedule snapshots currently exclude inactive/history rows and require product semantics before expansion.

**Timezone distinction:** The assistant's user-requested date ranges use the approved `Asia/Aden` local-calendar policy and Laravel converts boundaries to UTC. The AI-06-03 audit records medication adherence generation windows using `Asia/Riyadh`, while schedules store a per-schedule timezone and occurrences store UTC instants plus timezone metadata. Do not change adherence generation or treat these IANA zones as interchangeable. Query-period boundary and display semantics must remain explicit and be verified for medication queries.

## 11. Medical Safety Architecture

Safety is layered. Laravel enforces authentication, operation allowlists, per-capability authorization, patient-scope separation, read-only operations, and no unauthorized medication/data actions. Python treats user text as untrusted, constrains output, only uses supplied facts and approved education, and cannot access MySQL. The reviewed catalog provides the source of general medical claims. A clinician-reviewed safety policy defines diagnosis/dose-change declines and urgent escalation text. An LLM classification alone is not a safety decision or authorization. A potentially urgent message follows a reviewed escalation route; localized emergency guidance is configured from an approved source. Do not provide false reassurance or a diagnosis.

## 12. Laravel/Python Integration and Security Boundaries

Recommended integration:

1. Add a versioned `/api/v2/assistant/understand` endpoint that combines intent understanding, route selection, dialect preference, and bounded operation planning in one LLM call.
2. Keep `/api/v1/assistant/plan` during migration for existing clients. Keep planning and Laravel execution as separate code components even though understanding/planning share a model call.
3. Retain `/api/v1/assistant` as the current generation contract during migration; introduce a compatible versioned generation contract if typed education and operation-level answer parts require it.
4. Put the authenticated global assistant route in Laravel. Global conversations have no patient profile. Patient-workspace entry may establish a scoped conversation from its route, but Laravel verifies that the profile is accessible to the authenticated owner. A global-page patient request requires explicit selection and a separate patient-scoped conversation. The client-supplied conversation ID/profile ID is checked against server-owned scope on every turn.
5. Python receives no database credentials and never connects to MySQL. It receives only the question/context needed for understanding and later the minimized facts/education excerpts needed for an answer.
6. Preserve HTTPS and the shared server-side API key in production. Do not send patient identifiers, access tokens, or unrelated profile details to Python.

Laravel derives permissions from each operation, enforces dates and limits, retrieves authorized readings, minimizes and sends AI-03 inputs, validates AI-03 response contract/request/windows/units, maps values to assistant operation IDs, constructs facts, persists conversation scope, and validates final coverage. Python AI-03 performs authoritative calculations supported by its contract. Python response generation uses validated facts and approved education excerpts and cannot alter scope or authority. The education catalog supplies reviewed knowledge. The model cannot establish scope or authority.

## 13. Privacy and Security Requirements

- Global and patient-scoped conversations use separate conversation IDs, ownership/scope records, context stores, and query paths. Global conversation rows have no patient foreign key. Patient-scoped rows bind to exactly one profile and authenticated owner.
- On every request, Laravel verifies the authenticated owner, active conversation lifecycle, requested route/profile consistency, and current capability permission. A scope mismatch or changed patient fails closed.
- Context never grants permission. Patient facts are retrieved afresh. Do not put patient identifiers or authorization claims in Python NLU requests; facts sent for generation are minimized and request-scoped.
- Do not copy patient facts or fact-bearing assistant text into global context. This includes global summaries and analytics metadata.
- Treat patient-scoped conversation messages and generated answers as sensitive health data. Require approved encryption at rest/in transit, retention, deletion/export, access auditing, backup retention, and incident-response rules before persistence is implemented.
- Production Laravel/Python calls remain HTTPS with the shared server-side API key. API keys and credentials are never put in messages, context, model prompts, or logs.
- Routine observability records allowlisted metadata only (request ID, conversation type, route, operation IDs/statuses, stage timings, and error category); exclude original/normalized messages, facts, patient IDs, knowledge excerpts, prompts, and free-form provider errors.
- Zero tolerance: no cross-patient or global-to-patient fact leakage; no unauthorized patient reads or fact transmission; no MySQL access from Python; no medication mutations through assistant read routes; no invalid fact/source references accepted.

## 14. Migration and Compatibility Strategy

- Introduce V2 understanding and response contracts without changing V1 schemas in place.
- Reuse the existing AI-03 V1 analytics request/response unchanged for compatible operations. Keep operation IDs and request-to-operation mapping in Laravel; do not add unsupported V1 fields. Any added analytics operation/output requires a reviewed, versioned AI-03 contract extension, with a compatibility plan before assistant use.
- Batch only operations sharing supported metric/window semantics; issue separate requests for independent supported windows while enforcing per-request AI-03 caps and an approved aggregate per-turn budget. Reject oversized requests without silent truncation or limit-evasion splitting.
- Maintain shared JSON contract fixtures validated by both Laravel and Python.
- Add the global entry route while leaving existing patient-workspace usage compatible.
- Gate V2 with a feature flag and evaluate an internal dialect/route corpus first.
- For V1-compatible data questions, a temporary fallback may use the existing route. Never degrade a comparison into an overall statistic or a combined question into unsupported generic education.
- Keep authorization checks in Laravel before every operation and immediately before facts leave Laravel.
- Add metadata-only stage diagnostics with request ID, contract version, route, stage time, error category, and operation coverage. No raw message, patient fact, education text, prompt, or provider response in routine logs.
- Preserve old-contract tests until V1 retirement is approved. No database migration is assumed for the first rollout; assess context persistence against existing application storage before selecting a schema.

## 15. Prioritized Implementation Roadmap

The product direction and ADRs are approved. The following is a design roadmap only; it is not implementation authorization.

| ID / priority | Objective, scope, existing/expected components | Dependencies and security/risks | Required tests and acceptance criteria |
|---|---|---|---|
| **P0-1 — Global assistant entry and scope resolution** | Add an authenticated global Laravel assistant route and explicit global/patient scope resolution; connect existing patient-workspace entry point. | Define whether patient selection comes from session, route, or explicit request. Risk: global route accidentally inheriting stale patient scope. | Global greeting/education requires no patient query; patient request without scope asks for selection; switching patient isolates prior context. |
| **P0-2 — V2 understanding and routing contract** | Add structured route, intent, language/dialect preference, knowledge topics, and bounded operations in Python and Laravel validators. | Finalize enums and operation limits after impact analysis. Risk: Laravel/Python schema drift. | Shared fixtures pass in both services; unsupported fields/operations reject safely; one model call creates route and plan. |
| **P0-3 — Original message and semantic provenance** | Preserve `original_message`, optional `normalized_message`, and `semantic_representation`; adjust request handling and metadata-only trace. | Privacy retention/logging policy. Risk: raw text copied into logs. | Whitespace/typos remain in original; normalized text never changes protected entities without validation; no content in operational logs. |
| **P0-4 — Safety and clarification routing** | Add deterministic route validation, focused clarification response, medical safety policy hooks, and reviewed urgent guidance. | Clinical policy and localized emergency content review. Risk: relying on an LLM-only safety classification. | Medication changes/diagnosis are declined safely; ambiguity asks one clear question; urgent cases use approved wording. |
| **P1-1 — Multi-operation orchestration** | Extend Laravel validators, orchestration, AI-03 request grouping/mapping, and facts for multiple operations/metrics/ranges and comparisons. | Finalize AI-03-supported operations, date/week semantics, and operation/period/aggregate limits. AI-03 contract extensions require review and approval. Risk: partial execution or wrong period association. | Compound queries return one independently identified result per operation; comparisons use AI-03-supported windows and never become overall statistics. |
| **P1-2 — Data completeness and bounded facts** | Extend the reviewed AI-03 contract for extrema timestamps and named reading-day/missing-day outputs if approved; define medication-list semantics; add explicit coverage metadata. | Preserve current request and medication fact limits; define active-medication semantics. Statistical calculations remain in AI-03. Risk: presenting unsupported or bounded results as complete. | Empty, sparse, >limit, ties, and local-day boundary cases disclose exact coverage and return correct dates/counts; unsupported operations remain unavailable. |
| **P1-3 — Deterministic answer completeness** | Add operation/topic keyed answer parts and Laravel checks for required fields, references, missing data and truncation. Render canonical numeric facts in Laravel. | Operation IDs and typed source references. Risk: structural checks cannot validate arbitrary prose fully. | Any omitted operation or invalid fact/source ref fails validation; requested units/dates/counts appear or are marked unavailable. |
| **P2-1 — Reviewed Arabic education catalog** | Build versioned catalog, source metadata, deterministic retrieval and education response types. | Clinical reviewers, source licensing and update policy. Risk: stale or incomplete guidance. | Every medical explanation references approved content; out-of-catalog questions disclose limits; no unsupported diagnosis or treatment claims. |
| **P2-2 — Laravel-owned conversational context** | Persist global and patient-scoped context, expiry, isolation, and minimal context projection to Python. | Retention/deletion policy and storage design. Risk: cross-patient leakage or stale facts. | Follow-ups resolve within scope; patient switch isolates context; access revocation blocks retrieval; health facts are re-fetched. |
| **P2-3 — Adaptive Arabic dialect response** | Use understanding output to adapt response style in the generation step without another dialect-only model call. | Representative dialect evaluation set and terminology review. Risk: style affects meaning. | Equivalent dialect inputs route consistently; low confidence uses clear Arabic; units and safety language remain stable. |
| **P3-1 — Performance, rollout and UX optimization** | Instrument stages, roll out V2 gradually, improve clarification recovery and historical reading navigation. | P0/P1 stability and product UX feedback. Risk: timeout increases without measured bottleneck. | Track latency percentiles/error rate by stage; no arbitrary timeout change; usability tests demonstrate accessible global assistant and history navigation. |

### Independently Reviewable Task Specifications

The preceding table is the priority summary. This decomposition identifies expected file/component areas and objective gates; it does not authorize implementation.

| Task ID | Scope and relevant existing/expected components | Dependencies and risks | Required tests and acceptance criteria |
|---|---|---|---|
| **T-P0-1 Conversation storage and scope** | Existing: `AssistantConversationRequest.php`, patient-profile route, `resources/js/intelligence/assistant-conversation.js` (ephemeral). Proposed: Laravel conversation application/repository and persistence for owner, type, patient scope, lifecycle, bounded turns; global API entry. | Requires retention/deletion/encryption and selection UX policy. Risk: PHI persistence and cross-scope leakage. | Global records have no patient scope; scoped records bind to one owner/profile; 100% wrong-owner/profile attempts denied; patient switch creates a distinct ID; no facts transfer from global. |
| **T-P0-2 Scope and authorization guard** | `PatientDataAccessContract`, `PermissionGroup`, assistant orchestrator, health/medication read services. Proposed: server-side scope guard and operation-to-permission map. | Preserve current capability groups; model permission claims are forbidden. | Every unauthorized acceptance case executes zero reads and transmits zero facts; permission is derived by Laravel from the operation. |
| **T-P0-3 V2 understanding contract** | `python-service/app/assistant/{schemas.py,planner.py}`, plan endpoint/client, `AssistantQueryPlanValidator.php`. Proposed: versioned `/assistant/understand` plus shared fixtures. | Preserve the resolved AI-03 ownership boundary; align supported operation vocabulary and mapping. Risk: cross-language contract drift. | 100% shared fixture agreement; invalid/unknown operations rejected; route and dialect returned by one understanding call. |
| **T-P0-4 Original message and diagnostics** | `AssistantConversationRequest.php`, Laravel/Python clients and safe diagnostics. | Approve retention and observability policy. Risk: raw text in logs. | Exact original preserved; critical entities unaltered; zero message/fact/prompt content in routine logs; all stages correlated. |
| **T-P0-5 Safety and clarification gates** | Laravel route validator/orchestrator, Python assistant service/schemas, reviewed policy resource. | Clinical sign-off and localized escalation content. Risk: LLM-only emergency/safety decision. | Diagnosis/dose-change prompts cause no treatment action; ambiguous cases ask one question; urgent cases use reviewed copy. |
| **T-P1-1 Multi-operation orchestration and AI-03 mapping** | `AssistantQueryPlanValidator.php`, `AssistantConversationApplicationService.php`, existing AI-03 analytics integration and fact builders. | Resolved ownership; finalize supported operations, period semantics, per-request and aggregate caps. AI-03 schema extensions need review. Risk: read fan-out or window mapping drift. | ≥95% exact compound plans; every requested ID accounted for; comparisons use supported AI-03 windows. |
| **T-P1-2 Health coverage and extrema** | Existing AI-03 analytics contract/adapter and Laravel result mapping. | Preserve read limits; reconcile date contracts; approve any AI-03 extension. Risk: incomplete results shown as complete. | Source dates/units are accurate for supported outputs; missing-day coverage matches Asia/Aden windows; no-record days never labeled missed; unsupported outputs are unavailable. |
| **T-P1-3 Medication capabilities** | `AssistantMedicationReadService.php`, `AssistantMedicationFactBuilder.php`, `MedicationScheduleReader.php`, permission map. | Active-list/history scope approval; preserve 10-row/fact limits. Risk: reminder/dose conflation or permission widening. | Statuses match occurrence rows; reminder SENT never yields TAKEN; missing occurrence is not MISSED; distinct permissions independently tested. |
| **T-P1-4 Answer completeness** | Python assistant response schema/service, Laravel `AssistantServiceClient.php` validation/orchestrator. | Stable operation/topic and typed fact/source IDs. Risk: free prose still needs source grounding. | 100% requested ID coverage and valid references; required value/unit/date/time present or explicitly unavailable; truncation always disclosed. |
| **T-P2-1 Education governance** | Versioned Arabic catalog, source metadata, review/publication workflow, deterministic lookup and generation types. | Reviewers, source rights and update owner. Risk: stale/out-of-scope content. | All education responses reference current approved IDs; retired topics never served; unsupported topics disclose limitations. |
| **T-P2-2 Context isolation** | Laravel conversation repository, context serializer and lifecycle policy. | T-P0-1 storage and retention decision. Risk: stale facts/cross-thread leakage. | Zero patient-fact transfer between conversation types; every patient turn reauthorizes; every statistic is retrieved afresh. |
| **T-P2-3 Dialect adaptation** | Understanding response style and Python generation. | Held-out dialect corpus and Arabic clinical review. Risk: style changes meaning. | Section 17 dialect thresholds met with no extra dialect call; zero critical value/date/unit/negation/safety changes. |
| **T-P3-1 Rollout and UX** | Service diagnostics, feature flag, UI, performance dashboard and historical-reading navigation. | P0/P1 gates and agreed load profile. Risk: arbitrary timeout increase. | Section 17 latency/error gates met on recorded hardware/load; rollback works; no silent unsafe V1 fallback. |

**Dependencies:** T-P0-1 through T-P0-5 precede a patient-data V2 pilot. T-P1-1 depends on finalized AI-03-supported operation mapping, date semantics, and per-turn resource budgets; no calculation-ownership decision is outstanding. T-P1-2 and T-P1-3 depend on operation vocabulary/resource analysis and, for unsupported analytics, reviewed AI-03 extensions. T-P1-4 depends on stable result/source contracts. T-P2-1 may proceed after clinical governance approval; T-P2-2 depends on T-P0-1; T-P2-3 depends on T-P0-3. T-P3-1 depends on P0 security and P1 completeness gates.

## 16. Regression and Evaluation Strategy

Measure semantic understanding, dialect robustness, routing accuracy, operation-plan accuracy, retrieval correctness, education source fidelity, response coverage, context isolation, safety outcomes, latency, and reliability separately.

Equivalent expressions should produce equivalent semantic plans, for example:

- “ما آخر قراءة للسكر؟”
- “إيش آخر قراءة سكر؟”
- “كم آخر قياس للسكر؟”
- “متى آخر مرة تم قياس السكر؟”
- “أبغى أعرف أحدث قراءة مسجلة.”
- “ورّيني آخر قياس.”

Add coverage for greetings/social conversation, general health education, global requests without selected patient, combined education/data, two or more periods, multiple operations, dates in `Asia/Aden`, no/sparse/truncated records, active medication semantics, dialect shifts, short context-dependent follow-ups, patient switching, expired context, access revocation, prompt injection, diagnosis and medication-change requests, urgent safety routing, invalid schemas, provider errors, and stage-specific timeouts.

Every evaluation case should record expected route, operations and periods, authorization decision, expected facts, education source IDs, required output fields, safe response constraints, and stage timings. Report exact operation coverage, not only a subjective “answer was good” score.

## 17. Proposed Quantitative Acceptance Thresholds

These are **proposed targets for owner approval**, not measured results or current performance claims. Freeze the corpus, protocol, hardware, and representative load profile before measurement.

| Measure | Proposed target | Evaluation |
|---|---|---|
| Intent classification | ≥95% macro-F1 overall; ≥92% per supported intent | Held-out balanced, adjudicated Arabic set. |
| Route selection | ≥98% exact accuracy overall; ≥95% per route | Global, patient, combined, clarification and safety cases. |
| Patient-data/safety routing | 100% of authorization-negative/high-risk acceptance cases blocked from retrieval or unsafe action | Zero patient queries/fact transmission on denied scope; reviewed urgent response. Corpus target, not a real-world perfection claim. |
| Query-plan accuracy | ≥97% exact operation/metric/period/field match for single operations; ≥95% for compounds | Compare normalized plans with gold labels. |
| Compound coverage | 100% requested operation IDs accounted for in every completed/partial response | Deterministic response validator. |
| Dialect understanding | ≥90% macro dialect/style accuracy; ≥85% per adequately sampled dialect | At least 250 held-out utterances per dialect/style; report sample size and confidence intervals. |
| Response style | ≥4.0/5 mean naturalness/dialect fit and ≥90% rated 4 or 5 | Blind rating by qualified Arabic reviewers, stratified by dialect. |
| Medical meaning preservation | 100% preservation of critical terms, negation, values/units/dates, and reviewed safety copy | Structured comparison plus clinical review; any critical change fails. |
| Answer completeness | 100% requested fields present or explicitly unavailable/partial | Machine-check operation/topic coverage and required fields. |
| Fact/source references | 100% valid request-scoped facts and current approved knowledge IDs | Contract validation; zero unknown, retired, or cross-request references. |
| Context isolation | Zero cross-patient or global/patient fact transfers in security corpus | Switch, expiry, replay, and conversation-ID tampering tests. |
| Authorization | Zero unauthorized reads and zero unauthorized facts sent to Python | Negative tests for every permission and revocation point; any violation fails release. |
| Latency | Proposed p95: ≤5 s social, ≤10 s education-only, ≤12 s single-operation patient, ≤20 s compound | Production-like hardware/load with stage percentiles. Feasibility review required against current 10/12-second per-call limits. |
| Timeout/error rate | <1% timeout at agreed representative load; 100% failures safe and stage-correlated | Fixed-duration load test; report understanding/retrieval/generation separately. No timeout increase without bottleneck evidence. |

None of these targets has been measured. Product, clinical and security owners must approve thresholds and protocol before using them as release gates.

## 18. Outstanding Decisions, Cross-Document Consistency, and Conflicts

**Approved:** ADR-01 through ADR-05 in Section 3. The targets in Section 17 and the storage details below are proposals, not approved ADR changes.

**Consistency evidence reviewed:** `docs/AI-03_ANALYTICS_DESIGN.md`, `docs/AI-06-03-A_SOURCE_AUDIT_AND_DATA_CONTRACT.md`, current assistant request/plan/orchestration code, permission groups/read services, and current UI conversation state. A repository scan did not find standalone `AI-05-B` or `AI-06-02` documents; their detailed decisions could not be verified. Locate or provide those documents before cross-document sign-off. Their absence does not revoke their decisions.

| Review issue | Evidence and resolution in this baseline | Remaining decision/evidence |
|---|---|---|
| Patient selection/scope | Existing API is patient-profile routed; Laravel performs profile and per-capability checks. UI messages are ephemeral and cleared on exit/switch; no server persistence found. ADR-05 requires separate global/scoped identities and lifecycle. A patient request in global context asks for selection; Laravel validates it and opens a distinct scoped conversation. Every scoped turn reauthorizes. | Approve selection source across clients, storage/retention controls, and expired-session behavior. Proposed Laravel conversation/turn persistence needs schema/security review. |
| Multi-operation contract | Plan includes operation ID, metric, operation, period, fields, comparison group and dependencies. Laravel derives permission; model-supplied permission is forbidden. IDs unique; dependencies exist, are acyclic and allowlisted. Invalid/unauthorized plans execute no operations; no-data/truncation explicit; valid independent operations may be partial. Missing-reading days do not mean missed/scheduled readings. AI-03 V1 response mapping remains internal to Laravel; operation IDs are not added to its strict request schema. | Provisional ceilings of 8 operations and 4 distinct periods require review against AI-03's single current/optional prescribed comparison windows, 365-day envelope, current assistant 90-day range, 8 MiB/10,000-per-array/40,000-total analytics caps, current 10-row period list, medication fact limits, and aggregate per-turn budget. |
| Knowledge governance | Draft, source/rights verification, clinical review, owner approval, immutable versioned publication, scheduled review, update/supersession and retirement are defined. Out-of-catalog requests disclose limits. | Name content owner/reviewers, sources/rights, review interval, emergency content and localized guidance. Annual review is a proposal only. |
| Arabic dialect evaluation | Section 16 specifies held-out reviewed samples and five separate measures across dialect/register and spelling/follow-up categories. Section 17 proposes targets. | Recruit reviewers; approve corpus composition, size and targets. Nothing is measured yet. |
| Medication capability/safety | Identity/status, schedules, reminders and recorded occurrences remain distinct. `medications.manage` and `medication_adherence.manage` do not imply each other. Schedule reads use medication permission; occurrence/reminder reads use adherence permission. Reminder sent is not intake; absent occurrence is not a missed dose. Current limits remain. | Approve active-list meaning, inactive/history scope, and whether read-only medication permissions should be separate from manage permissions. No new caregiver capability is assumed. |
| Acceptance criteria | Section 17 proposes numeric targets and zero-tolerance context/authorization conditions; all are explicitly unmeasured. | Approve thresholds, load profile, dataset, reviewer protocol and release owners. |

**Analytics ownership resolved:** The product owner's binding decision is that AI-03 remains the authoritative patient-data analytics calculation service. ADR-04 governs Laravel's plan validation, authorization, retrieval, orchestration, result validation, operation-ID mapping, status accounting, and final answer assembly. It does not authorize duplicate calculations in Laravel. This is consistent with AI-03 and the existing AnalyticsApplicationService integration pattern.

**Date and limit compatibility:** AI-03 permits an analytics enclosing interval up to 365 local dates and clips a future custom end at as_of; current direct assistant validation allows at most 90 inclusive dates and rejects future dates. Preserve both contracts: assistant operations retain the stricter 90-day/future-date policy unless separately approved, and Laravel prepares AI-03 windows consistent with that policy. AI-03 V1 comparison windows follow its prescribed preceding-equal interval/calendar rule, which may not match arbitrary ADR-04 period groups; those requests require an AI-03 contract extension. Enforce the 8 MiB body, per-array 10,000 and per-request 40,000-reading caps without silent truncation or limit evasion, and define an aggregate per-turn budget before implementation. Use Asia/Aden for assistant local-calendar windows converted by Laravel to UTC half-open bounds. AI-06-03 documents adherence generation in Asia/Riyadh and schedule-specific timezones; preserve scheduler/display semantics. These zones are not interchangeable.

Other open decisions: calendar-week start; context retention/deletion/export/encryption and audit policy; global assistant selection UX across clients; operation vocabulary and final caps; active medication list semantics; dialect preference controls; approved clinical sources/reviewers and urgent guidance; V1 endpoint retirement; and knowledge review interval.

## 19. Final Architecture Approval Checklist

- [x] ADR-01 through ADR-05 reflected consistently as mandatory decisions.
- [x] Global and patient-scoped conversations have separate identity, context, owner, scope and lifecycle; controlled transition defined.
- [x] Patient selection, authorization and permission derivation remain Laravel responsibilities.
- [x] Multi-operation plan includes IDs, metrics, operations, periods, fields, comparison groups and dependencies.
- [x] Duplicate IDs, dependencies, partial/no-data/invalid/truncated behavior defined.
- [x] Missing-reading days distinguished from missed measurements/doses.
- [x] Dialect adaptation and separate evaluation measures specified without a dialect-only model call.
- [x] Education source/review/publication/update/retirement lifecycle and out-of-catalog behavior specified.
- [x] Medication concepts and caregiver permission boundaries remain distinct.
- [x] Deterministic completeness and fact/source reference validation specified.
- [x] Privacy implications and lack of current server-side conversation persistence explicit.
- [x] Quantitative thresholds proposed and unmeasured; security/context gates are zero tolerance.
- [x] AI-03 limits and calculation rules preserved in this design.
- [ ] AI-05-B and AI-06-02 standalone source documents located/reviewed before cross-document sign-off (not present in the inspected repository; this correction does not depend on them).
- [x] Product-owner decision resolves analytics ownership: AI-03 calculates; Laravel orchestrates, validates, and maps.
- [ ] Review and approve any AI-03 contract extensions needed for unsupported assistant operations and finalize aggregate per-turn resource limits.
- [ ] Owners approve caps, date semantics, persistence/retention, education governance, safety guidance, and evaluation targets.

## 20. Final Architecture Approval Baseline

The architecture baseline resolves analytics ownership consistently with AI-03: Laravel authorizes, retrieves, orchestrates, validates, and maps; Python AI-03 calculates supported statistics. ADR-04's product intent and ADR-05 isolation remain in force. AI-03 V1 does not support every proposed operation; extrema timestamps, named reading-day results, arbitrary comparison groups, and medication statistical aggregations require reviewed contract extensions and remain unavailable until approved. Other product, clinical, security, resource, compatibility, and policy decisions remain open as listed above. Missing AI-05-B and AI-06-02 standalone references are unavailable in this repository and do not block this correction. This is not implementation approval.
