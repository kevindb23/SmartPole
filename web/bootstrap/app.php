<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias([
            'perm' => \App\Http\Middleware\RequirePermission::class,
            'device' => \App\Http\Middleware\AuthenticateDevice::class,
            'verified.signage' => \App\Http\Middleware\EnsureEmailIsVerified::class,
            'active' => \App\Http\Middleware\EnsureAccountIsActive::class,
            'admin' => \App\Http\Middleware\RequireAdmin::class,
        ]);
        // TRUSTED_PROXIES: comma separated proxy IPs/CIDRs, or "*" when the app is only reachable via the proxy.
        // Without it $request->ip() is the proxy's address and every rate limit is shared by all clients.
        if ($proxies = env('TRUSTED_PROXIES')) {
            $middleware->trustProxies(at: $proxies === '*' ? '*' : array_map('trim', explode(',', $proxies)));
        }
        // The update progress page keeps polling while the app is in maintenance mode.
        $middleware->preventRequestsDuringMaintenance(except: ['system-update/status']);
        $middleware->append(\App\Http\Middleware\SecurityHeaders::class);
        $middleware->redirectGuestsTo(fn () => route('login'));
        $middleware->redirectUsersTo(fn () => route('dashboard'));
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // A pairing code is typed once for adb; it must not be kept in the session after a failed validation.
        $exceptions->dontFlash(['pair_code']);
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
