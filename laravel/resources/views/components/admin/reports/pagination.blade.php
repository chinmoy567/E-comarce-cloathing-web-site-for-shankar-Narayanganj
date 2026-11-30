{{-- Previous / Next with "Page x of y" for one paginated report table (11-security-hardening §11.4). --}}
@props(['paginator'])
@php($paginator = $paginator->appends(request()->query()))
@if ($paginator->lastPage() > 1)
    <nav class="mt-md flex items-center justify-between gap-md text-sm" aria-label="Pagination">
        @if ($paginator->onFirstPage())
            <span class="inline-flex min-h-12 items-center rounded border border-border px-lg text-text-tertiary" aria-disabled="true">Previous</span>
        @else
            <a href="{{ $paginator->previousPageUrl() }}" rel="prev" class="inline-flex min-h-12 items-center rounded border border-border bg-white px-lg font-semibold text-text-primary hover:bg-surface">Previous</a>
        @endif
        <span class="text-text-secondary">Page {{ $paginator->currentPage() }} of {{ $paginator->lastPage() }}</span>
        @if ($paginator->hasMorePages())
            <a href="{{ $paginator->nextPageUrl() }}" rel="next" class="inline-flex min-h-12 items-center rounded border border-border bg-white px-lg font-semibold text-text-primary hover:bg-surface">Next</a>
        @else
            <span class="inline-flex min-h-12 items-center rounded border border-border px-lg text-text-tertiary" aria-disabled="true">Next</span>
        @endif
    </nav>
@endif
