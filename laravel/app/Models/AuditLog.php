<?php

namespace App\Models;

use App\Enums\ActorType;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * One append-only audit entry (06-rbac §5.15 rule 10, 07 §5.21.11). Written only
 * through AuditLogger::append(). The model refuses every update and delete, so
 * even an accidental $log->save() on an existing row fails.
 */
class AuditLog extends Model
{
    use HasUuids;

    public const UPDATED_AT = null;

    /** The actions the legacy security_events view selected (11-security-hardening §11.9). */
    public const SECURITY_ACTIONS = ['auth_failure', 'rate_limit_rejected', 'csrf_failure', 'permission_denied'];

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return [
            'previous_value' => 'array',
            'new_value' => 'array',
            'actor_type' => ActorType::class,
            'created_at' => 'immutable_datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Audit log entries are append-only.'));
        static::deleting(fn () => throw new LogicException('Audit log entries are append-only.'));
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_user_id');
    }

    /** Replaces the PostgreSQL security_events view. */
    public function scopeSecurityEvents(Builder $query): void
    {
        $query->whereIn('action', self::SECURITY_ACTIONS);
    }
}
