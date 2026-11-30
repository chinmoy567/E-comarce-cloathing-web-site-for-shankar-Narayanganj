{{--
    The Customer Risk level indicator (spec 16, 09-fraud-risk-check §7.7). Colour sits on a 4px start border and a small glyph only;
    the label is always text on white, so contrast never depends on the colour and colour is never the only signal.
    Props: level = LOW | MEDIUM | HIGH | UNKNOWN | CHECK_FAILED.
--}}
@props(['level'])
@php
    [$label, $border, $glyph] = match ($level) {
        'LOW' => ['LOW RISK', 'border-accent text-accent', 'M5 13l4 4L19 7'],
        'MEDIUM' => ['MEDIUM RISK', 'border-warning text-warning', 'M12 8v5m0 4h.01'],
        'HIGH' => ['HIGH RISK', 'border-error text-error', 'M12 4l9 16H3L12 4zm0 6v4m0 3h.01'],
        'CHECK_FAILED' => ['CHECK FAILED', 'border-text-secondary text-text-secondary', 'M6 6l12 12M18 6L6 18'],
        default => ['UNKNOWN', 'border-text-secondary text-text-secondary', 'M9.5 9a2.5 2.5 0 115 0c0 1.5-2.5 2-2.5 4m0 3h.01'],
    };
@endphp
<span {{ $attributes->class(['inline-flex items-center gap-sm border-l-4 bg-white py-xs pl-sm pr-md text-sm font-semibold text-text-primary', explode(' ', $border)[0]]) }} role="img" aria-label="Risk level: {{ $label }}" data-risk-level="{{ $level }}">
    <svg class="h-4 w-4 shrink-0 {{ explode(' ', $border)[1] }}" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="{{ $glyph }}"/></svg>
    <span>{{ $label }}</span>
</span>
