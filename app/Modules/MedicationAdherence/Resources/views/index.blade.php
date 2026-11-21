<x-app-layout>
    <x-slot name="header"><h1 class="text-xl font-semibold">Medication adherence</h1></x-slot>
    <div class="mx-auto max-w-4xl space-y-4 p-6">
        @foreach ($doses as $dose)
            <section class="rounded border bg-white p-4">
                <p class="font-semibold">{{ $dose->medication_name_snapshot ?? 'Medication details unavailable for this historical dose' }}</p>
                @if ($dose->medication_strength_snapshot)<p>{{ $dose->medication_strength_snapshot }}</p>@endif
                @if ($dose->dosage_value_snapshot !== null || $dose->dosage_unit_snapshot)<p>Dose: {{ $dose->dosage_value_snapshot ?? '—' }} {{ $dose->dosage_unit_snapshot }}</p>@endif
                @if ($dose->route_snapshot)<p>Route: {{ $dose->route_snapshot }}</p>@endif
                <p class="font-medium">{{ $dose->scheduled_at->setTimezone($dose->timezone)->format('Y-m-d H:i') }} {{ $dose->timezone }}</p>
                <p>Status: {{ str_replace('_', ' ', strtolower($dose->status)) }}</p>
                @if (in_array($dose->status, ['SCHEDULED', 'DUE', 'MISSED'], true))
                    <form method="post" action="{{ route('medication-adherence.doses.action', [$patientProfile, $dose->id]) }}" class="mt-3 flex gap-2">
                        @csrf
                        <button class="rounded bg-emerald-700 px-3 py-2 text-white" name="action" value="TAKEN">Taken</button>
                        @if ($dose->status !== 'MISSED')<button class="rounded bg-slate-700 px-3 py-2 text-white" name="action" value="SKIPPED">Skipped</button>@endif
                        <input name="reason" maxlength="500" placeholder="Optional reason" class="rounded border px-2">
                    </form>
                @endif
                <ol class="mt-3 list-inside list-disc text-sm">@foreach ($dose->events as $event)<li>{{ $event->event_type }} · {{ $event->recorded_at->setTimezone($dose->timezone)->format('Y-m-d H:i') }} {{ $dose->timezone }}</li>@endforeach</ol>
            </section>
        @endforeach
        {{ $doses->links() }}
    </div>
</x-app-layout>
