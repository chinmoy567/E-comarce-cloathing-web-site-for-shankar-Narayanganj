@props([
    'name',
    'label',
    'type' => 'text',
    'value' => null,
    'autocomplete' => 'off',
    'required' => true,
    'inputmode' => null,
    'maxlength' => 255,
    'hint' => null,
    'errorKey' => null,
])
@php($ek = $errorKey ?? $name)
{{-- A labelled form field: label above, 44px input at 16px (no mobile zoom), error text below. --}}
<div>
    <label for="{{ $name }}" class="block text-xs font-semibold text-text-primary">
        {{ $label }}@if ($required)<span class="text-error" aria-hidden="true"> *</span>@endif
    </label>
    <input id="{{ $name }}" name="{{ $name }}" type="{{ $type }}"
           @if ($type !== 'password') value="{{ old($ek, $value) }}" @endif
           autocomplete="{{ $autocomplete }}" @if ($required) required @endif maxlength="{{ $maxlength }}"
           @if ($inputmode) inputmode="{{ $inputmode }}" @endif
           @error($ek) aria-invalid="true" aria-describedby="{{ $name }}-error" @enderror
           class="mt-xs block min-h-11 w-full rounded border px-md text-base focus:border-2 focus:border-primary focus:outline-none @error($ek) border-2 border-error @else border-border @enderror">
    @if ($hint)<p class="mt-xs text-xs text-text-secondary">{{ $hint }}</p>@endif
    @error($ek)<p id="{{ $name }}-error" class="mt-xs text-sm text-error">{{ $message }}</p>@enderror
</div>