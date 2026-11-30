<?php

namespace App\Services\Courier;

use App\Enums\ActorType;
use App\Exceptions\NotFound;
use App\Exceptions\ValidationFailed;
use App\Models\Courier;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use Illuminate\Support\Facades\DB;

/**
 * Courier configuration (spec 14, `courier.manage`). Only NON-secret settings live in couriers.config. Writes are an
 * allowlist per adapter (its declared configSchema), so a secret can never be stored here through the app: adapters
 * declare no secret keys, and credentials stay in .env (§4.8, §11.9).
 */
final class CourierConfigService
{
    public function __construct(
        private readonly CourierService $couriers,
        private readonly AuditLogger $audit,
    ) {}

    /** @return list<array<string, mixed>> */
    public function list(): array
    {
        return Courier::query()->orderBy('display_order')->orderBy('code')->get()->map(fn (Courier $c) => $this->view($c))->all();
    }

    /** @return array<string, mixed> CourierConfigView; credentialsConfigured is a presence check, never a value */
    public function view(Courier $courier): array
    {
        $schema = $this->couriers->configSchema($courier);
        $allowed = array_column($schema, 'key');
        $config = [];
        foreach ((array) ($courier->config ?? []) as $key => $value) {
            if (in_array($key, $allowed, true) && (is_string($value) || is_int($value) || is_float($value))) {
                $config[$key] = $value;
            }
        }

        return [
            'code' => $courier->code,
            'name' => $courier->name,
            'isEnabled' => $courier->is_enabled,
            'displayOrder' => $courier->display_order,
            'trackingUrlTemplate' => $courier->tracking_url_template,
            'supportsCancel' => $courier->supports_cancel,
            'supportsTracking' => $courier->supports_tracking,
            'credentialsConfigured' => $this->couriers->isConfigured($courier),
            'config' => $config,
            'configSchema' => $schema,
        ];
    }

    /**
     * @param  array<string, mixed>  $changes  isEnabled, displayOrder, trackingUrlTemplate, config (already validated)
     * @return array<string, mixed>
     */
    public function update(string $code, array $changes, User $actor): array
    {
        $courier = Courier::query()->find($code) ?? throw new NotFound('Courier not found.');

        if (isset($changes['config'])) {
            $allowed = collect($this->couriers->configSchema($courier))->keyBy('key');
            $details = [];
            foreach ((array) $changes['config'] as $key => $value) {
                $field = $allowed->get($key);
                if ($field === null) {
                    $details[] = ['field' => "config.{$key}", 'message' => 'Unknown setting.'];
                } elseif ($field['type'] === 'number' ? ! is_numeric($value) || is_string($value) : ! is_string($value)) {
                    $details[] = ['field' => "config.{$key}", 'message' => "Must be a {$field['type']}."];
                }
            }
            if ($details !== []) {
                throw new ValidationFailed('Invalid courier settings.', $details);
            }
        }

        return DB::transaction(function () use ($courier, $changes, $actor) {
            $before = ['isEnabled' => $courier->is_enabled, 'displayOrder' => $courier->display_order];

            if (array_key_exists('isEnabled', $changes)) {
                $courier->is_enabled = (bool) $changes['isEnabled'];
            }
            if (array_key_exists('displayOrder', $changes)) {
                $courier->display_order = (int) $changes['displayOrder'];
            }
            if (array_key_exists('trackingUrlTemplate', $changes)) {
                $courier->tracking_url_template = $changes['trackingUrlTemplate'];
            }
            if (isset($changes['config'])) {
                // Merge so a partial PATCH never drops other non-secret keys.
                $courier->config = [...((array) ($courier->config ?? [])), ...(array) $changes['config']];
            }
            $courier->save();

            $this->audit->append([
                'entity_type' => 'courier',
                'action' => 'courier_config_update',
                'previous_value' => ['code' => $courier->code] + $before,
                'new_value' => ['code' => $courier->code, 'isEnabled' => $courier->is_enabled, 'displayOrder' => $courier->display_order, 'configKeys' => array_keys((array) ($changes['config'] ?? []))],
                'actor_user_id' => $actor->id,
                'actor_type' => ActorType::USER,
            ]);

            return $this->view($courier->refresh());
        });
    }
}
