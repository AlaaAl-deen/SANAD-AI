<x-shared::layouts.guest :title="$completionPage ? 'Complete your profile' : 'Personal profile'">
    <div class="space-y-6">
        <header class="space-y-2">
            <h1 class="text-2xl font-semibold">{{ $completionPage ? 'Complete your profile' : 'Personal profile' }}</h1>
            <p class="text-sm text-slate-700">Profile status: <strong>{{ $profile->profile_completion_status }}</strong></p>
        </header>

        @if (session('status'))
            <x-shared::components.alert type="success">{{ session('status') }}</x-shared::components.alert>
        @endif
        @if ($errors->any())
            <x-shared::components.alert type="error">{{ $errors->first() }}</x-shared::components.alert>
        @endif

        <form method="POST" action="{{ route('usermanagement.profile.update') }}" class="space-y-4 rounded-lg border border-slate-200 bg-white p-5">
            @csrf
            @method('PUT')

            <div>
                <label for="full_name" class="block text-sm font-medium">Full name</label>
                <input id="full_name" name="full_name" value="{{ old('full_name', $profile->full_name) }}" maxlength="255" class="mt-1 w-full rounded-md border border-slate-300 px-3 py-2" autocomplete="name">
            </div>

            <div>
                <label for="date_of_birth" class="block text-sm font-medium">Date of birth</label>
                <input id="date_of_birth" name="date_of_birth" type="date" value="{{ old('date_of_birth', $profile->date_of_birth?->toDateString()) }}" class="mt-1 w-full rounded-md border border-slate-300 px-3 py-2">
            </div>

            <div>
                <label for="gender" class="block text-sm font-medium">Gender</label>
                <select id="gender" name="gender" class="mt-1 w-full rounded-md border border-slate-300 px-3 py-2">
                    <option value="">Choose an option</option>
                    <option value="male" @selected(old('gender', $profile->gender) === 'male')>Male</option>
                    <option value="female" @selected(old('gender', $profile->gender) === 'female')>Female</option>
                </select>
            </div>

            <div>
                <label for="address" class="block text-sm font-medium">Address (optional)</label>
                <textarea id="address" name="address" rows="3" class="mt-1 w-full rounded-md border border-slate-300 px-3 py-2">{{ old('address', $profile->address) }}</textarea>
            </div>

            <fieldset class="space-y-2" @disabled($profile->profile_completion_status === 'complete')>
                <legend class="text-sm font-medium">Initial role selection</legend>
                <label class="flex items-center gap-2 text-sm">
                    <input type="checkbox" name="roles[]" value="patient" @checked(in_array('patient', $selectedRoles, true))>
                    Patient
                </label>
                <label class="flex items-center gap-2 text-sm">
                    <input type="checkbox" name="roles[]" value="caregiver" @checked(in_array('caregiver', $selectedRoles, true))>
                    Caregiver
                </label>
                @if ($profile->profile_completion_status === 'complete')
                    <p class="text-xs text-slate-600">Initial role selections cannot be changed after completion.</p>
                @endif
            </fieldset>

            <button class="rounded-md bg-indigo-700 px-4 py-2 text-white">Save profile</button>
        </form>

        <section class="space-y-4 rounded-lg border border-slate-200 bg-white p-5">
            <div>
                <h2 class="text-lg font-semibold">Phone numbers</h2>
                <p class="text-sm text-slate-600">Phone numbers are optional. Duplicate numbers on this profile are not allowed.</p>
            </div>

            @forelse ($profile->phoneNumbers as $phone)
                <div class="space-y-2 border-t border-slate-100 pt-3">
                    <form method="POST" action="{{ route('usermanagement.profile.phones.update', ['phoneNumber' => $phone->id]) }}" class="flex gap-2">
                        @csrf
                        @method('PUT')
                        <label class="sr-only" for="phone-{{ $phone->id }}">Phone number</label>
                        <input id="phone-{{ $phone->id }}" name="phone_number" value="{{ $phone->phone_number }}" maxlength="32" class="min-w-0 flex-1 rounded-md border border-slate-300 px-3 py-2">
                        <button class="rounded-md border border-slate-300 px-3 py-2">Update</button>
                    </form>
                    <form method="POST" action="{{ route('usermanagement.profile.phones.destroy', ['phoneNumber' => $phone->id]) }}">
                        @csrf
                        @method('DELETE')
                        <button class="text-sm text-red-700">Remove phone number</button>
                    </form>
                </div>
            @empty
                <p class="text-sm text-slate-600">No phone numbers have been added.</p>
            @endforelse

            <form method="POST" action="{{ route('usermanagement.profile.phones.store') }}" class="flex gap-2 border-t border-slate-100 pt-4">
                @csrf
                <label class="sr-only" for="new-phone-number">Add a phone number</label>
                <input id="new-phone-number" name="phone_number" maxlength="32" placeholder="Add a phone number" class="min-w-0 flex-1 rounded-md border border-slate-300 px-3 py-2" required>
                <button class="rounded-md bg-indigo-700 px-3 py-2 text-white">Add</button>
            </form>
        </section>

        @if (in_array('caregiver', $selectedRoles, true))
            <a class="inline-block text-indigo-700 underline" href="{{ route('usermanagement.caregiver-profile.show') }}">View or create your Caregiver Profile</a>
        @endif

        <form method="POST" action="{{ route('identity.logout') }}">
            @csrf
            <button class="rounded-md border border-slate-300 px-4 py-2">Sign out</button>
        </form>
    </div>
</x-shared::layouts.guest>
