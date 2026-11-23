@props(['title', 'description' => null, 'breadcrumb' => null])

<div class="dashboard-page-header">
    <div>
        @if ($breadcrumb)<p class="dashboard-breadcrumb">{{ $breadcrumb }}</p>@endif
        <h1>{{ $title }}</h1>
        @if ($description)<p>{{ $description }}</p>@endif
    </div>
    @if (isset($actions))<div class="dashboard-page-actions">{{ $actions }}</div>@endif
</div>
