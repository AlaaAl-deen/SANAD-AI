@props(['title' => 'لوحة التحكم', 'description' => null, 'breadcrumb' => null, 'navigationContext' => null])

@php
    if (! $navigationContext instanceof \App\Application\DashboardNavigation\DashboardNavigationContext) {
        $principal = auth()->user();
        $navigationContext = $principal instanceof \Illuminate\Contracts\Auth\Authenticatable
            ? app(\App\Application\DashboardNavigation\DashboardNavigationCapabilityPresenter::class)
                ->forPatientContext($principal, request()->route('patientProfile'))
            : new \App\Application\DashboardNavigation\DashboardNavigationContext(null, false, false, false);
    }
@endphp

<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="theme-color" content="#174A45">
    <script>document.documentElement.dataset.theme=localStorage.getItem('sanad-theme')||'light';if(localStorage.getItem('sanad-sidebar-collapsed')==='true')document.documentElement.dataset.sidebar='collapsed'</script>
    <title>{{ $title }} | SANAD Care</title>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="dashboard-body">
    <a class="skip-link" href="#dashboard-main">تجاوز إلى المحتوى</a>
    <div class="dashboard-shell">
        <x-dashboard.sidebar :navigation-context="$navigationContext" />
        <div class="dashboard-overlay" data-dashboard-overlay></div>
        <aside class="dashboard-drawer" id="dashboard-drawer" data-dashboard-drawer role="dialog" aria-modal="true" aria-label="قائمة التنقل على الهاتف" aria-hidden="true" inert>
            <button class="dashboard-drawer-close" type="button" data-dashboard-menu-close aria-label="إغلاق قائمة التنقل">×</button>
            <x-dashboard.sidebar :navigation-context="$navigationContext" />
        </aside>
        <div class="dashboard-workspace" data-dashboard-workspace>
            <x-dashboard.topbar :title="$title" />
            <main id="dashboard-main" class="dashboard-main">
                <x-dashboard.page-header :title="$title" :description="$description" :breadcrumb="$breadcrumb">
                    @isset($actions)
                        <x-slot:actions>{{ $actions }}</x-slot:actions>
                    @endisset
                </x-dashboard.page-header>
                {{ $slot }}
            </main>
        </div>
    </div>
</body>
</html>
