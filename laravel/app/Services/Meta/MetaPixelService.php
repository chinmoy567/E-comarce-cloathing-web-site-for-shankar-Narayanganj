<?php

namespace App\Services\Meta;

use App\Enums\ActorType;
use App\Enums\MetaEvent;
use App\Enums\MetaEventStatus;
use App\Exceptions\NotFound;
use App\Exceptions\ServiceUnavailable;
use App\Exceptions\ValidationFailed;
use App\Models\MetaEventLog;
use App\Models\MetaPixel;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Support\MetaEventContract;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Admin management of Meta Pixel / Conversions API destinations (`system.configure`, Admin only: 06-rbac 5.18).
 *
 * The access token is write-only: it is encrypted by the model's `encrypted` cast (APP_KEY) before it reaches the
 * database, and no view returned from here carries it, only `tokenSet`. Every write runs in one transaction with its
 * audit row (06-rbac 5.16, 11-security 11.7); audit values never contain the token.
 */
final class MetaPixelService
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly MetaCapiClient $capi,
    ) {}

    /**
     * @return array{pixels: list<array<string, mixed>>, usingEnvFallback: bool, envFallbackConfigured: bool}
     */
    public function overview(): array
    {
        $rows = MetaPixel::query()->orderBy('created_at')->orderBy('id')->get();

        return [
            'pixels' => $rows->map(fn (MetaPixel $p) => $this->view($p))->all(),
            // With no saved pixel, the server's .env pixel (when set) is the destination.
            'usingEnvFallback' => $rows->isEmpty(),
            'envFallbackConfigured' => (string) config('services.meta.pixel_id') !== '' && (string) config('services.meta.access_token') !== '',
        ];
    }

    /** @return array<string, mixed> MetaPixelView: never the token */
    public function view(MetaPixel $pixel): array
    {
        $last = MetaEventLog::query()->where('pixel_id', $pixel->pixel_id)->orderByDesc('sent_at')->orderByDesc('id')->first();

        return [
            'id' => $pixel->id,
            'label' => $pixel->label,
            'pixelId' => $pixel->pixel_id,
            'testEventCode' => $pixel->test_event_code,
            'isEnabled' => (bool) $pixel->is_enabled,
            'tokenSet' => true, // the column is NOT NULL: every saved row has a token
            'createdAt' => $pixel->created_at,
            'lastEvent' => $last === null ? null : [
                'eventName' => $last->event_name,
                'status' => $last->status->value,
                'httpStatus' => $last->http_status,
                'errorMessage' => $last->error_message,
                'sentAt' => $last->sent_at,
            ],
        ];
    }

    /** @param array{label: string, pixelId: string, accessToken: string, testEventCode?: ?string, isEnabled?: bool} $input */
    public function create(User $actor, array $input): MetaPixel
    {
        $pixel = DB::transaction(function () use ($actor, $input) {
            try {
                $pixel = MetaPixel::query()->create([
                    'label' => $input['label'],
                    'pixel_id' => $input['pixelId'],
                    'access_token_ciphertext' => $input['accessToken'],
                    'test_event_code' => $input['testEventCode'] ?? null,
                    'is_enabled' => $input['isEnabled'] ?? true,
                    'created_by' => $actor->id,
                ]);
            } catch (UniqueConstraintViolationException) {
                throw $this->taken();
            }

            $this->audit->append([
                'entity_type' => 'meta_pixel', 'entity_id' => $pixel->id, 'action' => 'meta_pixel_created',
                'new_value' => $this->snapshot($pixel) + ['tokenSet' => true],
                'actor_user_id' => $actor->id, 'actor_type' => ActorType::USER,
            ]);

            return $pixel;
        });
        MetaTargets::forgetPublicCache();

        return $pixel;
    }

    /** @param array{label?: string, pixelId?: string, accessToken?: ?string, testEventCode?: ?string, isEnabled?: bool} $input */
    public function update(User $actor, string $id, array $input): MetaPixel
    {
        $pixel = DB::transaction(function () use ($actor, $id, $input) {
            $pixel = MetaPixel::query()->lockForUpdate()->find($id) ?? throw new NotFound('Pixel not found.');
            $before = $this->snapshot($pixel);

            $changes = [];
            foreach (['label' => 'label', 'pixelId' => 'pixel_id', 'isEnabled' => 'is_enabled'] as $key => $column) {
                if (array_key_exists($key, $input)) {
                    $changes[$column] = $input[$key];
                }
            }
            if (array_key_exists('testEventCode', $input)) {
                $changes['test_event_code'] = $input['testEventCode'] === '' ? null : $input['testEventCode'];
            }
            // No new token: the saved one stays as it is.
            $replaced = isset($input['accessToken']) && $input['accessToken'] !== '';
            if ($replaced) {
                $changes['access_token_ciphertext'] = $input['accessToken'];
            }

            try {
                $pixel->forceFill($changes)->save();
            } catch (UniqueConstraintViolationException) {
                throw $this->taken();
            }

            $onlyToggle = array_keys($input) === ['isEnabled'];
            $this->audit->append([
                'entity_type' => 'meta_pixel', 'entity_id' => $pixel->id,
                'action' => $onlyToggle ? ($pixel->is_enabled ? 'meta_pixel_enabled' : 'meta_pixel_disabled') : 'meta_pixel_updated',
                'previous_value' => $before,
                'new_value' => $this->snapshot($pixel) + ['tokenReplaced' => $replaced],
                'actor_user_id' => $actor->id, 'actor_type' => ActorType::USER,
            ]);

            return $pixel->refresh();
        });
        MetaTargets::forgetPublicCache();

        return $pixel;
    }

    public function delete(User $actor, string $id): void
    {
        DB::transaction(function () use ($actor, $id) {
            $pixel = MetaPixel::query()->lockForUpdate()->find($id) ?? throw new NotFound('Pixel not found.');
            $before = $this->snapshot($pixel);
            $pixel->delete();

            $this->audit->append([
                'entity_type' => 'meta_pixel', 'entity_id' => $id, 'action' => 'meta_pixel_deleted',
                'previous_value' => $before,
                'actor_user_id' => $actor->id, 'actor_type' => ActorType::USER,
            ]);
        });
        MetaTargets::forgetPublicCache();
    }

    /**
     * Sends one PageView to this pixel only, with its own token, and records the outcome. Works on a disabled pixel too,
     * so a token can be checked before it goes live. With a test event code the event appears in Events Manager under
     * Test events and is not counted.
     *
     * @return array{status: string, httpStatus: ?int, errorMessage: ?string, eventId: string, testEventCodeUsed: bool}
     */
    public function sendTestEvent(User $actor, string $id, ?string $ip, ?string $userAgent): array
    {
        $pixel = MetaPixel::query()->find($id) ?? throw new NotFound('Pixel not found.');

        try {
            $token = (string) $pixel->access_token_ciphertext;
        } catch (DecryptException) {
            throw ServiceUnavailable::withCode('TOKEN_UNREADABLE', 'The saved token could not be decrypted. Re-enter the token and save.');
        }

        $payload = [
            'event_name' => MetaEvent::PAGE_VIEW->value,
            'event_id' => MetaEventContract::newEventId(),
            'event_time' => time(),
            'event_source_url' => rtrim((string) config('app.url'), '/'),
        ];
        // Meta requires customer information on website events. The admin's own IP and user agent are all that exist here.
        $outcome = $this->capi->post(
            new MetaTarget($pixel->pixel_id, $token, $pixel->test_event_code),
            $payload,
            MetaUserData::from(ip: $ip, userAgent: $userAgent),
        );

        DB::transaction(function () use ($payload, $pixel, $outcome, $actor) {
            MetaEventLog::query()->create([
                'event_id' => $payload['event_id'], 'event_name' => $payload['event_name'], 'pixel_id' => $pixel->pixel_id,
                'channel' => 'CAPI', 'status' => $outcome['status'], 'http_status' => $outcome['http'], 'error_message' => $outcome['error'],
            ]);
            $this->audit->append([
                'entity_type' => 'meta_pixel', 'entity_id' => $pixel->id, 'action' => 'meta_pixel_test_event',
                'new_value' => ['pixelId' => $pixel->pixel_id, 'status' => $outcome['status']->value, 'httpStatus' => $outcome['http']],
                'actor_user_id' => $actor->id, 'actor_type' => ActorType::USER,
            ]);
        });

        return [
            'status' => $outcome['status'] === MetaEventStatus::SENT ? 'SENT' : 'FAILED',
            'httpStatus' => $outcome['http'],
            'errorMessage' => $outcome['error'],
            'eventId' => $payload['event_id'],
            'testEventCodeUsed' => $pixel->test_event_code !== null,
        ];
    }

    /** Audit snapshot: everything about the row except the token. @return array<string, mixed> */
    private function snapshot(MetaPixel $pixel): array
    {
        return ['label' => $pixel->label, 'pixelId' => $pixel->pixel_id, 'testEventCode' => $pixel->test_event_code, 'isEnabled' => (bool) $pixel->is_enabled];
    }

    private function taken(): ValidationFailed
    {
        return ValidationFailed::withCode('META_PIXEL_EXISTS', 'This Pixel ID is already added.', [['field' => 'pixelId', 'message' => 'Already added.']]);
    }
}
