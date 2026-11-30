<?php

namespace App\Services\Shipping;

use App\Enums\ActorType;
use App\Enums\ShippingStrategy;
use App\Exceptions\Conflict;
use App\Exceptions\NotFound;
use App\Exceptions\ValidationFailed;
use App\Models\ShippingRate;
use App\Models\ShippingZone;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Admin management of the shipping zone and rate table (spec 21, system.configure). Every write runs in one
 * transaction with its audit row: a shipping-rate change moves money and must be attributable. Zones, districts
 * and rates are never hard-deleted. A rate change is an INSERT with a newer effective_from, and a district is
 * removed by replacing the zone's district list.
 */
final class ShippingZoneService
{
    public function __construct(private readonly AuditLogger $audit) {}

    // ---- reading ---------------------------------------------------------------------------

    /**
     * Every zone with its districts and current rate, in display order.
     *
     * @return list<array{zone: ShippingZone, districts: list<array{district: string, metro_only: bool}>, rate: ?ShippingRate}>
     */
    public function listZones(?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();
        $zones = ShippingZone::query()->orderBy('sort_order')->orderBy('code')->get();
        $districts = DB::table('shipping_zone_districts')->orderByRaw('LOWER(district)')->orderByDesc('metro_only')->get()->groupBy('zone_id');

        return $zones->map(fn (ShippingZone $zone) => [
            'zone' => $zone,
            'districts' => ($districts[$zone->id] ?? collect())->map(fn ($d) => ['district' => $d->district, 'metro_only' => (bool) $d->metro_only])->all(),
            'rate' => $this->currentRate($zone->id, $now),
        ])->all();
    }

    public function find(string $id): ShippingZone
    {
        return ShippingZone::query()->find($id) ?? throw new NotFound('Shipping zone not found.');
    }

    public function currentRate(string $zoneId, ?CarbonImmutable $now = null): ?ShippingRate
    {
        return ShippingRate::query()->where('zone_id', $zoneId)->where('effective_from', '<=', ShippingCalculator::bindable($now ?? CarbonImmutable::now()))
            ->orderByDesc('effective_from')->orderByDesc('created_at')->orderByDesc('id')->first();
    }

    public function rates(string $zoneId, int $pageSize, int $page): LengthAwarePaginator
    {
        $this->find($zoneId);

        return ShippingRate::query()->where('shipping_rates.zone_id', $zoneId)
            ->leftJoin('users', 'users.id', '=', 'shipping_rates.created_by')
            ->select('shipping_rates.*', 'users.user_identifier as created_by_identifier')
            ->orderByDesc('effective_from')->orderByDesc('shipping_rates.created_at')->orderByDesc('shipping_rates.id')
            ->paginate($pageSize, ['*'], 'page', $page);
    }

    /** Districts that fell through to the default zone. A text that now has a mapping is left out, so mapping it clears it. */
    public function unmatched(int $pageSize, int $page): LengthAwarePaginator
    {
        return DB::table('shipping_unmatched_districts as u')
            ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('shipping_zone_districts as d')->whereColumn('d.district_key', 'u.district_key'))
            ->orderByDesc('u.last_seen_at')
            ->paginate($pageSize, ['u.*'], 'page', $page);
    }

    // ---- writing ---------------------------------------------------------------------------

    /**
     * @param  array{code: string, name: string, sort_order?: int, districts?: list<array{district: string, metro_only: bool}>, rate?: array}  $data
     */
    public function createZone(User $actor, array $data): ShippingZone
    {
        $districts = $this->cleanDistricts($data['districts'] ?? []);
        if ($districts !== [] && empty($data['rate'])) {
            throw ValidationFailed::withCode('VALIDATION_ERROR', 'A rate is required when districts are assigned.', [['field' => 'rate', 'message' => 'Required when districts are assigned.']]);
        }

        return DB::transaction(function () use ($actor, $data, $districts) {
            try {
                $zone = ShippingZone::query()->create(['code' => $data['code'], 'name' => $data['name'], 'sort_order' => $data['sort_order'] ?? 0]);
            } catch (UniqueConstraintViolationException) {
                throw Conflict::withCode('SHIPPING_ZONE_CODE_EXISTS', 'A zone with this code already exists.');
            }
            $rate = ! empty($data['rate']) ? $this->insertRate($actor, $zone->id, $data['rate']) : null;
            $this->replaceDistricts($zone->id, $districts);

            $this->record($actor, 'shipping_zone', $zone->id, 'shipping_zone_created', null, [
                'code' => $zone->code, 'name' => $zone->name, 'districts' => $districts, 'rate' => $this->rateSnapshot($rate),
            ]);

            return $zone;
        });
    }

    /** @param  array{name?: string, sort_order?: int, districts?: list<array{district: string, metro_only: bool}>}  $data  districts is the FULL replacement list */
    public function updateZone(User $actor, string $id, array $data): ShippingZone
    {
        $districts = array_key_exists('districts', $data) ? $this->cleanDistricts($data['districts']) : null;

        return DB::transaction(function () use ($actor, $id, $data, $districts) {
            $zone = ShippingZone::query()->whereKey($id)->lockForUpdate()->first() ?? throw new NotFound('Shipping zone not found.');
            $before = ['name' => $zone->name, 'sort_order' => $zone->sort_order, 'districts' => $this->districtsOf($id)];

            if ($districts !== null && $districts !== [] && $this->currentRate($id) === null) {
                throw ValidationFailed::withCode('VALIDATION_ERROR', 'Set a rate before assigning districts to this zone.', [['field' => 'districts', 'message' => 'This zone has no rate yet.']]);
            }

            $zone->fill(array_intersect_key($data, ['name' => 1, 'sort_order' => 1]))->save();
            if ($districts !== null) {
                $this->replaceDistricts($id, $districts);
            }

            $this->record($actor, 'shipping_zone', $id, 'shipping_zone_updated', $before, [
                'name' => $zone->name, 'sort_order' => $zone->sort_order, 'districts' => $this->districtsOf($id),
            ]);

            return $zone->refresh();
        });
    }

    /** Maps one more district to a zone (the "Add to a zone" action on an unmatched district). The zone keeps its other districts. */
    public function addDistrict(User $actor, string $zoneId, string $district, bool $metroOnly): ShippingZone
    {
        return DB::transaction(function () use ($actor, $zoneId, $district, $metroOnly) {
            ShippingZone::query()->whereKey($zoneId)->lockForUpdate()->first() ?? throw new NotFound('Shipping zone not found.');

            return $this->updateZone($actor, $zoneId, ['districts' => [...$this->districtsOf($zoneId), ['district' => $district, 'metro_only' => $metroOnly]]]);
        });
    }

    /** Swaps the default zone in one transaction, so the single-default unique key stays valid. */
    public function makeDefault(User $actor, string $id): ShippingZone
    {
        return DB::transaction(function () use ($actor, $id) {
            // Lock every zone row in a fixed order, so two admins swapping at once queue instead of colliding.
            $zones = ShippingZone::query()->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $target = $zones[$id] ?? throw new NotFound('Shipping zone not found.');
            if ($target->is_default) {
                return $target;
            }
            if ($this->currentRate($id) === null) {
                throw ValidationFailed::withCode('VALIDATION_ERROR', 'Set a rate before making this zone the default.', [['field' => 'id', 'message' => 'This zone has no rate yet.']]);
            }
            $previous = $zones->first(fn (ShippingZone $z) => $z->is_default);

            DB::table('shipping_zones')->where('is_default', true)->update(['is_default' => false]);
            DB::table('shipping_zones')->where('id', $id)->update(['is_default' => true]);

            $this->record($actor, 'shipping_zone', $id, 'shipping_default_zone_changed', ['code' => $previous?->code], ['code' => $target->code]);

            return $target->refresh();
        });
    }

    /** Supersedes the zone's rate: a new row with a newer effective_from, never a mutation. */
    public function createRate(User $actor, string $zoneId, array $data): ShippingRate
    {
        return DB::transaction(function () use ($actor, $zoneId, $data) {
            $zone = ShippingZone::query()->whereKey($zoneId)->lockForUpdate()->first() ?? throw new NotFound('Shipping zone not found.');
            $previous = $this->currentRate($zoneId);
            $rate = $this->insertRate($actor, $zoneId, $data);

            $this->record($actor, 'shipping_rate', $rate->id, 'shipping_rate_changed',
                ['zone_code' => $zone->code] + ($this->rateSnapshot($previous) ?? []),
                ['zone_code' => $zone->code] + $this->rateSnapshot($rate));

            return $rate;
        });
    }

    // ---- internals -------------------------------------------------------------------------

    /** FREE stores 0 (flat_amount is NOT NULL); only a threshold rate keeps free_over_amount. */
    private function insertRate(User $actor, string $zoneId, array $data): ShippingRate
    {
        $strategy = ShippingStrategy::from($data['strategy']);

        return ShippingRate::query()->create([
            'zone_id' => $zoneId,
            'strategy' => $strategy,
            'flat_amount' => $strategy === ShippingStrategy::FREE ? '0.00' : ($data['flat_amount'] ?? '0.00'),
            'free_over_amount' => $strategy === ShippingStrategy::FREE_OVER_THRESHOLD ? $data['free_over_amount'] : null,
            // The application clock, the same one the calculator reads, so the rate is visible to the very next request.
            'effective_from' => CarbonImmutable::now(),
            'created_by' => $actor->id,
        ])->refresh();
    }

    /** @return list<array{district: string, metro_only: bool}> */
    private function cleanDistricts(array $districts): array
    {
        $seen = [];
        $clean = [];
        foreach ($districts as $row) {
            $district = trim((string) $row['district']);
            $metro = (bool) ($row['metro_only'] ?? false);
            $key = ShippingCalculator::districtKey($district).'|'.(int) $metro;
            if (isset($seen[$key])) {
                throw ValidationFailed::withCode('VALIDATION_ERROR', 'A district appears more than once in this list.', [['field' => 'districts', 'message' => '"'.$district.'" is listed twice.']]);
            }
            $seen[$key] = true;
            $clean[] = ['district' => $district, 'metro_only' => $metro];
        }

        return $clean;
    }

    /** A district already mapped to another zone at the same metro specificity is a 409 through the unique key. */
    private function replaceDistricts(string $zoneId, array $districts): void
    {
        DB::table('shipping_zone_districts')->where('zone_id', $zoneId)->delete();
        foreach ($districts as $row) {
            try {
                DB::table('shipping_zone_districts')->insert(['zone_id' => $zoneId, 'district' => $row['district'], 'metro_only' => $row['metro_only']]);
            } catch (UniqueConstraintViolationException) {
                throw Conflict::withCode('SHIPPING_DISTRICT_MAPPED', '"'.$row['district'].'" is already assigned to another zone.');
            }
        }
    }

    /** @return list<array{district: string, metro_only: bool}> */
    private function districtsOf(string $zoneId): array
    {
        return DB::table('shipping_zone_districts')->where('zone_id', $zoneId)->orderByRaw('LOWER(district)')->orderByDesc('metro_only')->get()
            ->map(fn ($d) => ['district' => $d->district, 'metro_only' => (bool) $d->metro_only])->all();
    }

    private function rateSnapshot(?ShippingRate $rate): ?array
    {
        return $rate === null ? null : [
            'strategy' => $rate->strategy->value, 'flat_amount' => $rate->flat_amount, 'free_over_amount' => $rate->free_over_amount,
        ];
    }

    private function record(User $actor, string $type, string $id, string $action, ?array $previous, ?array $new): void
    {
        $this->audit->append([
            'entity_type' => $type, 'entity_id' => $id, 'action' => $action,
            'previous_value' => $previous, 'new_value' => $new,
            'actor_user_id' => $actor->id, 'actor_type' => ActorType::USER,
        ]);
    }
}
