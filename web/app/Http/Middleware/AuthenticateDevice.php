<?php

namespace App\Http\Middleware;

use App\Models\Device;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;

class AuthenticateDevice
{
    public const MAX_FAILURES_PER_MINUTE = 60;

    public function handle(Request $request, Closure $next): Response
    {
        // Failed-auth limiter per client IP: random-token spraying must not be free (the per-token
        // throttle is useless against a fresh token on every request). Only failures are counted/blocked,
        // so valid devices behind the same NAT keep working while someone sprays.
        $failKey = 'device-auth-fail:'.$request->ip();

        $token = $request->bearerToken();
        if (! is_string($token) || strlen($token) < 20 || strlen($token) > 200) {
            return $this->deny($failKey);
        }

        $hash = hash('sha256', $token);
        $device = Device::where('token_hash', $hash)->first();
        // Lookup is by the (unique) hash; compare again in constant time.
        if (! $device || ! hash_equals($device->token_hash, $hash)) {
            return $this->deny($failKey);
        }

        $request->attributes->set('device', $device);

        return $next($request);
    }

    private function deny(string $failKey): Response
    {
        if (RateLimiter::tooManyAttempts($failKey, self::MAX_FAILURES_PER_MINUTE)) {
            return response()->json(['error' => 'too_many_attempts', 'message' => 'Too many failed attempts.'], 429, [
                'Retry-After' => (string) RateLimiter::availableIn($failKey),
            ]);
        }
        RateLimiter::hit($failKey, 60);

        return response()->json(['error' => 'unauthorized', 'message' => 'Invalid or missing device token.'], 401, ['WWW-Authenticate' => 'Bearer']);
    }
}
