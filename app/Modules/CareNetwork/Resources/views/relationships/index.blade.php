<x-shared::layouts.guest title="علاقات الرعاية">
    <div dir="rtl" class="mx-auto max-w-3xl space-y-6">
        @if (session('status')) <x-shared::components.alert type="success">{{ session('status') }}</x-shared::components.alert> @endif
        @if ($errors->any()) <x-shared::components.alert type="error">{{ $errors->first() }}</x-shared::components.alert> @endif
        <header class="rounded-lg border border-slate-200 bg-white p-5">
            <h1 class="text-2xl font-semibold">علاقات الرعاية</h1>
            <p class="mt-2 text-sm text-slate-600">تظهر العلاقات الحالية وسجلها. إنهاء العلاقة فوري ويلغي صلاحيات مقدم الرعاية المرتبطة بها.</p>
        </header>
        <section class="space-y-4">
            @forelse ($relationships as $row)
                @php($relationship = $row['relationship'])
                <article class="space-y-3 rounded-lg border border-slate-200 bg-white p-5">
                    <h2 class="font-semibold">المريض: {{ $row['patient_name'] }}</h2>
                    <p>مقدم الرعاية: {{ $row['caregiver_name'] }}</p>
                    @if ($relationship->status === $activeStatus)
                        <p class="text-sm text-green-800">الحالة: نشطة</p>
                        <p class="text-sm text-slate-600">بدأت: {{ $relationship->activated_at?->timezone(config('app.timezone', 'UTC'))->format('Y-m-d H:i') }}</p>
                        <form method="POST" action="{{ route('care-network.relationships.terminate', ['relationship' => $relationship->id]) }}" onsubmit="return confirm('هل تريد إنهاء علاقة الرعاية الآن؟ سيُلغى وصول مقدم الرعاية فورًا.');">
                            @csrf
                            <button class="rounded-md border border-red-300 px-4 py-2 text-red-800">إنهاء العلاقة</button>
                        </form>
                    @else
                        <p class="text-sm text-slate-700">الحالة: منتهية</p>
                        <p class="text-sm text-slate-600">انتهت: {{ $relationship->terminated_at?->timezone(config('app.timezone', 'UTC'))->format('Y-m-d H:i') }}</p>
                    @endif
                </article>
            @empty
                <p class="rounded-lg border border-slate-200 bg-white p-5 text-slate-600">لا توجد علاقات رعاية.</p>
            @endforelse
        </section>
    </div>
</x-shared::layouts.guest>
