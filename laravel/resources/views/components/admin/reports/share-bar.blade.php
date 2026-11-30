{{-- A two-segment proportion bar with a legend and direct labels. Props: segments = list of ['label', 'count'], label. --}}
@props(['segments', 'label'])
@php
    $total = collect($segments)->sum('count');
    $fills = ['#1F2937', '#9CA3AF'];
    $x = 0;
@endphp
<div class="mt-lg rounded border border-border bg-white p-lg">
    <svg viewBox="0 0 100 12" preserveAspectRatio="none" class="h-4 w-full" role="img" aria-label="{{ $label }}: {{ collect($segments)->map(fn ($s) => $s['label'].' '.number_format($s['count']))->implode(', ') }}">
        @if ($total === 0)
            <rect x="0" y="0" width="100" height="12" rx="2" fill="#E5E7EB"/>
        @else
            @foreach ($segments as $i => $s)
                @php($w = $s['count'] / $total * 100)
                @if ($w > 0)
                    <rect x="{{ round($x, 3) }}" y="0" width="{{ round(max($w - 0.4, 0.1), 3) }}" height="12" rx="2" fill="{{ $fills[$i % 2] }}"/>
                @endif
                @php($x += $w)
            @endforeach
        @endif
    </svg>
    <ul class="mt-md flex flex-wrap gap-x-xl gap-y-xs text-sm">
        @foreach ($segments as $i => $s)
            <li class="flex items-center gap-sm">
                <svg viewBox="0 0 10 10" class="h-3 w-3" aria-hidden="true"><rect width="10" height="10" rx="2" fill="{{ $fills[$i % 2] }}"/></svg>
                <span class="text-text-primary">{{ $s['label'] }}: <strong>{{ number_format($s['count']) }}</strong></span>
            </li>
        @endforeach
    </ul>
</div>
