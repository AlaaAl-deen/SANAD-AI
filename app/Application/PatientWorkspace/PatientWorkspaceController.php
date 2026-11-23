<?php

namespace App\Application\PatientWorkspace;

use App\Application\DashboardNavigation\DashboardNavigationCapabilityPresenter;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\View\View;

final class PatientWorkspaceController extends Controller
{
    public function show(
        Request $request,
        int $patientProfile,
        PatientWorkspaceAccessComposer $workspace,
        DashboardNavigationCapabilityPresenter $navigation,
    ): View
    {
        $identity = $workspace->forPatient($request->user(), $patientProfile);
        abort_if($identity === null, 404);

        return view('patient-workspace.show', [
            'patient' => $identity->patient,
            'patientProfileId' => $identity->patient->patientProfileId,
            'navigationContext' => $navigation->forPatientContext($request->user(), $identity->patient->patientProfileId),
        ]);
    }
}
