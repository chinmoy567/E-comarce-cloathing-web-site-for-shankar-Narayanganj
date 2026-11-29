<?php

namespace App\Models;

use App\Enums\UserRole;
use App\Support\Phone;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;

/**
 * A login identity: Admin, Manager or registered Customer (spec 02). A guest
 * customer has no row here. Written only by UserService (and SystemAdminSeeder
 * in spec 03).
 *
 * role, customer_id and is_system_admin are not mass assignable, and
 * password_hash never appears in serialized output (06-rbac §5.12.1, §11.7).
 */
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, HasUuids;

    /** Same as the column defaults, so a new in-memory user reads the way a saved one does. */
    protected $attributes = [
        'is_active' => true,
        'must_change_password' => false,
        'is_system_admin' => false,
    ];

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected $fillable = [
        'user_identifier', 'phone_number', 'email', 'email_verified_at',
        'is_active', 'must_change_password', 'last_login_at',
    ];

    protected $hidden = ['password_hash'];

    protected function casts(): array
    {
        return [
            'role' => UserRole::class,
            'is_system_admin' => 'boolean',
            'is_active' => 'boolean',
            'must_change_password' => 'boolean',
            'email_verified_at' => 'immutable_datetime',
            'last_login_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    public function getAuthPasswordName(): string
    {
        return 'password_hash';
    }

    /** The schema has no remember_token column; "remember me" is not offered. */
    public function getRememberTokenName(): string
    {
        return '';
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function permissionGrants(): HasMany
    {
        return $this->hasMany(UserPermission::class);
    }

    public function scopeByUserIdentifier(Builder $query, string $userIdentifier): void
    {
        $query->where('user_identifier', $userIdentifier);
    }

    public function scopeByPhone(Builder $query, string $phone): void
    {
        $query->where('phone_number', Phone::normalize($phone));
    }

    public function scopeManagers(Builder $query): void
    {
        $query->where('role', UserRole::MANAGER->value);
    }
}
