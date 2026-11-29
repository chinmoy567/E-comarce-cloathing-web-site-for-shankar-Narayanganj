{{-- $items: [['name' => ..., 'url' => string|null]]; the last item is the current page. Home is always first. --}}
@props(['items' => []])

<nav aria-label="Breadcrumb" class="text-sm text-text-secondary">
    <ol class="flex flex-wrap items-center gap-x-sm gap-y-xs">
        <li><a href="{{ route('home') }}" class="hover:text-primary">Home</a></li>
        @foreach ($items as $item)
            <li aria-hidden="true">/</li>
            <li @if ($loop->last) aria-current="page" @endif>
                @if ($item['url'] ?? null)
                    <a href="{{ $item['url'] }}" class="hover:text-primary">{{ $item['name'] }}</a>
                @else
                    <span class="text-text-primary">{{ $item['name'] }}</span>
                @endif
            </li>
        @endforeach
    </ol>
</nav>
