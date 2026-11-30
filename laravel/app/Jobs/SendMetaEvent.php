<?php

namespace App\Jobs;

use App\Services\Meta\MetaCapiClient;
use App\Services\Meta\MetaUserData;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * One Meta Conversions API event, sent from the database queue by the scheduler (spec 18, spec 23 section 10).
 *
 * $tries = 1 overrides the scheduler's global --tries, so the queue never re-runs a send: a timeout may mean Meta
 * accepted the event, and a retry would double-count (08-analytics-meta 6.8). The job carries the event payload and the
 * already-hashed user data, never an access token: the client reads the token when it sends.
 */
final class SendMetaEvent implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 30;

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, string>  $user  MetaUserData::toArray()
     */
    public function __construct(
        public array $payload,
        public array $user,
        public ?string $orderId = null,
        public ?string $value = null,
        public bool $exactlyOnce = false,
    ) {}

    public function handle(MetaCapiClient $client): void
    {
        $client->sendEvent($this->payload, MetaUserData::fromArray($this->user), $this->orderId, $this->value, $this->exactlyOnce);
    }
}
