<?php

namespace App\Services\Meta;

use App\Models\MetaPixel;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Where Meta events go. Every enabled meta_pixels row is a destination with its own token. When the table holds no rows
 * at all, META_PIXEL_ID + META_CAPI_ACCESS_TOKEN from .env are the one destination, so an install that never used the
 * admin page keeps working. Rows that exist but are all disabled mean "send nowhere": the owner switched tracking off.
 * Tokens are decrypted per call and never cached; only the public pixel ids are.
 */
final class MetaTargets
{
    private const PUBLIC_CACHE_KEY = 'meta.public_pixel_ids';

    /** @return list<MetaTarget> */
    public function resolve(): array
    {
        if (MetaPixel::query()->count() === 0) {
            $pixel = (string) config('services.meta.pixel_id');
            $token = (string) config('services.meta.access_token');
            $code = config('services.meta.test_event_code');

            return $pixel !== '' && $token !== ''
                ? [new MetaTarget($pixel, $token, is_string($code) && $code !== '' ? $code : null)]
                : [];
        }

        return MetaPixel::query()->where('is_enabled', true)->orderBy('created_at')->orderBy('id')->get()
            ->map(function (MetaPixel $row): MetaTarget {
                try {
                    return new MetaTarget($row->pixel_id, (string) $row->access_token_ciphertext, $row->test_event_code);
                } catch (DecryptException) {
                    // Never log the ciphertext; the pixel id is enough to find the row.
                    Log::error('meta pixel token could not be decrypted', ['pixel_id' => $row->pixel_id]);

                    return new MetaTarget($row->pixel_id, null, null, 'Saved token could not be decrypted. Re-enter the token.');
                }
            })->all();
    }

    /**
     * Pixel ids for the browser Pixel (not secret, 6.7). Cached for a minute; an admin write clears it.
     *
     * @return list<string>
     */
    public function publicPixelIds(): array
    {
        return Cache::remember(self::PUBLIC_CACHE_KEY, 60, function (): array {
            if (MetaPixel::query()->count() === 0) {
                $id = (string) config('services.meta.pixel_id');

                return preg_match('/^[0-9]{5,20}$/', $id) === 1 ? [$id] : [];
            }

            return MetaPixel::query()->where('is_enabled', true)->orderBy('created_at')->orderBy('id')->pluck('pixel_id')->all();
        });
    }

    public static function forgetPublicCache(): void
    {
        Cache::forget(self::PUBLIC_CACHE_KEY);
    }
}
