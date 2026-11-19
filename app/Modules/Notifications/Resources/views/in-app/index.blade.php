<x-shared::layouts.guest title="الإشعارات">
    <section dir="rtl" class="space-y-5" aria-labelledby="notifications-heading">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <div><h1 id="notifications-heading" class="text-2xl font-semibold">الإشعارات</h1><p class="text-sm text-slate-600">غير المقروء: {{ $unreadCount }}</p></div>
            @if ($unreadCount > 0)
                <form method="POST" action="{{ route('notifications.read-all') }}">@csrf<button type="submit" class="rounded-md border border-indigo-300 px-3 py-2 text-sm text-indigo-800 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-indigo-600">تحديد الكل كمقروء</button></form>
            @endif
        </div>
        @if (session('status')) <x-shared::components.alert type="success">{{ session('status') }}</x-shared::components.alert> @endif
        @forelse ($notifications as $notification)
            <article class="rounded-lg border p-4 {{ $notification->read_at === null ? 'border-indigo-300 bg-indigo-50' : 'border-slate-200 bg-white' }}" aria-label="{{ $notification->read_at === null ? 'إشعار غير مقروء' : 'إشعار مقروء' }}">
                <div class="flex items-start justify-between gap-4">
                    <div class="space-y-1"><h2 class="font-semibold">{{ $notification->title }}</h2><p class="text-sm text-slate-700">{{ $notification->message }}</p><time class="text-xs text-slate-500" datetime="{{ $notification->created_at->toIso8601String() }}">{{ $notification->created_at->timezone(config('app.timezone'))->format('Y-m-d H:i') }}</time></div>
                    @if ($notification->read_at === null)
                        <form method="POST" action="{{ route('notifications.read', ['notification' => $notification->id]) }}">@csrf<button type="submit" aria-label="تحديد {{ $notification->title }} كمقروء" class="text-sm text-indigo-800 underline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-indigo-600">مقروء</button></form>
                    @endif
                </div>
                @if ($notification->action_url !== null)<a class="mt-3 inline-block text-sm text-indigo-800 underline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-indigo-600" href="{{ $notification->action_url }}">عرض التفاصيل</a>@endif
            </article>
        @empty
            <p class="rounded-lg border border-dashed border-slate-300 bg-white p-6 text-center text-slate-600">لا توجد إشعارات حاليًا.</p>
        @endforelse
        <nav aria-label="صفحات الإشعارات">{{ $notifications->links() }}</nav>
    </section>
</x-shared::layouts.guest>
