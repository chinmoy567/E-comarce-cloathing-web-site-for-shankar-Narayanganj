{{--
    Async CSV export (spec 20, 11-security-hardening §11.4). This only shows the lifecycle: the server queues the file and,
    when it is ready, issues a short-lived signed link. Behaviour lives in resources/js/reports.js (Alpine CSP build).
--}}
@props(['report', 'from', 'to'])
<div x-data="reportExport" data-create-url="{{ route('admin.reports.exports.store') }}" data-show-url="{{ url('/admin/reports/exports') }}" data-report="{{ $report }}" data-from="{{ $from }}" data-to="{{ $to }}" class="w-full md:w-auto" data-testid="export">
    <button type="button" x-on:click="start" x-show="canStart" class="inline-flex min-h-12 w-full items-center justify-center rounded border border-secondary bg-white px-lg font-semibold text-secondary hover:bg-surface md:w-auto">
        <span x-text="buttonLabel">Export CSV</span>
    </button>
    <button type="button" disabled aria-busy="true" x-show="isPending" x-cloak class="inline-flex min-h-12 w-full items-center justify-center rounded border border-border bg-surface px-lg font-semibold text-text-secondary md:w-auto">Preparing export…</button>
    <div x-show="isReady" x-cloak>
        <a x-bind:href="url" rel="noopener" class="inline-flex min-h-12 w-full items-center justify-center rounded bg-primary px-lg font-semibold text-white hover:bg-primary-hover md:w-auto">Download CSV</a>
        <p class="mt-xs text-xs text-text-secondary">This link expires shortly. <button type="button" x-on:click="refreshLink" class="inline-flex min-h-11 items-center text-primary hover:underline">Get new link</button></p>
    </div>
    <p x-show="hasMessage" x-cloak x-text="message" role="alert" class="mt-xs text-sm text-error"></p>
</div>
