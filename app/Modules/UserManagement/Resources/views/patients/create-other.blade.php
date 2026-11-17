<x-shared::layouts.guest title="Create Patient Profile for Another Person">
    <div class="mx-auto max-w-xl space-y-5 rounded-lg border border-slate-200 bg-white p-6">
        <h1 class="text-2xl font-semibold">Create for another person</h1>
        <p class="text-sm text-slate-600">An existing Caregiver Profile and a completed Personal Profile with the Caregiver selection are required. This does not create sharing or healthcare access.</p>
        @if ($errors->any())
            <x-shared::components.alert type="error">{{ $errors->first() }}</x-shared::components.alert>
        @endif
        <form method="POST" action="{{ route('usermanagement.patients.store-other') }}" class="space-y-4">
            @csrf
            <div><label for="full_name" class="block text-sm font-medium">Full name</label><input id="full_name" name="full_name" value="{{ old('full_name') }}" maxlength="255" required class="mt-1 w-full rounded-md border border-slate-300 px-3 py-2"></div>
            <div><label for="date_of_birth" class="block text-sm font-medium">Date of birth</label><input id="date_of_birth" type="date" name="date_of_birth" value="{{ old('date_of_birth') }}" required class="mt-1 w-full rounded-md border border-slate-300 px-3 py-2"></div>
            <div><label for="gender" class="block text-sm font-medium">Gender</label><select id="gender" name="gender" required class="mt-1 w-full rounded-md border border-slate-300 px-3 py-2"><option value="">Choose an option</option><option value="male" @selected(old('gender') === 'male')>Male</option><option value="female" @selected(old('gender') === 'female')>Female</option></select></div>
            <button class="rounded-md bg-indigo-700 px-4 py-2 text-white">Create Patient Profile</button>
        </form>
    </div>
</x-shared::layouts.guest>
