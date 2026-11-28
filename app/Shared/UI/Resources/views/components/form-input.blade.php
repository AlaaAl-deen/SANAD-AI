@props([
    'name',
    'id' => null,
    'label' => null,
    'type' => 'text',
    'value' => null,
    'required' => false,
    'disabled' => false,
    'readonly' => false,
    'autocomplete' => null,
    'hint' => null,
    'error' => null,
])

@php
    $allowedTypes = [
        'text', 'email', 'password', 'search', 'tel', 'url', 'number',
        'date', 'datetime-local', 'time', 'month', 'week', 'color',
    ];

    $resolvedType = in_array($type, $allowedTypes, true) ? $type : 'text';

    $fieldId = $id !== null && $id !== ''
        ? $id
        : 'field-'.preg_replace('/[^a-z0-9]+/i', '-', str_replace(['[', ']'], ['-', ''], $name));

    $hintId = $fieldId.'-hint';
    $errorId = $fieldId.'-error';

    $resolvedError = $error;

    if ($resolvedError === null && isset($errors) && $errors->has($name)) {
        $resolvedError = $errors->first($name);
    }

    $isPassword = $resolvedType === 'password';
    $currentValue = $isPassword ? null : old($name, $value);

    $describedBy = trim(implode(' ', array_filter([
        $hint !== null && $hint !== '' ? $hintId : null,
        $resolvedError !== null && $resolvedError !== '' ? $errorId : null,
    ], static fn ($item) => $item !== null)));
@endphp

<div {{ $attributes->class(['space-y-1']) }}>
    @if ($label !== null && $label !== '')
        <label for="{{ $fieldId }}" class="ui-form-label block text-sm font-medium text-slate-900">
            {{ $label }}
            @if ($required)
                <span class="text-red-700" aria-hidden="true">*</span>
            @endif
        </label>
    @endif

    <input
        id="{{ $fieldId }}"
        name="{{ $name }}"
        type="{{ $resolvedType }}"
        @if (! $isPassword) value="{{ $currentValue }}" @endif
        @if ($required) required @endif
        @if ($disabled) disabled @endif
        @if ($readonly) readonly @endif
        @if ($autocomplete !== null && $autocomplete !== '') autocomplete="{{ $autocomplete }}" @endif
        @if ($describedBy !== '') aria-describedby="{{ $describedBy }}" @endif
        @if ($resolvedError !== null && $resolvedError !== '') aria-invalid="true" @endif
        @class([
            'ui-form-control',
            'block w-full rounded-md border px-3 py-2 text-sm shadow-sm transition focus:outline-none focus-visible:ring-2 focus-visible:ring-offset-2',
            'border-red-500 text-slate-900 focus-visible:ring-red-600' => $resolvedError !== null && $resolvedError !== '',
            'border-slate-300 text-slate-900 focus-visible:ring-indigo-600' => $resolvedError === null || $resolvedError === '',
            'cursor-not-allowed bg-slate-100 text-slate-500' => $disabled,
        ])
    />

    @if ($hint !== null && $hint !== '')
        <p id="{{ $hintId }}" class="ui-form-hint text-sm text-slate-600">{{ $hint }}</p>
    @endif

    @if ($resolvedError !== null && $resolvedError !== '')
        <p id="{{ $errorId }}" class="ui-form-error text-sm font-medium text-red-700">{{ $resolvedError }}</p>
    @endif
</div>
