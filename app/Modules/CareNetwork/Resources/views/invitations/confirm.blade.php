<x-shared::layouts.guest title="تأكيد دعوة الرعاية">
    <div dir="rtl" class="mx-auto max-w-2xl space-y-6">
        <header class="rounded-lg border border-slate-200 bg-white p-5">
            <h1 class="text-2xl font-semibold">مراجعة الدعوة قبل الإرسال</h1>
            <dl class="mt-4 grid gap-3 text-sm">
                <div><dt class="font-medium">المريض</dt><dd>{{ $patient->displayName }}</dd></div>
                <div><dt class="font-medium">مقدم الرعاية</dt><dd>{{ $caregiver->displayName }} ({{ session('care_network.invitation_draft.invitee_email') }})</dd></div>
                <div><dt class="font-medium">انتهاء الصلاحية</dt><dd>بعد سبعة أيام من الإرسال</dd></div>
            </dl>
        </header>
        <section class="rounded-lg border border-slate-200 bg-white p-5">
            <h2 class="font-semibold">الصلاحيات المطلوبة</h2>
            <ul class="mt-3 list-inside list-disc space-y-2">
                @foreach ($permissionGroups as $group)
                    <li>{{ $permissionLabels[$group] }}</li>
                @endforeach
            </ul>
        </section>
        <div class="flex flex-wrap gap-3">
            <form method="POST" action="{{ route('care-network.invitations.store', ['patientProfile' => $patient->patientProfileId]) }}">
                @csrf
                <button class="rounded-md bg-indigo-700 px-4 py-2 text-white">إرسال الدعوة</button>
            </form>
            <a class="rounded-md border border-slate-300 px-4 py-2 text-indigo-700 underline" href="{{ route('care-network.invitations.create', ['patientProfile' => $patient->patientProfileId]) }}">تعديل الاختيارات</a>
        </div>
    </div>
</x-shared::layouts.guest>
