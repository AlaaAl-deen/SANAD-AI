@php($statusLabels = ['SCHEDULED' => 'مجدولة', 'DUE' => 'مستحقة', 'TAKEN' => 'تم تناولها', 'SKIPPED' => 'تم تجاوزها', 'MISSED' => 'فائتة', 'TAKEN_LATE' => 'تم تناولها متأخرًا'])
@php($routeLabels = ['oral' => 'عن طريق الفم', 'topical' => 'موضعي', 'injection' => 'عن طريق الحقن', 'inhalation' => 'عن طريق الاستنشاق', 'other' => 'أخرى'])
<article class="medication-adherence-card">
    <header class="medication-adherence-card-header">
        <div class="medication-adherence-card-identity">
            <p class="medication-adherence-kicker"><span>موعد الجرعة</span><time datetime="{{ $dose->scheduled_at->toIso8601String() }}">{{ $dose->scheduled_at->setTimezone($dose->timezone)->format('Y-m-d H:i') }}</time> <bdi>{{ $dose->timezone }}</bdi></p>
            <h4>{{ $dose->medication_name_snapshot ?? 'تفاصيل الدواء غير متاحة لهذه الجرعة السابقة' }}</h4>
        </div>
        <span class="medication-adherence-status medication-adherence-status--{{ strtolower($dose->status) }}"><span class="medication-adherence-status-mark" aria-hidden="true"></span>{{ $statusLabels[$dose->status] ?? 'غير محددة' }}</span>
    </header>
    <dl class="medication-adherence-details">
        @if ($dose->medication_strength_snapshot)<div><dt>التركيز</dt><dd>{{ $dose->medication_strength_snapshot }}</dd></div>@endif
        @if ($dose->dosage_value_snapshot !== null || $dose->dosage_unit_snapshot)<div><dt>الجرعة الموصوفة</dt><dd><bdi>{{ $dose->dosage_value_snapshot ?? '—' }} {{ $dose->dosage_unit_snapshot }}</bdi></dd></div>@endif
        @if ($dose->route_snapshot)<div><dt>طريقة الإعطاء</dt><dd>{{ $routeLabels[$dose->route_snapshot] ?? 'غير محددة' }}</dd></div>@endif
        @if ($dose->actual_intake_at)<div><dt>وقت تسجيل التناول</dt><dd><bdi>{{ $dose->actual_intake_at->setTimezone($dose->timezone)->format('Y-m-d H:i') }} {{ $dose->timezone }}</bdi></dd></div>@endif
    </dl>
    @if ($allowActions && in_array($dose->status, ['SCHEDULED', 'DUE', 'MISSED'], true))
        <form method="post" action="{{ route('medication-adherence.doses.action', [$patientProfile, $dose->id]) }}" class="medication-adherence-actions">@csrf<div class="medication-adherence-action-buttons"><p>الإجراء المتاح</p><div><button class="button button-primary" name="action" value="TAKEN">تسجيل تناول الجرعة</button>@if ($dose->status !== 'MISSED')<button class="button button-secondary" name="action" value="SKIPPED">تسجيل تجاوز الجرعة</button>@endif</div></div><label class="medication-adherence-reason"><span>سبب (اختياري)</span><input name="reason" maxlength="500" placeholder="أدخل السبب عند الحاجة"></label></form>
    @endif
    @if ($dose->events->isNotEmpty())<details class="medication-adherence-history"><summary>سجل أحداث الجرعة</summary><ol>@foreach ($dose->events as $event)<li>{{ ['TAKEN' => 'تم تناولها', 'TAKEN_LATE' => 'تم تناولها متأخرًا', 'SKIPPED' => 'تم تجاوزها', 'MISSED' => 'فائتة', 'DUE' => 'أصبحت مستحقة'][$event->event_type] ?? 'تحديث حالة الجرعة' }} · <bdi>{{ $event->recorded_at->setTimezone($dose->timezone)->format('Y-m-d H:i') }} {{ $dose->timezone }}</bdi></li>@endforeach</ol></details>@endif
</article>
