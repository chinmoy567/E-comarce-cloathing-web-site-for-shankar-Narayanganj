<?php

namespace App\Support;

use App\Enums\MetaEvent;
use Illuminate\Support\Str;

/**
 * One source of truth for event names, currency and event_id generation (08-analytics-meta 6.9). The storefront
 * layout hands the same values to the browser as window.FRABRILIKE_META, so the two sides cannot drift.
 */
final class MetaEventContract
{
    /** 6.5: always BDT. */
    public const CURRENCY = 'BDT';

    /** UUID v4: the same strategy as the browser's crypto.randomUUID() (6.4). */
    public static function newEventId(): string
    {
        return (string) Str::uuid();
    }

    /**
     * The deterministic Purchase id (6.4). Built from the Order Number, never the internal id, so it can be shown to
     * the customer. The CAPI copy and a later Pixel copy carry the same value and Meta deduplicates them.
     */
    public static function purchaseEventId(string $orderNumber): string
    {
        return 'purchase:'.$orderNumber;
    }

    /** @return array{events: array<string, string>, currency: string} */
    public static function forBrowser(): array
    {
        $events = [];
        foreach (MetaEvent::cases() as $event) {
            $events[$event->name] = $event->value;
        }

        return ['events' => $events, 'currency' => self::CURRENCY];
    }
}
