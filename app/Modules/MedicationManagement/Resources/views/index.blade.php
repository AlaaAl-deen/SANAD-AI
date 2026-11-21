<x-shared::layouts.guest :title="__('medication-management::medications.title')">
    <main class="space-y-6">
        <header class="flex flex-wrap items-center justify-between gap-3">
            <div><h1 class="text-2xl font-semibold">{{ $history ? __('medication-management::medications.previous') : __('medication-management::medications.current') }}</h1><p class="text-sm text-slate-600">{{ __('medication-management::medications.record_notice') }}</p></div>
            <nav class="flex gap-3">
                <a class="text-indigo-700 underline" href="{{ route('medication-management.index', ['patientProfile' => $patientProfile]) }}">{{ __('medication-management::medications.current') }}</a>
                <a class="text-indigo-700 underline" href="{{ route('medication-management.index', ['patientProfile' => $patientProfile, 'history' => 1]) }}">{{ __('medication-management::medications.previous') }}</a>
                @if ($canManage && ! $history)<a class="rounded-md bg-indigo-700 px-3 py-2 text-white" href="{{ route('medication-management.create', $patientProfile) }}">{{ __('medication-management::medications.add') }}</a>@endif
            </nav>
        </header>

        @if (session('status'))<x-shared::components.alert type="success">{{ session('status') }}</x-shared::components.alert>@endif
        <section class="space-y-3">
            @forelse ($medications as $medication)
                <article class="rounded-lg border border-slate-200 bg-white p-4 shadow-sm">
                    <div class="flex flex-wrap items-start justify-between gap-3">
                        <div class="space-y-1">
                            <h2 class="text-lg font-semibold"><a class="text-indigo-700 underline" href="{{ route('medication-management.show', [$patientProfile, $medication->id]) }}">{{ $medication->medication_name }}</a></h2>
                            <p>{{ $medication->strength ?: '—' }} · {{ $medication->dosage_value }} {{ $medication->dosage_unit }} · {{ __('medication-management::medications.route_options.'.$medication->route) }}</p>
                            <p class="text-sm text-slate-600">{{ __('medication-management::medications.frequency_options.'.$medication->schedule->frequency_type) }} · {{ implode(', ', $medication->schedule->scheduled_times) }} · {{ $medication->schedule->timezone }}</p>
                            <p class="text-sm text-slate-600">{{ $medication->start_date->toDateString() }} – {{ $medication->end_date?->toDateString() ?? '—' }} · {{ __('medication-management::medications.status_options.'.$medication->status) }}</p>
                            <p class="text-sm text-slate-600">{{ __('medication-management::medications.prescription_source') }}: {{ __('medication-management::medications.source_options.'.$medication->prescription_source) }} {{ $medication->prescription_source_details }}</p>
                        </div>
                        @if ($canManage)<a class="text-indigo-700 underline" href="{{ route('medication-management.history', [$patientProfile, $medication->id]) }}">{{ __('medication-management::medications.changes') }}</a>@endif
                    </div>
                </article>
            @empty
                <p class="rounded-lg border border-slate-200 bg-white p-5 text-slate-600">{{ __('medication-management::medications.no_records') }}</p>
            @endforelse
        </section>
        {{ $medications->links() }}
    </main>
</x-shared::layouts.guest>
