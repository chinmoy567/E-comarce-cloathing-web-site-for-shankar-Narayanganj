{{--
    The Customer Risk panel (spec 16, 09-fraud-risk-check §7.7). It loads the cached result with GET when the page opens and never
    triggers the provider; only the button does, with POST. Everything shown comes from the server's RiskCheckResponse: the
    page does not work out the CONFIRMED/PROCESSING rule, the success rate or the risk band. Fields the provider did not return are
    left out, not shown as 0. The wording is "delivery-history indicators"; nothing here says or implies proven wrongdoing (§7.1).
--}}
<section class="mt-lg rounded border border-border bg-white p-lg" aria-labelledby="risk-heading" data-slot="customer-risk"
         x-data="customerRisk" data-url="{{ route('admin.orders.risk-check.show', $order->order_number) }}" data-fresh-url="{{ route('admin.orders.risk-check.store', $order->order_number) }}">
    <h2 id="risk-heading" class="font-semibold text-text-primary">Customer Risk</h2>

    <p x-show="loading" class="mt-md min-h-24 text-sm text-text-secondary" aria-busy="true">Loading customer risk&hellip;</p>

    <p x-show="forbidden" x-cloak class="mt-md text-sm text-text-secondary" role="alert">You do not have permission to view customer risk.</p>

    <div x-show="loadFailed" x-cloak class="mt-md" role="alert">
        <p class="text-sm text-error" x-text="loadError"></p>
        <button type="button" x-on:click="load" class="mt-sm inline-flex min-h-12 w-full items-center justify-center rounded border border-border px-lg font-semibold text-text-primary hover:bg-surface md:w-auto">Reload</button>
    </div>

    <div x-show="ready" x-cloak class="mt-md">
        <div x-show="hasResult" x-cloak>
            <div class="mb-md" x-show="show.LOW"><x-admin.risk-level-badge level="LOW" /></div>
            <div class="mb-md" x-show="show.MEDIUM" x-cloak><x-admin.risk-level-badge level="MEDIUM" /></div>
            <div class="mb-md" x-show="show.HIGH" x-cloak><x-admin.risk-level-badge level="HIGH" /></div>
            <div class="mb-md" x-show="show.UNKNOWN" x-cloak><x-admin.risk-level-badge level="UNKNOWN" /></div>
            <div class="mb-md" x-show="show.CHECK_FAILED" x-cloak><x-admin.risk-level-badge level="CHECK_FAILED" /></div>

            <dl class="grid grid-cols-1 gap-sm text-sm md:grid-cols-2">
                <div><dt class="text-text-secondary">Phone</dt><dd class="font-semibold text-text-primary" x-text="data.phoneNumber"></dd></div>
                <div x-show="has.totalOrders" x-cloak><dt class="text-text-secondary">Total Orders</dt><dd class="font-semibold text-text-primary" x-text="data.totalOrders"></dd></div>
                <div x-show="has.successfulOrders" x-cloak><dt class="text-text-secondary">Delivered</dt><dd class="font-semibold text-text-primary" x-text="data.successfulOrders"></dd></div>
                <div x-show="has.returnedOrders" x-cloak><dt class="text-text-secondary">Returned</dt><dd class="font-semibold text-text-primary" x-text="data.returnedOrders"></dd></div>
                <div x-show="has.successRatePercent" x-cloak><dt class="text-text-secondary">Success Rate</dt><dd class="font-semibold text-text-primary" x-text="successRate"></dd></div>
                <div x-show="has.riskScore" x-cloak><dt class="text-text-secondary">Risk Score</dt><dd class="font-semibold text-text-primary" x-text="data.riskScore"></dd></div>
                <div x-show="has.checkedAt" x-cloak><dt class="text-text-secondary">Last Checked</dt><dd class="font-semibold text-text-primary" x-text="checkedDate"></dd></div>
            </dl>
            <p x-show="has.checkedByUserIdentifier" x-cloak class="mt-sm text-xs text-text-secondary" x-text="checkedBy"></p>
        </div>

        <p x-show="hasMessage" x-cloak class="mt-md text-sm text-text-primary" role="status" x-text="data.message"></p>

        <p x-show="error" x-cloak class="mt-md text-sm text-error" role="alert" x-text="error"></p>

        <button type="button" x-on:click="check" x-bind:disabled="buttonDisabled" x-bind:aria-busy="busy" aria-describedby="risk-help"
                class="mt-md inline-flex min-h-12 w-full items-center justify-center rounded bg-primary px-lg font-semibold text-white hover:bg-primary-hover active:bg-primary-active disabled:opacity-60 md:w-auto">
            <span x-text="buttonLabel">Check Customer Risk</span>
        </button>
        <p id="risk-help" class="mt-sm text-xs text-text-secondary" x-text="helpText"></p>
        <p class="sr-only" role="status" x-text="announce"></p>
    </div>
</section>
