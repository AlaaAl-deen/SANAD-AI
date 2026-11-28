@props([
    'type' => 'info',
    'title' => null,
])

@php
    $allowedTypes = ['info', 'success', 'warning', 'error'];
    $resolvedType = in_array($type, $allowedTypes, true) ? $type : 'info';

    $styles = [
        'info' => 'border-sky-300 bg-sky-50 text-sky-900',
        'success' => 'border-emerald-300 bg-emerald-50 text-emerald-900',
        'warning' => 'border-amber-300 bg-amber-50 text-amber-900',
        'error' => 'border-red-300 bg-red-50 text-red-900',
    ];

    $isAssertive = in_array($resolvedType, ['error', 'warning'], true);
@endphp

<div
    @if ($isAssertive) role="alert" @else role="status" aria-live="polite" @endif
    @class(['ui-alert', 'ui-alert--'.$resolvedType, 'rounded-md border px-4 py-3 text-sm', $styles[$resolvedType]])
>
    @if ($title !== null && $title !== '')
        <p class="font-semibold">{{ $title }}</p>
    @endif

    <div @class(['mt-1' => $title !== null && $title !== ''])>{{ $slot }}</div>
</div>
