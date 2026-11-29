<?php

namespace App\Providers;

use App\Auth\RoleScopedUserProvider;
use App\Enums\PermissionKey;
use App\Models\User;
use App\Services\Auth\PermissionService;
use App\Support\RateLimits;
use App\Support\RequiredConfig;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\View;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        // Fail fast, naming the missing env key (never its value).
        if (! RequiredConfig::shouldSkip($this->app->runningInConsole(), $_SERVER['argv'] ?? [])) {
            RequiredConfig::check();
        }

        // Named rate limiters (spec 04), mounted as throttle:<name>.
        RateLimits::register();
        RateLimits::warnIfUnsafeStore();

        // The `role_scoped` user provider behind the admin and customer guards (spec 03).
        Auth::provider('role_scoped', fn ($app, array $config) => new RoleScopedUserProvider(
            $app['hash'], $config['model'], $config['roles'],
        ));

        // One gate per permission key, so routes can say can:order.confirm. Evaluated
        // on every request against the database (06-rbac §5.18, 11-security §11.7).
        foreach (PermissionKey::cases() as $key) {
            Gate::define($key->value, fn (User $user) => app(PermissionService::class)->allows($user, $key));
        }

        // The signed-in staff member, for every back-office view.
        View::composer(['layouts.admin', 'admin.*'], function ($view) {
            $user = Auth::guard('admin')->user();
            $view->with('currentStaff', $user === null ? null : [
                'id' => $user->id,
                'userIdentifier' => $user->user_identifier,
                'role' => $user->role->value,
                'isSystemAdmin' => $user->is_system_admin,
                'permissions' => app(PermissionService::class)->effectiveKeys($user),
            ]);
        });

        // Production URLs are always HTTPS (.htaccess also redirects http -> https).
        if ($this->app->isProduction()) {
            URL::forceScheme('https');
        }
    }
}
