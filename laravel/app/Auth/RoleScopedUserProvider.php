<?php

namespace App\Auth;

use Illuminate\Auth\EloquentUserProvider;
use Illuminate\Contracts\Hashing\Hasher;

/**
 * An Eloquent user provider that can only see users with certain roles
 * (spec 03). The admin guard sees ADMIN and MANAGER; the customer guard sees
 * CUSTOMER. Because every lookup (by id from the session, or by credentials)
 * is limited by role, a session key from one guard can never load the other
 * kind of account.
 */
class RoleScopedUserProvider extends EloquentUserProvider
{
    /** @param  list<string>  $roles */
    public function __construct(Hasher $hasher, string $model, private readonly array $roles)
    {
        parent::__construct($hasher, $model);
    }

    public function newModelQuery($model = null)
    {
        return parent::newModelQuery($model)->whereIn('role', $this->roles);
    }
}
