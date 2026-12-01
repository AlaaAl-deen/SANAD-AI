import json

from app.middleware.resource_limits import (
    MAX_READINGS_PER_ARRAY,
    MAX_TOTAL_READINGS,
    _count_limit_violation,
    _recognized_array_counts,
)


def _v2_body(counts: list[int]) -> bytes:
    reading_sets = []
    for index, count in enumerate(counts):
        reading_sets.append({
            "reading_set_id": f"r{index}",
            "period_id": f"p{index}",
            "blood_pressure_readings": [None] * count,
            "blood_glucose_readings": [],
        })
    return json.dumps({"reading_sets": reading_sets}, separators=(",", ":")).encode()


def test_v2_reader_scanner_counts_arrays_inside_reading_sets():
    body = _v2_body([2, 3])
    counts = _recognized_array_counts(body, v2=True)
    assert counts == (2, 0, 3, 0)
    assert _count_limit_violation(counts) is None


def test_v2_reader_scanner_enforces_each_array_limit():
    counts = _recognized_array_counts(_v2_body([MAX_READINGS_PER_ARRAY + 1]), v2=True)
    assert _count_limit_violation(counts) == "array"


def test_v2_reader_scanner_enforces_total_across_period_reading_sets():
    each = MAX_READINGS_PER_ARRAY
    counts = _recognized_array_counts(_v2_body([each, each, each, each, 1]), v2=True)
    assert sum(counts) == MAX_TOTAL_READINGS + 1
    assert _count_limit_violation(counts) == "total"
