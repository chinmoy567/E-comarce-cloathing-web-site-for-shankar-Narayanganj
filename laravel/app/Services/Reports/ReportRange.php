<?php

namespace App\Services\Reports;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Validator;

/**
 * A bounded report range (spec 20 "Shared query contract"). `from` and `to` are Asia/Dhaka calendar days, both
 * inclusive. Dhaka is UTC+6 with no daylight saving, so a Dhaka day is the exact UTC window
 * [from 00:00 +06:00, (to + 1 day) 00:00 +06:00), which is what the queries bind: no CONVERT_TZ (shared MySQL hosts
 * often lack the time-zone tables) and the orders.created_at index stays usable.
 */
final class ReportRange
{
    public const TIMEZONE = 'Asia/Dhaka';

    private function __construct(public readonly string $from, public readonly string $to) {}

    public static function of(string $from, string $to): self
    {
        return new self($from, $to);
    }

    /** The last $days Dhaka days including today. */
    public static function lastDays(int $days): self
    {
        $today = CarbonImmutable::now(self::TIMEZONE)->startOfDay();

        return new self($today->subDays($days - 1)->toDateString(), $today->toDateString());
    }

    /**
     * The range presets of the selector (Asia/Dhaka calendar days): label => range.
     *
     * @return array<string, self>
     */
    public static function presets(): array
    {
        $today = CarbonImmutable::now(self::TIMEZONE)->startOfDay();

        return [
            'Today' => new self($today->toDateString(), $today->toDateString()),
            '7 days' => self::lastDays(7),
            '30 days' => self::lastDays(30),
            'This month' => new self($today->startOfMonth()->toDateString(), $today->toDateString()),
        ];
    }

    public static function today(): string
    {
        return CarbonImmutable::now(self::TIMEZONE)->toDateString();
    }

    public static function maxDays(): int
    {
        return (int) config('frabrilike.reports.max_range_days', 366);
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{0: ?self, 1: ?array{code: string, field: string, message: string}}
     */
    public static function check(array $input): array
    {
        $v = Validator::make($input, [
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d'],
        ], ['required' => 'Required.', 'date_format' => 'Use an ISO date (YYYY-MM-DD).']);

        if ($v->fails()) {
            $field = (string) array_key_first($v->errors()->messages());

            return [null, ['code' => 'VALIDATION_ERROR', 'field' => $field, 'message' => (string) $v->errors()->first($field)]];
        }

        $from = (string) $input['from'];
        $to = (string) $input['to'];
        // date_format accepts 2026-02-30 in some PHP builds as an overflow; round-trip to be exact.
        foreach (['from' => $from, 'to' => $to] as $field => $value) {
            if (CarbonImmutable::createFromFormat('!Y-m-d', $value)->toDateString() !== $value) {
                return [null, ['code' => 'VALIDATION_ERROR', 'field' => $field, 'message' => 'Not a valid calendar date.']];
            }
        }

        if ($from > $to) {
            return [null, ['code' => 'VALIDATION_ERROR', 'field' => 'from', 'message' => 'The start date must be on or before the end date.']];
        }

        $range = new self($from, $to);
        if ($range->days() > self::maxDays()) {
            return [null, ['code' => 'RANGE_TOO_LARGE', 'field' => 'to', 'message' => 'Choose a range of '.self::maxDays().' days or fewer.']];
        }

        return [$range, null];
    }

    /** Whole days, inclusive of both ends. */
    public function days(): int
    {
        return (int) CarbonImmutable::parse($this->from)->diffInDays(CarbonImmutable::parse($this->to)) + 1;
    }

    /** Inclusive start of the first Dhaka day, as a UTC instant. */
    public function startUtc(): CarbonImmutable
    {
        return CarbonImmutable::parse($this->from.' 00:00:00', self::TIMEZONE)->utc();
    }

    /** Exclusive end: the start of the day after `to`, as a UTC instant. */
    public function endUtc(): CarbonImmutable
    {
        return CarbonImmutable::parse($this->to.' 00:00:00', self::TIMEZONE)->addDay()->utc();
    }

    /** @return array{from: string, to: string} */
    public function toArray(): array
    {
        return ['from' => $this->from, 'to' => $this->to];
    }
}
