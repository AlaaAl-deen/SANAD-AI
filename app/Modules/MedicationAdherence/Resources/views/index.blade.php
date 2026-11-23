<x-layouts.dashboard title="الالتزام الدوائي" description="مواعيد الجرعات المسجلة وإجراءات توثيقها لهذا الملف." breadcrumb="مساحة المريض / الالتزام الدوائي">
    <section class="medication-adherence" aria-labelledby="adherence-title">
        <header class="medication-adherence-header"><div><p class="medication-adherence-eyebrow">متابعة الجرعات</p><h2 id="adherence-title">الالتزام الدوائي</h2><p>راجع مواعيد الجرعات وسجل الإجراء بعد تأكيده.</p></div></header>
        @if (session('status'))<p class="medication-adherence-feedback" role="status">{{ session('status') === 'Action recorded.' ? 'تم تسجيل الإجراء.' : session('status') }}</p>@endif

        @foreach ([
            'today' => ['title' => 'جرعات اليوم', 'description' => 'الجرعات المتبقية من اليوم حسب وقت الجدول.', 'empty' => 'لا توجد جرعات مستحقة أو قادمة اليوم.', 'actions' => true],
            'upcoming' => ['title' => 'الجرعات القادمة', 'description' => 'الجرعات المجدولة للأيام القادمة.', 'empty' => 'لا توجد جرعات مجدولة للأيام القادمة.', 'actions' => false],
            'history' => ['title' => 'السجل السابق', 'description' => 'الجرعات التي مر وقتها المجدول والإجراءات المسجلة عليها.', 'empty' => 'لا توجد جرعات سابقة حتى الآن.', 'actions' => true],
        ] as $section => $copy)
            @php($doses = $sections[$section])
            <section class="medication-adherence-section" aria-labelledby="adherence-{{ $section }}-title">
                <header><h3 id="adherence-{{ $section }}-title">{{ $copy['title'] }}</h3><p>{{ $copy['description'] }}</p></header>
                @if ($doses->isEmpty())
                    <div class="medication-adherence-empty"><p>{{ $copy['empty'] }}</p></div>
                @else
                    <div class="medication-adherence-list">
                        @foreach ($doses as $dose)
                            @include('medication-adherence::partials.dose-card', ['dose' => $dose, 'patientProfile' => $patientProfile, 'allowActions' => $copy['actions']])
                        @endforeach
                    </div>
                    <nav class="medication-adherence-pagination" aria-label="التنقل بين صفحات {{ $copy['title'] }}">{{ $doses->appends(request()->except($section.'_page'))->links() }}</nav>
                @endif
            </section>
        @endforeach
    </section>
</x-layouts.dashboard>
