@props([
    'label',
    'icon' => 'grid',
    'active' => false,
    'href' => null,
    'unavailableLabel' => 'اختر ملفًا',
])

@php
    $icons = [
        'grid' => '<path d="M4 4h6v6H4zM14 4h6v6h-6zM4 14h6v6H4zM14 14h6v6h-6z" />',
        'folder' => '<path d="M3 7h7l2 2h9v10H3z" /><path d="M3 7V5h7l2 2" />',
        'pulse' => '<path d="M3 12h4l2.5-5 4 10 2.5-5H21" />',
        'capsule' => '<path d="m8 5 11 11a4.2 4.2 0 0 1-6 6L2 11a4.2 4.2 0 0 1 6-6Z" /><path d="m6 15 9-9" />',
        'calendar' => '<rect x="4" y="5" width="16" height="15" rx="2" /><path d="M8 3v4m8-4v4M4 10h16" />',
        'check' => '<path d="M9 11.5 11 14l4-5" /><circle cx="12" cy="12" r="9" />',
        'users' => '<circle cx="9" cy="8" r="3" /><path d="M3 20c0-3.5 2.5-6 6-6s6 2.5 6 6M16 5.5a3 3 0 0 1 0 5.5m2 9c0-2.7-1.1-4.7-3-5.6" />',
        'bell' => '<path d="M18 9a6 6 0 0 0-12 0c0 7-3 7-3 9h18c0-2-3-2-3-9M10 21h4" />',
        'settings' => '<circle cx="12" cy="12" r="3" /><path d="M19.4 15a1.8 1.8 0 0 0 .4 2l.1.1-2.3 2.3-.1-.1a1.8 1.8 0 0 0-2-.4 1.8 1.8 0 0 0-1.1 1.6v.2h-3.2v-.2A1.8 1.8 0 0 0 10.1 19a1.8 1.8 0 0 0-2 .4l-.1.1-2.3-2.3.1-.1a1.8 1.8 0 0 0 .4-2 1.8 1.8 0 0 0-1.6-1.1h-.2v-3.2h.2A1.8 1.8 0 0 0 6.2 9a1.8 1.8 0 0 0-.4-2l-.1-.1L8 4.6l.1.1a1.8 1.8 0 0 0 2 .4 1.8 1.8 0 0 0 1.1-1.6v-.2h3.2v.2A1.8 1.8 0 0 0 15.5 5a1.8 1.8 0 0 0 2-.4l.1-.1L19.9 7l-.1.1a1.8 1.8 0 0 0-.4 2 1.8 1.8 0 0 0 1.6 1.1h.2v3.2H21a1.8 1.8 0 0 0-1.6 1.6Z" />',
    ];
    $iconMarkup = $icons[$icon] ?? $icons['grid'];
@endphp

@if ($href)
    <a href="{{ $href }}" title="{{ $label }}" aria-label="{{ $label }}" @class(['dashboard-nav-item', 'is-active' => $active]) @if ($active) aria-current="page" @endif>
        <svg viewBox="0 0 24 24" aria-hidden="true">{!! $iconMarkup !!}</svg>
        <span>{{ $label }}</span>
    </a>
@else
    <span title="{{ $label }}" aria-label="{{ $label }}" @class(['dashboard-nav-item', 'dashboard-nav-item--unavailable', 'is-active' => $active]) @if ($active) aria-current="page" @endif>
        <svg viewBox="0 0 24 24" aria-hidden="true">{!! $iconMarkup !!}</svg>
        <span>{{ $label }}</span><span class="dashboard-nav-status">{{ $unavailableLabel }}</span>
    </span>
@endif
