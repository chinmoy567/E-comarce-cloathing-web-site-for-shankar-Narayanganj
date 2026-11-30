<?php

namespace App\Services\Shipping;

use App\Enums\ShippingStrategy;
use App\Exceptions\ServiceUnavailable;
use App\Models\ShippingRate;
use App\Models\ShippingZone;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The single authority for "what does delivery cost" (spec 21). Pure and deterministic for a given
 * (address, subtotal, rate-table state, now): called twice in one transaction it returns the same number.
 * It reads the rate tables, so createOrder() (spec 11) calls it inside its own transaction and writes the
 * amount in the same statement as the order.
 *
 * Resolution: metro rule -> non-metro rule -> the default zone (the unique default_flag key guarantees one).
 * Falling through to the default is never silent: it is logged and, when asked, tallied for the admin screen.
 * Checkout is never blocked by an unmatched district. All arithmetic is whole paisa, as in the coupon engine.
 */
final class ShippingCalculator
{
    /** The tally key and text are bounded: a guest district is free text. */
    private const KEY_MAX = 120;

    private const TEXT_MAX = 150;

    public function computeShipping(ShippingInput $input): ShippingQuote
    {
        [$zone, $matched] = $this->resolveZone($input->district, $input->isMetropolitan);

        if (! $matched && $input->recordUnmatched) {
            $this->recordUnmatched($input->district);
        }

        $rate = ShippingRate::query()
            ->where('zone_id', $zone->id)
            ->where('effective_from', '<=', self::bindable($input->now))
            ->orderByDesc('effective_from')->orderByDesc('created_at')->orderByDesc('id')
            ->first() ?? throw ServiceUnavailable::withCode('SHIPPING_NOT_CONFIGURED', 'Delivery charge is not configured.');

        return $this->apply($zone, $rate, $input->merchandiseSubtotal);
    }

    /**
     * A timestamp for a datetime(6) comparison. The query builder binds a Carbon at whole-second precision, which
     * would hide a rate saved a few milliseconds ago until the next second; the microseconds are kept explicitly.
     */
    public static function bindable(\DateTimeInterface $at): string
    {
        return CarbonImmutable::instance($at)->utc()->format('Y-m-d H:i:s.u');
    }

    /** The key under which a district is matched and tallied: case- and space-insensitive. */
    public static function districtKey(string $district): string
    {
        return mb_substr(mb_strtolower(trim($district)), 0, self::KEY_MAX);
    }

    /** @return array{0: ShippingZone, 1: bool} the zone, and whether a district rule matched */
    private function resolveZone(string $district, bool $isMetropolitan): array
    {
        $key = self::districtKey($district);

        foreach ($isMetropolitan ? [true, false] : [false] as $metroOnly) {
            $zoneId = DB::table('shipping_zone_districts')
                ->where('district_key', $key)->where('metro_only', $metroOnly)->value('zone_id');
            if ($zoneId !== null) {
                return [ShippingZone::query()->findOrFail($zoneId), true];
            }
        }

        // Structurally always present once the migration has seeded the default zone; never charge 0 silently.
        $default = ShippingZone::query()->where('is_default', true)->first()
            ?? throw ServiceUnavailable::withCode('SHIPPING_NOT_CONFIGURED', 'Delivery charge is not configured.');

        return [$default, false];
    }

    private function apply(ShippingZone $zone, ShippingRate $rate, string $merchandiseSubtotal): ShippingQuote
    {
        $flat = Money::toMinor($rate->flat_amount);
        $subtotal = Money::toMinor($merchandiseSubtotal);

        [$amount, $free, $remaining] = match ($rate->strategy) {
            ShippingStrategy::FREE => [0, true, null],
            ShippingStrategy::FREE_OVER_THRESHOLD => $this->threshold($flat, $subtotal, Money::toMinor($rate->free_over_amount ?? '0')),
            ShippingStrategy::FLAT => [$flat, false, null],
        };

        return new ShippingQuote($zone->code, $zone->name, Money::fromMinor($amount), $free, $remaining === null ? null : Money::fromMinor($remaining));
    }

    /** Exactly at the threshold ships free; one taka below pays the flat amount. */
    private function threshold(int $flat, int $subtotal, int $threshold): array
    {
        return $subtotal >= $threshold ? [0, true, null] : [$flat, false, $threshold - $subtotal];
    }

    private function recordUnmatched(string $district): void
    {
        Log::warning('shipping.zone_unmatched', ['district' => mb_substr(trim($district), 0, self::TEXT_MAX)]);

        try {
            DB::statement(
                'INSERT INTO shipping_unmatched_districts (district_key, district_text, occurrences, first_seen_at, last_seen_at)
                 VALUES (?, ?, 1, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))
                 ON DUPLICATE KEY UPDATE occurrences = occurrences + 1, last_seen_at = UTC_TIMESTAMP(6)',
                [self::districtKey($district), mb_substr(trim($district), 0, self::TEXT_MAX)],
            );
        } catch (Throwable $e) {
            // The tally is a diagnostic; failing to write it must never fail the order.
            Log::error('shipping.unmatched_district_record_failed', ['exception' => $e::class]);
        }
    }
}
