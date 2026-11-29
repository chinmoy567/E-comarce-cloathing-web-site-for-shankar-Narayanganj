{{-- Storefront pagination: plain links, server-rendered, keeps the query string (withQueryString). --}}
@if ($paginator->hasPages())
    <nav aria-label="Pagination" class="mt-2xl flex items-center justify-between gap-sm text-sm">
        @if ($paginator->onFirstPage())
            <span class="inline-flex min-h-11 items-center rounded border border-border px-lg text-text-tertiary" aria-disabled="true">Previous</span>
        @else
            <a href="{{ $paginator->previousPageUrl() }}" rel="prev" class="inline-flex min-h-11 items-center rounded border border-primary px-lg font-semibold text-primary hover:bg-primary hover:text-white">Previous</a>
        @endif
        <span class="text-text-secondary">Page {{ $paginator->currentPage() }} of {{ $paginator->lastPage() }}</span>
        @if ($paginator->hasMorePages())
            <a href="{{ $paginator->nextPageUrl() }}" rel="next" class="inline-flex min-h-11 items-center rounded border border-primary px-lg font-semibold text-primary hover:bg-primary hover:text-white">Next</a>
        @else
            <span class="inline-flex min-h-11 items-center rounded border border-border px-lg text-text-tertiary" aria-disabled="true">Next</span>
        @endif
    </nav>
@endif
