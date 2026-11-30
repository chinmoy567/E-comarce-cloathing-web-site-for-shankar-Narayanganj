@extends('layouts.admin')

@section('title', 'Homepage builder')

{{--
    The Homepage Builder (13-homepage-cms §13.12). Every control is a plain form, so it works without JavaScript:
    Move up / Move down post the COMPLETE new order in one request, Publish / Disable / Enable change the stored
    status, Delete asks inside the page. The label on each row is the server's computed displayStatus.
--}}
@php
    $tone = fn (string $s) => match ($s) {
        'ACTIVE' => 'border-success text-text-primary',
        'SCHEDULED' => 'border-primary text-primary',
        'DISABLED' => 'border-error text-error',
        default => 'border-border text-text-secondary',
    };
    $typeLabel = fn ($t) => ucwords(strtolower(str_replace('_', ' ', $t->value)));
    $tz = config('site.timezone', 'Asia/Dhaka');
    $count = count($orderedIds);
@endphp

@section('content')
    <div class="flex flex-wrap items-center justify-between gap-md">
        <h1 class="text-2xl font-bold text-text-primary">Homepage builder</h1>
        <div class="flex flex-wrap gap-sm">
            <a href="{{ route('admin.content.homepage.preview') }}" class="inline-flex min-h-12 items-center rounded border border-text-primary px-lg font-semibold text-text-primary hover:bg-surface">Preview</a>
            <a href="{{ route('admin.content.homepage.create') }}" class="inline-flex min-h-12 items-center rounded bg-primary px-lg font-semibold text-white hover:bg-primary-hover">+ Add section</a>
        </div>
    </div>
    <p class="mt-sm text-sm text-text-secondary">Sections show on the homepage from the top down. Only published sections inside their dates are visible to customers. {{ $count }} of {{ $limit }} used.</p>

    @if ($rows->isEmpty())
        <p class="mt-2xl rounded border border-border bg-white p-lg text-text-secondary">No sections yet. <a href="{{ route('admin.content.homepage.create') }}" class="font-semibold text-primary hover:underline">Add the first one</a>.</p>
    @else
        <ul class="mt-2xl flex flex-col gap-sm" aria-label="Homepage sections in display order">
            @foreach ($rows as $row)
                @php
                    $s = $row['model'];
                    $position = array_search($s->id, $orderedIds, true);
                    $name = $s->title ?: $typeLabel($s->section_type);
                    $swap = function (int $to) use ($orderedIds, $position) {
                        $ids = $orderedIds;
                        [$ids[$position], $ids[$to]] = [$ids[$to], $ids[$position]];

                        return $ids;
                    };
                    $stored = $s->status->value;
                @endphp
                <li class="rounded border border-border bg-white p-lg" data-testid="section-row" data-section-id="{{ $s->id }}">
                    <div class="flex flex-wrap items-start justify-between gap-md">
                        <div class="min-w-0">
                            <p class="font-semibold text-text-primary">
                                <span class="text-text-secondary">{{ $position + 1 }}.</span>
                                <a href="{{ route('admin.content.homepage.edit', $s->id) }}" class="text-primary hover:underline">{{ $name }}</a>
                            </p>
                            <p class="mt-xs text-sm text-text-secondary">
                                {{ $typeLabel($s->section_type) }}
                                @if ($s->campaign) · Campaign: {{ $s->campaign->name }} @endif
                                @if ($s->starts_at || $s->ends_at)
                                    · {{ $s->starts_at ? $s->starts_at->setTimezone($tz)->format('j M Y, g:i a') : 'now' }} to {{ $s->ends_at ? $s->ends_at->setTimezone($tz)->format('j M Y, g:i a') : 'no end' }}
                                @endif
                            </p>
                        </div>
                        <span class="inline-block rounded border px-sm py-xs text-xs font-semibold {{ $tone($row['display']) }}" data-status="{{ $row['display'] }}">Status: {{ ucfirst(strtolower($row['display'])) }}</span>
                    </div>

                    <div class="mt-md flex flex-wrap items-center gap-sm">
                        <a href="{{ route('admin.content.homepage.edit', $s->id) }}" class="inline-flex min-h-12 items-center rounded border border-border px-lg text-sm font-semibold text-text-primary hover:bg-surface">Edit</a>

                        @if ($stored === 'DRAFT' || $stored === 'DISABLED')
                            <form method="POST" action="{{ route('admin.homepage.sections.update', $s->id) }}" x-data="submitOnce" x-on:submit="start">
                                @csrf @method('PATCH')
                                <input type="hidden" name="status" value="ACTIVE">
                                <button type="submit" x-bind:disabled="busy" class="inline-flex min-h-12 items-center rounded bg-primary px-lg text-sm font-semibold text-white hover:bg-primary-hover disabled:opacity-60">{{ $stored === 'DRAFT' ? 'Publish' : 'Enable' }}</button>
                            </form>
                        @else
                            <form method="POST" action="{{ route('admin.homepage.sections.update', $s->id) }}" x-data="submitOnce" x-on:submit="start">
                                @csrf @method('PATCH')
                                <input type="hidden" name="status" value="DISABLED">
                                <button type="submit" x-bind:disabled="busy" class="inline-flex min-h-12 items-center rounded border border-border px-lg text-sm font-semibold text-text-primary hover:bg-surface disabled:opacity-60">Disable</button>
                            </form>
                        @endif

                        @foreach ([['up', $position - 1, 'Move up', '↑'], ['down', $position + 1, 'Move down', '↓']] as [$dir, $to, $verb, $arrow])
                            @if ($to >= 0 && $to < $count)
                                <form method="POST" action="{{ route('admin.homepage.sections.reorder') }}" x-data="submitOnce" x-on:submit="start">
                                    @csrf
                                    @foreach ($swap($to) as $id)<input type="hidden" name="section_ids[]" value="{{ $id }}">@endforeach
                                    <button type="submit" x-bind:disabled="busy" aria-label="{{ $verb }}: {{ $name }}" class="inline-flex size-12 items-center justify-center rounded border border-border text-lg font-semibold text-text-primary hover:bg-surface disabled:opacity-60">{{ $arrow }}</button>
                                </form>
                            @else
                                <span aria-hidden="true" class="inline-flex size-12 items-center justify-center rounded border border-border text-lg text-text-tertiary opacity-50">{{ $arrow }}</span>
                            @endif
                        @endforeach

                        <details class="ml-auto">
                            <summary class="inline-flex min-h-12 cursor-pointer items-center rounded border border-error px-lg text-sm font-semibold text-error hover:bg-surface">Delete</summary>
                            <div role="alertdialog" aria-label="Delete {{ $name }}" class="mt-sm rounded border-2 border-error bg-white p-lg">
                                <p class="text-sm text-text-primary">Delete this section? This cannot be undone.</p>
                                <form method="POST" action="{{ route('admin.homepage.sections.destroy', $s->id) }}" x-data="submitOnce" x-on:submit="start" class="mt-md">
                                    @csrf @method('DELETE')
                                    <button type="submit" x-bind:disabled="busy" class="inline-flex min-h-12 items-center rounded bg-error px-lg text-sm font-semibold text-white disabled:opacity-60">Yes, delete</button>
                                </form>
                            </div>
                        </details>
                    </div>
                </li>
            @endforeach
        </ul>
        <div class="mt-lg">{{ $page->links() }}</div>
    @endif
@endsection
