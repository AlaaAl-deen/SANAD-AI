<?php

namespace App\Modules\MedicationAdherence\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\MedicationAdherence\Application\DoseOccurrenceManager;
use App\Modules\MedicationAdherence\Http\Resources\DoseOccurrenceResource;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

final class DoseOccurrenceController extends Controller
{
    public function index(Request $request, int $patientProfile, DoseOccurrenceManager $manager)
    {
        $perPage = (int) $request->query('per_page', 20);
        if ($request->expectsJson()) {
            return DoseOccurrenceResource::collection($manager->list($request->user(), $patientProfile, $perPage));
        }

        $sections = $manager->listSections($request->user(), $patientProfile, $perPage);

        return view('medication-adherence::index', compact('sections', 'patientProfile'));
    }

    public function act(Request $request, int $patientProfile, int $dose, DoseOccurrenceManager $manager)
    {
        $data = Validator::make($request->all(), [
            'action' => ['required', 'in:TAKEN,SKIPPED'], 'reason' => ['nullable', 'string', 'max:500'],
            'actual_intake_at' => ['nullable', 'string', 'max:40'],
        ])->validate();
        $record = $manager->act($request->user(), $patientProfile, $dose, $data['action'], $data['reason'] ?? null, $data['actual_intake_at'] ?? null);

        return $request->expectsJson() ? (new DoseOccurrenceResource($record->load('events'))) : back()->with('status', __('Action recorded.'));
    }
}
