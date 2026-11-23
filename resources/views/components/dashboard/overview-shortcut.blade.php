@props(['title', 'description', 'icon' => 'activity', 'href' => null])

@php
    $icons = [
        'activity' => '<path d="M3 12h4l2.5-5 4 10 2.5-5H21" />',
        'pill' => '<path d="m8 5 11 11a4.2 4.2 0 0 1-6 6L2 11a4.2 4.2 0 0 1 6-6Z" /><path d="m6 15 9-9" />',
        'calendar-check' => '<rect x="4" y="5" width="16" height="15" rx="2" /><path d="M8 3v4m8-4v4M4 10h16m-9 5 2 2 4-4" />',
        'heart-handshake' => '<path d="M12 20s-7-4.2-7-9.4C5 8.6 6.4 7 8.5 7c1.4 0 2.6.8 3.5 1.9C12.9 7.8 14.1 7 15.5 7 17.6 7 19 8.6 19 10.6 19 15.8 12 20 12 20Z" /><path d="M3 14h5l1.2-2 2.1 3 1.4-2H17" />',
    ];
@endphp

@if ($href)<a class="overview-shortcut-link" href="{{ $href }}">@endif
<article class="overview-shortcut" @if (! $href) aria-label="{{ $title }}، قريبًا" @endif>
    <span class="overview-shortcut-icon" aria-hidden="true"><svg viewBox="0 0 24 24">{!! $icons[$icon] ?? $icons['activity'] !!}</svg></span>
    <div><h3>{{ $title }}</h3><p>{{ $description }}</p></div>
    @unless ($href)<span class="overview-unavailable">قريبًا</span>@endunless
</article>
@if ($href)</a>@endif
