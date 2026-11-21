<x-shared::layouts.guest :title="__('medication-management::medications.changes')">
    <main class="space-y-5">
        <a class="text-indigo-700 underline" href="{{ route('medication-management.show', [$patientProfile, $medication]) }}">{{ __('medication-management::medications.back') }}</a>
        <h1 class="text-2xl font-semibold">{{ __('medication-management::medications.changes') }}</h1>
        <ol class="space-y-3">
            @forelse ($changes as $change)
                <li class="rounded-lg border border-slate-200 bg-white p-4">
                    <p class="font-medium">{{ $change->change_type }} · {{ $change->created_at }} · {{ __('medication-management::medications.created_by') }} {{ $change->actor_user_id }}</p>
                    @if ($change->reason)<p>{{ __('medication-management::medications.reason') }}: {{ $change->reason }}</p>@endif
                    <div class="mt-2 grid gap-3 md:grid-cols-2"><div><h2 class="font-medium">{{ __('medication-management::medications.previous') }}</h2><pre class="overflow-auto rounded bg-slate-50 p-3 text-xs">{{ json_encode($change->previous_values, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) }}</pre></div><div><h2 class="font-medium">{{ __('medication-management::medications.updated') }}</h2><pre class="overflow-auto rounded bg-slate-50 p-3 text-xs">{{ json_encode($change->new_values, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) }}</pre></div></div>
                </li>
            @empty
                <li class="rounded-lg border bg-white p-4">{{ __('medication-management::medications.no_records') }}</li>
            @endforelse
        </ol>
        {{ $changes->links() }}
    </main>
</x-shared::layouts.guest>
