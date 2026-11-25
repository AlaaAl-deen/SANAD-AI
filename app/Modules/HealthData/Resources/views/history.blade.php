@php($isPressure = $type === 'blood-pressure')
<x-layouts.dashboard :title="$isPressure ? 'سجل ضغط الدم' : 'سجل سكر الدم'" description="عرض زمني للقراءات التي تم تسجيلها لهذا الملف." breadcrumb="القراءات الصحية / السجل">
    <a class="health-data-back-link" href="{{ route('health-data.index', $patientProfile) }}">← العودة إلى القراءات الصحية</a>
    <section class="health-data-history" aria-label="{{ $isPressure ? 'سجل ضغط الدم' : 'سجل سكر الدم' }}">
        @forelse ($readings as $item)<a class="health-data-history-card" href="{{ route('health-data.show', [$patientProfile, $type, $item->id]) }}"><span class="health-data-history-icon" aria-hidden="true">{{ $isPressure ? '↗' : '+' }}</span><div><h2>{{ $isPressure ? $item->systolic.' / '.$item->diastolic.' mmHg' : $item->value.' '.$item->unit }}</h2><p><time @if (($item->timestamp_status ?? null) === 'resolved') data-health-utc-timestamp data-utc-value="{{ $item->getRawOriginal('measured_at') }}" @endif>{{ $item->getRawOriginal('measured_at') }}</time>@if (! $isPressure) · {{ $item->context }}@endif</p>@if ($isPressure && $item->pulse !== null)<p>النبض {{ $item->pulse }}</p>@endif</div><span aria-hidden="true">‹</span></a>@empty<div class="health-data-empty health-data-empty--large"><span aria-hidden="true">○</span><p>لا توجد قراءات مسجلة في هذا السجل بعد.</p></div>@endforelse
    </section>
    <div class="health-data-pagination">{{ $readings->links() }}</div>
</x-layouts.dashboard>
