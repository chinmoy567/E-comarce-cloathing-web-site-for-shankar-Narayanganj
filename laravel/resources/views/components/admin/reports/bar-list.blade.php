{{-- Horizontal bars for a distribution. Bar length is the server's count over the largest count (geometry only). Props: items = list of ['label', 'count', 'href'?], label. --}}
@props(['items', 'label'])
@php($max = max(1, collect($items)->max('count') ?? 1))
<ul class="mt-lg space-y-sm" aria-label="{{ $label }}">
    @foreach ($items as $item)
        <li class="grid grid-cols-[8rem_1fr_3rem] items-center gap-md text-sm md:grid-cols-[12rem_1fr_4rem]">
            <span class="truncate text-text-primary">{{ $item['label'] }}</span>
            <svg viewBox="0 0 100 10" preserveAspectRatio="none" class="h-3 w-full" role="presentation" aria-hidden="true">
                <rect x="0" y="0" width="100" height="10" rx="2" fill="#E5E7EB"/>
                @if ($item['count'] > 0)
                    <rect x="0" y="0" width="{{ round($item['count'] / $max * 100, 2) }}" height="10" rx="2" fill="#1F2937"/>
                @endif
            </svg>
            <span class="text-right font-medium tabular-nums text-text-primary">
                @if (! empty($item['href']))<a href="{{ $item['href'] }}" class="inline-flex min-h-11 items-center text-primary hover:underline">{{ number_format($item['count']) }}</a>@else{{ number_format($item['count']) }}@endif
            </span>
        </li>
    @endforeach
</ul>
