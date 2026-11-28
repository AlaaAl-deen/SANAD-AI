@props(['title' => 'لوحة التحكم'])

<header class="dashboard-topbar">
    <div class="dashboard-topbar-start">
        <button class="dashboard-icon-button dashboard-desktop-sidebar-toggle" type="button" data-dashboard-sidebar-toggle aria-label="طي القائمة الجانبية" aria-expanded="true" title="طي القائمة الجانبية">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M4 5h16v14H4zM9 5v14"/><path d="m14 9 3 3-3 3"/></svg>
        </button>
        <button class="dashboard-icon-button dashboard-mobile-menu-button" type="button" data-dashboard-menu-button aria-label="فتح قائمة التنقل" aria-controls="dashboard-drawer" aria-expanded="false">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M4 7h16M4 12h16M4 17h16"/></svg>
        </button>
        <p class="dashboard-context">{{ $title }}</p>
    </div>
    <div class="dashboard-topbar-actions">
        <a class="dashboard-icon-button" href="{{ route('notifications.index') }}" aria-label="الانتقال إلى الإشعارات" title="الإشعارات">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M18 9a6 6 0 0 0-12 0c0 7-3 7-3 9h18c0-2-3-2-3-9M10 21h4"/></svg>
        </a>
        <button class="dashboard-icon-button" type="button" data-theme-toggle aria-label="تفعيل الوضع الداكن" title="تفعيل الوضع الداكن">
            <svg class="theme-icon theme-icon--sun" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><circle cx="12" cy="12" r="4"/><path d="M12 2v2m0 16v2M4.93 4.93l1.41 1.41m11.32 11.32 1.41 1.41M2 12h2m16 0h2M4.93 19.07l1.41-1.41m11.32-11.32 1.41-1.41"/></svg>
            <svg class="theme-icon theme-icon--moon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M21 12.8A9 9 0 1 1 11.2 3 7 7 0 0 0 21 12.8Z"/></svg>
        </button>
        <a class="dashboard-user-trigger" href="{{ route('usermanagement.profile.show') }}" aria-label="الانتقال إلى الملف الشخصي">
            <span class="dashboard-avatar" aria-hidden="true">س</span><span class="dashboard-user-label">الحساب</span>
        </a>
    </div>
</header>
