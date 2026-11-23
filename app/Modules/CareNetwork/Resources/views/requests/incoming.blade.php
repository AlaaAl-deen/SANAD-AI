<x-layouts.dashboard title="طلبات الارتباط الواردة" description="تظهر هنا معلومات مقدم الرعاية الأساسية فقط. لا تُشارك البيانات الصحية قبل الموافقة." breadcrumb="شبكة الرعاية الأسرية">
    <section class="care-network" aria-label="قائمة طلبات الارتباط الواردة">
        @if (session('status'))<div class="care-network-alert care-network-alert--success" role="status">{{ session('status') }}</div>@endif
        @if ($errors->any())<div class="care-network-alert care-network-alert--error" role="alert">{{ $errors->first() }}</div>@endif
        <div class="care-network-list">
            @forelse ($requests as $row)
                @php($request = $row['request'])
                <article class="care-network-card">
                    <header class="care-network-card-header"><div><p class="care-network-card-kicker">طلب ارتباط من مقدم رعاية</p><h2>{{ $row['caregiver_name'] }}</h2></div><span class="care-network-status care-network-status--{{ strtolower($request->status) }}">الحالة: {{ ['PENDING' => 'بانتظار المراجعة', 'ACCEPTED' => 'مقبول', 'REJECTED' => 'مرفوض', 'CANCELLED' => 'ملغى', 'EXPIRED' => 'منتهي الصلاحية'][$request->status] ?? 'غير معروفة' }}</span></header>
                    <dl class="care-network-details"><div><dt>البريد الإلكتروني</dt><dd>{{ $row['caregiver_email'] }}</dd></div><div><dt>تاريخ الطلب</dt><dd>{{ $request->created_at?->timezone(config('app.timezone', 'UTC'))->format('Y-m-d H:i') }}</dd></div><div><dt>تنتهي</dt><dd>{{ $request->expires_at?->timezone(config('app.timezone', 'UTC'))->format('Y-m-d H:i') }}</dd></div></dl>
                    @if ($request->status === 'PENDING' && $request->expires_at->isFuture())
                        <div class="care-network-card-actions"><p class="care-network-action-note">تُنشئ الموافقة علاقة رعاية بالصلاحيات الأساسية المعتمدة حاليًا: عرض البيانات الصحية وتسجيل القياسات الصحية.</p><form method="POST" action="{{ route('care-network.requests.accept', ['connectionRequest' => $request->id]) }}">@csrf<button class="care-network-primary-button" type="submit">موافقة وتفعيل العلاقة</button></form><form method="POST" action="{{ route('care-network.requests.reject', ['connectionRequest' => $request->id]) }}">@csrf<button class="care-network-secondary-button" type="submit">رفض الطلب</button></form></div>
                    @endif
                </article>
            @empty
                <div class="care-network-empty" role="status"><span aria-hidden="true">✉</span><div><h2>لا توجد طلبات واردة</h2><p>ستظهر هنا طلبات الارتباط التي تنتظر مراجعتك.</p></div></div>
            @endforelse
        </div>
    </section>
</x-layouts.dashboard>
