<x-layouts.dashboard title="تفاصيل الدواء" description="بيانات الوصفة والجدول المسجلان لهذا الملف." breadcrumb="مساحة المريض / إدارة الأدوية / التفاصيل">
    <x-slot:actions>
        <a class="button button-secondary" href="{{ route('medication-management.index', $patientProfile) }}">العودة إلى الأدوية</a>
    </x-slot:actions>

    <section class="medication-management medication-management-details" aria-labelledby="medication-details-title">
        @if (session('status'))
            <p class="medication-management-status" role="status">{{ session('status') }}</p>
        @endif

        <article class="medication-management-detail-card">
            <header class="medication-management-detail-heading">
                <div><p>وصفة دوائية مسجلة</p><h2 id="medication-details-title">{{ $record->medication_name }}</h2></div>
                <span class="medication-management-status-badge medication-management-status-badge--{{ strtolower($record->status) }}">{{ trans('medication-management::medications.status_options.'.$record->status, [], 'ar') !== 'medication-management::medications.status_options.'.$record->status ? trans('medication-management::medications.status_options.'.$record->status, [], 'ar') : trans('medication-management::medications.unknown_value', [], 'ar') }}</span>
            </header>
            <dl class="medication-management-detail-list">
                <div><dt>التركيز</dt><dd>{{ $record->strength ?: '—' }}</dd></div>
                <div><dt>الجرعة الموصوفة</dt><dd><bdi>{{ $record->dosage_value }} {{ $record->dosage_unit }}</bdi></dd></div>
                <div><dt>طريقة الإعطاء</dt><dd>{{ trans('medication-management::medications.route_options.'.$record->route, [], 'ar') }}</dd></div>
                <div><dt>فترة العلاج</dt><dd><bdi>{{ $record->start_date->toDateString() }}</bdi> — <bdi>{{ $record->end_date?->toDateString() ?? '—' }}</bdi></dd></div>
                <div><dt>مصدر الوصفة</dt><dd>{{ trans('medication-management::medications.source_options.'.$record->prescription_source, [], 'ar') }}@if ($record->prescription_source_details) · {{ $record->prescription_source_details }}@endif</dd></div>
                <div><dt>وقت التسجيل</dt><dd><bdi>{{ $record->created_at }}</bdi></dd></div>
                <div class="medication-management-detail-list-wide"><dt>تعليمات الوصفة</dt><dd class="medication-management-preserve-text">{{ $record->instructions ?: '—' }}</dd></div>
            </dl>
        </article>

        <article class="medication-management-detail-card">
            <h2>الجدول الموصوف</h2>
            <dl class="medication-management-detail-list">
                <div><dt>تكرار الجدول</dt><dd>{{ trans('medication-management::medications.frequency_options.'.$record->schedule->frequency_type, [], 'ar') }}</dd></div>
                @if ($record->schedule->frequency_interval)<div><dt>الفاصل بالساعات</dt><dd><bdi>{{ $record->schedule->frequency_interval }}</bdi></dd></div>@endif
                <div><dt>الأوقات المحددة</dt><dd><bdi>{{ implode('، ', $record->schedule->scheduled_times) }}</bdi></dd></div>
                <div><dt>المنطقة الزمنية</dt><dd>{{ trans('medication-management::medications.timezone_options.'.$record->schedule->timezone, [], 'ar') }} <bdi>({{ $record->schedule->timezone }})</bdi></dd></div>
                @if ($record->schedule->scheduled_days)<div><dt>الأيام المحددة</dt><dd>{{ collect($record->schedule->scheduled_days)->map(fn ($day) => trans('medication-management::medications.weekday_options.'.$day, [], 'ar'))->implode('، ') }}</dd></div>@endif
                <div><dt>مدة سريان الجدول</dt><dd><bdi>{{ $record->schedule->effective_start_date->toDateString() }}</bdi> — <bdi>{{ $record->schedule->effective_end_date?->toDateString() ?? '—' }}</bdi></dd></div>
            </dl>
        </article>

        @if ($canManage)
            <section class="medication-management-detail-actions" aria-label="إجراءات إدارة الدواء">
                <a class="button button-secondary" href="{{ route('medication-management.history', [$patientProfile, $record->id]) }}">سجل التغييرات</a>
                @if (in_array($record->status, ['ACTIVE', 'ON_HOLD'], true))
                    <a class="button button-secondary" href="{{ route('medication-management.edit', [$patientProfile, $record->id]) }}">تعديل بيانات الدواء</a>
                    @foreach (['complete' => 'COMPLETED', 'discontinue' => 'DISCONTINUED', 'hold' => 'ON_HOLD', 'resume' => 'ACTIVE'] as $action => $target)
                        @if (($action === 'resume' && $record->status === 'ON_HOLD') || ($action !== 'resume' && $record->status === 'ACTIVE'))
                            <form method="POST" action="{{ route('medication-management.'.$action, [$patientProfile, $record->id]) }}">@csrf<button class="button button-plain" type="submit">{{ trans('medication-management::medications.lifecycle_actions.'.$action, [], 'ar') }}</button></form>
                        @endif
                    @endforeach
                @endif
            </section>
        @endif
    </section>
</x-layouts.dashboard>
