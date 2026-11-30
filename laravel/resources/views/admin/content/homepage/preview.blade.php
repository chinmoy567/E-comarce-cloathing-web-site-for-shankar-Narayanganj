@extends('layouts.storefront')

{{--
    The authenticated preview (13-homepage-cms §13.12): the same <x-home.*> components as the public page, through the
    same partial, with each section tagged by its computed status. Served only on this admin route: no public URL, no
    query-string variant of "/", noindex, and no-store.
--}}
@section('title', 'Homepage preview')

@push('seo')
    <meta name="robots" content="noindex, nofollow">
@endpush

@section('content')
    <div class="sticky top-0 z-30 border-b-2 border-primary bg-white px-lg py-md" role="status">
        <div class="mx-auto flex max-w-page flex-wrap items-center justify-between gap-md">
            <p class="font-semibold text-text-primary">Preview: not live. Customers only see published sections inside their dates.</p>
            <a href="{{ route('admin.content.homepage.index') }}" class="inline-flex min-h-12 items-center rounded border border-text-primary px-lg font-semibold text-text-primary hover:bg-surface">Back to builder</a>
        </div>
    </div>

    @if ($homepage['sections'] === [])
        <p class="mx-auto mt-2xl max-w-page px-lg text-text-secondary">No sections yet.</p>
    @else
        @include('partials.home-sections', ['sections' => $homepage['sections'], 'preview' => true])
    @endif
@endsection
