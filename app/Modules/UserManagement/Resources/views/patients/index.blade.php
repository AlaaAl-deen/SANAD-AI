<x-shared::layouts.guest title="My Patient Profiles">
    <div class="space-y-6">
        <header class="flex items-center justify-between gap-4">
            <h1 class="text-2xl font-semibold">My Patient Profiles</h1>
            <nav class="flex gap-3 text-sm">
                <a class="text-indigo-700 underline" href="{{ route('usermanagement.patients.create-self') }}">Create my Patient Profile</a>
                <a class="text-indigo-700 underline" href="{{ route('usermanagement.patients.create-other') }}">Create for another person</a>
            </nav>
        </header>

        @if (session('status'))
            <x-shared::components.alert type="success">{{ session('status') }}</x-shared::components.alert>
        @endif

        <form method="GET" action="{{ route('usermanagement.patients.index') }}" class="flex gap-2">
            <label class="sr-only" for="patient-search">Search by name or patient number</label>
            <input id="patient-search" name="q" value="{{ request('q') }}" placeholder="Name or patient number" class="min-w-0 flex-1 rounded-md border border-slate-300 px-3 py-2">
            <button class="rounded-md border border-slate-300 px-3 py-2">Search</button>
        </form>

        <div class="overflow-x-auto rounded-lg border border-slate-200 bg-white">
            <table class="w-full text-left text-sm">
                <thead class="bg-slate-50"><tr><th class="p-3">Patient number</th><th class="p-3">Full name</th><th class="p-3">Date of birth</th><th class="p-3">Gender</th><th class="p-3">Created</th><th class="p-3"></th></tr></thead>
                <tbody>
                    @forelse ($patients as $patient)
                        <tr class="border-t border-slate-100">
                            <td class="p-3">{{ $patient->patient_number }}</td>
                            <td class="p-3">{{ $patient->personalProfile->full_name }}</td>
                            <td class="p-3">{{ $patient->personalProfile->date_of_birth?->toDateString() }}</td>
                            <td class="p-3">{{ $patient->personalProfile->gender }}</td>
                            <td class="p-3">{{ $patient->created_at?->toDateString() }}</td>
                            <td class="p-3"><a class="text-indigo-700 underline" href="{{ route('usermanagement.patients.show', ['patientProfile' => $patient->id]) }}">View</a></td>
                        </tr>
                    @empty
                        <tr><td colspan="6" class="p-4 text-slate-600">No Patient Profiles found.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        {{ $patients->links() }}
    </div>
</x-shared::layouts.guest>
