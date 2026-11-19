<x-shared::layouts.guest title="دعوات الرعاية">
    <div dir="rtl" class="space-y-6">
        @if (session('status')) <x-shared::components.alert type="success">{{ session('status') }}</x-shared::components.alert> @endif
        @if ($errors->any()) <x-shared::components.alert type="error">{{ $errors->first() }}</x-shared::components.alert> @endif
        <header class="flex flex-wrap items-center justify-between gap-4 rounded-lg border border-slate-200 bg-white p-5">
            <div><h1 class="text-2xl font-semibold">دعوات الرعاية</h1><p class="mt-2 text-slate-700">المريض: {{ $patient->displayName }}</p></div>
            <a class="rounded-md bg-indigo-700 px-4 py-2 text-white" href="{{ route('care-network.invitations.create', ['patientProfile' => $patient->patientProfileId]) }}">دعوة مقدم رعاية</a>
        </header>
        <a class="text-indigo-700 underline" href="{{ route('usermanagement.patients.show', ['patientProfile' => $patient->patientProfileId]) }}">العودة إلى ملف المريض</a>
        <section class="space-y-4">
            @forelse ($items as $row)
                @php($invitation = $row['invitation'])
                <article class="space-y-3 rounded-lg border border-slate-200 bg-white p-5">
                    <div class="flex flex-wrap justify-between gap-2"><h2 class="font-semibold">إلى: {{ $row['caregiver_name'] }}</h2><span class="rounded-full bg-slate-100 px-3 py-1 text-sm">{{ $statusLabels[$invitation->status] ?? $invitation->status }}</span></div>
                    <p class="text-sm text-slate-700">أُنشئت: {{ $invitation->created_at?->timezone(config('app.timezone', 'UTC'))->format('Y-m-d H:i') }} · تنتهي: {{ $invitation->expires_at?->timezone(config('app.timezone', 'UTC'))->format('Y-m-d H:i') }}</p>
                    <ul class="list-inside list-disc text-sm">@foreach ($invitation->permissionGroups as $group)<li>{{ $permissionLabels[$group->permission_group] ?? 'صلاحية غير معروفة' }}</li>@endforeach</ul>
                    @if ($invitation->rejection_reason)<p class="text-sm text-slate-700">سبب الرفض: {{ $invitation->rejection_reason }}</p>@endif
                    @if ($invitation->status === 'PENDING' && (int) $invitation->inviter_user_id === $actorId && $invitation->expires_at->isFuture())
                        <form method="POST" action="{{ route('care-network.invitations.cancel', ['invitation' => $invitation->id]) }}">@csrf<button class="rounded-md border border-red-300 px-3 py-2 text-red-800">إلغاء الدعوة</button></form>
                    @endif
                </article>
            @empty
                <p class="rounded-lg border border-slate-200 bg-white p-5 text-slate-600">لا توجد دعوات لهذا الملف بعد.</p>
            @endforelse
        </section>
    </div>
</x-shared::layouts.guest>
