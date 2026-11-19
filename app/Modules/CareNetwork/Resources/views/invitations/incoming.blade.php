<x-shared::layouts.guest title="دعوات الرعاية الواردة">
    <div dir="rtl" class="space-y-6">
        @if (session('status')) <x-shared::components.alert type="success">{{ session('status') }}</x-shared::components.alert> @endif
        @if ($errors->any()) <x-shared::components.alert type="error">{{ $errors->first() }}</x-shared::components.alert> @endif
        <header class="rounded-lg border border-slate-200 bg-white p-5"><h1 class="text-2xl font-semibold">دعوات الرعاية الواردة</h1><p class="mt-2 text-sm text-slate-600">راجع الصلاحيات المطلوبة قبل اتخاذ القرار. الدعوة وحدها لا تتيح الاطلاع على البيانات الصحية.</p></header>
        <section class="space-y-4">
            @forelse ($items as $row)
                @php($invitation = $row['invitation'])
                <article class="space-y-3 rounded-lg border border-slate-200 bg-white p-5">
                    <div class="flex flex-wrap justify-between gap-2"><h2 class="font-semibold">المريض: {{ $row['patient_name'] }}</h2><span class="rounded-full bg-slate-100 px-3 py-1 text-sm">{{ $statusLabels[$invitation->status] ?? $invitation->status }}</span></div>
                    <p class="text-sm text-slate-700">أُرسلت: {{ $invitation->created_at?->timezone(config('app.timezone', 'UTC'))->format('Y-m-d H:i') }} · تنتهي: {{ $invitation->expires_at?->timezone(config('app.timezone', 'UTC'))->format('Y-m-d H:i') }}</p>
                    <div><h3 class="text-sm font-medium">الصلاحيات المطلوبة</h3><ul class="mt-1 list-inside list-disc text-sm">@foreach ($invitation->permissionGroups as $group)<li>{{ $permissionLabels[$group->permission_group] ?? 'صلاحية غير معروفة' }}</li>@endforeach</ul></div>
                    @if ($invitation->status === 'PENDING' && $invitation->expires_at->isFuture())
                        <div class="flex flex-wrap items-end gap-3 border-t border-slate-100 pt-3">
                            <form method="POST" action="{{ route('care-network.invitations.accept', ['invitation' => $invitation->id]) }}">@csrf<button class="rounded-md bg-indigo-700 px-4 py-2 text-white">قبول الدعوة</button></form>
                            <form method="POST" action="{{ route('care-network.invitations.reject', ['invitation' => $invitation->id]) }}" class="flex flex-wrap items-end gap-2">@csrf<div><label for="reason-{{ $invitation->id }}" class="block text-sm">سبب الرفض (اختياري)</label><input id="reason-{{ $invitation->id }}" name="reason" maxlength="500" class="rounded-md border border-slate-300 px-3 py-2"></div><button class="rounded-md border border-slate-300 px-4 py-2">رفض</button></form>
                        </div>
                    @endif
                </article>
            @empty
                <p class="rounded-lg border border-slate-200 bg-white p-5 text-slate-600">لا توجد دعوات واردة.</p>
            @endforelse
        </section>
    </div>
</x-shared::layouts.guest>
