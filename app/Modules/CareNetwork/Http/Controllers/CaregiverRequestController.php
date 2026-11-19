<?php

namespace App\Modules\CareNetwork\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\CareNetwork\Application\CaregiverRequestManager;
use App\Modules\CareNetwork\Domain\InvitationStatus;
use App\Modules\CareNetwork\Domain\PendingConnectionConflict;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

final class CaregiverRequestController extends Controller
{
    private const SUBMISSION_FEEDBACK = 'تم استلام الطلب. إذا كان الحساب مؤهلًا فسيصل الطلب للمراجعة.';

    private const CANCELLATION_FEEDBACK = 'تم استلام طلب الإلغاء. إذا وُجد طلب معلّق مطابق فسيُلغى.';

    public function create(Request $request, CaregiverRequestManager $requests): View
    {
        $requests->assertCanRequest((int) $request->user()->getAuthIdentifier());

        return view('care-network::requests.create');
    }

    public function store(Request $request, CaregiverRequestManager $requests): RedirectResponse
    {
        $data = $request->validate(['patient_email' => ['required', 'string', 'email', 'max:254']]);
        try {
            $requests->create((int) $request->user()->getAuthIdentifier(), $data['patient_email']);
        } catch (PendingConnectionConflict) {
            return redirect()->route('care-network.requests.create')->with('status', self::SUBMISSION_FEEDBACK);
        } catch (ValidationException $exception) {
            if (! array_key_exists('patient_email', $exception->errors())) {
                throw $exception;
            }

            return redirect()->route('care-network.requests.create')->with('status', self::SUBMISSION_FEEDBACK);
        }

        return redirect()->route('care-network.requests.create')->with('status', self::SUBMISSION_FEEDBACK);
    }

    public function incoming(Request $request, CaregiverRequestManager $requests): View
    {
        return view('care-network::requests.incoming', ['requests' => $requests->incoming((int) $request->user()->getAuthIdentifier())]);
    }

    public function accept(Request $request, int $connectionRequest, CaregiverRequestManager $requests): RedirectResponse
    {
        $result = $requests->respond((int) $request->user()->getAuthIdentifier(), $connectionRequest, true);

        return redirect()->route('care-network.requests.incoming')->with('status', $result->status === InvitationStatus::Expired->value
            ? 'انتهت صلاحية الطلب.' : 'تم قبول الطلب وتفعيل العلاقة.');
    }

    public function reject(Request $request, int $connectionRequest, CaregiverRequestManager $requests): RedirectResponse
    {
        $result = $requests->respond((int) $request->user()->getAuthIdentifier(), $connectionRequest, false);

        return redirect()->route('care-network.requests.incoming')->with('status', $result->status === InvitationStatus::Expired->value
            ? 'انتهت صلاحية الطلب.' : 'تم رفض الطلب.');
    }

    public function cancel(Request $request, CaregiverRequestManager $requests): RedirectResponse
    {
        $data = $request->validate(['patient_email' => ['required', 'string', 'email', 'max:254']]);
        $requests->cancelByPatientEmail((int) $request->user()->getAuthIdentifier(), $data['patient_email']);

        return redirect()->route('care-network.requests.create')->with('status', self::CANCELLATION_FEEDBACK);
    }
}
