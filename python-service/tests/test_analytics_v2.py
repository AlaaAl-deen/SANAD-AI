from copy import deepcopy
import json
from datetime import date

import pytest
from pydantic import ValidationError

from app.analytics import v2_service
from app.analytics.v2_service import calculate_analytics_v2
from app.schemas.analytics_v2_request import AnalyticsV2Request
from app.schemas.analytics_v2_response import AnalyticsV2Response, OperationResultOutput

REQUEST_ID = "b645fbe5-093d-4aab-ae4b-d680035f12ac"


def reading_ref(number: int) -> str:
    return f"src_{number:016d}"


def glucose(at: str, value: str, ref: int, unit: str = "mmol/L") -> dict:
    return {
        "source_ref": reading_ref(ref),
        "measured_at": at,
        "value": value,
        "unit": unit,
        "context": "unspecified",
    }


def pressure(at: str, systolic: int, diastolic: int, pulse, ref: int) -> dict:
    return {
        "source_ref": reading_ref(ref),
        "measured_at": at,
        "systolic": systolic,
        "diastolic": diastolic,
        "pulse": pulse,
        "unit": "mmHg",
    }


def valid_request() -> dict:
    return {
        "contract_version": "2",
        "request_id": REQUEST_ID,
        "as_of": "2026-11-23T00:00:00Z",
        "timezone": "Asia/Aden",
        "periods": [
            {
                "period_id": "p_current",
                "window": {
                    "start_utc": "2026-11-19T21:00:00Z",
                    "end_utc": "2026-11-22T21:00:00Z",
                },
            }
        ],
        "reading_sets": [
            {
                "reading_set_id": "r_current",
                "period_id": "p_current",
                "blood_pressure_readings": [
                    pressure("2026-11-20T08:00:00Z", 120, 80, 70, 1),
                    pressure("2026-11-21T08:00:00Z", 130, 84, None, 2),
                ],
                "blood_glucose_readings": [
                    glucose("2026-11-20T08:00:00Z", "5.00", 3),
                    glucose("2026-11-21T08:00:00Z", "6.00", 4),
                ],
            }
        ],
        "operations": [
            {"operation_id": "op_ag", "operation": "aggregate", "metric": "blood_glucose", "period_id": "p_current", "reading_set_id": "r_current"},
            {"operation_id": "op_ext", "operation": "extrema", "metric": "blood_glucose", "period_id": "p_current", "reading_set_id": "r_current"},
            {"operation_id": "op_daily", "operation": "daily_series", "metric": "blood_glucose", "period_id": "p_current", "reading_set_id": "r_current"},
            {"operation_id": "op_missing", "operation": "missing_days", "metric": "blood_glucose", "period_id": "p_current", "reading_set_id": "r_current"},
        ],
    }


def comparison_request() -> dict:
    payload = valid_request()
    payload["periods"] = [
        {"period_id": "baseline", "window": {"start_utc": "2026-11-17T21:00:00Z", "end_utc": "2026-11-19T21:00:00Z"}},
        {"period_id": "comparison", "window": {"start_utc": "2026-11-19T21:00:00Z", "end_utc": "2026-11-21T21:00:00Z"}},
    ]
    payload["reading_sets"] = [
        {
            "reading_set_id": "r_baseline", "period_id": "baseline",
            "blood_pressure_readings": [
                pressure("2026-11-18T08:00:00Z", 120, 80, 70, 11),
                pressure("2026-11-19T08:00:00Z", 120, 80, 72, 12),
            ],
            "blood_glucose_readings": [glucose("2026-11-18T08:00:00Z", "4.00", 13), glucose("2026-11-19T08:00:00Z", "4.00", 14)],
        },
        {
            "reading_set_id": "r_comparison", "period_id": "comparison",
            "blood_pressure_readings": [
                pressure("2026-11-20T08:00:00Z", 130, 90, None, 21),
                pressure("2026-11-21T08:00:00Z", 130, 90, None, 22),
            ],
            "blood_glucose_readings": [glucose("2026-11-20T08:00:00Z", "6.00", 23), glucose("2026-11-21T08:00:00Z", "8.00", 24)],
        },
    ]
    payload["operations"] = [
        {
            "operation_id": "op_compare", "operation": "comparison", "metric": "blood_glucose",
            "baseline_period_id": "baseline", "comparison_period_id": "comparison",
            "baseline_reading_set_id": "r_baseline", "comparison_reading_set_id": "r_comparison",
        },
        {
            "operation_id": "op_pressure_compare", "operation": "comparison", "metric": "blood_pressure",
            "baseline_period_id": "baseline", "comparison_period_id": "comparison",
            "baseline_reading_set_id": "r_baseline", "comparison_reading_set_id": "r_comparison",
        },
    ]
    return payload


def test_valid_v2_contract_and_aggregate_extrema_daily_and_missing_operations():
    request = AnalyticsV2Request.model_validate(valid_request())
    response = calculate_analytics_v2(request)

    assert response.status == "completed"
    by_id = {result.operation_id: result for result in response.results}
    assert by_id["op_ag"].data.glucose.mean == "5.50"
    assert by_id["op_ag"].data.glucose.minimum == "5.00"
    assert by_id["op_ag"].data.glucose.maximum == "6.00"
    assert by_id["op_ext"].data.glucose_minimum.source_ref == reading_ref(3)
    assert by_id["op_ext"].data.glucose_maximum.measured_at.isoformat() == "2026-11-21T08:00:00+00:00"
    assert [day.reading_count for day in by_id["op_daily"].data.glucose_days] == [1, 1, 0]
    assert by_id["op_missing"].data.fully_missing_days == [date(2026, 11, 22)]


def test_blood_pressure_aggregate_preserves_null_pulse_semantics():
    payload = valid_request()
    payload["operations"] = [
        {"operation_id": "op_bp", "operation": "aggregate", "metric": "blood_pressure", "period_id": "p_current", "reading_set_id": "r_current"}
    ]
    response = calculate_analytics_v2(AnalyticsV2Request.model_validate(payload))
    data = response.results[0].data
    assert data.blood_pressure.systolic.mean == "125.00"
    assert data.blood_pressure.systolic.minimum == 120
    assert data.blood_pressure.pulse.reading_count == 1
    assert data.blood_pressure.pulse.mean == "70.00"


def test_partial_november_period_uses_inclusive_local_start_and_exclusive_next_day_boundary():
    payload = valid_request()
    payload["as_of"] = "2026-12-01T00:00:00Z"
    payload["periods"] = [{
        "period_id": "november_first_half",
        "window": {"start_utc": "2026-10-31T21:00:00Z", "end_utc": "2026-11-15T21:00:00Z"},
    }]
    payload["reading_sets"] = [{
        "reading_set_id": "r_first_half", "period_id": "november_first_half",
        "blood_pressure_readings": [
            pressure("2026-10-31T21:00:00Z", 120, 80, 70, 71),
            pressure("2026-11-08T08:00:00Z", 124, 82, 72, 72),
            pressure("2026-11-15T20:59:59Z", 130, 86, 74, 73),
        ],
        "blood_glucose_readings": [],
    }]
    payload["operations"] = [{
        "operation_id": "bp_first_half", "operation": "aggregate", "metric": "blood_pressure",
        "period_id": "november_first_half", "reading_set_id": "r_first_half",
    }]
    result = calculate_analytics_v2(AnalyticsV2Request.model_validate(payload)).results[0]
    assert result.status == "completed"
    assert result.periods[0].start_utc.isoformat() == "2026-10-31T21:00:00+00:00"
    assert result.periods[0].end_utc.isoformat() == "2026-11-15T21:00:00+00:00"
    assert result.data.blood_pressure.systolic.reading_count == 3
    assert result.data.blood_pressure.systolic.mean == "124.67"

    payload["reading_sets"][0]["blood_pressure_readings"].append(
        pressure("2026-11-15T21:00:00Z", 150, 95, 80, 74),
    )
    with pytest.raises(ValidationError, match="within its associated period"):
        AnalyticsV2Request.model_validate(payload)


def test_blood_pressure_extrema_return_component_specific_source_readings():
    payload = valid_request()
    payload["operations"] = [
        {"operation_id": "op_bp_ext", "operation": "extrema", "metric": "blood_pressure", "period_id": "p_current", "reading_set_id": "r_current"}
    ]
    result = calculate_analytics_v2(AnalyticsV2Request.model_validate(payload)).results[0]
    assert result.data.blood_pressure.systolic_minimum.value == 120
    assert result.data.blood_pressure.systolic_minimum.source_ref == reading_ref(1)
    assert result.data.blood_pressure.diastolic_maximum.value == 84
    assert result.data.blood_pressure.diastolic_maximum.source_ref == reading_ref(2)
    assert result.data.blood_pressure.pulse_minimum.value == 70
    assert result.data.blood_pressure.pulse_maximum.value == 70
    assert result.data.blood_pressure.pulse_minimum.source_ref == reading_ref(1)


def test_daily_series_uses_timezone_local_day_and_half_open_boundaries():
    payload = valid_request()
    payload["reading_sets"][0]["blood_glucose_readings"] = [
        glucose("2026-11-19T21:00:00Z", "5.00", 5),
        glucose("2026-11-22T20:59:59Z", "6.00", 6),
    ]
    payload["operations"] = [
        {"operation_id": "op_daily", "operation": "daily_series", "metric": "blood_glucose", "period_id": "p_current", "reading_set_id": "r_current"}
    ]
    result = calculate_analytics_v2(AnalyticsV2Request.model_validate(payload)).results[0]
    assert [(day.date, day.reading_count) for day in result.data.glucose_days] == [
        (date(2026, 11, 20), 1),
        (date(2026, 11, 21), 0),
        (date(2026, 11, 22), 1),
    ]


def test_reading_at_exclusive_end_is_rejected_as_period_mismatch():
    payload = valid_request()
    payload["reading_sets"][0]["blood_glucose_readings"] = [
        glucose("2026-11-22T21:00:00Z", "5.00", 15),
    ]
    with pytest.raises(ValidationError, match="within its associated period"):
        AnalyticsV2Request.model_validate(payload)


def test_partial_boundary_days_are_not_classified_as_fully_missing():
    payload = valid_request()
    payload["periods"][0]["window"] = {
        "start_utc": "2026-11-20T09:00:00Z",
        "end_utc": "2026-11-22T09:00:00Z",
    }
    payload["as_of"] = "2026-11-22T09:00:00Z"
    payload["reading_sets"][0]["blood_pressure_readings"] = []
    payload["reading_sets"][0]["blood_glucose_readings"] = []
    payload["operations"] = [
        {"operation_id": "op_missing", "operation": "missing_days", "metric": "blood_glucose", "period_id": "p_current", "reading_set_id": "r_current"}
    ]
    result = calculate_analytics_v2(AnalyticsV2Request.model_validate(payload)).results[0]
    assert result.status == "no_data"
    assert result.data.fully_missing_days == []
    assert result.data.partial_coverage_days == [date(2026, 11, 20), date(2026, 11, 22)]


def test_daily_series_reports_partial_boundary_coverage_without_partial_operation_status():
    payload = valid_request()
    payload["periods"][0]["window"] = {
        "start_utc": "2026-11-20T09:00:00Z",
        "end_utc": "2026-11-22T09:00:00Z",
    }
    payload["as_of"] = "2026-11-22T09:00:00Z"
    payload["reading_sets"][0]["blood_pressure_readings"] = []
    payload["reading_sets"][0]["blood_glucose_readings"] = []
    payload["operations"] = [
        {"operation_id": "op_daily", "operation": "daily_series", "metric": "blood_glucose", "period_id": "p_current", "reading_set_id": "r_current"}
    ]
    result = calculate_analytics_v2(AnalyticsV2Request.model_validate(payload)).results[0]
    assert result.status == "completed"
    assert result.data.glucose_days[0].coverage == "partial_coverage_day"
    assert result.data.glucose_days[-1].coverage == "partial_current_day"


def test_empty_daily_series_is_a_valid_completed_coverage_result():
    payload = valid_request()
    payload["reading_sets"][0]["blood_glucose_readings"] = []
    payload["operations"] = [
        {"operation_id": "op_daily", "operation": "daily_series", "metric": "blood_glucose", "period_id": "p_current", "reading_set_id": "r_current"}
    ]
    result = calculate_analytics_v2(AnalyticsV2Request.model_validate(payload)).results[0]
    assert result.status == "completed"
    assert [day.reading_count for day in result.data.glucose_days] == [0, 0, 0]


def test_glucose_conversion_uses_approved_decimal_coefficient_and_rounding():
    payload = valid_request()
    payload["reading_sets"][0]["blood_glucose_readings"] = [
        glucose("2026-11-20T08:00:00Z", "100.000", 3, "mg/dL"),
        glucose("2026-11-21T08:00:00Z", "5.555", 4),
    ]
    payload["operations"] = [
        {"operation_id": "op_ag", "operation": "aggregate", "metric": "blood_glucose", "period_id": "p_current", "reading_set_id": "r_current"}
    ]
    response = calculate_analytics_v2(AnalyticsV2Request.model_validate(payload))
    assert response.results[0].data.glucose.mean == "5.55"
    assert response.results[0].data.glucose.minimum == "5.55"


def test_extrema_tie_breaking_uses_earliest_timestamp_then_source_ref():
    payload = valid_request()
    payload["reading_sets"][0]["blood_glucose_readings"] = [
        glucose("2026-11-21T08:00:00Z", "5.00", 9),
        glucose("2026-11-20T08:00:00Z", "5.00", 8),
        glucose("2026-11-20T08:00:00Z", "5.00", 7),
    ]
    payload["operations"] = [
        {"operation_id": "op_ext", "operation": "extrema", "metric": "blood_glucose", "period_id": "p_current", "reading_set_id": "r_current"}
    ]
    result = calculate_analytics_v2(AnalyticsV2Request.model_validate(payload)).results[0]
    assert result.data.glucose_minimum.source_ref == reading_ref(7)
    assert result.data.glucose_maximum.source_ref == reading_ref(7)


def test_empty_aggregate_and_extrema_return_no_data_with_structured_results():
    payload = valid_request()
    payload["reading_sets"][0]["blood_glucose_readings"] = []
    payload["operations"] = [
        {"operation_id": "op_ag", "operation": "aggregate", "metric": "blood_glucose", "period_id": "p_current", "reading_set_id": "r_current"},
        {"operation_id": "op_ext", "operation": "extrema", "metric": "blood_glucose", "period_id": "p_current", "reading_set_id": "r_current"},
    ]
    response = calculate_analytics_v2(AnalyticsV2Request.model_validate(payload))
    assert response.status == "completed"
    assert [result.status for result in response.results] == ["no_data", "no_data"]
    assert response.results[0].data.glucose.mean is None
    assert response.results[1].data.glucose_minimum is None


def test_comparison_returns_aggregates_changes_and_v1_eligibility():
    response = calculate_analytics_v2(AnalyticsV2Request.model_validate(comparison_request()))
    by_id = {result.operation_id: result for result in response.results}
    glucose_result = by_id["op_compare"]
    assert glucose_result.status == "completed"
    assert glucose_result.data.baseline.glucose.mean == "4.00"
    assert glucose_result.data.comparison.glucose.mean == "7.00"
    assert glucose_result.data.blood_glucose_change.difference == "3.00"
    assert glucose_result.data.blood_glucose_change.percentage_difference == "75.00"
    pressure_result = by_id["op_pressure_compare"]
    assert pressure_result.status == "partial"
    assert pressure_result.data.pulse_change.status == "insufficient_data"
    assert response.status == "completed"


def test_comparison_with_insufficient_distinct_dates_is_explicit():
    payload = comparison_request()
    payload["reading_sets"][0]["blood_glucose_readings"] = [
        glucose("2026-11-18T08:00:00Z", "4.00", 31),
        glucose("2026-11-18T09:00:00Z", "4.00", 32),
    ]
    payload["reading_sets"][1]["blood_glucose_readings"] = [
        glucose("2026-11-20T08:00:00Z", "6.00", 33),
        glucose("2026-11-20T09:00:00Z", "8.00", 34),
    ]
    payload["operations"] = [payload["operations"][0]]
    result = calculate_analytics_v2(AnalyticsV2Request.model_validate(payload)).results[0]
    assert result.status == "insufficient_data"
    assert result.data.blood_glucose_change.status == "insufficient_data"
    assert result.data.blood_glucose_change.difference is None


def test_blood_pressure_comparison_calculates_each_period_separately_and_requires_distinct_dates_for_trend():
    payload = comparison_request()
    payload["operations"] = [payload["operations"][1]]
    payload["reading_sets"][0]["blood_pressure_readings"] = [
        pressure("2026-11-18T08:00:00Z", 120, 80, 70, 61),
        pressure("2026-11-19T08:00:00Z", 122, 82, 72, 62),
    ]
    payload["reading_sets"][1]["blood_pressure_readings"] = [
        pressure("2026-11-20T08:00:00Z", 130, 90, 74, 63),
        pressure("2026-11-21T08:00:00Z", 132, 92, 76, 64),
    ]
    result = calculate_analytics_v2(AnalyticsV2Request.model_validate(payload)).results[0]
    assert result.status == "completed"
    assert result.data.baseline.blood_pressure.systolic.mean == "121.00"
    assert result.data.comparison.blood_pressure.systolic.mean == "131.00"
    assert result.data.systolic_change.difference == "10.00"
    assert result.data.systolic_change.direction == "higher"

    # Two readings on one local day are not enough to establish a trend.
    payload["reading_sets"][0]["blood_pressure_readings"] = [
        pressure("2026-11-18T08:00:00Z", 120, 80, 70, 65),
        pressure("2026-11-18T09:00:00Z", 122, 82, 72, 66),
    ]
    result = calculate_analytics_v2(AnalyticsV2Request.model_validate(payload)).results[0]
    assert result.status == "insufficient_data"
    assert result.data.systolic_change.status == "insufficient_data"
    assert result.data.systolic_change.difference is None


def test_weekly_glucose_comparison_with_as_of_aligned_windows_is_complete_and_equal_duration():
    payload = comparison_request()
    payload["as_of"] = "2026-11-25T09:30:00Z"
    payload["periods"] = [
        {"period_id": "baseline", "window": {"start_utc": "2026-11-13T21:00:00Z", "end_utc": "2026-11-18T09:30:00Z"}},
        {"period_id": "comparison", "window": {"start_utc": "2026-11-20T21:00:00Z", "end_utc": "2026-11-25T09:30:00Z"}},
    ]
    payload["operations"] = [payload["operations"][0]]
    payload["reading_sets"][0]["blood_pressure_readings"] = []
    payload["reading_sets"][1]["blood_pressure_readings"] = []
    payload["reading_sets"][0]["blood_glucose_readings"] = [
        glucose("2026-11-14T08:00:00Z", "4.00", 41), glucose("2026-11-15T08:00:00Z", "4.00", 42),
    ]
    payload["reading_sets"][1]["blood_glucose_readings"] = [
        glucose("2026-11-21T08:00:00Z", "5.00", 43), glucose("2026-11-22T08:00:00Z", "5.00", 44),
    ]
    request = AnalyticsV2Request.model_validate(payload)
    baseline, current = [period.window for period in request.periods]
    assert baseline.end_utc - baseline.start_utc == current.end_utc - current.start_utc

    result = calculate_analytics_v2(request).results[0]
    assert result.status == "completed"
    assert result.periods[0].effective_end_utc == result.periods[0].end_utc
    assert result.periods[1].effective_end_utc == result.periods[1].end_utc
    assert result.data.baseline.glucose.mean == "4.00"
    assert result.data.comparison.glucose.mean == "5.00"
    assert result.data.blood_glucose_change.direction == "higher"
    assert result.data.blood_glucose_change.difference == "1.00"


def test_saturday_weekly_comparison_with_only_one_local_date_remains_insufficient():
    payload = comparison_request()
    payload["as_of"] = "2026-11-21T03:00:00Z"
    payload["periods"] = [
        {"period_id": "baseline", "window": {"start_utc": "2026-11-13T21:00:00Z", "end_utc": "2026-11-14T03:00:00Z"}},
        {"period_id": "comparison", "window": {"start_utc": "2026-11-20T21:00:00Z", "end_utc": "2026-11-21T03:00:00Z"}},
    ]
    payload["operations"] = [payload["operations"][0]]
    payload["reading_sets"][0]["blood_pressure_readings"] = []
    payload["reading_sets"][1]["blood_pressure_readings"] = []
    payload["reading_sets"][0]["blood_glucose_readings"] = [
        glucose("2026-11-13T22:00:00Z", "4.00", 51), glucose("2026-11-14T02:00:00Z", "4.00", 52),
    ]
    payload["reading_sets"][1]["blood_glucose_readings"] = [
        glucose("2026-11-20T22:00:00Z", "5.00", 53), glucose("2026-11-21T02:00:00Z", "5.00", 54),
    ]
    request = AnalyticsV2Request.model_validate(payload)
    baseline, current = [period.window for period in request.periods]
    assert baseline.end_utc - baseline.start_utc == current.end_utc - current.start_utc

    result = calculate_analytics_v2(request).results[0]
    assert result.status == "insufficient_data"
    assert result.data.blood_glucose_change.status == "insufficient_data"
    assert result.data.blood_glucose_change.difference is None


def test_operation_failure_does_not_prevent_independent_results(monkeypatch):
    request = AnalyticsV2Request.model_validate(valid_request())
    original = v2_service._execute_operation

    def fail_one(operation, periods, reading_sets, request):
        if operation.operation_id == "op_ag":
            raise RuntimeError("sensitive calculation detail")
        return original(operation, periods, reading_sets, request)

    monkeypatch.setattr(v2_service, "_execute_operation", fail_one)
    response = calculate_analytics_v2(request)
    assert response.status == "partial"
    assert [result.operation_id for result in response.results] == ["op_ag", "op_ext", "op_daily", "op_missing"]
    assert response.results[0].status == "failed"
    assert response.results[0].error.message == "This operation could not be processed."
    assert response.results[0].error.code == "calculation_failed"
    assert response.results[1].status == "completed"


def test_overall_status_is_failed_only_when_every_operation_fails(monkeypatch):
    request = AnalyticsV2Request.model_validate(valid_request())

    def fail_all(operation, periods, reading_sets, request):
        raise RuntimeError("internal failure")

    monkeypatch.setattr(v2_service, "_execute_operation", fail_all)
    response = calculate_analytics_v2(request)
    assert response.status == "failed"
    assert len(response.results) == len(request.operations)
    assert all(result.status == "failed" for result in response.results)


def test_response_schema_rejects_contradictory_data_status_but_accepts_empty_missing_days():
    response = calculate_analytics_v2(AnalyticsV2Request.model_validate(valid_request()))
    payload = response.model_dump(mode="json")

    contradictory_no_data = deepcopy(payload)
    contradictory_no_data["results"][0]["status"] = "no_data"
    with pytest.raises(ValidationError):
        AnalyticsV2Response.model_validate_json(json.dumps(contradictory_no_data))

    contradictory_insufficient = calculate_analytics_v2(
        AnalyticsV2Request.model_validate(comparison_request())
    ).model_dump(mode="json")
    contradictory_insufficient["results"][0]["status"] = "insufficient_data"
    with pytest.raises(ValidationError):
        AnalyticsV2Response.model_validate_json(json.dumps(contradictory_insufficient))

    empty_missing_days = deepcopy(payload)
    empty_missing_days["results"][3]["data"]["fully_missing_days"] = []
    empty_missing_days["results"][3]["data"]["partial_coverage_days"] = []
    validated = AnalyticsV2Response.model_validate_json(json.dumps(empty_missing_days))
    assert validated.results[3].status == "completed"
    assert validated.results[3].data.fully_missing_days == []


@pytest.mark.parametrize(
    ("mutate", "message"),
    [
        (lambda p: p.update(extra=True), "extra"),
        (lambda p: p["operations"].append(deepcopy(p["operations"][0])), "operation_id"),
        (lambda p: p["periods"].append(deepcopy(p["periods"][0])), "period_id"),
        (lambda p: p["operations"][0].update(period_id="missing"), "unknown period"),
        (lambda p: p["operations"][0].update(metric="medication"), "metric"),
        (lambda p: p["operations"][0].update(operation="median"), "operation"),
        (lambda p: p["reading_sets"][0]["blood_glucose_readings"][0].update(source_ref="1"), "source_ref"),
        (lambda p: p["reading_sets"][0]["blood_glucose_readings"][0].update(unit="g/L"), "unit"),
        (lambda p: p["reading_sets"][0]["blood_glucose_readings"][0].update(measured_at="2026-11-20T08:00:00"), "timezone"),
    ],
)
def test_invalid_request_contract_is_rejected(mutate, message):
    payload = valid_request()
    mutate(payload)
    with pytest.raises(ValidationError):
        AnalyticsV2Request.model_validate(payload)


def test_invalid_reading_set_period_reference_is_rejected():
    payload = valid_request()
    payload["reading_sets"][0]["period_id"] = "other"
    with pytest.raises(ValidationError, match="existing period"):
        AnalyticsV2Request.model_validate(payload)


def test_operation_cannot_use_reading_set_from_another_period():
    payload = comparison_request()
    payload["operations"] = [
        {"operation_id": "op_bad", "operation": "aggregate", "metric": "blood_glucose", "period_id": "baseline", "reading_set_id": "r_comparison"}
    ]
    with pytest.raises(ValidationError, match="must belong to its period"):
        AnalyticsV2Request.model_validate(payload)


def test_duplicate_source_refs_are_rejected():
    payload = valid_request()
    payload["reading_sets"][0]["blood_glucose_readings"][1]["source_ref"] = reading_ref(3)
    with pytest.raises(ValidationError, match="source_ref"):
        AnalyticsV2Request.model_validate(payload)


def test_comparison_rejects_unequal_duration_or_overlapping_periods():
    payload = comparison_request()
    payload["periods"][1]["window"]["end_utc"] = "2026-11-22T21:00:00Z"
    with pytest.raises(ValidationError, match="equal elapsed duration"):
        AnalyticsV2Request.model_validate(payload)

    payload = comparison_request()
    payload["periods"][1]["window"]["start_utc"] = "2026-11-19T20:00:00Z"
    with pytest.raises(ValidationError, match="without overlap"):
        AnalyticsV2Request.model_validate(payload)


def test_zero_comparison_mean_is_not_representable_under_approved_positive_input_rules():
    payload = comparison_request()
    payload["reading_sets"][0]["blood_glucose_readings"][0]["value"] = "0"
    with pytest.raises(ValidationError, match="greater than 0"):
        AnalyticsV2Request.model_validate(payload)


def test_future_period_end_is_clipped_for_coverage_not_reported_as_missing():
    payload = valid_request()
    payload["periods"][0]["window"]["end_utc"] = "2026-11-25T21:00:00Z"
    payload["operations"] = [
        {"operation_id": "op_missing", "operation": "missing_days", "metric": "blood_glucose", "period_id": "p_current", "reading_set_id": "r_current"}
    ]
    result = calculate_analytics_v2(AnalyticsV2Request.model_validate(payload)).results[0]
    assert result.status == "partial"
    assert result.periods[0].end_utc.isoformat() == "2026-11-25T21:00:00+00:00"
    assert result.periods[0].effective_end_utc.isoformat() == "2026-11-23T00:00:00+00:00"
    assert result.data.fully_missing_days == [date(2026, 11, 22)]


def _current_month_missing_request(readings):
    payload = valid_request()
    payload["as_of"] = "2026-11-15T09:30:00Z"  # 12:30 Asia/Aden
    payload["periods"] = [{"period_id": "glucose_current_month", "window": {
        "start_utc": "2026-10-31T21:00:00Z", "end_utc": "2026-11-15T21:00:00Z",
    }}]
    payload["reading_sets"] = [{"reading_set_id": "r_month", "period_id": "glucose_current_month",
        "blood_pressure_readings": [], "blood_glucose_readings": readings}]
    payload["operations"] = [{"operation_id": "glucose_missing_days_current_month", "operation": "missing_days",
        "metric": "blood_glucose", "period_id": "glucose_current_month", "reading_set_id": "r_month"}]
    return payload


def test_month_missing_days_empty_month_is_no_data_and_does_not_claim_no_missing_days():
    response = calculate_analytics_v2(AnalyticsV2Request.model_validate(_current_month_missing_request([])))
    result = response.results[0]
    assert response.status == "completed"
    assert result.status == "no_data"
    assert result.data.fully_missing_days == []
    assert result.data.partial_coverage_days == [date(2026, 11, 15)]

    malformed = result.model_dump(mode="python")
    malformed["data"]["fully_missing_days"] = [date(2026, 11, 1)]
    with pytest.raises(ValidationError, match="cannot classify complete days as missing"):
        OperationResultOutput.model_validate(malformed)


def test_empty_period_containing_only_the_current_incomplete_day_is_no_data_not_missing_day():
    payload = _current_month_missing_request([])
    payload["periods"][0]["window"] = {
        "start_utc": "2026-11-14T21:00:00Z", "end_utc": "2026-11-15T21:00:00Z",
    }
    payload["periods"][0]["period_id"] = "glucose_current_month"
    payload["reading_sets"][0]["period_id"] = "glucose_current_month"
    payload["operations"][0]["period_id"] = "glucose_current_month"
    result = calculate_analytics_v2(AnalyticsV2Request.model_validate(payload)).results[0]
    assert result.status == "no_data"
    assert result.data.fully_missing_days == []
    assert result.data.partial_coverage_days == [date(2026, 11, 15)]


def test_month_missing_days_readings_remove_full_days_and_as_of_boundary_remains_partial():
    readings = [
        glucose("2026-10-31T21:00:00Z", "5.10", 401),  # first local-month instant included
        glucose("2026-11-14T20:00:00Z", "5.20", 402),  # reading on Nov 14
        glucose("2026-11-15T09:29:59Z", "5.30", 404),  # current partial day has an eligible reading
        glucose("2026-11-15T09:30:00Z", "5.30", 403),  # as_of/effective end excluded
    ]
    result = calculate_analytics_v2(AnalyticsV2Request.model_validate(_current_month_missing_request(readings))).results[0]
    assert result.status == "partial"
    assert result.data.fully_missing_days == [date(2026, 11, day) for day in range(2, 14)]
    assert result.data.partial_coverage_days == [date(2026, 11, 15)]


def test_month_missing_days_with_readings_on_every_completed_date_can_have_zero_missing_days():
    readings = [glucose(f"2026-10-{day:02d}T21:30:00Z", "5.20", 500 + day) for day in range(31, 32)]
    readings.extend(glucose(f"2026-11-{day:02d}T08:00:00Z", "5.20", 510 + day) for day in range(1, 15))
    readings.append(glucose("2026-11-15T08:00:00Z", "5.20", 600))
    result = calculate_analytics_v2(AnalyticsV2Request.model_validate(_current_month_missing_request(readings))).results[0]
    assert result.status == "partial"
    assert result.data.fully_missing_days == []
    assert result.data.partial_coverage_days == [date(2026, 11, 15)]


def test_glucose_extrema_with_one_reading_preserves_valid_equal_minimum_and_maximum():
    payload = valid_request()
    payload["reading_sets"][0]["blood_glucose_readings"] = [glucose("2026-11-22T08:00:00Z", "5.20", 701)]
    payload["operations"] = [
        {"operation_id": "op_ext", "operation": "extrema", "metric": "blood_glucose", "period_id": "p_current", "reading_set_id": "r_current"}
    ]
    result = calculate_analytics_v2(AnalyticsV2Request.model_validate(payload)).results[0]
    assert result.status == "completed"
    assert result.data.source_reading_count == 1
    assert result.data.glucose_minimum.value == "5.20"
    assert result.data.glucose_maximum.value == "5.20"


def test_readings_after_as_of_are_rejected_instead_of_silently_counted_or_ignored():
    payload = valid_request()
    payload["periods"][0]["window"]["end_utc"] = "2026-11-25T21:00:00Z"
    payload["reading_sets"][0]["blood_glucose_readings"].append(
        glucose("2026-11-24T08:00:00Z", "5.00", 99)
    )
    with pytest.raises(ValidationError, match="cannot be after as_of"):
        AnalyticsV2Request.model_validate(payload)
