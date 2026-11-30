@extends('layouts.admin')

@section('title', $section ? 'Edit section' : 'Add section')

{{--
    The section editor (13-homepage-cms §13.4, §13.12). It shows only the fields that matter for the section type, which
    is chosen once and then read-only. Campaign and category are picked from lists, never typed as ids. Times are typed in
    Asia/Dhaka and stored in UTC. Every field is validated again by the server.
--}}
@php
    use App\Enums\SectionType;
    $labels = [
        'HERO' => ['Hero banner', 'A large promotional banner with a title, a short line and buttons.'],
        'CATEGORY_GRID' => ['Category grid', 'Cards that link to your categories.'],
        'PRODUCT_CAROUSEL' => ['Product list', 'A row of products, chosen automatically or by hand.'],
        'CAMPAIGN_BANNER' => ['Campaign banner', 'A full-width banner for one of your campaigns.'],
        'PROMO_BANNER' => ['Promo banner', 'A single offer strip, such as Special Offers.'],
        'CUSTOM_CONTENT' => ['Custom content', 'A block of text, such as Why shop with us.'],
    ];
    $tz = config('site.timezone', 'Asia/Dhaka');
    $local = fn ($date) => $date ? $date->setTimezone($tz)->format('Y-m-d\TH:i') : null;
    $cfg = old('content_config', $section?->content_config ?? []);
    $hasImages = $type && in_array($type->value, ['HERO', 'CAMPAIGN_BANNER', 'PROMO_BANNER'], true);
    $input = 'mt-xs block min-h-11 w-full rounded border border-border bg-white px-md text-base focus:border-2 focus:border-primary focus:outline-none';
    $categoryOptions = $categories->map(fn ($c) => ['id' => $c->id, 'name' => ($c->parent_id ? '— ' : '').$c->name, 'slug' => $c->slug])->values();
@endphp

@section('content')
    <p class="text-sm"><a href="{{ route('admin.content.homepage.index') }}" class="inline-flex min-h-11 items-center font-semibold text-primary hover:underline">← Homepage builder</a></p>

    @if (! $type)
        <h1 class="mt-sm text-2xl font-bold text-text-primary">Add a section</h1>
        <p class="mt-sm text-text-secondary">Choose what kind of section this is. You cannot change it afterwards.</p>
        <ul class="mt-lg grid gap-sm md:grid-cols-2">
            @foreach (SectionType::cases() as $case)
                <li>
                    <a href="{{ route('admin.content.homepage.create', ['type' => $case->value]) }}" class="block min-h-12 rounded border border-border bg-white p-lg hover:border-primary">
                        <span class="block font-semibold text-text-primary">{{ $labels[$case->value][0] }}</span>
                        <span class="mt-xs block text-sm text-text-secondary">{{ $labels[$case->value][1] }}</span>
                    </a>
                </li>
            @endforeach
        </ul>
    @else
        <div class="mt-sm flex flex-wrap items-center justify-between gap-md">
            <h1 class="text-2xl font-bold text-text-primary">{{ $section ? 'Edit section' : 'Add section' }}: {{ $labels[$type->value][0] }}</h1>
            @if ($section)
                <span class="inline-block rounded border border-border px-sm py-xs text-xs font-semibold text-text-primary">Status: {{ ucfirst(strtolower($display)) }}</span>
            @endif
        </div>
        @if ($errors->any())
            <p role="alert" class="mt-lg rounded border-2 border-error bg-white px-lg py-md text-sm text-error">Some fields need attention. They are marked below.</p>
        @endif

        <form method="POST" action="{{ $section ? route('admin.homepage.sections.update', $section->id) : route('admin.homepage.sections.store') }}"
              x-data="cmsSectionForm" x-on:submit="start"
              data-mode="{{ $cfg['mode'] ?? ($type === SectionType::PRODUCT_CAROUSEL ? 'AUTOMATIC' : ($type === SectionType::CATEGORY_GRID ? 'ALL_ACTIVE_TOP_LEVEL' : '')) }}"
              data-rule="{{ $cfg['rule'] ?? 'LATEST' }}" data-link-type="{{ $cfg['linkType'] ?? '' }}"
              class="mt-lg grid gap-md rounded border border-border bg-white p-lg md:grid-cols-2">
            @csrf
            @if ($section) @method('PATCH') @else <input type="hidden" name="section_type" value="{{ $type->value }}"> @endif

            <div class="md:col-span-2">
                <p class="text-xs font-semibold text-text-primary">Section type</p>
                <p class="mt-xs text-sm text-text-secondary">{{ $labels[$type->value][0] }} (fixed once created)</p>
            </div>

            <x-field name="title" label="Title" :required="false" :value="$section?->title" hint="Optional. Leave empty to show no heading." />
            <x-field name="subtitle" label="Subtitle" :required="false" :value="$section?->subtitle" hint="Optional short text." />

            {{-- ---- type-specific settings (content_config) ---- --}}
            @if ($type === SectionType::HERO)
                <div>
                    <label for="cc_overlay" class="block text-xs font-semibold text-text-primary">Text position</label>
                    <select id="cc_overlay" name="content_config[overlayPosition]" class="{{ $input }}">
                        @foreach (['left' => 'Left', 'center' => 'Centre', 'right' => 'Right'] as $v => $l)
                            <option value="{{ $v }}" @selected(($cfg['overlayPosition'] ?? 'left') === $v)>{{ $l }}</option>
                        @endforeach
                    </select>
                    @error('content_config.overlayPosition')<p class="mt-xs text-sm text-error">{{ $message }}</p>@enderror
                </div>
            @elseif ($type === SectionType::CATEGORY_GRID)
                <div>
                    <label for="cc_mode" class="block text-xs font-semibold text-text-primary">Which categories <span class="text-error" aria-hidden="true">*</span></label>
                    <select id="cc_mode" name="content_config[mode]" x-model="mode" class="{{ $input }}">
                        <option value="ALL_ACTIVE_TOP_LEVEL">All main categories</option>
                        <option value="MANUAL">Choose by hand</option>
                    </select>
                    @error('content_config.mode')<p class="mt-xs text-sm text-error">{{ $message }}</p>@enderror
                </div>
                <div>
                    <label for="cc_columns" class="block text-xs font-semibold text-text-primary">Columns on a computer</label>
                    <select id="cc_columns" name="content_config[columns]" class="{{ $input }}">
                        @foreach ([2, 3, 4] as $n)<option value="{{ $n }}" @selected((int) ($cfg['columns'] ?? 4) === $n)>{{ $n }}</option>@endforeach
                    </select>
                    @error('content_config.columns')<p class="mt-xs text-sm text-error">{{ $message }}</p>@enderror
                </div>
            @elseif ($type === SectionType::PRODUCT_CAROUSEL)
                <div>
                    <label for="cc_mode" class="block text-xs font-semibold text-text-primary">How to choose products <span class="text-error" aria-hidden="true">*</span></label>
                    <select id="cc_mode" name="content_config[mode]" x-model="mode" class="{{ $input }}">
                        <option value="AUTOMATIC">Automatic (by a rule)</option>
                        <option value="MANUAL">Choose by hand</option>
                    </select>
                    @error('content_config.mode')<p class="mt-xs text-sm text-error">{{ $message }}</p>@enderror
                </div>
                <fieldset x-bind:disabled="notAutomatic" x-show="automatic" class="contents">
                    <div>
                        <label for="cc_rule" class="block text-xs font-semibold text-text-primary">Rule</label>
                        <select id="cc_rule" name="content_config[rule]" x-model="rule" class="{{ $input }}">
                            @foreach (['LATEST' => 'Latest products', 'FEATURED' => 'Featured products', 'CATEGORY' => 'Products in a category', 'ON_SALE' => 'On sale'] as $v => $l)
                                <option value="{{ $v }}">{{ $l }}</option>
                            @endforeach
                        </select>
                        @error('content_config.rule')<p class="mt-xs text-sm text-error">{{ $message }}</p>@enderror
                    </div>
                    <div>
                        <label for="cc_limit" class="block text-xs font-semibold text-text-primary">How many products (1 to 24)</label>
                        <input id="cc_limit" name="content_config[limit]" type="number" min="1" max="24" value="{{ $cfg['limit'] ?? 8 }}" class="{{ $input }}">
                        @error('content_config.limit')<p class="mt-xs text-sm text-error">{{ $message }}</p>@enderror
                    </div>
                    <div>
                        <label for="cc_category" class="block text-xs font-semibold text-text-primary">Category <span x-show="categoryRule" class="text-error" aria-hidden="true">*</span></label>
                        <select id="cc_category" name="content_config[categoryId]" class="{{ $input }}">
                            <option value="">Any category</option>
                            @foreach ($categoryOptions as $c)<option value="{{ $c['id'] }}" @selected(($cfg['categoryId'] ?? null) === $c['id'])>{{ $c['name'] }}</option>@endforeach
                        </select>
                        <p class="mt-xs text-xs text-text-secondary">Required for the category rule. Optional for latest and featured.</p>
                        @error('content_config.categoryId')<p class="mt-xs text-sm text-error">{{ $message }}</p>@enderror
                    </div>
                </fieldset>
                <p x-show="manual" class="text-sm text-text-secondary md:col-span-2">Save the section, then choose its products below.</p>
            @elseif ($type === SectionType::CAMPAIGN_BANNER)
                <p class="text-sm text-text-secondary md:col-span-2">This banner shows the campaign chosen below. Pick the campaign, then add a link and an image if you want to override the campaign's own.</p>
            @elseif ($type === SectionType::PROMO_BANNER)
                <div>
                    <label for="cc_link" class="block text-xs font-semibold text-text-primary">What it links to</label>
                    <select id="cc_link" name="content_config[linkType]" x-model="linkType" class="{{ $input }}">
                        <option value="">Just the link below</option>
                        <option value="CATEGORY">A category</option>
                        <option value="COUPON">Show a coupon code</option>
                        <option value="URL">A web address</option>
                    </select>
                    @error('content_config.linkType')<p class="mt-xs text-sm text-error">{{ $message }}</p>@enderror
                </div>
                <div x-show="linksToCategory">
                    <label for="cc_promo_category" class="block text-xs font-semibold text-text-primary">Category</label>
                    <select id="cc_promo_category" name="content_config[categoryId]" x-bind:disabled="notLinksToCategory" x-on:change="categoryChosen" class="{{ $input }}">
                        <option value="">Choose a category</option>
                        @foreach ($categoryOptions as $c)<option value="{{ $c['id'] }}" data-slug="{{ $c['slug'] }}" @selected(($cfg['categoryId'] ?? null) === $c['id'])>{{ $c['name'] }}</option>@endforeach
                    </select>
                    @error('content_config.categoryId')<p class="mt-xs text-sm text-error">{{ $message }}</p>@enderror
                </div>
                <div x-show="linksToCoupon">
                    <label for="cc_coupon" class="block text-xs font-semibold text-text-primary">Coupon code to show</label>
                    <input id="cc_coupon" name="content_config[couponCode]" type="text" maxlength="64" x-bind:disabled="notLinksToCoupon" value="{{ $cfg['couponCode'] ?? '' }}" class="{{ $input }}">
                    <p class="mt-xs text-xs text-text-secondary">The code is only shown as text. The discount itself is set up under Coupons.</p>
                    @error('content_config.couponCode')<p class="mt-xs text-sm text-error">{{ $message }}</p>@enderror
                </div>
            @elseif ($type === SectionType::CUSTOM_CONTENT)
                <div class="md:col-span-2">
                    <label for="cc_body" class="block text-xs font-semibold text-text-primary">Content <span class="text-error" aria-hidden="true">*</span></label>
                    <textarea id="cc_body" name="content_config[body]" rows="8" maxlength="20000" required class="mt-xs block w-full rounded border border-border px-md py-sm text-base focus:border-2 focus:border-primary focus:outline-none">{{ $cfg['body'] ?? '' }}</textarea>
                    <p class="mt-xs text-xs text-text-secondary">Unsupported markup is removed when you save. Allowed: paragraphs, bold, italic, lists, headings and links.</p>
                    @error('content_config.body')<p class="mt-xs text-sm text-error">{{ $message }}</p>@enderror
                </div>
            @endif

            {{-- ---- links ---- --}}
            <x-field name="cta_label" label="Button label" :required="false" maxlength="100" :value="$section?->cta_label" hint="Needs a link." />
            <x-field name="cta_url" label="Button link" :required="false" maxlength="2000" :value="$section?->cta_url" hint="A path on this site such as /category/men, or an https:// address." />
            @if ($type === SectionType::HERO)
                <x-field name="secondary_cta_label" label="Second button label" :required="false" maxlength="100" :value="$section?->secondary_cta_label" />
                <x-field name="secondary_cta_url" label="Second button link" :required="false" maxlength="2000" :value="$section?->secondary_cta_url" />
            @endif

            {{-- ---- images ---- --}}
            @if ($hasImages)
                <div class="md:col-span-2 grid gap-md md:grid-cols-2">
                    <x-admin.cms.image-upload name="desktop_image_url" label="Desktop image" kind="section-desktop" :url="old('desktop_image_url', $section?->desktop_image_url)" />
                    <x-admin.cms.image-upload name="mobile_image_url" label="Phone image" kind="section-mobile" :url="old('mobile_image_url', $section?->mobile_image_url)" />
                    <p class="text-xs text-text-secondary md:col-span-2">If you add only one image, it is used on both desktop and phone.</p>
                </div>
            @endif

            {{-- ---- campaign and schedule ---- --}}
            <div>
                <label for="campaign_id" class="block text-xs font-semibold text-text-primary">Campaign @if ($type === SectionType::CAMPAIGN_BANNER)<span class="text-error" aria-hidden="true">*</span>@endif</label>
                <select id="campaign_id" name="campaign_id" class="{{ $input }}">
                    <option value="">No campaign</option>
                    @foreach ($campaigns as $campaign)
                        <option value="{{ $campaign->id }}" @selected(old('campaign_id', $section?->campaign_id) === $campaign->id)>{{ $campaign->name }}</option>
                    @endforeach
                </select>
                <p class="mt-xs text-xs text-text-secondary">The section is hidden whenever its campaign is hidden or outside its dates.</p>
                @error('campaign_id')<p class="mt-xs text-sm text-error">{{ $message }}</p>@enderror
            </div>
            <div>
                <label for="status" class="block text-xs font-semibold text-text-primary">Status</label>
                <select id="status" name="status" class="{{ $input }}">
                    @foreach (['DRAFT' => 'Draft (not shown)', 'ACTIVE' => 'Published', 'DISABLED' => 'Disabled'] as $v => $l)
                        <option value="{{ $v }}" @selected(old('status', $section?->status?->value ?? 'DRAFT') === $v)>{{ $l }}</option>
                    @endforeach
                </select>
                @error('status')<p class="mt-xs text-sm text-error">{{ $message }}</p>@enderror
            </div>
            <div>
                <label for="starts_at" class="block text-xs font-semibold text-text-primary">Show from</label>
                <input id="starts_at" name="starts_at" type="datetime-local" value="{{ old('starts_at', $local($section?->starts_at)) }}" class="{{ $input }}">
                <p class="mt-xs text-xs text-text-secondary">Times are Bangladesh time (Asia/Dhaka). Leave empty to start straight away.</p>
                @error('starts_at')<p class="mt-xs text-sm text-error">{{ $message }}</p>@enderror
            </div>
            <div>
                <label for="ends_at" class="block text-xs font-semibold text-text-primary">Show until</label>
                <input id="ends_at" name="ends_at" type="datetime-local" value="{{ old('ends_at', $local($section?->ends_at)) }}" class="{{ $input }}">
                <p class="mt-xs text-xs text-text-secondary">Leave empty to never end.</p>
                @error('ends_at')<p class="mt-xs text-sm text-error">{{ $message }}</p>@enderror
            </div>

            <div class="md:col-span-2 flex flex-wrap gap-sm">
                <button type="submit" x-bind:disabled="busy" class="inline-flex min-h-12 items-center rounded bg-primary px-2xl font-semibold text-white hover:bg-primary-hover disabled:opacity-60">
                    <span x-show="idle">Save section</span><span x-show="busy" x-cloak>Saving…</span>
                </button>
                <a href="{{ route('admin.content.homepage.index') }}" class="inline-flex min-h-12 items-center rounded border border-border px-lg font-semibold text-text-primary hover:bg-surface">Cancel</a>
            </div>
        </form>

        {{-- ---- ordered attachments (their own atomic save) ---- --}}
        @if ($section && $type === SectionType::PRODUCT_CAROUSEL)
            <x-admin.cms.picker kind="products" title="Products" :action="route('admin.homepage.sections.products.sync', $section->id)"
                :lookup-url="route('admin.cms.lookups.products')" :selected="$selectedProducts"
                note="Used when the section is set to choose by hand. Products that are inactive stay hidden until they are active again." />
        @endif
        @if ($section && $type === SectionType::CATEGORY_GRID)
            <x-admin.cms.picker kind="categories" title="Categories" :action="route('admin.homepage.sections.categories.sync', $section->id)"
                :options="$categoryOptions" :selected="$selectedCategories" note="Used when the section is set to choose by hand." />
        @endif
    @endif
@endsection
