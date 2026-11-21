<?php

namespace App\Modules\MedicationManagement\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\MedicationManagement\Application\MedicationManager;
use App\Modules\MedicationManagement\Http\Requests\MedicationLifecycleRequest;
use App\Modules\MedicationManagement\Http\Requests\StoreMedicationRequest;
use App\Modules\MedicationManagement\Http\Requests\UpdateMedicationRequest;
use App\Modules\MedicationManagement\Http\Requests\UpdateMedicationScheduleRequest;
use App\Modules\MedicationManagement\Http\Resources\MedicationResource;
use Illuminate\Http\Request;

final class MedicationController extends Controller
{
    public function __construct(private readonly MedicationManager $medications) {}

    public function index(Request $request, int $patientProfile)
    {
        $history = $request->boolean('history');
        $medications = $this->medications->list($request->user(), $patientProfile, $history);
        $canManage = $this->medications->canManage($request->user(), $patientProfile);

        return $request->expectsJson()
            ? MedicationResource::collection($medications)
            : view('medication-management::index', compact('patientProfile', 'medications', 'canManage', 'history'));
    }

    public function create(Request $request, int $patientProfile)
    {
        abort_unless($this->medications->canManage($request->user(), $patientProfile), 403);

        return view('medication-management::form', ['patientProfile' => $patientProfile, 'medication' => null, 'schedule' => null]);
    }

    public function store(StoreMedicationRequest $request, int $patientProfile)
    {
        $data = $request->validated();
        $schedule = $data['schedule'];
        $reason = $data['reason'] ?? null;
        unset($data['schedule'], $data['reason']);
        $medication = $this->medications->create($request->user(), $patientProfile, $data, $schedule, $reason);

        return $request->expectsJson()
            ? (new MedicationResource($medication))->response()->setStatusCode(201)
            : redirect()->route('medication-management.show', [$patientProfile, $medication->id])->with('status', __('medication-management::medications.created'));
    }

    public function show(Request $request, int $patientProfile, int $medication)
    {
        $record = $this->medications->find($request->user(), $patientProfile, $medication);
        $canManage = $this->medications->canManage($request->user(), $patientProfile);

        return $request->expectsJson()
            ? new MedicationResource($record)
            : view('medication-management::show', compact('patientProfile', 'record', 'canManage'));
    }

    public function edit(Request $request, int $patientProfile, int $medication)
    {
        abort_unless($this->medications->canManage($request->user(), $patientProfile), 403);
        $record = $this->medications->find($request->user(), $patientProfile, $medication);

        return view('medication-management::form', ['patientProfile' => $patientProfile, 'medication' => $record, 'schedule' => $record->schedule]);
    }

    public function update(UpdateMedicationRequest $request, int $patientProfile, int $medication)
    {
        $data = $request->validated();
        $reason = $data['reason'] ?? null;
        unset($data['reason']);
        $record = $this->medications->update($request->user(), $patientProfile, $medication, $data, $reason);

        return $request->expectsJson()
            ? new MedicationResource($record)
            : redirect()->route('medication-management.show', [$patientProfile, $medication])->with('status', __('medication-management::medications.updated'));
    }

    public function updateSchedule(UpdateMedicationScheduleRequest $request, int $patientProfile, int $medication)
    {
        $data = $request->validated();
        $reason = $data['reason'] ?? null;
        unset($data['reason']);
        $record = $this->medications->updateSchedule($request->user(), $patientProfile, $medication, $data, $reason);

        return $request->expectsJson()
            ? new MedicationResource($record)
            : redirect()->route('medication-management.show', [$patientProfile, $medication])->with('status', __('medication-management::medications.schedule_updated'));
    }

    public function history(Request $request, int $patientProfile, int $medication)
    {
        $changes = $this->medications->changeHistory($request->user(), $patientProfile, $medication);

        return $request->expectsJson()
            ? response()->json($changes)
            : view('medication-management::history', compact('patientProfile', 'medication', 'changes'));
    }

    public function complete(MedicationLifecycleRequest $request, int $patientProfile, int $medication)
    {
        return $this->transition($request, $patientProfile, $medication, 'COMPLETED');
    }

    public function discontinue(MedicationLifecycleRequest $request, int $patientProfile, int $medication)
    {
        return $this->transition($request, $patientProfile, $medication, 'DISCONTINUED');
    }

    public function hold(MedicationLifecycleRequest $request, int $patientProfile, int $medication)
    {
        return $this->transition($request, $patientProfile, $medication, 'ON_HOLD');
    }

    public function resume(MedicationLifecycleRequest $request, int $patientProfile, int $medication)
    {
        return $this->transition($request, $patientProfile, $medication, 'ACTIVE');
    }

    private function transition(MedicationLifecycleRequest $request, int $patientProfile, int $medication, string $status)
    {
        $record = $this->medications->transition($request->user(), $patientProfile, $medication, $status, $request->validated('reason'));

        return $request->expectsJson()
            ? new MedicationResource($record)
            : redirect()->route('medication-management.show', [$patientProfile, $medication])->with('status', __('medication-management::medications.status_updated'));
    }
}
