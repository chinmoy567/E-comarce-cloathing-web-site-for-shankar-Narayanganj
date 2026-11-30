@extends('layouts.admin')

@section('title', 'Campaigns')

{{-- The campaigns list (13-homepage-cms §13.12): schedule, computed status, and the sections that use each campaign. --}}
@php
    $tz = config('site.timezone', 'Asia/Dhaka');
    $tone = fn (string $s) => match ($s) {
        'ACTIVE' => 'border-success text-text-primary',
        'SCHEDULED' => 'border-primary text-primary',
        'DISABLED' => 'border-error text-error',
        default => 'border-border text-text-secondary',
    };
@endphp

@section('content')
    <div class="flex flex-wrap items-center justify-between gap-md">
        <h1 class="text-2xl font-bold text-text-primary">Campaigns</h1>
        <a href="{{ route('admin.content.campaigns.create') }}" class="inline-flex min-h-12 items-center rounded bg-primary px-lg font-semibold text-white hover:bg-primary-hover">New campaign</a>
    </div>
    <p class="mt-sm text-sm text-text-secondary">A campaign is a themed period such as Eid or Winter. Sections linked to a campaign show only while the campaign is live.</p>

    @if ($campaigns->isEmpty())
        <p class="mt-2xl rounded border border-border bg-white p-lg text-text-secondary">No campaigns yet.</p>
    @else
        <ul class="mt-2xl flex flex-col gap-sm" aria-label="Campaigns">
            @foreach ($campaigns as $campaign)
                @php($display = \App\Services\Cms\CampaignService::displayStatus($campaign, $now))
                <li class="rounded border border-border bg-white p-lg" data-testid="campaign-row">
                    <div class="flex flex-wrap items-start justify-between gap-md">
                        <div class="min-w-0">
                            <a href="{{ route('admin.content.campaigns.edit', $campaign->id) }}" class="font-semibold text-primary hover:underline">{{ $campaign->name }}</a>
                            <p class="text-sm text-text-secondary">{{ $campaign->slug }}</p>
                            <p class="mt-xs text-sm text-text-secondary">
                                {{ $campaign->starts_at ? $campaign->starts_at->setTimezone($tz)->format('j M Y, g:i a') : 'No start' }}
                                to {{ $campaign->ends_at ? $campaign->ends_at->setTimezone($tz)->format('j M Y, g:i a') : 'no end' }}
                            </p>
                            <p class="mt-xs text-sm text-text-secondary">
                                Sections:
                                @forelse ($campaign->sections as $section)
                                    <a href="{{ route('admin.content.homepage.edit', $section->id) }}" class="font-semibold text-primary hover:underline">{{ $section->title ?: ucwords(strtolower(str_replace('_', ' ', $section->section_type->value))) }}</a>@unless ($loop->last), @endunless
                                @empty
                                    none
                                @endforelse
                            </p>
                        </div>
                        <span class="inline-block rounded border px-sm py-xs text-xs font-semibold {{ $tone($display) }}" data-status="{{ $display }}">Status: {{ ucfirst(strtolower($display)) }}</span>
                    </div>
                    <div class="mt-md flex flex-wrap items-center gap-sm">
                        <a href="{{ route('admin.content.campaigns.edit', $campaign->id) }}" class="inline-flex min-h-12 items-center rounded border border-border px-lg text-sm font-semibold text-text-primary hover:bg-surface">Edit</a>
                        <details class="ml-auto">
                            <summary class="inline-flex min-h-12 cursor-pointer items-center rounded border border-error px-lg text-sm font-semibold text-error hover:bg-surface">Delete</summary>
                            <div role="alertdialog" aria-label="Delete {{ $campaign->name }}" class="mt-sm rounded border-2 border-error bg-white p-lg">
                                <p class="text-sm text-text-primary">Delete this campaign? Its sections are kept, but they will no longer belong to it. This cannot be undone.</p>
                                <form method="POST" action="{{ route('admin.campaigns.destroy', $campaign->id) }}" x-data="submitOnce" x-on:submit="start" class="mt-md">
                                    @csrf @method('DELETE')
                                    <button type="submit" x-bind:disabled="busy" class="inline-flex min-h-12 items-center rounded bg-error px-lg text-sm font-semibold text-white disabled:opacity-60">Yes, delete</button>
                                </form>
                            </div>
                        </details>
                    </div>
                </li>
            @endforeach
        </ul>
        <div class="mt-lg">{{ $campaigns->links() }}</div>
    @endif
@endsection
