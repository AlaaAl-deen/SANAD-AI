@props(['navigationContext'])

@php
    $patientProfileId = $navigationContext->patientProfileId;
@endphp

<aside class="dashboard-sidebar" aria-label="التنقل الرئيسي">
    <div class="dashboard-brand">
        <svg class="dashboard-brand-mark" viewBox="0 0 48 48" aria-hidden="true"><rect width="48" height="48" rx="14" fill="#174A45"/><path fill="#A9C9B9" d="M24 8C16 8 10 14 10 22c0 12 14 20 14 20s14-8 14-20C38 14 32 8 24 8Zm0 18a6 6 0 1 1 0-12 6 6 0 0 1 0 12Z"/><path fill="#fff" d="M21 17h6v4h4v6h-4v4h-6v-4h-4v-6h4v-4Z"/></svg>
        <span dir="ltr">SANAD Care</span>
    </div>
    <nav class="dashboard-nav-list">
        <p class="dashboard-nav-group">التنقل الرئيسي</p>
        <x-dashboard.navigation-item label="الرئيسية" icon="grid" :href="route('identity.home')" :active="request()->routeIs('identity.home')" />
        <x-dashboard.navigation-item label="ملفات المرضى" icon="folder" :href="route('usermanagement.patients.index')" />
        @if ($navigationContext->canViewHealthData)
            <x-dashboard.navigation-item label="القراءات الصحية" icon="pulse" :href="route('health-data.index', ['patientProfile' => $patientProfileId])" :active="request()->routeIs('health-data.*')" />
        @endif
        @if ($navigationContext->canViewMedications || $navigationContext->canViewAdherence)
            <p class="dashboard-nav-group">إدارة الأدوية</p>
            @if ($navigationContext->canViewMedications)
                <x-dashboard.navigation-item label="إدارة الأدوية" icon="capsule" :href="route('medication-management.index', ['patientProfile' => $patientProfileId])" :active="request()->routeIs('medication-management.*')" />
            @endif
            @if ($navigationContext->canViewAdherence)
                <x-dashboard.navigation-item label="الالتزام الدوائي" icon="check" :href="route('medication-adherence.doses.index', ['patientProfile' => $patientProfileId])" :active="request()->routeIs('medication-adherence.*')" />
            @endif
        @endif
        <p class="dashboard-nav-group">الرعاية الأسرية</p>
        <x-dashboard.navigation-item label="شبكة الرعاية الأسرية" icon="users" :href="route('care-network.patients.index')" />
        <p class="dashboard-nav-group">النظام</p>
        <x-dashboard.navigation-item label="الإشعارات" icon="bell" :href="route('notifications.index')" />
        <x-dashboard.navigation-item label="الملف الشخصي" icon="settings" :href="route('usermanagement.profile.show')" />
    </nav>
    <form method="POST" action="{{ route('identity.logout') }}" class="dashboard-logout-form">
        @csrf
        <button class="dashboard-nav-item dashboard-logout-button" type="submit" aria-label="تسجيل الخروج" title="تسجيل الخروج">تسجيل الخروج</button>
    </form>
    <p class="dashboard-sidebar-note">تتطلب بعض الأقسام اختيار ملف رعاية أولًا.</p>
</aside>
