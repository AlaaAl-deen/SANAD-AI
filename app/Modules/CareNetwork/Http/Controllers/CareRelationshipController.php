<?php

namespace App\Modules\CareNetwork\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\CareNetwork\Application\CareRelationshipManager;
use App\Modules\CareNetwork\Domain\CareRelationshipNotActive;
use App\Modules\CareNetwork\Domain\CareRelationshipStatus;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

final class CareRelationshipController extends Controller
{
    public function index(Request $request, CareRelationshipManager $relationships): View
    {
        return view('care-network::relationships.index', [
            'relationships' => $relationships->visibleToActor((int) $request->user()->getAuthIdentifier()),
            'activeStatus' => CareRelationshipStatus::Active->value,
        ]);
    }

    public function terminate(Request $request, int $relationship, CareRelationshipManager $relationships): RedirectResponse
    {
        try {
            $relationships->terminate((int) $request->user()->getAuthIdentifier(), $relationship);
        } catch (CareRelationshipNotActive) {
            return redirect()->route('care-network.relationships.index')
                ->withErrors(['relationship' => 'هذه العلاقة لم تعد نشطة.']);
        }

        return redirect()->route('care-network.relationships.index')
            ->with('status', 'تم إنهاء علاقة الرعاية.');
    }
}
