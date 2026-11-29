<?php

namespace App\Support;

use Illuminate\Support\Facades\Log;

/**
 * The single place a wa.me link is built (12-whatsapp-contact §12.4-§12.7, spec 19).
 * Plain https://wa.me/<number>?text=<message>; no API, no endpoint. The number comes only
 * from config('site.whatsapp_number'). Unset or malformed means no link, so no button (fail closed).
 * The message carries product facts only, never customer data (§12.8).
 */
final class WhatsAppLink
{
    /** International format, digits only, no leading + (e.g. 8801XXXXXXXXX). */
    private const PATTERN = '/^[1-9]\d{7,15}$/';

    /** @var array{0: bool, 1: ?string}|null */
    private static ?array $resolved = null;

    public static function number(): ?string
    {
        if (self::$resolved === null || self::$resolved[0] !== true) {
            $raw = trim((string) config('site.whatsapp_number'));
            $number = preg_match(self::PATTERN, $raw) === 1 ? $raw : null;
            if ($raw !== '' && $number === null && app()->isLocal()) {
                Log::warning('[whatsapp] The WhatsApp number is set but not in international format (digits only, no leading +). The Chat on WhatsApp button will not render.');
            }
            self::$resolved = [true, $number];
        }

        return self::$resolved[1];
    }

    /** Forget the validated number (tests and long-lived workers only). */
    public static function flush(): void
    {
        self::$resolved = null;
    }

    public static function enabled(): bool
    {
        return self::number() !== null;
    }

    public static function build(string $productName, ?string $productSku, ?string $selectedSize, ?string $selectedColour, string $canonicalUrl): ?string
    {
        $number = self::number();
        if ($number === null) {
            return null;
        }

        $parts = ["Hello, I am interested in {$productName}."];
        if (filled($productSku)) {
            $parts[] = "Product ID: {$productSku}.";
        }
        $variantBits = array_values(array_filter([$selectedSize, $selectedColour], fn ($v) => filled($v)));
        if ($variantBits !== []) {
            $parts[] = implode(', ', $variantBits).'.';
        }
        $parts[] = 'Is this product available?';
        $parts[] = $canonicalUrl;

        return 'https://wa.me/'.$number.'?text='.rawurlencode(implode(' ', $parts));
    }
}
