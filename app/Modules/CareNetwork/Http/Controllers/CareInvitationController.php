<?php

namespace App\Modules\CareNetwork\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\CareNetwork\Application\CareInvitationManager;
use App\Modules\CareNetwork\Domain\InvitationStatus;
use App\Modules\CareNetwork\Domain\PendingConnectionConflict;
use App\Modules\CareNetwork\Domain\PendingConnectionConflictReason;
use App\Modules\CareNetwork\Domain\PermissionGroup;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

final class CareInvitationController extends Controller
{
    public function patients(Request $request, CareInvitationManager $invitations): View
    {
        return view('care-network::invitations.patients', [
            'patients' => $invitations->patientsForActor($this->actorId($request)),
        ]);
    }

    public function incoming(Request $request, CareInvitationManager $invitations): View
    {
        $items = $invitations->incoming($this->actorId($request))->map(function ($invitation) use ($invitations): array {
            return [
                'invitation' => $invitation,
                'patient_name' => $invitations->patientDisplayName((int) $invitation->patient_profile_id),
            ];
        });

        return view('care-network::invitations.incoming', [
            'items' => $items,
            'statusLabels' => $this->statusLabels(),
            'permissionLabels' => $this->permissionLabels(),
        ]);
    }

    public function outgoing(Request $request, int $patientProfile, CareInvitationManager $invitations): View
    {
        $actorId = $this->actorId($request);
        $patient = $invitations->patientForActor($actorId, $patientProfile);
        $items = $invitations->outgoing($actorId, $patientProfile)->map(function ($invitation) use ($invitations): array {
            return [
                'invitation' => $invitation,
                'caregiver_name' => $invitations->caregiverDisplayName((int) $invitation->invitee_user_id) ?? 'مقدم رعاية',
            ];
        });

        return view('care-network::invitations.outgoing', [
            'patient' => $patient,
            'items' => $items,
            'actorId' => $actorId,
            'statusLabels' => $this->statusLabels(),
            'permissionLabels' => $this->permissionLabels(),
        ]);
    }

    public function create(Request $request, int $patientProfile, CareInvitationManager $invitations): View
    {
        $patient = $invitations->patientForActor($this->actorId($request), $patientProfile);

        return view('care-network::invitations.create', [
            'patient' => $patient,
            'permissionLabels' => $this->permissionLabels(),
        ]);
    }

    public function preview(Request $request, int $patientProfile, CareInvitationManager $invitations): RedirectResponse
    {
        $data = $request->validate([
            'invitee_email' => ['required', 'string', 'email', 'max:254'],
            'permission_groups' => ['required', 'array', 'min:1'],
            'permission_groups.*' => ['required', 'string', 'in:'.implode(',', PermissionGroup::values()), 'distinct:strict'],
        ]);
        $draft = $invitations->prepare(
            $this->actorId($request),
            $patientProfile,
            $data['invitee_email'],
            $data['permission_groups'],
        );

        $request->session()->put('care_network.invitation_draft', [
            'patient_profile_id' => $patientProfile,
            'invitee_email' => $data['invitee_email'],
            'permission_groups' => $draft['permission_groups'],
        ]);

        return redirect()->route('care-network.invitations.confirm', ['patientProfile' => $patientProfile]);
    }

    public function confirm(Request $request, int $patientProfile, CareInvitationManager $invitations): View|RedirectResponse
    {
        $draft = $request->session()->get('care_network.invitation_draft');
        if (! is_array($draft) || (int) ($draft['patient_profile_id'] ?? 0) !== $patientProfile) {
            return redirect()->route('care-network.invitations.create', ['patientProfile' => $patientProfile]);
        }

        $prepared = $invitations->prepare(
            $this->actorId($request),
            $patientProfile,
            (string) ($draft['invitee_email'] ?? ''),
            is_array($draft['permission_groups'] ?? null) ? $draft['permission_groups'] : [],
        );

        return view('care-network::invitations.confirm', [
            'patient' => $prepared['patient'],
            'caregiver' => $prepared['caregiver'],
            'permissionGroups' => $prepared['permission_groups'],
            'permissionLabels' => $this->permissionLabels(),
        ]);
    }

    public function store(Request $request, int $patientProfile, CareInvitationManager $invitations): RedirectResponse
    {
        $draft = $request->session()->get('care_network.invitation_draft');
        if (! is_array($draft) || (int) ($draft['patient_profile_id'] ?? 0) !== $patientProfile) {
            return redirect()->route('care-network.invitations.create', ['patientProfile' => $patientProfile]);
        }

        try {
            $invitation = $invitations->create(
                $this->actorId($request),
                $patientProfile,
                (string) ($draft['invitee_email'] ?? ''),
                is_array($draft['permission_groups'] ?? null) ? $draft['permission_groups'] : [],
            );
        } catch (PendingConnectionConflict $conflict) {
            $message = match ($conflict->reason) {
                PendingConnectionConflictReason::PendingRequest => 'يوجد طلب ارتباط معلق بالفعل بين الطرفين.',
                PendingConnectionConflictReason::ExistingRelationship => 'توجد علاقة رعاية قائمة بالفعل بين الطرفين.',
            };

            return back()->withErrors(['invitee_email' => $message])->withInput();
        }

        $request->session()->forget('care_network.invitation_draft');

        return redirect()->route('care-network.invitations.outgoing', ['patientProfile' => $patientProfile])
            ->with('status', 'تم إرسال الدعوة.');
    }

    public function accept(Request $request, int $invitation, CareInvitationManager $invitations): RedirectResponse
    {
        $result = $invitations->respond($this->actorId($request), $invitation, true);

        return redirect()->route('care-network.invitations.incoming')
            ->with('status', $result->status === InvitationStatus::Expired->value ? 'انتهت صلاحية الدعوة.' : 'تم قبول الدعوة وتفعيل العلاقة.');
    }

    public function reject(Request $request, int $invitation, CareInvitationManager $invitations): RedirectResponse
    {
        $data = $request->validate(['reason' => ['nullable', 'string', 'max:500']]);
        $result = $invitations->respond($this->actorId($request), $invitation, false, $data['reason'] ?? null);

        return redirect()->route('care-network.invitations.incoming')
            ->with('status', $result->status === InvitationStatus::Expired->value ? 'انتهت صلاحية الدعوة.' : 'تم رفض الدعوة.');
    }

    public function cancel(Request $request, int $invitation, CareInvitationManager $invitations): RedirectResponse
    {
        $item = $invitations->cancel($this->actorId($request), $invitation);

        return redirect()->route('care-network.invitations.outgoing', ['patientProfile' => $item->patient_profile_id])
            ->with('status', $item->status === InvitationStatus::Expired->value ? 'انتهت صلاحية الدعوة.' : 'تم إلغاء الدعوة.');
    }

    private function actorId(Request $request): int
    {
        return (int) $request->user()->getAuthIdentifier();
    }

    /** @return array<string, string> */
    private function permissionLabels(): array
    {
        return [
            'health_data.view' => 'عرض البيانات الصحية',
            'health_data.record' => 'تسجيل القياسات الصحية',
            'medications.manage' => 'إدارة الأدوية ضمن الصلاحيات المعتمدة',
            'medication_adherence.manage' => 'إدارة سجلات الالتزام بالأدوية',
        ];
    }

    /** @return array<string, string> */
    private function statusLabels(): array
    {
        return [
            'PENDING' => 'بانتظار الرد',
            'ACCEPTED' => 'مقبولة',
            'REJECTED' => 'مرفوضة',
            'CANCELLED' => 'ملغاة',
            'EXPIRED' => 'منتهية الصلاحية',
        ];
    }
}
