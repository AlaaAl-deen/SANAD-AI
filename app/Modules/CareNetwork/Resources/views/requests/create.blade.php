<x-shared::layouts.guest title="طلب ارتباط بمريض">
    <div dir="rtl" class="mx-auto max-w-2xl space-y-6">
        @if ($errors->any()) <x-shared::components.alert type="error">{{ $errors->first() }}</x-shared::components.alert> @endif
        @if (session('status')) <x-shared::components.alert type="success">{{ session('status') }}</x-shared::components.alert> @endif
        <header class="rounded-lg border border-slate-200 bg-white p-5">
            <h1 class="text-2xl font-semibold">طلب الارتباط بمريض</h1>
            <p class="mt-2 text-sm text-slate-600">أدخل البريد الإلكتروني المسجل للمريض. لن تظهر بياناته الصحية، ولن تُفعّل العلاقة قبل موافقته أو موافقة ممثله المخوّل.</p>
        </header>
        <form method="POST" action="{{ route('care-network.requests.store') }}" class="space-y-4 rounded-lg border border-slate-200 bg-white p-5">
            @csrf
            <label for="patient_email" class="block text-sm font-medium">البريد الإلكتروني المسجل للمريض</label>
            <input id="patient_email" name="patient_email" type="email" maxlength="254" required autocomplete="email" value="{{ old('patient_email') }}" class="w-full rounded-md border border-slate-300 px-3 py-2">
            <button class="rounded-md bg-indigo-700 px-4 py-2 text-white">إرسال طلب الارتباط</button>
        </form>
        <section class="space-y-3 rounded-lg border border-slate-200 bg-white p-5">
            <h2 class="font-medium">إلغاء طلب ارتباط معلّق</h2>
            <p class="text-sm text-slate-600">أدخل البريد الإلكتروني نفسه الذي استخدمته عند إرسال الطلب. ستظهر الرسالة نفسها سواء وُجد طلب مطابق أم لا.</p>
            <form method="POST" action="{{ route('care-network.requests.cancel') }}" class="space-y-3">
                @csrf
                <label for="cancel_patient_email" class="block text-sm font-medium">البريد الإلكتروني المسجل للمريض</label>
                <input id="cancel_patient_email" name="patient_email" type="email" maxlength="254" required autocomplete="email" class="w-full rounded-md border border-slate-300 px-3 py-2">
                <button class="rounded-md border border-red-300 px-4 py-2 text-red-800">إرسال طلب الإلغاء</button>
            </form>
        </section>
    </div>
</x-shared::layouts.guest>
