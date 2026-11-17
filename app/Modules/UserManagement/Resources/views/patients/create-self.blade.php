<x-shared::layouts.guest title="Create Patient Profile">
    <div class="mx-auto max-w-xl space-y-5 rounded-lg border border-slate-200 bg-white p-6">
        <h1 class="text-2xl font-semibold">Create your Patient Profile</h1>
        <p class="text-sm text-slate-600">This is an explicit request. Your existing personal information will be used.</p>
        @if ($errors->any())
            <x-shared::components.alert type="error">{{ $errors->first() }}</x-shared::components.alert>
        @endif
        <form method="POST" action="{{ route('usermanagement.patients.store-self') }}">
            @csrf
            <button class="rounded-md bg-indigo-700 px-4 py-2 text-white">Create Patient Profile</button>
        </form>
    </div>
</x-shared::layouts.guest>
