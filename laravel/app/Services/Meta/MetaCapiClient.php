<?php

namespace App\Services\Meta;

use App\Enums\MetaEventStatus;
use App\Models\MetaEventLog;
use App\Support\SafeHttp;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The only class that reads a Conversions API access token (08-analytics-meta 6.7). It sends one event to every
 * destination and never throws to its caller: every failure is caught, logged and recorded per pixel (6.8). One pixel
 * failing never blocks another. There is no retry: a timeout may mean Meta accepted the event, so a blind retry could
 * double-count (6.8). The event_id is identical for every pixel, so each pixel still deduplicates its browser copy
 * against this server copy (6.4).
 *
 * Payload keys (snake_case, Meta's names): event_name, event_id, event_time, event_source_url, content_type,
 * content_ids, contents, content_name, content_category, search_string, num_items, value, currency.
 */
final class MetaCapiClient
{
    /** Meta's own request ceiling is generous; ours is short so a slow Graph API cannot hold a queue worker (6.8). */
    private const TIMEOUT_SECONDS = 3;

    public function __construct(private readonly MetaTargets $targets) {}

    /**
     * @param  array<string, mixed>  $payload
     * @param  bool  $exactlyOnce  Purchase only: claim the (order, pixel) slot before each send, so every pixel gets a given
     *                             order's Purchase at most once (6.3). The unique purchase_once_key index is the guard.
     */
    public function sendEvent(array $payload, MetaUserData $user, ?string $orderId = null, ?string $value = null, bool $exactlyOnce = false): void
    {
        try {
            $targets = $this->targets->resolve();
        } catch (Throwable $e) {
            // The destination list itself is unreadable (database down): nothing can be sent or recorded.
            Log::error('meta capi destinations unavailable', ['event_id' => $payload['event_id'] ?? null, 'error' => $e::class]);

            return;
        }

        $base = [
            'event_id' => (string) $payload['event_id'],
            'event_name' => (string) $payload['event_name'],
            'order_id' => $orderId,
            'value_amount' => $value ?? (isset($payload['value']) ? (string) $payload['value'] : null),
        ];

        if ($targets === []) {
            // No destination: still record it (and, for a Purchase, claim the slot so a second emission cannot slip through).
            $this->record($base + ['pixel_id' => null], $exactlyOnce && $orderId !== null, MetaEventStatus::SKIPPED, null, null);

            return;
        }

        foreach ($targets as $target) {
            try {
                $row = $base + ['pixel_id' => $target->pixelId];
                $claimed = null;
                if ($exactlyOnce && $orderId !== null) {
                    $claimed = $this->claim($row);
                    if ($claimed === null) {
                        continue; // this pixel already has this order's Purchase
                    }
                }

                $outcome = $target->error !== null
                    ? ['status' => MetaEventStatus::FAILED, 'http' => null, 'error' => $target->error]
                    : $this->post($target, $payload, $user);

                $this->finish($row, $claimed, $outcome['status'], $outcome['http'], $outcome['error']);
            } catch (Throwable $e) {
                Log::error('meta capi send crashed', ['event_id' => $base['event_id'], 'pixel_id' => $target->pixelId, 'error' => $e::class]);
            }
        }
    }

    /**
     * One HTTP call to one pixel. Never throws. Also used by the admin "Send test event" action.
     *
     * @param  array<string, mixed>  $payload
     * @return array{status: MetaEventStatus, http: ?int, error: ?string}
     */
    public function post(MetaTarget $target, array $payload, MetaUserData $user): array
    {
        $version = (string) config('services.meta.graph_version');
        $url = rtrim((string) config('services.meta.base_url'), '/')."/{$version}/{$target->pixelId}/events";

        // Meta's documented call takes access_token as a request parameter. It goes in the POST body, not the URL, so it
        // never lands in an access log.
        $body = [
            'access_token' => $target->accessToken,
            'data' => [[
                'event_name' => $payload['event_name'],
                'event_id' => $payload['event_id'],
                'event_time' => $payload['event_time'],
                // Required by the Conversions API for every server event; every event here comes from the website.
                'action_source' => 'website',
                'event_source_url' => $payload['event_source_url'] ?? null,
                'user_data' => $user->toArray(),
                'custom_data' => $this->customData($payload),
            ]],
        ];
        if ($target->testEventCode !== null) {
            // Beside `data`, per Meta's "Using the API" docs. Must be absent in production so events count normally.
            $body['test_event_code'] = $target->testEventCode;
        }

        try {
            $response = SafeHttp::client($url)->timeout(self::TIMEOUT_SECONDS)->asJson()->post($url, $body);
            if ($response->successful()) {
                return ['status' => MetaEventStatus::SENT, 'http' => $response->status(), 'error' => null];
            }

            $message = $this->redact(mb_substr((string) $response->body(), 0, 500), (string) $target->accessToken);
            Log::error('meta capi request failed', ['event_id' => $payload['event_id'], 'pixel_id' => $target->pixelId, 'status' => $response->status(), 'error' => $message]);

            return ['status' => MetaEventStatus::FAILED, 'http' => $response->status(), 'error' => $message];
        } catch (Throwable $e) {
            $message = $this->redact(mb_substr($e->getMessage(), 0, 500), (string) $target->accessToken);
            Log::error('meta capi send error', ['event_id' => $payload['event_id'], 'pixel_id' => $target->pixelId, 'error' => $message]);

            return ['status' => MetaEventStatus::FAILED, 'http' => null, 'error' => $message];
        }
    }

    /** @param array<string, mixed> $payload @return array<string, mixed> */
    private function customData(array $payload): array
    {
        $keys = ['value', 'currency', 'content_name', 'content_category', 'content_type', 'contents', 'content_ids', 'num_items', 'search_string'];

        return array_filter(array_intersect_key($payload, array_flip($keys)), fn ($v) => $v !== null);
    }

    /** Defence in depth: a provider or network error string must never carry the token onward. */
    private function redact(string $text, string $token): string
    {
        return $token === '' ? $text : str_replace($token, '[redacted]', $text);
    }

    /**
     * Claims the Purchase slot for one pixel before sending. Null when the slot is taken, or when it cannot be claimed
     * (then we cannot prove exactly-once, so we do not send).
     *
     * @param  array<string, mixed>  $row
     */
    private function claim(array $row): ?MetaEventLog
    {
        try {
            return MetaEventLog::query()->create($row + ['channel' => 'CAPI', 'status' => MetaEventStatus::FAILED, 'error_message' => 'in-flight']);
        } catch (UniqueConstraintViolationException) {
            return null;
        } catch (Throwable $e) {
            Log::error('failed to claim meta purchase slot', ['event_id' => $row['event_id'], 'pixel_id' => $row['pixel_id'], 'error' => $e::class]);

            return null;
        }
    }

    /** @param array<string, mixed> $row */
    private function record(array $row, bool $claimFirst, MetaEventStatus $status, ?int $http, ?string $error): void
    {
        try {
            $claimed = null;
            if ($claimFirst) {
                $claimed = $this->claim($row);
                if ($claimed === null) {
                    return;
                }
            }
            $this->finish($row, $claimed, $status, $http, $error);
        } catch (Throwable $e) {
            Log::error('failed to record meta event log', ['event_id' => $row['event_id'], 'error' => $e::class]);
        }
    }

    /** @param array<string, mixed> $row */
    private function finish(array $row, ?MetaEventLog $claimed, MetaEventStatus $status, ?int $http, ?string $error): void
    {
        try {
            if ($claimed !== null) {
                $claimed->forceFill(['status' => $status, 'http_status' => $http, 'error_message' => $error, 'sent_at' => now()])->save();

                return;
            }
            MetaEventLog::query()->create($row + ['channel' => 'CAPI', 'status' => $status, 'http_status' => $http, 'error_message' => $error]);
        } catch (Throwable $e) {
            Log::error('failed to record meta event log', ['event_id' => $row['event_id'], 'error' => $e::class]);
        }
    }
}
