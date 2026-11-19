<x-shared::layouts.guest title="Patient Profile">
    <div class="mx-auto max-w-2xl space-y-6">
        @if (session('status'))
            <x-shared::components.alert type="success">{{ session('status') }}</x-shared::components.alert>
        @endif
        @if ($errors->any())
            <x-shared::components.alert type="error">{{ $errors->first() }}</x-shared::components.alert>
        @endif
        <header class="rounded-lg border border-slate-200 bg-white p-5">
            <h1 class="text-2xl font-semibold">Patient Profile</h1>
            <p class="mt-2">Patient number: <strong>{{ $profile->patient_number }}</strong></p>
            <p>Created: {{ $profile->created_at?->toDateString() }}</p>
        </header>
        <a class="inline-flex rounded-md border border-indigo-300 px-4 py-2 text-indigo-800 underline" href="{{ route('care-network.invitations.outgoing', ['patientProfile' => $profile->id]) }}">إدارة دعوات الرعاية</a>
        <a class="inline-flex rounded-md border border-indigo-300 px-4 py-2 text-indigo-800 underline" href="{{ route('care-network.requests.incoming') }}">طلبات الارتباط الواردة</a>
        <a class="inline-flex rounded-md border border-indigo-300 px-4 py-2 text-indigo-800 underline" href="{{ route('care-network.relationships.index') }}">علاقات الرعاية</a>
        <form method="POST" action="{{ route('usermanagement.patients.update', ['patientProfile' => $profile->id]) }}" class="space-y-4 rounded-lg border border-slate-200 bg-white p-5">
            @csrf
            @method('PUT')
            <div><label for="full_name" class="block text-sm font-medium">Full name</label><input id="full_name" name="full_name" value="{{ old('full_name', $profile->personalProfile->full_name) }}" maxlength="255" required class="mt-1 w-full rounded-md border border-slate-300 px-3 py-2"></div>
            <div><label for="date_of_birth" class="block text-sm font-medium">Date of birth</label><input id="date_of_birth" type="date" name="date_of_birth" value="{{ old('date_of_birth', $profile->personalProfile->date_of_birth?->toDateString()) }}" required class="mt-1 w-full rounded-md border border-slate-300 px-3 py-2"></div>
            <div><label for="gender" class="block text-sm font-medium">Gender</label><select id="gender" name="gender" required class="mt-1 w-full rounded-md border border-slate-300 px-3 py-2"><option value="male" @selected(old('gender', $profile->personalProfile->gender) === 'male')>Male</option><option value="female" @selected(old('gender', $profile->personalProfile->gender) === 'female')>Female</option></select></div>
            <div><label for="address" class="block text-sm font-medium">Address (optional)</label><textarea id="address" name="address" rows="3" class="mt-1 w-full rounded-md border border-slate-300 px-3 py-2">{{ old('address', $profile->personalProfile->address) }}</textarea></div>
            <button class="rounded-md bg-indigo-700 px-4 py-2 text-white">Save patient details</button>
        </form>
        <section class="rounded-lg border border-slate-200 bg-white p-5">
            <h2 class="font-semibold">Phone numbers</h2>
            @forelse ($profile->personalProfile->phoneNumbers as $phone)
                <p class="mt-2">{{ $phone->phone_number }}</p>
            @empty
                <p class="mt-2 text-sm text-slate-600">No phone numbers are recorded.</p>
            @endforelse
        </section>
    </div>
</x-shared::layouts.guest>
