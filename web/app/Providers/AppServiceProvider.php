<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
    }

    public function boot(): void
    {
        // Manifest media URLs are built with url(); never emit http:// links in production
        // (a TLS-terminating proxy without trusted-proxy config would otherwise produce them).
        if ($this->app->isProduction()) {
            URL::forceScheme('https');
        }

        // Pairing-code guessing: per account and per IP, so many accounts from one IP do not multiply the budget.
        RateLimiter::for('device-activate', fn (Request $r) => [
            Limit::perMinute(10)->by('u:'.($r->user()?->id ?? $r->ip())),
            Limit::perMinute(30)->by('ip:'.$r->ip()),
        ]);
        RateLimiter::for('device-register', fn (Request $r) => Limit::perMinute(10)->by($r->ip()));

        RateLimiter::for('device-api', function (Request $r) {
            $token = $r->bearerToken();
            $key = $token ? 'tok:'.hash('sha256', $token) : 'ip:'.$r->ip();

            return Limit::perMinute(240)->by($key);
        });
    }
}
