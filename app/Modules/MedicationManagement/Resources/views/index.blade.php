<x-layouts.dashboard
    title="إدارة الأدوية"
    description="عرض الوصفات الدوائية المسجلة لهذا الملف ومتابعة خططها المعتمدة."
    breadcrumb="مساحة المريض / إدارة الأدوية"
>
    @if ($canManage && ! $history)
        <x-slot:actions>
            <a class="button button-primary" href="{{ route('medication-management.create', $patientProfile) }}">تسجيل وصفة دوائية</a>
        </x-slot:actions>
    @endif

    <section class="medication-management" aria-labelledby="medication-management-tabs-title">
        @if (session('status'))
            <p class="medication-management-status" role="status">{{ session('status') }}</p>
        @endif

        <p class="medication-management-notice">سجّل وصفة دوائية موجودة فقط. لا يصف النظام الأدوية ولا يوصي بالجرعات.</p>

        <nav class="medication-management-tabs" aria-labelledby="medication-management-tabs-title">
            <h2 id="medication-management-tabs-title" class="sr-only">عرض سجلات الأدوية</h2>
            <a href="{{ route('medication-management.index', ['patientProfile' => $patientProfile]) }}" @if (! $history) aria-current="page" @endif>الأدوية الحالية</a>
            <a href="{{ route('medication-management.index', ['patientProfile' => $patientProfile, 'history' => 1]) }}" @if ($history) aria-current="page" @endif>الأدوية السابقة</a>
        </nav>

        <section class="medication-management-list" aria-label="{{ $history ? 'الأدوية السابقة' : 'الأدوية الحالية' }}">
            @forelse ($medications as $medication)
                <article class="medication-management-card">
                    <div class="medication-management-card-header">
                        <div>
                            <p class="medication-management-card-kicker">{{ $history ? 'سجل علاجي سابق' : 'وصفة مسجلة' }}</p>
                            <h2><a href="{{ route('medication-management.show', [$patientProfile, $medication->id]) }}">{{ $medication->medication_name }}</a></h2>
                        </div>
                        <span class="medication-management-status-badge medication-management-status-badge--{{ strtolower($medication->status) }}">{{ __('medication-management::medications.status_options.'.$medication->status) }}</span>
                    </div>

                    <dl class="medication-management-card-details">
                        <div><dt>الجرعة الموصوفة</dt><dd><bdi>{{ $medication->dosage_value }} {{ $medication->dosage_unit }}</bdi>@if ($medication->strength) · {{ $medication->strength }}@endif</dd></div>
                        <div><dt>طريقة الإعطاء</dt><dd>{{ __('medication-management::medications.route_options.'.$medication->route) }}</dd></div>
                        <div><dt>الجدول</dt><dd>{{ __('medication-management::medications.frequency_options.'.$medication->schedule->frequency_type) }} · <bdi>{{ implode('، ', $medication->schedule->scheduled_times) }}</bdi></dd></div>
                        <div><dt>فترة العلاج</dt><dd><bdi>{{ $medication->start_date->toDateString() }}</bdi> — <bdi>{{ $medication->end_date?->toDateString() ?? '—' }}</bdi></dd></div>
                    </dl>

                    <div class="medication-management-card-actions">
                        <a href="{{ route('medication-management.show', [$patientProfile, $medication->id]) }}">عرض التفاصيل <span aria-hidden="true">‹</span></a>
                        @if ($canManage)
                            <a href="{{ route('medication-management.history', [$patientProfile, $medication->id]) }}">سجل التغييرات</a>
                        @endif
                    </div>
                </article>
            @empty
                <div class="medication-management-empty">
                    <span aria-hidden="true">◈</span>
                    <div>
                        <h2>{{ $history ? 'لا توجد أدوية سابقة مسجلة' : 'لا توجد وصفات دوائية حالية' }}</h2>
                        <p>{{ $canManage && ! $history ? 'يمكنك تسجيل وصفة دوائية موجودة عند توفرها.' : 'ستظهر السجلات المتاحة لهذا الملف هنا.' }}</p>
                    </div>
                </div>
            @endforelse
        </section>

        <div class="medication-management-pagination">{{ $medications->links() }}</div>
    </section>
</x-layouts.dashboard>
