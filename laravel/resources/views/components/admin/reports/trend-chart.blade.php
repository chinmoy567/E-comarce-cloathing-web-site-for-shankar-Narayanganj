{{--
    One-series line chart, hand-built SVG (spec 20, dataviz). One axis, project palette only (#1F2937 series, #E5E7EB grid),
    no gradient or animation. Every point is keyboard-focusable and carries its value in a <title>; the table equivalent sits
    directly beneath (see the sales page), so colour and hover are never the only carriers of meaning.
    Props: points (TrendPoint list), measure (key), label, money (bool), granularity.
--}}
@props(['points', 'measure', 'label', 'money' => false, 'granularity' => 'day'])
@php
    $w = 640; $h = 260; $left = 64; $right = 16; $top = 16; $bottom = 40;
    $count = count($points);
    $values = array_map(fn ($p) => (float) $p[$measure], $points);
    $max = max($values ?: [0]);
    $magnitude = $max > 0 ? 10 ** floor(log10($max)) : 1;
    $niceMax = $max <= 0 ? 1 : (float) ($magnitude * ceil($max / $magnitude));
    $px = fn (int $i) => $count === 1 ? $left + ($w - $left - $right) / 2 : $left + $i * ($w - $left - $right) / max(1, $count - 1);
    $py = fn (float $v) => $top + ($h - $top - $bottom) * (1 - $v / $niceMax);
    $fmt = fn (float $v) => $money ? '৳ '.number_format($v) : number_format($v);
    $fmtFull = fn (float $v) => $money ? format_bdt($v) : number_format($v);
    $day = fn (string $d) => \Carbon\CarbonImmutable::parse($d)->format('d M');
    // Thin the x labels: first, last and a few between, never overlapping.
    $labelEvery = max(1, (int) ceil($count / 5));
    $path = collect($values)->map(fn ($v, $i) => ($i === 0 ? 'M' : 'L').round($px($i), 1).' '.round($py($v), 1))->implode(' ');
    $aria = $label.' per '.$granularity.', '.$count.' point'.($count === 1 ? '' : 's').($count ? ', from '.$day($points[0]['day']).' to '.$day($points[$count - 1]['day']) : '');
@endphp
<figure class="mt-lg rounded border border-border bg-white p-md">
    <figcaption class="px-sm text-sm font-semibold text-text-primary">{{ $label }}</figcaption>
    <svg viewBox="0 0 {{ $w }} {{ $h }}" class="mt-sm h-auto w-full" role="img" aria-label="{{ $aria }}" data-testid="trend-chart">
        @foreach ([0, 0.5, 1] as $t)
            @php($y = $py($niceMax * $t))
            <line x1="{{ $left }}" x2="{{ $w - $right }}" y1="{{ round($y, 1) }}" y2="{{ round($y, 1) }}" stroke="#E5E7EB" stroke-width="1"/>
            <text x="{{ $left - 8 }}" y="{{ round($y + 4, 1) }}" text-anchor="end" font-size="11" class="fill-text-secondary">{{ $fmt($niceMax * $t) }}</text>
        @endforeach
        @if ($count > 1)
            <path d="{{ $path }}" fill="none" stroke="#1F2937" stroke-width="2" stroke-linejoin="round" stroke-linecap="round"/>
        @endif
        @foreach ($values as $i => $v)
            @if ($i % $labelEvery === 0 || $i === $count - 1)
                <text x="{{ round($px($i), 1) }}" y="{{ $h - 14 }}" text-anchor="middle" font-size="11" class="fill-text-secondary">{{ $day($points[$i]['day']) }}</text>
            @endif
            <g tabindex="0" role="img" aria-label="{{ $day($points[$i]['day']) }}: {{ $fmtFull($v) }}">
                <title>{{ $day($points[$i]['day']) }}: {{ $fmtFull($v) }}</title>
                <circle cx="{{ round($px($i), 1) }}" cy="{{ round($py($v), 1) }}" r="12" fill="transparent"/>
                <circle cx="{{ round($px($i), 1) }}" cy="{{ round($py($v), 1) }}" r="4" fill="#1F2937"/>
            </g>
        @endforeach
    </svg>
</figure>
