<x-shared::layouts.guest title="شبكة الرعاية">
    <div dir="rtl" class="space-y-6">
        <header class="rounded-lg border border-slate-200 bg-white p-5">
            <h1 class="text-2xl font-semibold">إدارة شبكة الرعاية</h1>
            <p class="mt-2 text-sm text-slate-600">اختر ملف المريض الذي تملك أو تمثل صلاحيته لإدارة دعوات مقدمي الرعاية.</p>
        </header>
        <section class="grid gap-4 md:grid-cols-2">
            @forelse ($patients as $patient)
                <article class="flex items-center justify-between gap-4 rounded-lg border border-slate-200 bg-white p-5">
                    <h2 class="font-medium">{{ $patient->displayName }}</h2>
                    <a class="rounded-md border border-indigo-300 px-3 py-2 text-indigo-800 underline" href="{{ route('care-network.invitations.outgoing', ['patientProfile' => $patient->patientProfileId]) }}">إدارة الدعوات</a>
                </article>
            @empty
                <p class="rounded-lg border border-slate-200 bg-white p-5 text-slate-600">لا توجد ملفات مرضى تملك أو تمثل صلاحية إدارتها.</p>
            @endforelse
        </section>
    </div>
</x-shared::layouts.guest>
