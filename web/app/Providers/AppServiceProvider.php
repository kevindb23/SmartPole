<?php

namespace App\Providers;

use App\Support\EncodingWorker;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
    }

    /** SIGNAGE_FORCE_HTTPS wins when it is set; otherwise links are forced to https in production only. */
    public static function shouldForceHttps(?bool $configured, bool $production): bool
    {
        return $configured ?? $production;
    }

    public function boot(): void
    {
        // The queue worker records that it is alive, so the Encoding queue dialog can say when none is running.
        $beat = fn () => Cache::put(EncodingWorker::HEARTBEAT_KEY, now()->timestamp, now()->addMinutes(10));
        Queue::looping($beat);
        Queue::before($beat);

        // Manifest media URLs are built with url(); never emit http:// links in production
        // (a TLS-terminating proxy without trusted-proxy config would otherwise produce them).
        if (self::shouldForceHttps(config('signage.force_https'), $this->app->isProduction())) {
            URL::forceScheme('https');
        }

        // Pairing-code guessing: per account and per IP, so many accounts from one IP do not multiply the budget.
        RateLimiter::for('device-activate', fn (Request $r) => [
            Limit::perMinute(10)->by('u:'.($r->user()?->id ?? $r->ip())),
            Limit::perMinute(30)->by('ip:'.$r->ip()),
        ]);
        // Player account sign-up and sign-in (device token authenticated, so keyed by device and IP).
        $acct = fn (Request $r, int $perMinute) => [
            Limit::perMinute($perMinute)->by('dev:'.($r->attributes->get('device')?->id ?? 'x').'|'.$r->ip()),
            Limit::perMinute($perMinute * 3)->by('ip:'.$r->ip()),
        ];
        RateLimiter::for('device-account-register', fn (Request $r) => $acct($r, 5));
        RateLimiter::for('device-account-verify', fn (Request $r) => $acct($r, 10));
        RateLimiter::for('device-account-resend', fn (Request $r) => $acct($r, 5));
        RateLimiter::for('device-account-login', fn (Request $r) => $acct($r, 10));
        RateLimiter::for('device-register', fn (Request $r) => Limit::perMinute(10)->by($r->ip()));

        RateLimiter::for('device-api', function (Request $r) {
            $token = $r->bearerToken();
            $key = $token ? 'tok:'.hash('sha256', $token) : 'ip:'.$r->ip();

            return Limit::perMinute(240)->by($key);
        });
    }
}
