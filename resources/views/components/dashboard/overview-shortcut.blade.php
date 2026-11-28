@props(['title', 'description', 'icon' => 'activity', 'href' => null, 'featured' => false])

@php
    $icons = [
        'activity' => '<path d="M3 12h4l2.5-5 4 10 2.5-5H21" />',
        'folder' => '<path d="M3.5 6.5A2.5 2.5 0 0 1 6 4h4l2 2h6a2.5 2.5 0 0 1 2.5 2.5v9A2.5 2.5 0 0 1 18 20H6a2.5 2.5 0 0 1-2.5-2.5Z" />',
        'pill' => '<path d="m8 5 11 11a4.2 4.2 0 0 1-6 6L2 11a4.2 4.2 0 0 1 6-6Z" /><path d="m6 15 9-9" />',
        'calendar-check' => '<rect x="4" y="5" width="16" height="15" rx="2" /><path d="M8 3v4m8-4v4M4 10h16m-9 5 2 2 4-4" />',
        'heart-handshake' => '<path d="M12 20s-7-4.2-7-9.4C5 8.6 6.4 7 8.5 7c1.4 0 2.6.8 3.5 1.9C12.9 7.8 14.1 7 15.5 7 17.6 7 19 8.6 19 10.6 19 15.8 12 20 12 20Z" /><path d="M3 14h5l1.2-2 2.1 3 1.4-2H17" />',
        'user-plus' => '<circle cx="9" cy="8" r="3" /><path d="M3 20c0-3.5 2.2-5.5 6-5.5 1.3 0 2.4.25 3.3.7M19 8v6m-3-3h6" />',
        'users' => '<circle cx="9" cy="8" r="3" /><path d="M3 20c0-3.5 2.2-5.5 6-5.5s6 2 6 5.5m1-11a3 3 0 0 1 0 5.8m2 1.1c2 .7 3 2.2 3 4.1" />',
        'mail' => '<rect x="3" y="5" width="18" height="14" rx="2" /><path d="m4 7 8 6 8-6" />',
        'inbox' => '<path d="M4 4h16l2 10v5H2v-5L4 4Z" /><path d="M2 14h5l2 3h6l2-3h5" />',
    ];
@endphp

@if ($href)<a class="overview-shortcut-link" href="{{ $href }}">@endif
<article class="overview-shortcut{{ $featured ? ' overview-shortcut--featured' : '' }}" @if (! $href) aria-label="{{ $title }}، قريبًا" @endif>
    <span class="overview-shortcut-icon" aria-hidden="true"><svg viewBox="0 0 24 24">{!! $icons[$icon] ?? $icons['activity'] !!}</svg></span>
    <div><h3>{{ $title }}</h3><p>{{ $description }}</p></div>
    @unless ($href)<span class="overview-unavailable">قريبًا</span>@endunless
    @if ($href)<svg class="overview-shortcut-arrow" viewBox="0 0 24 24" aria-hidden="true"><path d="M19 12H5m6 6-6-6 6-6" /></svg>@endif
</article>
@if ($href)</a>@endif
