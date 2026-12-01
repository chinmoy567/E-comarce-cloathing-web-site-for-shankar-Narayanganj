<?php

namespace App\Providers;

use App\Auth\RoleScopedUserProvider;
use App\Contracts\CourierCancellationPort;
use App\Enums\PermissionKey;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductAttribute;
use App\Models\ProductAttributeValue;
use App\Models\ProductVariant;
use App\Models\User;
use App\Services\Auth\PermissionService;
use App\Services\Catalogue\PublicProductService;
use App\Services\Courier\Adapters\PathaoAdapter;
use App\Services\Courier\Adapters\SteadfastAdapter;
use App\Services\Courier\CourierRegistry;
use App\Services\Courier\ShipmentCourierCancellation;
use App\Services\Fraud\Providers\BdCourierProvider;
use App\Services\Fraud\Providers\RiskCheckProvider;
use App\Support\RateLimits;
use App\Support\RequiredConfig;
use Google\Client as GoogleClient;
use Google\Service\Drive as GoogleDrive;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use League\Flysystem\Filesystem;
use Masbug\Flysystem\GoogleDriveAdapter;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Spec 14: the courier registry maps couriers.adapter_key to an adapter class. A third courier is one class
        // registered here plus a `couriers` row; nothing else changes (04-courier 4.9).
        $this->app->singleton(CourierRegistry::class, function () {
            $registry = new CourierRegistry;
            $registry->register(new PathaoAdapter);
            $registry->register(new SteadfastAdapter);

            return $registry;
        });

        // 07-order-state-machine 5.21.7: cancelling an order whose parcel exists calls the courier first.
        $this->app->bind(CourierCancellationPort::class, ShipmentCourierCancellation::class);

        // Spec 16: one configured risk provider behind an interface (a second one is a class and this line).
        $this->app->bind(RiskCheckProvider::class, BdCourierProvider::class);
    }

    public function boot(): void
    {
        // Off-server backup disk on Google Drive. The closure runs only when the disk is first used, so nothing
        // calls Google on a normal request.
        Storage::extend('gdrive', function ($app, array $config) {
            $client = new GoogleClient;
            $client->setClientId($config['clientId']);
            $client->setClientSecret($config['clientSecret']);
            $client->fetchAccessTokenWithRefreshToken($config['refreshToken']);

            $adapter = new GoogleDriveAdapter(new GoogleDrive($client), $config['folder'] ?: null);

            return new FilesystemAdapter(new Filesystem($adapter, $config), $adapter, $config);
        });

        // Fail fast, naming the missing env key (never its value).
        if (! RequiredConfig::shouldSkip($this->app->runningInConsole(), $_SERVER['argv'] ?? [])) {
            RequiredConfig::check();
        }

        // Spec 23 O-5: behind Cloudflare the real client IP arrives in X-Forwarded-For. Empty trusts no proxy.
        $proxies = config('frabrilike.trusted_proxies');
        if ($proxies !== []) {
            TrustProxies::at($proxies === ['*'] ? '*' : $proxies);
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

        // The cached category tree, filter facets and sitemap follow every catalogue edit (spec 07).
        foreach ([Category::class, Product::class, ProductVariant::class, ProductAttribute::class, ProductAttributeValue::class] as $model) {
            foreach (['saved', 'deleted'] as $event) {
                $model::$event(fn () => PublicProductService::forgetCaches());
            }
        }

        // Production URLs are always HTTPS (.htaccess also redirects http -> https).
        if ($this->app->isProduction()) {
            URL::forceScheme('https');
        }
    }
}
