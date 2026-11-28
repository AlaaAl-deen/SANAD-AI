<x-layouts.dashboard title="الالتزام الدوائي" description="مواعيد الجرعات المسجلة وإجراءات توثيقها لهذا الملف." breadcrumb="مساحة المريض / الالتزام الدوائي">
    <x-slot:actions>
        <a class="button button-secondary" href="{{ route('patient-workspace.show', ['patientProfile' => $patientProfile]) }}">العودة إلى مساحة المريض</a>
    </x-slot:actions>

    <section class="medication-adherence" aria-labelledby="adherence-title">
        <header class="medication-adherence-header"><div><p class="medication-adherence-eyebrow">متابعة الجرعات لهذا الملف</p><h2 id="adherence-title">الجرعات حسب الموعد</h2><p>راجع حالة كل جرعة، ثم اختر الإجراء المتاح عند الحاجة.</p></div></header>
        @if (session('status'))<p class="medication-adherence-feedback" role="status">{{ session('status') === 'Action recorded.' ? 'تم تسجيل الإجراء.' : session('status') }}</p>@endif
        @if ($errors->any())<div class="medication-adherence-error" role="alert"><strong>تعذر تسجيل الإجراء.</strong><p>راجع البيانات وحاول مرة أخرى.</p></div>@endif

        <section class="medication-adherence-overview" aria-label="ملخص الجرعات حسب الموعد">
            <article class="medication-adherence-overview-card"><span>جرعات اليوم</span><strong>{{ $sections['today']->total() }}</strong><small>ضمن مواعيد اليوم لهذا الملف</small></article>
            <article class="medication-adherence-overview-card"><span>الجرعات القادمة</span><strong>{{ $sections['upcoming']->total() }}</strong><small>مجدولة للأيام القادمة</small></article>
            <article class="medication-adherence-overview-card"><span>السجل السابق</span><strong>{{ $sections['history']->total() }}</strong><small>جرعات مرّ موعدها المحدد</small></article>
        </section>

        @foreach ([
            'today' => ['title' => 'جرعات اليوم', 'description' => 'الجرعات المتبقية من اليوم حسب وقت الجدول.', 'empty' => 'لا توجد جرعات مستحقة أو قادمة اليوم.', 'actions' => true],
            'upcoming' => ['title' => 'الجرعات القادمة', 'description' => 'الجرعات المجدولة للأيام القادمة.', 'empty' => 'لا توجد جرعات مجدولة للأيام القادمة.', 'actions' => false],
            'history' => ['title' => 'السجل السابق', 'description' => 'الجرعات التي مر وقتها المجدول والإجراءات المسجلة عليها.', 'empty' => 'لا توجد جرعات سابقة حتى الآن.', 'actions' => true],
        ] as $section => $copy)
            @php($doses = $sections[$section])
            <section class="medication-adherence-section medication-adherence-section--{{ $section }}" aria-labelledby="adherence-{{ $section }}-title">
                <header class="medication-adherence-section-heading"><div><h3 id="adherence-{{ $section }}-title">{{ $copy['title'] }}</h3><p>{{ $copy['description'] }}</p></div><span class="medication-adherence-section-count"><bdi>{{ $doses->total() }}</bdi> جرعة</span></header>
                @if ($doses->isEmpty())
                    <div class="medication-adherence-empty" role="status"><span class="medication-adherence-empty-icon" aria-hidden="true">✓</span><div><h4>لا توجد جرعات في هذا القسم</h4><p>{{ $copy['empty'] }}</p></div></div>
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
