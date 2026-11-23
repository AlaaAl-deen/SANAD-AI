@php($changeLabels = ['created' => 'تم التسجيل', 'updated' => 'تم التحديث', 'schedule_updated' => 'تم تحديث الجدول', 'completed' => 'تم الإكمال', 'discontinued' => 'تم الإيقاف', 'on_hold' => 'تم التعليق', 'resumed' => 'تم الاستئناف'])

<x-layouts.dashboard title="سجل تغييرات الدواء" description="سجل محفوظ للتعديلات التي تمت على هذه الوصفة." breadcrumb="مساحة المريض / إدارة الأدوية / سجل التغييرات">
    <x-slot:actions><a class="button button-secondary" href="{{ route('medication-management.show', [$patientProfile, $medication]) }}">العودة إلى تفاصيل الدواء</a></x-slot:actions>
    <section class="medication-management medication-management-history" aria-label="سجل تغييرات الدواء">
        <ol class="medication-management-change-list">
            @forelse ($changes as $change)
                <li class="medication-management-change-card">
                    <header><div><h2>{{ $changeLabels[$change->change_type] ?? $change->change_type }}</h2><p>وقت التغيير: <bdi>{{ $change->created_at }}</bdi></p></div><span>سجله المستخدم <bdi>{{ $change->actor_user_id }}</bdi></span></header>
                    @if ($change->reason)<p class="medication-management-change-reason">سبب التغيير: {{ $change->reason }}</p>@endif
                    <div class="medication-management-change-values"><section><h3>القيم السابقة</h3><pre>{{ json_encode($change->previous_values, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) }}</pre></section><section><h3>القيم بعد التعديل</h3><pre>{{ json_encode($change->new_values, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) }}</pre></section></div>
                </li>
            @empty
                <li class="medication-management-empty"><span aria-hidden="true">◈</span><div><h2>لا توجد تغييرات مسجلة</h2><p>سيظهر سجل التعديلات لهذا الدواء هنا عند توفره.</p></div></li>
            @endforelse
        </ol>
        <div class="medication-management-pagination">{{ $changes->links() }}</div>
    </section>
</x-layouts.dashboard>
