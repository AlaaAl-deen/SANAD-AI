<x-shared::layouts.guest title="إرسال دعوة رعاية">
    <div dir="rtl" class="mx-auto max-w-2xl space-y-6">
        @if ($errors->any()) <x-shared::components.alert type="error">{{ $errors->first() }}</x-shared::components.alert> @endif
        <header class="rounded-lg border border-slate-200 bg-white p-5">
            <h1 class="text-2xl font-semibold">دعوة مقدم رعاية</h1>
            <p class="mt-2 text-slate-700">المريض: <strong>{{ $patient->displayName }}</strong></p>
            <p class="mt-1 text-sm text-slate-600">لن تُفعّل العلاقة إلا بعد قبول مقدم الرعاية للدعوة.</p>
        </header>

        <form method="POST" action="{{ route('care-network.invitations.preview', ['patientProfile' => $patient->patientProfileId]) }}" class="space-y-5 rounded-lg border border-slate-200 bg-white p-5">
            @csrf
            <div>
                <label for="invitee_email" class="block text-sm font-medium">البريد الإلكتروني لحساب مقدم الرعاية المسجل</label>
                <input id="invitee_email" name="invitee_email" type="email" maxlength="254" required value="{{ old('invitee_email') }}" autocomplete="email" class="mt-1 w-full rounded-md border border-slate-300 px-3 py-2">
            </div>
            <fieldset class="space-y-3">
                <legend class="font-medium">مجموعات الصلاحيات المطلوبة</legend>
                @foreach ($permissionLabels as $value => $label)
                    <label class="flex items-start gap-3 rounded-md border border-slate-200 p-3">
                        <input type="checkbox" name="permission_groups[]" value="{{ $value }}" @checked(in_array($value, old('permission_groups', []), true)) class="mt-1 rounded border-slate-300">
                        <span>{{ $label }}</span>
                    </label>
                @endforeach
            </fieldset>
            <p class="text-sm text-slate-600">اختر صلاحية واحدة على الأقل. سيتمكن مقدم الرعاية من مراجعة هذه الصلاحيات قبل القبول.</p>
            <button class="rounded-md bg-indigo-700 px-4 py-2 text-white">مراجعة الدعوة</button>
        </form>
        <a class="text-indigo-700 underline" href="{{ route('care-network.invitations.outgoing', ['patientProfile' => $patient->patientProfileId]) }}">العودة إلى الدعوات</a>
    </div>
</x-shared::layouts.guest>
