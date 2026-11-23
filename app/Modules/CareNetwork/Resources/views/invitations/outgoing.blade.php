<x-layouts.dashboard title="دعوات الرعاية" description="المريض: {{ $patient->displayName }}" breadcrumb="شبكة الرعاية الأسرية">
    <x-slot:actions><a class="care-network-primary-button" href="{{ route('care-network.invitations.create', ['patientProfile' => $patient->patientProfileId]) }}">دعوة مقدم رعاية</a></x-slot:actions>
    <section class="care-network" aria-label="دعوات الرعاية الصادرة">
        @if (session('status'))<div class="care-network-alert care-network-alert--success" role="status">{{ session('status') }}</div>@endif
        @if ($errors->any())<div class="care-network-alert care-network-alert--error" role="alert">{{ $errors->first() }}</div>@endif
        <a class="care-network-back-link" href="{{ route('usermanagement.patients.show', ['patientProfile' => $patient->patientProfileId]) }}">العودة إلى ملف المريض</a>
        <div class="care-network-list">
            @forelse ($items as $row)
                @php($invitation = $row['invitation'])
                <article class="care-network-card">
                    <header class="care-network-card-header"><div><p class="care-network-card-kicker">دعوة إلى مقدم رعاية</p><h2>{{ $row['caregiver_name'] }}</h2></div><span class="care-network-status care-network-status--{{ strtolower($invitation->status) }}">الحالة: {{ $statusLabels[$invitation->status] ?? $invitation->status }}</span></header>
                    <dl class="care-network-details"><div><dt>أُنشئت</dt><dd>{{ $invitation->created_at?->timezone(config('app.timezone', 'UTC'))->format('Y-m-d H:i') }}</dd></div><div><dt>تنتهي</dt><dd>{{ $invitation->expires_at?->timezone(config('app.timezone', 'UTC'))->format('Y-m-d H:i') }}</dd></div></dl>
                    <section class="care-network-permissions" aria-label="الصلاحيات المحددة"><h3>الصلاحيات المحددة</h3><ul>@foreach ($invitation->permissionGroups as $group)<li>{{ $permissionLabels[$group->permission_group] ?? 'صلاحية غير معروفة' }}</li>@endforeach</ul></section>
                    @if ($invitation->rejection_reason)<p class="care-network-note"><strong>سبب الرفض:</strong> {{ $invitation->rejection_reason }}</p>@endif
                    @if ($invitation->status === 'PENDING' && (int) $invitation->inviter_user_id === $actorId && $invitation->expires_at->isFuture())<form method="POST" action="{{ route('care-network.invitations.cancel', ['invitation' => $invitation->id]) }}">@csrf<button class="care-network-danger-button" type="submit">إلغاء الدعوة</button></form>@endif
                </article>
            @empty
                <div class="care-network-empty" role="status"><span aria-hidden="true">✉</span><div><h2>لا توجد دعوات لهذا الملف بعد</h2><p>يمكنك إرسال دعوة إلى مقدم رعاية مؤهل من الزر أعلاه.</p></div></div>
            @endforelse
        </div>
    </section>
</x-layouts.dashboard>
