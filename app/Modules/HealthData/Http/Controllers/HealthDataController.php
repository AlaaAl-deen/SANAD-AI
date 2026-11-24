<?php

namespace App\Modules\HealthData\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\HealthData\Application\HealthReadingManager;
use App\Modules\HealthData\Application\MeasurementTimestampResolver;
use App\Modules\HealthData\Models\BloodGlucoseReading;
use App\Modules\HealthData\Models\BloodPressureReading;
use InvalidArgumentException;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class HealthDataController extends Controller
{
    public function __construct(
        private readonly HealthReadingManager $manager,
        private readonly MeasurementTimestampResolver $timestampResolver,
    ) {}

    public function index(Request $request, int $patientProfile)
    {
        $this->manager->authorize($request->user(), $patientProfile);
        $data = [
            'patientId' => $patientProfile,
            'canRecord' => $this->manager->canAccess($request->user(), $patientProfile, true),
            'pressures' => BloodPressureReading::where('patient_id', $patientProfile)->orderByDesc('measured_at')->orderByDesc('id')->paginate(10, ['*'], 'pressure_page'),
            'glucose' => BloodGlucoseReading::where('patient_id', $patientProfile)->orderByDesc('measured_at')->orderByDesc('id')->paginate(10, ['*'], 'glucose_page'),
        ];

        return $request->expectsJson() ? response()->json(['blood_pressure' => $data['pressures'], 'blood_glucose' => $data['glucose']]) : view('health-data::index', $data);
    }

    public function history(Request $request, int $patientProfile, string $type)
    {
        $this->manager->authorize($request->user(), $patientProfile);
        abort_unless(in_array($type, ['blood-pressure', 'blood-glucose'], true), 404);
        $class = $type === 'blood-pressure' ? BloodPressureReading::class : BloodGlucoseReading::class;
        $readings = $class::where('patient_id', $patientProfile)->orderByDesc('measured_at')->orderByDesc('id')->paginate(20);

        return $request->expectsJson() ? response()->json($readings) : view('health-data::history', compact('patientProfile', 'type', 'readings'));
    }

    public function show(Request $request, int $patientProfile, string $type, int $reading)
    {
        $this->manager->authorize($request->user(), $patientProfile);
        [$class, $key] = $this->readingType($type);
        $item = $class::where('patient_id', $patientProfile)->with('corrections')->findOrFail($reading);
        $canCorrect = $this->manager->canAccess($request->user(), $patientProfile, true);

        return $request->expectsJson() ? response()->json(['data' => $item]) : view('health-data::show', compact('patientProfile', 'type', 'item', 'canCorrect'));
    }

    public function storePressure(Request $request, int $patientProfile)
    {
        $data = $request->validate([
            'systolic' => ['required', 'integer', 'min:1', 'max:65535'],
            'diastolic' => ['required', 'integer', 'min:1', 'max:65535'],
            'pulse' => ['nullable', 'integer', 'min:1', 'max:65535'],
            'measured_at' => ['required', 'string', 'max:25'],
            'measured_at_timezone' => ['required', 'string', 'max:64'],
            'notes' => ['nullable', 'string', 'max:5000'],
        ]);
        $this->validateMeasurementTimestamp($data);
        $item = $this->manager->recordPressure($request->user(), $patientProfile, $data);

        return $request->expectsJson() ? response()->json(['data' => $item], 201) : redirect()->route('health-data.show', [$patientProfile, 'blood-pressure', $item->id])->with('status', 'Reading recorded.');
    }

    public function storeGlucose(Request $request, int $patientProfile)
    {
        $data = $request->validate([
            'value' => ['required', 'numeric', 'gt:0', 'decimal:0,3'],
            'unit' => ['required', Rule::in(['mg/dL', 'mmol/L'])],
            'context' => ['nullable', Rule::in(['fasting', 'after_meal', 'random', 'unspecified'])],
            'measured_at' => ['required', 'string', 'max:25'],
            'measured_at_timezone' => ['required', 'string', 'max:64'],
            'notes' => ['nullable', 'string', 'max:5000'],
        ]);
        $this->validateMeasurementTimestamp($data);
        $item = $this->manager->recordGlucose($request->user(), $patientProfile, $data);

        return $request->expectsJson() ? response()->json(['data' => $item], 201) : redirect()->route('health-data.show', [$patientProfile, 'blood-glucose', $item->id])->with('status', 'Reading recorded.');
    }

    public function correct(Request $request, int $patientProfile, string $type, int $reading)
    {
        [$class] = $this->readingType($type);
        $existing = $class::where('patient_id', $patientProfile)->findOrFail($reading);
        $input = $request->all();
        if (array_key_exists('timestamp_status', $input)) {
            throw ValidationException::withMessages([
                'timestamp_status' => 'Timestamp status is assigned by the system.',
            ]);
        }
        $hasTimestamp = array_key_exists('measured_at', $input);
        $hasTimezone = array_key_exists('measured_at_timezone', $input);
        if ($hasTimestamp !== $hasTimezone) {
            throw ValidationException::withMessages([
                $hasTimestamp ? 'measured_at_timezone' : 'measured_at' => 'Provide both timestamp and measurement timezone.',
            ]);
        }

        $rules = $type === 'blood-pressure'
            ? ['systolic' => ['sometimes', 'required', 'integer', 'min:1', 'max:65535'], 'diastolic' => ['sometimes', 'required', 'integer', 'min:1', 'max:65535'], 'pulse' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:65535'], 'notes' => ['sometimes', 'nullable', 'string', 'max:5000']]
            : ['value' => ['sometimes', 'required', 'numeric', 'gt:0', 'decimal:0,3'], 'unit' => ['sometimes', 'required', Rule::in(['mg/dL', 'mmol/L'])], 'context' => ['sometimes', 'required', Rule::in(['fasting', 'after_meal', 'random', 'unspecified'])], 'notes' => ['sometimes', 'nullable', 'string', 'max:5000']];
        $rules += [
            'measured_at' => ['sometimes', 'required', 'string', 'max:25'],
            'measured_at_timezone' => ['sometimes', 'required', 'string', 'max:64'],
            'edit_timestamp' => ['sometimes', 'accepted'],
        ];
        $data = $request->validate($rules + ['reason' => ['nullable', 'string', 'max:500']]);
        unset($data['patient_id'], $data['recorded_by'], $data['edit_timestamp']);
        $item = $this->manager->correct($request->user(), $type === 'blood-pressure' ? 'blood_pressure' : 'blood_glucose', $existing->id, $data);

        return $request->expectsJson() ? response()->json(['data' => $item]) : redirect()->route('health-data.show', [$patientProfile, $type, $reading])->with('status', 'Correction saved.');
    }

    private function readingType(string $type): array
    {
        abort_unless(in_array($type, ['blood-pressure', 'blood-glucose'], true), 404);

        return [$type === 'blood-pressure' ? BloodPressureReading::class : BloodGlucoseReading::class, $type === 'blood-pressure' ? 'blood_pressure' : 'blood_glucose'];
    }

    private function validateMeasurementTimestamp(array $data): void
    {
        try {
            $this->timestampResolver->resolve($data['measured_at'], $data['measured_at_timezone']);
        } catch (InvalidArgumentException) {
            throw ValidationException::withMessages([
                'measured_at' => 'Enter a valid measurement timestamp and timezone.',
                'measured_at_timezone' => 'Choose a valid measurement timezone for this timestamp.',
            ]);
        }
    }
}
