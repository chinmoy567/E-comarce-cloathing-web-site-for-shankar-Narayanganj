<?php

namespace Tests\Support;

use App\Models\User;
use App\Services\Auth\StaffSessions;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/**
 * Shared test helpers for the back office (spec 03). Use with
 * `uses(StaffHelpers::class)` in a Pest file.
 */
trait StaffHelpers
{
    /** Sign a staff member in without the login form (the session still carries the login time). */
    protected function asStaff(User $user): static
    {
        return $this->actingAs($user, 'admin')->withSession([StaffSessions::LOGIN_AT_KEY => now()->getTimestamp()]);
    }

    /** A Manager with no extra grants. */
    protected function makeManager(array $state = []): User
    {
        return User::factory()->create($state);
    }

    /** Store sessions in the sessions table for this test, so rows can be inspected and revoked. */
    protected function useDatabaseSessions(): void
    {
        config(['session.driver' => 'database']);
        app('session')->forgetDrivers();
    }

    /** Forget the guard's cached user between two requests of one test. */
    protected function forgetGuards(): void
    {
        app('auth')->forgetGuards();
        app()->forgetInstance('auth.driver');
        Auth::shouldUse('web');
    }

    /** The plaintext password every factory user has. */
    protected function factoryPassword(): string
    {
        return \Database\Factories\UserFactory::PASSWORD;
    }

    protected function sessionRowsFor(string $userId): int
    {
        return DB::table('sessions')->where('user_id', $userId)->count();
    }

    protected function hashOf(string $plain): string
    {
        return Hash::make($plain);
    }
}
