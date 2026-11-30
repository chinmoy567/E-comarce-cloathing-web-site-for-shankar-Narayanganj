{{-- The shipment lifecycle from the courier's normalized events ONLY (spec 15). A node is reached when an event for it
     exists or a later node is reached; a time is shown only when an event supplies one. Nothing is invented. --}}
@props(['events' => [], 'currentStatus'])
@php
    use App\Enums\ShipmentStatus as S;

    $line = [S::CREATED, S::SHIPPED, S::IN_TRANSIT, S::OUT_FOR_DELIVERY, S::DELIVERED];
    $exception = in_array($currentStatus, [S::DELIVERY_FAILED, S::RETURNED], true) ? $currentStatus : null;
    // On a failed or returned parcel the trail stops at the last normal step and ends in the exception node.
    $nodes = $exception === null ? $line : array_merge(array_slice($line, 0, 4), [$exception]);

    $timeOf = [];
    $noteOf = [];
    foreach ($events as $event) {
        $timeOf[$event['status']->value] = $event['occurredAt'] ?? null;
        $noteOf[$event['status']->value] = $event['description'] ?? '';
    }
    $currentOrdinal = $currentStatus->ordinal();
@endphp
<ol {{ $attributes->class('flex flex-col gap-md md:flex-row md:gap-0') }} data-progress-trail>
    @foreach ($nodes as $node)
        @php
            $reached = array_key_exists($node->value, $timeOf) || $node->ordinal() <= $currentOrdinal;
            $isCurrent = $node === $currentStatus;
            $time = $timeOf[$node->value] ?? null;
            $note = $noteOf[$node->value] ?? '';
        @endphp
        <li @if ($isCurrent) aria-current="step" @endif class="flex items-start gap-md md:flex-1 md:flex-col md:items-start md:gap-sm" data-node="{{ $node->value }}" data-reached="{{ $reached ? 'yes' : 'no' }}">
            <span class="mt-xs inline-flex size-5 shrink-0 items-center justify-center rounded-full border-2 text-xs {{ $reached ? ($exception === $node ? 'border-error bg-error text-white' : 'border-accent bg-accent text-white') : 'border-border bg-white text-transparent' }}" aria-hidden="true">&#10003;</span>
            <span class="min-w-0 text-sm">
                <span class="block font-semibold {{ $reached ? 'text-text-primary' : 'text-text-tertiary' }}">{{ status_label($node) }}@if ($isCurrent) <span class="ml-xs rounded border border-primary px-xs text-xs font-semibold text-primary">Current</span>@endif</span>
                @if ($note !== '')<span class="block text-xs text-text-secondary">{{ $note }}</span>@endif
                @if ($time)<time datetime="{{ $time }}" class="block text-xs text-text-secondary">{{ \Carbon\CarbonImmutable::parse($time)->timezone('Asia/Dhaka')->format('d M Y, h:i A') }}</time>@endif
            </span>
        </li>
    @endforeach
</ol>
