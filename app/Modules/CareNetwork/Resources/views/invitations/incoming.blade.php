<x-layouts.dashboard title="دعوات الرعاية الواردة" description="راجع الصلاحيات المطلوبة قبل اتخاذ القرار؛ الدعوة وحدها لا تتيح الاطلاع على البيانات الصحية." breadcrumb="شبكة الرعاية الأسرية">
    <section class="care-network" aria-label="قائمة دعوات الرعاية الواردة">
        @if (session('status'))<div class="care-network-alert care-network-alert--success" role="status">{{ session('status') }}</div>@endif
        @if ($errors->any())<div class="care-network-alert care-network-alert--error" role="alert">{{ $errors->first() }}</div>@endif
        <div class="care-network-list">
            @forelse ($items as $row)
                @php($invitation = $row['invitation'])
                <article class="care-network-card">
                    <header class="care-network-card-header"><div><p class="care-network-card-kicker">دعوة مرتبطة بالمريض</p><h2>{{ $row['patient_name'] }}</h2></div><span class="care-network-status care-network-status--{{ strtolower($invitation->status) }}">الحالة: {{ $statusLabels[$invitation->status] ?? $invitation->status }}</span></header>
                    <dl class="care-network-details"><div><dt>أُرسلت</dt><dd>{{ $invitation->created_at?->timezone(config('app.timezone', 'UTC'))->format('Y-m-d H:i') }}</dd></div><div><dt>تنتهي</dt><dd>{{ $invitation->expires_at?->timezone(config('app.timezone', 'UTC'))->format('Y-m-d H:i') }}</dd></div></dl>
                    <section class="care-network-permissions" aria-label="الصلاحيات المطلوبة"><h3>الصلاحيات المطلوبة</h3><ul>@foreach ($invitation->permissionGroups as $group)<li>{{ $permissionLabels[$group->permission_group] ?? 'صلاحية غير معروفة' }}</li>@endforeach</ul><p class="care-network-consent-note">قبول الدعوة يفعّل علاقة الرعاية بالصلاحيات المذكورة أعلاه فقط. لا تمنح الدعوة بحد ذاتها وصولًا إلى البيانات الصحية.</p></section>
                    @if ($invitation->status === 'PENDING' && $invitation->expires_at->isFuture())
                        <div class="care-network-card-actions">
                            <form method="POST" action="{{ route('care-network.invitations.accept', ['invitation' => $invitation->id]) }}">@csrf<button class="care-network-primary-button" type="submit">قبول الدعوة</button></form>
                            <form method="POST" action="{{ route('care-network.invitations.reject', ['invitation' => $invitation->id]) }}" class="care-network-reject-form">@csrf<div class="care-network-field"><label for="care-network-rejection-reason-{{ $invitation->id }}">سبب الرفض <span>اختياري</span></label><input id="care-network-rejection-reason-{{ $invitation->id }}" name="reason" maxlength="500"></div><button class="care-network-secondary-button" type="submit">رفض الدعوة</button></form>
                        </div>
                    @endif
                </article>
            @empty
                <div class="care-network-empty" role="status"><span aria-hidden="true">✉</span><div><h2>لا توجد دعوات واردة</h2><p>ستظهر هنا دعوات الرعاية التي تنتظر مراجعتك.</p></div></div>
            @endforelse
        </div>
    </section>
</x-layouts.dashboard>
