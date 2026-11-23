<x-layouts.dashboard title="الإشعارات" description="تابع آخر المستجدات المتعلقة بحسابك وشبكة الرعاية." breadcrumb="الإشعارات">
    @php
        $notificationLabels = [
            'care.invitation.created' => ['title' => 'استلمت دعوة ارتباط جديدة', 'message' => 'راجع الدعوة وتعرّف على الصلاحيات المطلوبة.'],
            'care.invitation.accepted' => ['title' => 'تم قبول دعوة الارتباط', 'message' => 'تمت الموافقة على دعوة الارتباط الخاصة بك.'],
            'care.invitation.rejected' => ['title' => 'تم رفض دعوة الارتباط', 'message' => 'تم رفض دعوة الارتباط الخاصة بك.'],
            'care.request.created' => ['title' => 'استلمت طلب ارتباط جديد', 'message' => 'راجع الطلب قبل اتخاذ قرار القبول أو الرفض.'],
            'care.request.approved' => ['title' => 'تمت الموافقة على طلب الارتباط', 'message' => 'تم تفعيل علاقة الرعاية بعد الموافقة.'],
            'care.request.rejected' => ['title' => 'تم رفض طلب الارتباط', 'message' => 'تم رفض طلب الارتباط الخاص بك.'],
            'care.relationship.terminated' => ['title' => 'تم إنهاء علاقة الرعاية', 'message' => 'لم تعد علاقة الرعاية السابقة نشطة.'],
            'medication_adherence.before_dose' => ['title' => 'اقترب موعد الجرعة', 'message' => 'تذكير بجرعة دواء قادمة.'],
            'medication_adherence.dose_due' => ['title' => 'حان موعد الجرعة', 'message' => 'توجد جرعة مستحقة للتسجيل.'],
            'medication_adherence.dose_missed' => ['title' => 'جرعة فائتة', 'message' => 'توجد جرعة لم تُسجل ضمن وقتها المحدد.'],
        ];
    @endphp
    <section dir="rtl" class="notifications-page" aria-labelledby="notifications-heading">
        <header class="notifications-page-header">
            <div><p class="notifications-eyebrow">مركز التنبيهات</p><h1 id="notifications-heading">الإشعارات</h1><p class="notifications-description">تابع الرسائل والإجراءات التي تحتاج إلى انتباهك.</p></div>
            <div class="notifications-header-actions"><span class="notifications-unread-count" aria-label="عدد الإشعارات غير المقروءة">غير المقروء: {{ $unreadCount }}</span>@if ($unreadCount > 0)<form method="POST" action="{{ route('notifications.read-all') }}">@csrf<button type="submit" class="notifications-mark-all">تحديد الكل كمقروء</button></form>@endif</div>
        </header>
        @if (session('status'))<div class="notifications-alert" role="status">{{ session('status') }}</div>@endif
        <div class="notifications-list">
            @forelse ($notifications as $notification)
                @php $label = $notificationLabels[$notification->type] ?? ['title' => 'إشعار جديد', 'message' => (string) $notification->message]; $isUnread = $notification->read_at === null; @endphp
                <article class="notification-card {{ $isUnread ? 'is-unread' : '' }}" aria-label="{{ $isUnread ? 'إشعار غير مقروء' : 'إشعار مقروء' }}"><div class="notification-card-icon" aria-hidden="true">{{ $isUnread ? '!' : '✓' }}</div><div class="notification-card-content"><div class="notification-card-heading"><h2>{{ $label['title'] }}</h2>@if ($isUnread)<span class="notification-unread-dot" aria-label="غير مقروء"></span>@endif</div><p>{{ $label['message'] }}</p><time datetime="{{ $notification->created_at->toIso8601String() }}">{{ $notification->created_at->timezone(config('app.timezone'))->format('Y-m-d H:i') }}</time>@if ($notification->action_url !== null)<a class="notification-action" href="{{ $notification->action_url }}">عرض التفاصيل</a>@endif</div>@if ($isUnread)<form method="POST" action="{{ route('notifications.read', ['notification' => $notification->id]) }}">@csrf<button type="submit" class="notification-read-action" aria-label="تحديد {{ $label['title'] }} كمقروء">مقروء</button></form>@endif</article>
            @empty
                <div class="notifications-empty" role="status"><div class="notifications-empty-icon" aria-hidden="true">✓</div><h2>لا توجد إشعارات.</h2><p>ستظهر هنا التحديثات الجديدة المتعلقة بحسابك وشبكة الرعاية.</p></div>
            @endforelse
        </div>
        @if ($notifications->hasPages())<nav class="notifications-pagination" aria-label="صفحات الإشعارات">{{ $notifications->links() }}</nav>@endif
    </section>
</x-layouts.dashboard>
