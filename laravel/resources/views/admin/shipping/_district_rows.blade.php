{{--
    The district rows of a zone form (spec 21). $districts is the zone's current list. Blank rows are for adding; a
    district is removed by clearing its name. The whole list is sent on save and replaces the zone's list.
--}}
@php
    $rows = old('districts', array_map(fn ($d) => ['district' => $d['district'], 'metro_only' => $d['metro_only']], $districts));
    $rows = array_values($rows);
    $blank = max(0, 5 - max(0, count($rows) - count($districts)));
    for ($i = 0; $i < $blank; $i++) {
        $rows[] = ['district' => '', 'metro_only' => false];
    }
@endphp

<fieldset class="md:col-span-2">
    <legend class="text-xs font-semibold text-text-primary">Districts</legend>
    <p class="mt-xs text-xs text-text-secondary">Type a district name exactly as customers choose it. Tick "Metro only" to apply only to city (Thana) addresses. To remove a district, clear its name.</p>
    @error('districts')<p class="mt-xs text-sm text-error">{{ $message }}</p>@enderror

    <div class="mt-sm space-y-sm" data-testid="district-rows">
        @foreach ($rows as $i => $row)
            <div class="grid items-start gap-sm sm:grid-cols-[1fr_auto]">
                <div>
                    <label for="district-{{ $i }}" class="sr-only">District {{ $i + 1 }}</label>
                    <input id="district-{{ $i }}" name="districts[{{ $i }}][district]" type="text" maxlength="100" value="{{ $row['district'] ?? '' }}" placeholder="District name"
                           class="block min-h-11 w-full rounded border px-md text-base focus:border-2 focus:border-primary focus:outline-none @error('districts.'.$i.'.district') border-2 border-error @else border-border @enderror">
                    @error('districts.'.$i.'.district')<p class="mt-xs text-sm text-error">{{ $message }}</p>@enderror
                </div>
                <label class="inline-flex min-h-11 items-center gap-sm text-sm text-text-primary">
                    <input type="hidden" name="districts[{{ $i }}][metro_only]" value="0">
                    <input type="checkbox" name="districts[{{ $i }}][metro_only]" value="1" @checked(! empty($row['metro_only'])) class="size-5"> Metro only
                </label>
            </div>
        @endforeach
    </div>
</fieldset>
