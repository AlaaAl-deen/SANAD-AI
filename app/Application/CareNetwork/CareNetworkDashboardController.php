<?php

namespace App\Application\CareNetwork;

use App\Application\PatientDirectory\PatientDirectoryComposer;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\View\View;

final class CareNetworkDashboardController extends Controller
{
    public function index(Request $request, PatientDirectoryComposer $directory): View
    {
        $filters = $request->validate([
            'q' => ['sometimes', 'nullable', 'string', 'max:100'],
            'page' => ['sometimes', 'integer', 'min:1', 'max:1000000'],
            'caregiver_page' => ['sometimes', 'integer', 'min:1', 'max:1000000'],
        ]);

        return view('care-network::invitations.patients', [
            'directory' => $directory->forAccount(
                (int) $request->user()->getAuthIdentifier(),
                $filters['q'] ?? null,
                $filters['page'] ?? 1,
                $filters['caregiver_page'] ?? 1,
            ),
        ]);
    }
}
