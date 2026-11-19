<x-shared::layouts.guest title="Account">
    <div class="space-y-4"><h1 class="text-2xl font-semibold">You are signed in</h1><p class="text-sm text-slate-700">Profile and care features are available from their owning modules.</p>
        <nav class="flex flex-wrap gap-3 text-sm" aria-label="التنقل الرئيسي"><a class="text-indigo-700 underline" href="{{ route('notifications.index') }}">الإشعارات @if (($unreadNotificationCount ?? 0) > 0)<span class="rounded-full bg-indigo-100 px-2 py-0.5" aria-label="إشعارات غير مقروءة">{{ $unreadNotificationCount }}</span>@endif</a><a class="text-indigo-700 underline" href="{{ route('usermanagement.patients.index') }}">ملفات المرضى</a><a class="text-indigo-700 underline" href="{{ route('care-network.patients.index') }}">إدارة شبكة الرعاية</a><a class="text-indigo-700 underline" href="{{ route('care-network.relationships.index') }}">علاقات الرعاية</a><a class="text-indigo-700 underline" href="{{ route('care-network.requests.create') }}">طلب الارتباط بمريض</a><a class="text-indigo-700 underline" href="{{ route('care-network.requests.incoming') }}">طلبات الارتباط الواردة</a><a class="text-indigo-700 underline" href="{{ route('usermanagement.caregiver-profile.show') }}">ملف مقدم الرعاية</a></nav>
        @if (session('status')) <x-shared::components.alert type="success">{{ session('status') }}</x-shared::components.alert> @endif
        @if ($errors->any()) <x-shared::components.alert type="error">{{ $errors->first() }}</x-shared::components.alert> @endif
        <form method="POST" action="{{ route('identity.logout') }}">@csrf<button class="rounded-md border border-slate-300 px-4 py-2">Sign out</button></form>
        <form method="POST" action="{{ route('identity.password.change') }}" class="space-y-3">@csrf @method('PUT')<h2 class="font-medium">Change password</h2>
            <x-shared::components.form-input name="current_password" label="Current password" type="password" autocomplete="current-password" required />
            <x-shared::components.form-input name="password" label="New password" type="password" autocomplete="new-password" required />
            <x-shared::components.form-input name="password_confirmation" label="Confirm new password" type="password" autocomplete="new-password" required />
            <button class="rounded-md bg-indigo-700 px-4 py-2 text-white">Change password</button>
        </form>
        <form method="POST" action="{{ route('identity.logout-all') }}" class="space-y-3">@csrf<h2 class="font-medium">Sign out on all devices</h2><x-shared::components.form-input name="current_password" label="Current password" type="password" autocomplete="current-password" required /><button class="rounded-md border border-red-300 px-4 py-2 text-red-800">Sign out everywhere</button></form>
    </div>
</x-shared::layouts.guest>
