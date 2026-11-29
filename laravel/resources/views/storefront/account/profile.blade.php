@extends('layouts.storefront')

@section('title', 'Profile and address')

@push('seo')
    <meta name="robots" content="noindex, nofollow">
@endpush

@section('content')
    <section class="mx-auto w-full max-w-narrow px-lg py-3xl">
        @include('storefront.account._nav')
        <h1 class="text-2xl font-bold text-text-primary">Profile and delivery address</h1>

        @unless ($completeness['complete'])
            <div role="status" class="mt-lg rounded border border-warning bg-white px-lg py-md text-sm text-text-primary">
                <p class="font-semibold">Still needed before you can order with this account:</p>
                <ul class="mt-xs list-disc pl-2xl">
                    @foreach ($completeness['missingFields'] as $field)
                        <li>{{ ['fullName' => 'Full name', 'phoneNumber' => 'Mobile number', 'division' => 'Division', 'district' => 'District', 'areaUnit' => 'Upazila / Thana', 'wardUnit' => 'Union / Ward', 'detailedAddress' => 'Detailed address'][$field] ?? $field }}</li>
                    @endforeach
                </ul>
            </div>
        @endunless

        <form method="POST" action="{{ route('account.profile.update') }}" novalidate x-data="submitOnce" x-on:submit="start"
              class="mt-2xl space-y-lg rounded border border-border bg-white p-lg">
            @csrf
            @method('PATCH')
            <x-field name="full_name" label="Full name" :value="$customer->full_name" autocomplete="name" />
            <x-button>Save name</x-button>
        </form>

        <form method="POST" action="{{ route('account.addresses.update') }}" novalidate x-data="addressForm" x-on:submit="start"
              data-division="{{ old('division', $customer->division) }}" data-district="{{ old('district', $customer->district) }}"
              class="mt-2xl space-y-lg rounded border border-border bg-white p-lg">
            @csrf
            @method('PUT')
            <h2 class="text-lg font-semibold text-text-primary">Delivery address</h2>

            <div>
                <label for="division" class="block text-xs font-semibold text-text-primary">Division <span class="text-error" aria-hidden="true">*</span></label>
                <select id="division" name="division" required x-model="division" x-on:change="divisionChanged"
                        class="mt-xs block min-h-11 w-full rounded border px-md text-base focus:border-2 focus:border-primary focus:outline-none @error('division') border-2 border-error @else border-border @enderror">
                    <option value="">Choose a division</option>
                    @foreach ($geography as $g)
                        <option value="{{ $g['name'] }}" @selected(old('division', $customer->division) === $g['name'])>{{ $g['name'] }}</option>
                    @endforeach
                </select>
                @error('division')<p class="mt-xs text-sm text-error">{{ $message }}</p>@enderror
            </div>

            <div>
                <label for="district" class="block text-xs font-semibold text-text-primary">District <span class="text-error" aria-hidden="true">*</span></label>
                <select id="district" name="district" required x-model="district"
                        class="mt-xs block min-h-11 w-full rounded border px-md text-base focus:border-2 focus:border-primary focus:outline-none @error('district') border-2 border-error @else border-border @enderror">
                    <option value="">Choose a district</option>
                    @foreach ($geography as $g)
                        @foreach ($g['districts'] as $d)
                            <option value="{{ $d }}" data-division="{{ $g['name'] }}" @selected(old('district', $customer->district) === $d && old('division', $customer->division) === $g['name'])>{{ $d }}</option>
                        @endforeach
                    @endforeach
                </select>
                @error('district')<p class="mt-xs text-sm text-error">{{ $message }}</p>@enderror
            </div>

            <div>
                <label for="area_unit_type" class="block text-xs font-semibold text-text-primary">Area type <span class="text-error" aria-hidden="true">*</span></label>
                <select id="area_unit_type" name="area_unit_type" required class="mt-xs block min-h-11 w-full rounded border border-border px-md text-base focus:border-2 focus:border-primary focus:outline-none">
                    @foreach ($areaTypes as $t)
                        <option value="{{ $t->value }}" @selected(old('area_unit_type', $customer->area_unit_type->value) === $t->value)>{{ $t === \App\Enums\AreaUnitType::THANA ? 'Thana (city)' : 'Upazila (rural)' }}</option>
                    @endforeach
                </select>
            </div>
            <x-field name="area_unit_name" label="Upazila / Thana" :value="$customer->area_unit_name" />

            <div>
                <label for="ward_unit_type" class="block text-xs font-semibold text-text-primary">Ward type <span class="text-error" aria-hidden="true">*</span></label>
                <select id="ward_unit_type" name="ward_unit_type" required class="mt-xs block min-h-11 w-full rounded border border-border px-md text-base focus:border-2 focus:border-primary focus:outline-none">
                    @foreach ($wardTypes as $t)
                        <option value="{{ $t->value }}" @selected(old('ward_unit_type', $customer->ward_unit_type->value) === $t->value)>{{ $t === \App\Enums\WardUnitType::WARD ? 'Ward (city)' : 'Union (rural)' }}</option>
                    @endforeach
                </select>
            </div>
            <x-field name="ward_unit_name" label="Union / Ward" :value="$customer->ward_unit_name" />

            <x-field name="detailed_address" label="Detailed address" :value="$customer->detailed_address" maxlength="500" hint="House, road, area" autocomplete="street-address" />
            <x-field name="postal_code" label="Postal code (optional)" :value="$customer->postal_code" :required="false" maxlength="20" autocomplete="postal-code" inputmode="numeric" />
            <x-button>Save address</x-button>
        </form>
    </section>
@endsection