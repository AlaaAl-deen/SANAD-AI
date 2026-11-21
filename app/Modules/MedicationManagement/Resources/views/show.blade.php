<x-shared::layouts.guest :title="$record->medication_name">
    <main class="mx-auto max-w-4xl space-y-6">
        <a class="text-indigo-700 underline" href="{{ route('medication-management.index', $patientProfile) }}">{{ __('medication-management::medications.back') }}</a>
        @if (session('status'))<x-shared::components.alert type="success">{{ session('status') }}</x-shared::components.alert>@endif
        <section class="rounded-lg border border-slate-200 bg-white p-5">
            <header class="flex flex-wrap items-center justify-between gap-3"><h1 class="text-2xl font-semibold">{{ $record->medication_name }}</h1><span>{{ __('medication-management::medications.status_options.'.$record->status) }}</span></header>
            <dl class="mt-4 grid gap-3 sm:grid-cols-2">
                <div><dt class="font-medium">{{ __('medication-management::medications.strength') }}</dt><dd>{{ $record->strength ?: '—' }}</dd></div>
                <div><dt class="font-medium">{{ __('medication-management::medications.dosage_value') }}</dt><dd>{{ $record->dosage_value }} {{ $record->dosage_unit }}</dd></div>
                <div><dt class="font-medium">{{ __('medication-management::medications.route') }}</dt><dd>{{ __('medication-management::medications.route_options.'.$record->route) }}</dd></div>
                <div><dt class="font-medium">{{ __('medication-management::medications.start_date') }}</dt><dd>{{ $record->start_date->toDateString() }} – {{ $record->end_date?->toDateString() ?? '—' }}</dd></div>
                <div><dt class="font-medium">{{ __('medication-management::medications.prescription_source') }}</dt><dd>{{ __('medication-management::medications.source_options.'.$record->prescription_source) }} {{ $record->prescription_source_details }}</dd></div>
                <div><dt class="font-medium">{{ __('medication-management::medications.created_by') }}</dt><dd>{{ $record->created_by }} · {{ $record->created_at }}</dd></div>
                <div class="sm:col-span-2"><dt class="font-medium">{{ __('medication-management::medications.instructions') }}</dt><dd class="whitespace-pre-wrap">{{ $record->instructions ?: '—' }}</dd></div>
            </dl>
        </section>

        <section class="rounded-lg border border-slate-200 bg-white p-5">
            <h2 class="text-xl font-semibold">{{ __('medication-management::medications.schedule') }}</h2>
            <p>{{ __('medication-management::medications.frequency_options.'.$record->schedule->frequency_type) }} @if($record->schedule->frequency_interval) · {{ $record->schedule->frequency_interval }} hours @endif</p>
            <p>{{ implode(', ', $record->schedule->scheduled_times) }} · {{ $record->schedule->timezone }}</p>
            @if ($record->schedule->scheduled_days)<p>{{ implode(', ', $record->schedule->scheduled_days) }}</p>@endif
            <p>{{ $record->schedule->effective_start_date->toDateString() }} – {{ $record->schedule->effective_end_date?->toDateString() ?? '—' }}</p>
        </section>

        @if ($canManage)
            <section class="flex flex-wrap gap-3">
                <a class="rounded border border-indigo-700 px-3 py-2 text-indigo-700" href="{{ route('medication-management.history', [$patientProfile, $record->id]) }}">{{ __('medication-management::medications.changes') }}</a>
                @if (in_array($record->status, ['ACTIVE', 'ON_HOLD'], true))
                    <a class="rounded border border-slate-400 px-3 py-2" href="{{ route('medication-management.edit', [$patientProfile, $record->id]) }}">{{ __('medication-management::medications.edit') }}</a>
                    @foreach (['complete' => 'COMPLETED', 'discontinue' => 'DISCONTINUED', 'hold' => 'ON_HOLD', 'resume' => 'ACTIVE'] as $action => $target)
                        @if (($action === 'resume' && $record->status === 'ON_HOLD') || ($action !== 'resume' && $record->status === 'ACTIVE'))
                            <form method="POST" action="{{ route('medication-management.'.$action, [$patientProfile, $record->id]) }}">@csrf<button class="rounded border border-slate-400 px-3 py-2">{{ __('medication-management::medications.status_options.'.$target) }}</button></form>
                        @endif
                    @endforeach
                @endif
            </section>
        @endif
    </main>
</x-shared::layouts.guest>
