<?php

namespace App\Services\Courier;

use App\Enums\ShipmentStatus;
use App\Enums\SyncSkipReason;
use App\Enums\SyncSource;
use App\Exceptions\InvalidTransition;
use App\Models\Courier;
use App\Models\Order;
use App\Models\Shipment;
use App\Models\ShipmentSyncEvent;
use App\Services\Courier\Data\CourierStatusUpdate;
use App\Services\Courier\Data\NormalizedTracking;
use App\Services\Courier\Data\SyncOutcome;
use App\Services\Orders\OrderStateMachine;
use App\Services\Orders\TransitionContext;
use App\Services\Orders\Transitions;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Courier status synchronization (spec 15, 04-courier §4.6, 07-order-state-machine §5.21.4/§5.21.6/§5.21.9).
 *
 * Webhooks, the poller and the Track Order refresh all funnel through apply(). No ingestion path writes a status
 * column itself, so the same transition reported twice (or by both a webhook and a poll) applies once, an older
 * status after a newer one never regresses, and history gets a row only when a transition really applied.
 *
 * One update is one transaction under the order and shipment locks: duplicate check, staleness check, the chain of
 * SYSTEM transitions, then the DELIVERED/RETURNED order cascade that the state machine performs in the same
 * transaction. If any step is refused the whole thing rolls back and the update is recorded as INVALID_TRANSITION.
 *
 * Courier sync never takes over an admin action: CREATED -> SHIPPED stays the manual hand-over step, so an update
 * that needs it is recorded INVALID_TRANSITION and applies on a later poll once an admin marked the parcel shipped.
 */
final class CourierStatusSync
{
    /** Shipment states a sync may move between. Creation states belong to the admin and creation path. */
    private const SYNCABLE = [
        ShipmentStatus::SHIPPED, ShipmentStatus::IN_TRANSIT, ShipmentStatus::OUT_FOR_DELIVERY,
        ShipmentStatus::DELIVERED, ShipmentStatus::DELIVERY_FAILED, ShipmentStatus::RETURNED,
    ];

    /** Failure states can legitimately repeat an ordinal, so they skip the ordinal staleness test. */
    private const FAILURE_STATES = [ShipmentStatus::CREATION_FAILED, ShipmentStatus::DELIVERY_FAILED];

    /** States in which a courier can still report something new. */
    public const ACTIVE = [
        ShipmentStatus::CREATED, ShipmentStatus::SHIPPED, ShipmentStatus::IN_TRANSIT,
        ShipmentStatus::OUT_FOR_DELIVERY, ShipmentStatus::DELIVERY_FAILED,
    ];

    public function __construct(
        private readonly OrderStateMachine $machine,
        private readonly CourierService $couriers,
    ) {}

    public function apply(CourierStatusUpdate $update): SyncOutcome
    {
        $shipment = Shipment::query()->where('courier', $update->courierCode)->where('courier_order_id', $update->courierOrderId)->first();

        if ($shipment === null || $update->status === null) {
            $reason = $shipment === null ? SyncSkipReason::UNKNOWN_SHIPMENT : SyncSkipReason::UNRECOGNIZED_STATUS;
            if ($update->status === null) {
                Log::warning('unrecognized courier status ignored', ['courier' => $update->courierCode]);
            }
            DB::transaction(function () use ($update, $shipment, $reason) {
                $this->record($update, $shipment?->id, $update->status, $this->dedupeKey($update), false, $reason);
                // The status is never guessed; a report that needs a person (partial delivery...) is flagged instead.
                if ($shipment !== null && $update->status === null && $update->attention !== null) {
                    $this->setSyncProblem($shipment->id, $update->attention);
                }
            });

            return new SyncOutcome(false, $reason, $shipment?->id, $shipment?->shipment_status);
        }

        $target = $update->status;
        $key = $this->dedupeKey($update);

        return DB::transaction(function () use ($update, $shipment, $target, $key): SyncOutcome {
            // Order first, then shipment: the same order shipment creation locks in, so the two cannot deadlock.
            $order = Order::query()->whereKey($shipment->order_id)->lockForUpdate()->firstOrFail();
            $locked = Shipment::query()->whereKey($shipment->id)->lockForUpdate()->firstOrFail();
            $current = $locked->shipment_status;

            $skip = function (SyncSkipReason $reason) use ($update, $locked, $target, $key, $current): SyncOutcome {
                $this->record($update, $locked->id, $target, $key, false, $reason);

                return new SyncOutcome(false, $reason, $locked->id, $current);
            };

            // §4.6 duplicate: the same provider event seen before, or the shipment is already in that status.
            if ($current === $target || ShipmentSyncEvent::query()->where('shipment_id', $locked->id)->where('dedupe_key', $key)->where('applied', true)->exists()) {
                return $skip(SyncSkipReason::DUPLICATE);
            }
            // §4.6 out of order: an update that is not ahead of what is recorded never regresses the status.
            if (! in_array($target, self::FAILURE_STATES, true) && $target->ordinal() <= (int) $locked->status_sequence) {
                return $skip(SyncSkipReason::STALE);
            }

            $path = $this->systemPath($current, $target);
            if ($path === null) {
                return $skip(SyncSkipReason::INVALID_TRANSITION);
            }

            try {
                // A savepoint, so a refused step undoes the earlier steps of this chain and nothing else.
                DB::transaction(function () use ($order, $path, $update) {
                    foreach ($path as $step) {
                        $this->machine->transitionShipmentStatus($order->id, $step, TransitionContext::system('Courier sync ('.strtolower($update->source->value).')'));
                    }
                });
            } catch (InvalidTransition $e) {
                Log::warning('courier sync update could not be applied', ['shipment_id' => $locked->id, 'from' => $current->value, 'to' => $target->value]);

                return $skip(SyncSkipReason::INVALID_TRANSITION);
            }

            $this->record($update, $locked->id, $target, $key, true, null);

            return new SyncOutcome(true, null, $locked->id, $target);
        });
    }

    /**
     * Asks the courier for one shipment's current state, at most once per TTL (an atomic claim), caches the snapshot
     * and applies any status change through apply(). A provider failure never touches internal state.
     *
     * @return array{called: bool, applied: bool}
     */
    public function refresh(Shipment $shipment): array
    {
        $none = ['called' => false, 'applied' => false];
        if ($shipment->courier === null || $shipment->courier_order_id === null || ! in_array($shipment->shipment_status, self::ACTIVE, true)) {
            return $none;
        }
        $courier = Courier::query()->find($shipment->courier);
        if ($courier === null || ! $courier->is_enabled || ! $courier->supports_tracking) {
            return $none;
        }
        if (! $this->claimRefresh($shipment->id)) {
            return $none;
        }

        try {
            $tracking = $this->couriers->trackShipment($courier, $shipment->id, $shipment->courier_order_id);
            $this->saveSnapshot($shipment->id, $tracking);

            if ($tracking->status === $shipment->shipment_status) {
                return ['called' => true, 'applied' => false];
            }
            $latest = collect($tracking->events)->reverse()->first(fn ($e) => $e['status'] === $tracking->status);
            $outcome = $this->apply(new CourierStatusUpdate($courier->code, $shipment->courier_order_id, $tracking->status, SyncSource::POLL, null, $latest['occurred_at'] ?? null));

            return ['called' => true, 'applied' => $outcome->applied];
        } catch (Throwable $e) {
            // A provider failure must never break the caller or touch internal state (CLAUDE.md §6).
            Log::warning('courier refresh failed', ['shipment_id' => $shipment->id, 'courier' => $courier->code, 'error' => mb_substr($e->getMessage(), 0, 200)]);
            // A failure that will not fix itself is flagged for a person; a timeout or 5xx is transient: the next poll retries.
            if ($e instanceof CourierCallException && $this->needsAttention($e)) {
                $this->setSyncProblem($shipment->id, $e->getMessage());
            }

            return ['called' => true, 'applied' => false];
        }
    }

    /**
     * One polling pass (scheduler only, never a request): the least recently synced parcels first.
     *
     * @return array{examined: int, calls: int, applied: int}
     */
    public function poll(int $limit): array
    {
        $batch = Shipment::query()
            ->join('couriers', 'couriers.code', '=', 'shipments.courier')
            ->whereIn('shipments.shipment_status', array_map(fn ($s) => $s->value, self::ACTIVE))
            ->whereNotNull('shipments.courier_order_id')
            ->where('couriers.is_enabled', true)->where('couriers.supports_tracking', true)
            ->orderByRaw('shipments.last_synced_at IS NOT NULL, shipments.last_synced_at ASC')
            ->limit($limit)->select('shipments.*')->get();

        $summary = ['examined' => $batch->count(), 'calls' => 0, 'applied' => 0];
        foreach ($batch as $shipment) {
            $result = $this->refresh($shipment);
            $summary['calls'] += $result['called'] ? 1 : 0;
            $summary['applied'] += $result['applied'] ? 1 : 0;
        }

        return $summary;
    }

    /**
     * The shortest chain of SYSTEM-allowed shipment transitions from one syncable state to another.
     *
     * @return list<ShipmentStatus>|null
     */
    private function systemPath(ShipmentStatus $from, ShipmentStatus $to): ?array
    {
        if (! in_array($from, self::SYNCABLE, true) || ! in_array($to, self::SYNCABLE, true)) {
            return null;
        }
        $queue = [[$from]];
        $seen = [$from->value => true];
        while ($queue !== []) {
            $path = array_shift($queue);
            $current = end($path);
            foreach (Transitions::from('shipment', $current) as $rule) {
                $next = $rule['to'];
                if (! in_array(TransitionContext::SYSTEM, $rule['actors'], true) || ! in_array($next, self::SYNCABLE, true) || isset($seen[$next->value])) {
                    continue;
                }
                $candidate = [...$path, $next];
                if ($next === $to) {
                    return array_slice($candidate, 1);
                }
                $seen[$next->value] = true;
                $queue[] = $candidate;
            }
        }

        return null;
    }

    private function dedupeKey(CourierStatusUpdate $update): string
    {
        if ($update->providerEventId !== null && $update->providerEventId !== '') {
            return mb_substr($update->providerEventId, 0, 200);
        }

        return $update->status === null ? 'unrecognized' : mb_substr($update->status->value.'|'.($update->occurredAt ?? ''), 0, 200);
    }

    private function record(CourierStatusUpdate $update, ?string $shipmentId, ?ShipmentStatus $status, string $key, bool $applied, ?SyncSkipReason $reason): void
    {
        ShipmentSyncEvent::query()->create([
            'shipment_id' => $shipmentId,
            'courier_code' => $update->courierCode,
            'courier_order_id' => mb_substr($update->courierOrderId, 0, 100),
            'source' => $update->source,
            'reported_status' => $status,
            'provider_event_id' => $update->providerEventId === null ? null : mb_substr($update->providerEventId, 0, 255),
            'dedupe_key' => $key,
            'occurred_at' => $update->occurredAt === null ? null : CarbonImmutable::parse($update->occurredAt)->utc()->format('Y-m-d H:i:s.u'),
            'applied' => $applied,
            'skip_reason' => $reason,
        ]);
    }

    private function claimRefresh(string $shipmentId): bool
    {
        $ttl = max(0, (int) config('frabrilike.courier.track_refresh_ttl_seconds'));
        $now = CarbonImmutable::now('UTC');

        return DB::table('shipments')->where('id', $shipmentId)
            ->where(fn ($q) => $q->whereNull('last_synced_at')->orWhere('last_synced_at', '<', $now->subSeconds($ttl)->format('Y-m-d H:i:s.u')))
            ->update(['last_synced_at' => $now->format('Y-m-d H:i:s.u')]) > 0;
    }

    private function saveSnapshot(string $shipmentId, NormalizedTracking $tracking): void
    {
        DB::table('shipments')->where('id', $shipmentId)->update([
            'last_synced_at' => CarbonImmutable::now('UTC')->format('Y-m-d H:i:s.u'),
            'last_events' => json_encode(array_map(fn ($e) => [
                'status' => $e['status']->value, 'occurred_at' => $e['occurred_at'], 'description' => mb_substr((string) $e['description'], 0, 200),
            ], array_slice($tracking->events, -30))),
            'last_estimated_delivery' => $tracking->estimatedDeliveryAt === null ? null : CarbonImmutable::parse($tracking->estimatedDeliveryAt)->utc()->format('Y-m-d H:i:s.u'),
            'last_delivery_area' => $tracking->deliveryAreaSummary === null ? null : mb_substr($tracking->deliveryAreaSummary, 0, 255),
            'sync_problem' => null,
            'sync_problem_at' => null,
        ]);
    }

    private function setSyncProblem(string $shipmentId, string $message): void
    {
        DB::table('shipments')->where('id', $shipmentId)->update([
            'sync_problem' => mb_substr($message, 0, 300),
            'sync_problem_at' => DB::raw('COALESCE(sync_problem_at, '.DB::getPdo()->quote(CarbonImmutable::now('UTC')->format('Y-m-d H:i:s.u')).')'),
        ]);
    }

    /** Unrecognized status, rejected credentials, unknown parcel: a 4xx (not 429) or an unmapped status. */
    private function needsAttention(CourierCallException $e): bool
    {
        return $e->unrecognizedStatus || ($e->httpStatus !== null && $e->httpStatus >= 400 && $e->httpStatus < 500 && $e->httpStatus !== 429);
    }
}
