<x-shared::layouts.guest title="Caregiver Profile">
    <div class="mx-auto max-w-2xl space-y-6">
        <header>
            <h1 class="text-2xl font-semibold">Caregiver Profile</h1>
            <p class="mt-2 text-sm text-slate-600">This profile does not create a relationship with a patient or grant access to patient information.</p>
        </header>

        @if (session('status'))
            <x-shared::components.alert type="success">{{ session('status') }}</x-shared::components.alert>
        @endif
        @if ($errors->any())
            <x-shared::components.alert type="error">{{ $errors->first() }}</x-shared::components.alert>
        @endif

        @if ($caregiverProfile)
            <section class="rounded-lg border border-slate-200 bg-white p-5">
                <h2 class="font-medium">Your Caregiver Profile is set up</h2>
                <p class="mt-2 text-sm text-slate-600">Created {{ $caregiverProfile->created_at?->toDateString() }}.</p>
                <a class="mt-3 inline-block text-indigo-700 underline" href="{{ route('care-network.invitations.incoming') }}">عرض دعوات الرعاية الواردة</a>
                <a class="mt-3 inline-block text-indigo-700 underline" href="{{ route('care-network.requests.create') }}">طلب الارتباط بمريض</a>
                <a class="mt-3 inline-block text-indigo-700 underline" href="{{ route('care-network.relationships.index') }}">علاقات الرعاية</a>
            </section>
        @elseif ($canCreate)
            <section class="rounded-lg border border-slate-200 bg-white p-5">
                <p class="text-sm text-slate-700">Create your Caregiver Profile when you are ready. This action does not create a Patient Profile.</p>
                <form method="POST" action="{{ route('usermanagement.caregiver-profile.store') }}" class="mt-4">
                    @csrf
                    <button class="rounded-md bg-indigo-700 px-4 py-2 text-white">Create Caregiver Profile</button>
                </form>
            </section>
        @else
            <section class="rounded-lg border border-slate-200 bg-white p-5">
                <p class="text-sm text-slate-700">A Caregiver Profile is available only to users who selected Caregiver during initial profile completion.</p>
            </section>
        @endif
    </div>
</x-shared::layouts.guest>
