<x-layouts.dashboard title="علاقات الرعاية" description="تظهر العلاقات الحالية وسجلها. إنهاء العلاقة فوري ويلغي صلاحيات مقدم الرعاية المرتبطة بها." breadcrumb="شبكة الرعاية الأسرية">
    <section class="care-network" aria-label="علاقات الرعاية">
        @if (session('status'))<div class="care-network-alert care-network-alert--success" role="status">{{ session('status') }}</div>@endif
        @if ($errors->any())<div class="care-network-alert care-network-alert--error" role="alert">{{ $errors->first() }}</div>@endif
        @php($activeRelationships = collect($relationships)->filter(fn ($row) => $row['relationship']->status === $activeStatus))
        @php($terminatedRelationships = collect($relationships)->reject(fn ($row) => $row['relationship']->status === $activeStatus))
        @if ($relationships !== [])
            @if ($activeRelationships->isNotEmpty())
                <section class="care-network-relationship-group" aria-labelledby="care-network-active-relationships"><header><h2 id="care-network-active-relationships">العلاقات النشطة</h2><p>تتطلب البيانات الصحية صلاحيات محددة لكل علاقة.</p></header><div class="care-network-list">@foreach ($activeRelationships as $row)
                    @php($relationship = $row['relationship'])
                    <article class="care-network-card"><header class="care-network-card-header"><div><p class="care-network-card-kicker">المريض: {{ $row['patient_name'] }}</p><h3>مقدم الرعاية: {{ $row['caregiver_name'] }}</h3></div><span class="care-network-status care-network-status--active">الحالة: نشطة</span></header><dl class="care-network-details"><div><dt>بدأت</dt><dd>{{ $relationship->activated_at?->timezone(config('app.timezone', 'UTC'))->format('Y-m-d H:i') }}</dd></div></dl><p class="care-network-action-note" id="care-network-termination-note-{{ $relationship->id }}">إنهاء العلاقة يلغي وصول مقدم الرعاية المرتبط بهذه العلاقة فورًا. لا يؤثر ذلك تلقائيًا في الدعوات أو الطلبات المعلقة.</p><details class="care-network-permission-panel"><summary>إدارة الصلاحيات <span aria-hidden="true">⚙</span></summary><div class="care-network-permission-panel-body"><h4>إدارة صلاحيات مقدم الرعاية</h4><p>المريض: {{ $row['patient_name'] }} · مقدم الرعاية: {{ $row['caregiver_name'] }}</p><p class="care-network-permission-unavailable" role="status">عرض الصلاحيات وتعديلها غير متاحين حاليًا لهذا الإصدار.</p><fieldset disabled><legend>القياسات والبيانات الصحية</legend><label><input type="checkbox"> تسجيل القياسات الصحية</label><label><input type="checkbox"> عرض البيانات الصحية</label></fieldset><fieldset disabled><legend>إدارة العلاج والأدوية</legend><label><input type="checkbox"> إدارة سجلات الالتزام بالأدوية</label><label><input type="checkbox"> إدارة الأدوية ضمن الصلاحيات المعتمدة</label></fieldset><button type="button" disabled>حفظ التغييرات</button></div></details><form method="POST" action="{{ route('care-network.relationships.terminate', ['relationship' => $relationship->id]) }}" onsubmit="return confirm('هل تريد إنهاء علاقة الرعاية الآن؟ سيُلغى وصول مقدم الرعاية المرتبط بهذه العلاقة فورًا.');">@csrf<button class="care-network-danger-button" type="submit" aria-describedby="care-network-termination-note-{{ $relationship->id }}">إنهاء علاقة الرعاية</button></form></article>
                @endforeach</div></section>
            @endif
            @if ($terminatedRelationships->isNotEmpty())
                <section class="care-network-relationship-group" aria-labelledby="care-network-terminated-relationships"><header><h2 id="care-network-terminated-relationships">سجل العلاقات السابقة</h2><p>هذه العلاقات محفوظة للسجل ولا تمنح صلاحيات حالية.</p></header><div class="care-network-list">@foreach ($terminatedRelationships as $row)
                    @php($relationship = $row['relationship'])
                    <article class="care-network-card care-network-card--historical"><header class="care-network-card-header"><div><p class="care-network-card-kicker">المريض: {{ $row['patient_name'] }}</p><h3>مقدم الرعاية: {{ $row['caregiver_name'] }}</h3></div><span class="care-network-status care-network-status--terminated">الحالة: منتهية</span></header><dl class="care-network-details"><div><dt>بدأت</dt><dd>{{ $relationship->activated_at?->timezone(config('app.timezone', 'UTC'))->format('Y-m-d H:i') }}</dd></div><div><dt>انتهت</dt><dd>{{ $relationship->terminated_at?->timezone(config('app.timezone', 'UTC'))->format('Y-m-d H:i') }}</dd></div></dl></article>
                @endforeach</div></section>
            @endif
        @else
            <div class="care-network-empty" role="status"><span aria-hidden="true">⌘</span><div><h2>لا توجد علاقات رعاية</h2><p>ستظهر العلاقات النشطة وسجل العلاقات السابقة هنا.</p></div></div>
        @endif
    </section>
</x-layouts.dashboard>
