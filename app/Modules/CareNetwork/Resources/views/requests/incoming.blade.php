<x-shared::layouts.guest title="طلبات الرعاية الواردة">
    <div dir="rtl" class="space-y-6">
        @if (session('status')) <x-shared::components.alert type="success">{{ session('status') }}</x-shared::components.alert> @endif
        @if ($errors->any()) <x-shared::components.alert type="error">{{ $errors->first() }}</x-shared::components.alert> @endif
        <header class="rounded-lg border border-slate-200 bg-white p-5"><h1 class="text-2xl font-semibold">طلبات الارتباط الواردة</h1><p class="mt-2 text-sm text-slate-600">تظهر هنا معلومات مقدم الرعاية الأساسية فقط. لا تُشارك البيانات الصحية قبل موافقتك أو موافقة ممثلك المخوّل.</p></header>
        @forelse ($requests as $row)
            @php($request = $row['request'])
            <article class="space-y-2 rounded-lg border border-slate-200 bg-white p-5">
                <p>مقدم الرعاية: {{ $row['caregiver_name'] }}</p>
                <p>البريد الإلكتروني: {{ $row['caregiver_email'] }}</p>
                <p>تاريخ الطلب: {{ $request->created_at?->timezone(config('app.timezone', 'UTC'))->format('Y-m-d H:i') }}</p>
                @if ($request->status === 'PENDING' && $request->expires_at->isFuture())
                    <div class="flex gap-3 border-t border-slate-100 pt-3">
                        <form method="POST" action="{{ route('care-network.requests.accept', ['connectionRequest' => $request->id]) }}">@csrf<button class="rounded-md bg-indigo-700 px-4 py-2 text-white">موافقة وتفعيل العلاقة</button></form>
                        <form method="POST" action="{{ route('care-network.requests.reject', ['connectionRequest' => $request->id]) }}">@csrf<button class="rounded-md border border-slate-300 px-4 py-2">رفض الطلب</button></form>
                    </div>
                @else
                    <p>الحالة: {{ ['PENDING' => 'بانتظار المراجعة', 'ACCEPTED' => 'مقبول', 'REJECTED' => 'مرفوض', 'CANCELLED' => 'ملغى', 'EXPIRED' => 'منتهي الصلاحية'][$request->status] ?? $request->status }}</p>
                @endif
            </article>
        @empty
            <p class="rounded-lg border border-slate-200 bg-white p-5 text-slate-600">لا توجد طلبات واردة.</p>
        @endforelse
    </div>
</x-shared::layouts.guest>
