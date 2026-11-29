<?php

namespace App\Providers;

use App\Support\RequiredConfig;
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

        // Production URLs are always HTTPS (.htaccess also redirects http -> https).
        if ($this->app->isProduction()) {
            URL::forceScheme('https');
        }
    }
}
