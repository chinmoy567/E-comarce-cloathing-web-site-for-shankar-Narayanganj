@extends('layouts.admin')

@section('title', $campaign ? 'Edit campaign' : 'New campaign')

{{-- The campaign form (13-homepage-cms §13.7). Times are Asia/Dhaka, stored in UTC. The theme is a fixed choice, never CSS. --}}
@php
    $tz = config('site.timezone', 'Asia/Dhaka');
    $local = fn ($date) => $date ? $date->setTimezone($tz)->format('Y-m-d\TH:i') : null;
    $hero = old('hero_content', $campaign?->hero_content ?? []);
    $theme = old('visual_theme', $campaign?->visual_theme ?? []);
    $input = 'mt-xs block min-h-11 w-full rounded border border-border bg-white px-md text-base focus:border-2 focus:border-primary focus:outline-none';
    $categoryOptions = $categories->map(fn ($c) => ['id' => $c->id, 'name' => ($c->parent_id ? '— ' : '').$c->name, 'slug' => $c->slug])->values();
@endphp

@section('content')
    <p class="text-sm"><a href="{{ route('admin.content.campaigns.index') }}" class="inline-flex min-h-11 items-center font-semibold text-primary hover:underline">← Campaigns</a></p>
    <div class="mt-sm flex flex-wrap items-center justify-between gap-md">
        <h1 class="text-2xl font-bold text-text-primary">{{ $campaign ? 'Edit campaign' : 'New campaign' }}</h1>
        @if ($campaign)
            <span class="inline-block rounded border border-border px-sm py-xs text-xs font-semibold text-text-primary">Status: {{ ucfirst(strtolower($display)) }}</span>
        @endif
    </div>
    @if ($errors->any())
        <p role="alert" class="mt-lg rounded border-2 border-error bg-white px-lg py-md text-sm text-error">Some fields need attention. They are marked below.</p>
    @endif

    <form method="POST" action="{{ $campaign ? route('admin.campaigns.update', $campaign->id) : route('admin.campaigns.store') }}" x-data="submitOnce" x-on:submit="start"
          class="mt-lg grid gap-md rounded border border-border bg-white p-lg md:grid-cols-2">
        @csrf
        @if ($campaign) @method('PATCH') @endif

        <x-field name="name" label="Name" maxlength="150" :value="$campaign?->name" hint="For example Eid Collection." />
        <x-field name="slug" label="Short name for the address" :required="false" maxlength="255" :value="$campaign?->slug" hint="Lowercase letters, numbers and dashes. Filled in from the name if empty." />

        <div class="md:col-span-2">
            <label for="description" class="block text-xs font-semibold text-text-primary">Description</label>
            <textarea id="description" name="description" rows="2" maxlength="2000" class="mt-xs block w-full rounded border border-border px-md py-sm text-base focus:border-2 focus:border-primary focus:outline-none">{{ old('description', $campaign?->description) }}</textarea>
            @error('description')<p class="mt-xs text-sm text-error">{{ $message }}</p>@enderror
        </div>

        <div>
            <label for="starts_at" class="block text-xs font-semibold text-text-primary">Starts</label>
            <input id="starts_at" name="starts_at" type="datetime-local" value="{{ old('starts_at', $local($campaign?->starts_at)) }}" class="{{ $input }}">
            <p class="mt-xs text-xs text-text-secondary">Times are Bangladesh time (Asia/Dhaka). Leave empty to start straight away.</p>
            @error('starts_at')<p class="mt-xs text-sm text-error">{{ $message }}</p>@enderror
        </div>
        <div>
            <label for="ends_at" class="block text-xs font-semibold text-text-primary">Ends</label>
            <input id="ends_at" name="ends_at" type="datetime-local" value="{{ old('ends_at', $local($campaign?->ends_at)) }}" class="{{ $input }}">
            @error('ends_at')<p class="mt-xs text-sm text-error">{{ $message }}</p>@enderror
        </div>
        <div>
            <label for="status" class="block text-xs font-semibold text-text-primary">Status</label>
            <select id="status" name="status" class="{{ $input }}">
                @foreach (['ACTIVE' => 'Active (follows its dates)', 'DRAFT' => 'Draft (not shown)', 'DISABLED' => 'Disabled'] as $v => $l)
                    <option value="{{ $v }}" @selected(old('status', $campaign?->status?->value ?? 'ACTIVE') === $v)>{{ $l }}</option>
                @endforeach
            </select>
            @error('status')<p class="mt-xs text-sm text-error">{{ $message }}</p>@enderror
        </div>

        <fieldset class="md:col-span-2 grid gap-md rounded border border-border p-lg md:grid-cols-2">
            <legend class="px-sm text-sm font-semibold text-text-primary">Banner content (optional)</legend>
            <p class="text-xs text-text-secondary md:col-span-2">Replaces the text and images of a linked hero banner, and the page title and description of the homepage while the campaign is live.</p>
            <x-field name="hero_content[title]" error-key="hero_content.title" label="Title" :required="false" maxlength="120" :value="$hero['title'] ?? null" />
            <x-field name="hero_content[subtitle]" error-key="hero_content.subtitle" label="Subtitle" :required="false" maxlength="200" :value="$hero['subtitle'] ?? null" />
            <x-field name="hero_content[ctaLabel]" error-key="hero_content.ctaLabel" label="Button label" :required="false" maxlength="100" :value="$hero['ctaLabel'] ?? null" />
            <x-field name="hero_content[ctaUrl]" error-key="hero_content.ctaUrl" label="Button link" :required="false" maxlength="2000" :value="$hero['ctaUrl'] ?? null" hint="A path on this site such as /category/eid, or an https:// address." />
            <x-admin.cms.image-upload name="hero_content[desktopImageUrl]" label="Desktop image" kind="campaign-hero" :url="$hero['desktopImageUrl'] ?? null" />
            <x-admin.cms.image-upload name="hero_content[mobileImageUrl]" label="Phone image" kind="campaign-hero" :url="$hero['mobileImageUrl'] ?? null" />
        </fieldset>

        <div>
            <label for="accent" class="block text-xs font-semibold text-text-primary">Accent colour</label>
            <select id="accent" name="visual_theme[accent]" class="{{ $input }}">
                <option value="">None</option>
                @foreach (['PRIMARY' => 'Brand red', 'DARK' => 'Dark', 'ACCENT' => 'Green'] as $v => $l)
                    <option value="{{ $v }}" @selected(($theme['accent'] ?? null) === $v)>{{ $l }}</option>
                @endforeach
            </select>
        </div>
        <div>
            <label for="treatment" class="block text-xs font-semibold text-text-primary">Banner style</label>
            <select id="treatment" name="visual_theme[treatment]" class="{{ $input }}">
                @foreach (['PLAIN' => 'Plain', 'BORDERED' => 'Bordered'] as $v => $l)
                    <option value="{{ $v }}" @selected(($theme['treatment'] ?? 'PLAIN') === $v)>{{ $l }}</option>
                @endforeach
            </select>
        </div>

        <div class="md:col-span-2 flex flex-wrap gap-sm">
            <button type="submit" x-bind:disabled="busy" class="inline-flex min-h-12 items-center rounded bg-primary px-2xl font-semibold text-white hover:bg-primary-hover disabled:opacity-60">Save campaign</button>
            <a href="{{ route('admin.content.campaigns.index') }}" class="inline-flex min-h-12 items-center rounded border border-border px-lg font-semibold text-text-primary hover:bg-surface">Cancel</a>
        </div>
    </form>

    @if ($campaign)
        <x-admin.cms.picker kind="products" title="Products" :action="route('admin.campaigns.products.sync', $campaign->id)"
            :lookup-url="route('admin.cms.lookups.products')" :selected="$selectedProducts" note="Products that belong to this campaign." />
        <x-admin.cms.picker kind="categories" title="Categories" :action="route('admin.campaigns.categories.sync', $campaign->id)"
            :options="$categoryOptions" :selected="$selectedCategories" note="Categories that belong to this campaign." />
    @endif
@endsection
