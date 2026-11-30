{{--
    The shipment section of the order panel (spec 14). Everything shown or enabled here comes from ShipmentViewBuilder
    ($shipment): the buttons are its allowedActions, never a rule worked out in the browser. The server re-checks every
    action. No courier name is written in this file: the list comes from the registry (04-courier 4.9), and there is no
    credential field anywhere (4.8). Order, payment and shipment stay three separate badges (5.21.11).

    Inputs: $order, $shipment (ShipmentView array), $couriers (list of code/name), $callHistory (last courier calls).
--}}
@php
    $tz = config('site.timezone', 'Asia/Dhaka');
    $when = fn ($iso) => $iso ? \Illuminate\Support\Carbon::parse($iso)->setTimezone($tz)->format('j M Y, g:i a') : null;
    $actions = $shipment['allowedActions'];
    $status = $shipment['status'];
    $isCod = $order->payment_method->value === 'COD';
    $trackable = $shipment['trackingUrl'] !== null && str_starts_with($shipment['trackingUrl'], 'https://');
    $statusLabel = ucfirst(strtolower(str_replace('_', ' ', $order->order_status->value)));
@endphp

<section class="mt-lg rounded border border-border bg-white p-lg" aria-labelledby="shipment-heading" data-slot="shipment" data-shipment-status="{{ $status }}">
    <div class="flex flex-wrap items-center justify-between gap-sm">
        <h2 id="shipment-heading" class="font-semibold text-text-primary" tabindex="-1">Shipment</h2>
        @include('admin.orders._status-badge', ['kind' => 'shipment', 'value' => $status])
    </div>

    @if ($status === 'CREATING')
        {{-- The lock is the committed row, so this also covers a second tab or a reload during a slow courier call. --}}
        <p class="mt-md rounded border border-primary p-md text-sm text-text-primary" role="status" data-testid="shipment-creating">
            Creating shipment&hellip; The courier has been asked and has not answered yet. Reload in a few seconds.
        </p>
        <p class="mt-sm"><a href="{{ route('admin.orders.show', $order->order_number) }}" class="inline-flex min-h-12 items-center rounded border border-border px-lg font-semibold text-text-primary hover:bg-surface">Refresh</a></p>
    @endif

    {{-- A parcel exists (or is past that): the read-only card. --}}
    @if (! in_array($status, ['NOT_CREATED', 'CREATING', 'CREATION_FAILED'], true))
        <dl class="mt-md grid gap-sm text-sm sm:grid-cols-2 lg:grid-cols-3" data-testid="shipment-card">
            <div><dt class="text-text-secondary">Courier</dt><dd class="font-semibold text-text-primary">{{ $shipment['courierName'] ?? $shipment['courierCode'] }}</dd></div>
            <div class="min-w-0"><dt class="text-text-secondary">Parcel / Tracking ID</dt><dd class="break-all font-mono text-text-primary" data-testid="courier-order-id">{{ $shipment['courierOrderId'] ?? '—' }}</dd></div>
            <div><dt class="text-text-secondary">Cash to collect</dt><dd class="text-text-primary">{{ format_bdt($shipment['codAmount'] ?? 0) }}</dd></div>
            @if ($shipment['declaredWeightGrams'])
                <div><dt class="text-text-secondary">Declared weight</dt><dd class="text-text-primary">{{ number_format($shipment['declaredWeightGrams']) }} g</dd></div>
            @endif
            @if ($when($shipment['createdWithCourierAt']))
                <div><dt class="text-text-secondary">Created with courier</dt><dd class="text-text-primary">{{ $when($shipment['createdWithCourierAt']) }}</dd></div>
            @endif
            @if ($when($shipment['shippedAt']))
                <div><dt class="text-text-secondary">Handed over</dt><dd class="text-text-primary">{{ $when($shipment['shippedAt']) }}</dd></div>
            @endif
            @if ($when($shipment['cancelledWithCourierAt']))
                <div><dt class="text-text-secondary">Cancelled with courier</dt><dd class="text-text-primary">{{ $when($shipment['cancelledWithCourierAt']) }}</dd></div>
            @endif
        </dl>
        @if ($trackable)
            <p class="mt-sm"><a href="{{ $shipment['trackingUrl'] }}" target="_blank" rel="noopener noreferrer" class="inline-flex min-h-12 items-center text-primary hover:underline">Track on {{ $shipment['courierName'] ?? 'courier site' }}</a></p>
        @endif
        @if ($shipment['syncProblem'])
            <p class="mt-sm rounded border border-error p-md text-sm text-error" role="alert">Courier update needs attention: {{ $shipment['syncProblem'] }}</p>
        @endif
        @if (in_array('MARK_SHIPPED', $actions, true))
            <form method="POST" action="{{ route('admin.orders.shipment.mark-shipped', $order->order_number) }}" x-data="submitOnce" x-on:submit="start" class="mt-md sm:w-64">
                @csrf
                <x-button type="submit">Mark as shipped</x-button>
            </form>
            <p class="mt-xs text-xs text-text-secondary">Use this when the courier has collected the parcel.</p>
        @endif
    @endif

    {{-- Failure: the recorded error, then the ways out. The order and payment are untouched (4.11, 5.6, 5.21.5). --}}
    @if ($status === 'CREATION_FAILED')
        <div class="mt-md rounded border-2 border-error p-md" role="alert" data-testid="shipment-failed">
            <p class="font-semibold text-error">The shipment could not be created.</p>
            @if ($shipment['lastError'])
                <p class="mt-xs text-sm text-text-primary">{{ $shipment['lastError'] }}</p>
            @endif
            @if ($shipment['lastErrorAt'])
                <p class="mt-xs text-xs text-text-secondary">{{ $when($shipment['lastErrorAt']) }}@if ($shipment['lastErrorCourier']) &middot; {{ $couriers ? (collect($couriers)->firstWhere('code', $shipment['lastErrorCourier'])['name'] ?? $shipment['courierName']) : $shipment['courierName'] }}@endif</p>
            @endif
            <p class="mt-sm text-sm text-text-primary">The order is still {{ $statusLabel }}; no payment or order change was made.</p>
        </div>

        @if ($shipment['outcomeUnknown'])
            <p class="mt-md rounded border border-border bg-surface p-md text-sm text-text-primary" data-testid="outcome-unknown">
                The courier did not give a clear answer, so a parcel may already exist for this order. Check the courier's merchant panel.
                If you find the parcel, link it below. If there is none, confirm that when you retry.
            </p>
        @endif

        <div class="mt-md grid gap-lg lg:grid-cols-2">
            @if (in_array('RETRY_SHIPMENT', $actions, true))
                <form method="POST" action="{{ route('admin.orders.shipment.retry', $order->order_number) }}" x-data="submitOnce" x-on:submit="start" class="space-y-sm" data-testid="retry-form">
                    @csrf
                    <h3 class="text-sm font-semibold text-text-primary">Try again with {{ $shipment['courierName'] ?? 'the same courier' }}</h3>
                    @if ($shipment['outcomeUnknown'])
                        <label class="flex min-h-12 items-start gap-sm text-sm text-text-primary">
                            <input type="checkbox" name="confirmNoExistingParcel" value="1" class="mt-xs size-5">
                            <span>I checked the courier's merchant panel and there is no parcel for this order.</span>
                        </label>
                    @endif
                    @if ($shipment['retryMayDuplicate'])
                        <p class="text-xs text-error">This courier cannot be searched by order number, so retrying can create a second parcel. Only retry after checking.</p>
                    @endif
                    <x-button type="submit">Retry shipment</x-button>
                </form>
            @endif

            @if (in_array('CHANGE_COURIER', $actions, true))
                <form method="POST" action="{{ route('admin.orders.shipment.change-courier', $order->order_number) }}" x-data="submitOnce" x-on:submit="start" class="space-y-sm" data-testid="change-form">
                    @csrf
                    <fieldset>
                        <legend class="text-sm font-semibold text-text-primary">Use a different courier</legend>
                        @foreach ($couriers as $courier)
                            @continue($courier['code'] === $shipment['courierCode'])
                            <label class="mt-xs flex min-h-12 cursor-pointer items-center gap-sm rounded border border-border px-md text-text-primary">
                                <input type="radio" name="courierCode" value="{{ $courier['code'] }}" required class="size-5">
                                <span>{{ $courier['name'] }}</span>
                            </label>
                        @endforeach
                    </fieldset>
                    @if ($shipment['outcomeUnknown'])
                        <label class="flex min-h-12 items-start gap-sm text-sm text-text-primary">
                            <input type="checkbox" name="confirmNoExistingParcel" value="1" class="mt-xs size-5">
                            <span>I checked the first courier's merchant panel and there is no parcel for this order.</span>
                        </label>
                    @endif
                    <x-button type="submit">Create with this courier</x-button>
                </form>
            @endif
        </div>

        @if (in_array('LINK_EXISTING_PARCEL', $actions, true))
            <form method="POST" action="{{ route('admin.orders.shipment.link', $order->order_number) }}" x-data="submitOnce" x-on:submit="start" class="mt-lg space-y-sm" data-testid="link-form">
                @csrf
                <h3 class="text-sm font-semibold text-text-primary">The parcel already exists at the courier</h3>
                <label for="courierOrderId" class="block text-xs font-semibold text-text-primary">Consignment ID, exactly as the courier shows it</label>
                <input id="courierOrderId" name="courierOrderId" type="text" required minlength="4" maxlength="64" autocomplete="off"
                       class="block min-h-12 w-full rounded border border-border px-md font-mono text-base sm:w-80 focus:border-2 focus:border-primary focus:outline-none">
                <div class="sm:w-64"><x-button type="submit">Link this parcel</x-button></div>
            </form>
        @endif
    @endif

    {{-- Nothing created yet. --}}
    @if ($status === 'NOT_CREATED')
        @if (in_array('CREATE_SHIPMENT', $actions, true))
            @if ($couriers === [])
                <p class="mt-md text-sm text-text-secondary" data-testid="no-couriers">No couriers are enabled.
                    @can('courier.manage') <a href="{{ route('admin.couriers.settings') }}" class="text-primary hover:underline">Enable one in Courier settings.</a>@else Ask an administrator to enable one in Courier settings.@endcan
                </p>
            @else
                <form method="POST" action="{{ route('admin.orders.shipment.store', $order->order_number) }}" x-data="submitOnce" x-on:submit="start" class="mt-md space-y-md" data-testid="create-form">
                    @csrf
                    <fieldset>
                        <legend class="text-sm font-semibold text-text-primary">Courier</legend>
                        @foreach ($couriers as $courier)
                            <label class="mt-xs flex min-h-12 cursor-pointer items-center gap-sm rounded border border-border px-md text-text-primary" data-testid="courier-option">
                                <input type="radio" name="courierCode" value="{{ $courier['code'] }}" required class="size-5">
                                <span>{{ $courier['name'] }}</span>
                            </label>
                        @endforeach
                    </fieldset>
                    <p class="text-sm text-text-secondary" data-testid="cod-line">
                        @if ($isCod) The courier will collect {{ format_bdt($order->total_amount) }} from the customer.
                        @else Prepaid by bKash: the courier collects nothing ({{ format_bdt(0) }}).
                        @endif
                        Name, phone, address and items are sent from the order; there is nothing to copy by hand.
                    </p>
                    <x-button type="submit">Create Shipment</x-button>
                </form>
            @endif
        @else
            <p class="mt-md text-sm text-text-secondary" data-testid="shipment-not-ready">
                @if (\App\Services\Courier\ShipmentService::readiness($order) === 'ORDER_NOT_READY_FOR_SHIPMENT')
                    No shipment yet. One can be created once the order is Confirmed.
                @elseif (\App\Services\Courier\ShipmentService::readiness($order) === 'PAYMENT_NOT_VERIFIED')
                    No shipment yet. The bKash payment must be verified first.
                @else
                    No shipment yet. You do not have permission to create one.
                @endif
            </p>
        @endif
    @endif

    {{-- The last courier calls: operation, outcome and time. Never the payload, never customer data. --}}
    @if ($callHistory !== [])
        <details class="mt-lg" data-testid="courier-history">
            <summary class="inline-flex min-h-12 cursor-pointer items-center text-sm font-semibold text-text-primary">Courier call history</summary>
            <ul class="mt-xs divide-y divide-border text-sm">
                @foreach ($callHistory as $call)
                    <li class="py-sm">
                        <span class="font-semibold">{{ ucfirst(strtolower($call['operation'])) }}</span>
                        <span class="{{ $call['succeeded'] ? 'text-text-primary' : 'text-error' }}">{{ $call['succeeded'] ? 'succeeded' : 'failed' }}</span>
                        <span class="text-text-secondary">&middot; {{ $when($call['createdAt']) }}@if ($call['durationMs'] !== null) &middot; {{ $call['durationMs'] }} ms @endif</span>
                        @if ($call['errorMessage']) <span class="block text-text-secondary">{{ $call['errorMessage'] }}</span> @endif
                    </li>
                @endforeach
            </ul>
        </details>
    @endif
</section>
