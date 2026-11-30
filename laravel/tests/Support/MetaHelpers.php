<?php

namespace Tests\Support;

use App\Models\MetaPixel;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Spec 18 test helpers. No outside call is ever made: Graph API traffic goes through Http::fake, and SafeHttp's DNS
 * answer is pinned to a public address. Use with `uses(MetaHelpers::class)`.
 */
trait MetaHelpers
{
    public const TOKEN = 'EAAB-test-token-1234567890-abcdefghij-SECRET';

    protected function metaSetup(): void
    {
        config([
            'services.meta.base_url' => 'https://graph.facebook.com',
            'services.meta.graph_version' => 'v26.0',
            'services.meta.pixel_id' => null,
            'services.meta.access_token' => null,
            'services.meta.test_event_code' => null,
            'services.outbound_resolve' => ['graph.facebook.com' => ['203.0.113.20']],
        ]);
        Cache::flush();
        // Concurrency tests commit real rows (no rollback), so start from an empty Meta log and pixel list.
        \Illuminate\Support\Facades\DB::table('meta_event_log')->delete();
        \Illuminate\Support\Facades\DB::table('meta_pixels')->delete();
    }

    /** A fresh fake each time: Laravel keeps earlier stubs and the first match wins. */
    protected function fakeMeta(mixed $response = null): void
    {
        app()->forgetInstance(\Illuminate\Http\Client\Factory::class);
        Http::clearResolvedInstance(\Illuminate\Http\Client\Factory::class);
        Http::fake(['graph.facebook.com/*' => $response ?? Http::response(['events_received' => 1], 200)]);
    }

    protected function savePixel(string $pixelId = '111111111111111', array $extra = []): MetaPixel
    {
        return MetaPixel::factory()->create(array_merge(['pixel_id' => $pixelId, 'access_token_ciphertext' => self::TOKEN], $extra));
    }

    /** @return list<Request> every request that went to Meta */
    protected function metaRequests(): array
    {
        return collect(Http::recorded())->map(fn ($pair) => $pair[0])->filter(fn (Request $r) => str_contains($r->url(), 'graph.facebook.com'))->values()->all();
    }

    /** The one event inside the first Meta request. @return array<string, mixed> */
    protected function sentEvent(int $index = 0): array
    {
        return $this->metaRequests()[$index]->data()['data'][0];
    }
}
