<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\AccountRegistration;
use App\Services\DeviceActivation;
use App\Services\EmailVerification;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

/**
 * Account sign-up and sign-in from the player. The device is authenticated by its token (it may be unactivated).
 * The app stores no password and no user token: login claims this device into the account and that is all.
 */
class DeviceAccountController extends Controller
{
    private const LOGIN_FAILS = 5;
    private const LOGIN_FAIL_WINDOW = 900; // 15 minutes

    public function __construct(private EmailVerification $verification)
    {
    }

    public function register(Request $request): JsonResponse
    {
        $registration = app(AccountRegistration::class);
        $registration->normalize($request);
        $data = $request->validate($registration->rules(false));

        $user = $registration->create($data);
        $required = ! $user->hasVerifiedEmail();
        if ($required) {
            $user->sendEmailVerificationNotification(); // a failed send is logged; the app can use resend
        }

        return response()->json([
            'email' => $user->email,
            'verification_required' => $required,
            'code_ttl_seconds' => config('signage.verification.code_ttl_minutes') * 60,
            'resend_after_seconds' => (int) config('signage.verification.resend_seconds'),
        ], 201);
    }

    public function verify(Request $request): JsonResponse
    {
        $data = $request->validate(['email' => ['required', 'string', 'max:255'], 'code' => ['required', 'string', 'max:20']]);
        $user = $this->find($data['email']);
        $code = trim($data['code']);

        // Unknown email, nothing pending, or a malformed code all look like a wrong code.
        $wrong = fn () => response()->json(['error' => 'invalid_code', 'attempts_left' => 0], 422);
        if (! $user || ! preg_match('/^\d{6}$/', $code)) {
            return $wrong();
        }

        $result = $this->verification->attempt($user, $code);

        return match ($result) {
            EmailVerification::OK => response()->json(['verified' => true]),
            EmailVerification::INVALID => response()->json(['error' => 'invalid_code', 'attempts_left' => $this->verification->attemptsLeft($user->fresh())], 422),
            EmailVerification::EXPIRED => response()->json(['error' => 'code_expired'], 410),
            EmailVerification::LOCKED => response()->json(['error' => 'too_many_attempts'], 423),
            default => $wrong(),
        };
    }

    public function resend(Request $request): JsonResponse
    {
        $data = $request->validate(['email' => ['required', 'string', 'max:255']]);
        $email = Str::lower(trim($data['email']));
        $cfg = config('signage.verification');

        // The limiter is keyed by the email text, not by the account, so existing and unknown addresses behave the same.
        $minute = 'acct-resend-min:'.sha1($email);
        $hour = 'acct-resend-hour:'.sha1($email);
        if (RateLimiter::tooManyAttempts($minute, 1) || RateLimiter::tooManyAttempts($hour, $cfg['resend_per_hour'])) {
            $wait = max(RateLimiter::availableIn($minute), RateLimiter::tooManyAttempts($hour, $cfg['resend_per_hour']) ? RateLimiter::availableIn($hour) : 0);

            return response()->json(['error' => 'too_many_requests'], 429, ['Retry-After' => (string) max(1, $wait)]);
        }
        RateLimiter::hit($minute, $cfg['resend_seconds']);
        RateLimiter::hit($hour, 3600);

        $user = $this->find($email);
        if ($user && ! $user->hasVerifiedEmail()) {
            $user->sendEmailVerificationNotification();
        }

        return response()->json(['resend_after_seconds' => (int) $cfg['resend_seconds']]);
    }

    public function login(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'string', 'max:255'],
            'password' => ['required', 'string', 'max:255'],
            'device_name' => ['required', 'string', 'max:120'],
        ]);
        $device = $request->attributes->get('device');
        if ($device->activated_at !== null) {
            return response()->json(['error' => 'already_activated'], 409);
        }

        $email = Str::lower(trim($data['email']));
        $failKey = 'acct-login-fail:'.sha1($email.'|'.$request->ip());
        if (RateLimiter::tooManyAttempts($failKey, self::LOGIN_FAILS)) {
            return response()->json(['error' => 'too_many_attempts'], 429, ['Retry-After' => (string) max(1, RateLimiter::availableIn($failKey))]);
        }

        $user = $this->find($email);
        // Always run a password hash comparison so unknown emails take as long as known ones.
        $passwordOk = Hash::check($data['password'], $user?->password ?? $this->dummyHash());
        $generic = function () use ($failKey) {
            RateLimiter::hit($failKey, self::LOGIN_FAIL_WINDOW);

            return response()->json(['message' => 'These credentials do not match our records.', 'errors' => ['email' => ['These credentials do not match our records.']]], 422);
        };
        if (! $user || ! $passwordOk || $user->isDisabled()) {
            return $generic();
        }
        if (! $user->hasVerifiedEmail()) {
            return response()->json(['error' => 'email_not_verified'], 403);
        }
        if (! $user->hasPermission('devices.manage')) {
            return $generic();
        }

        $status = app(DeviceActivation::class)->claim($user, $device, $data['device_name']);
        if ($status === 'already') {
            return response()->json(['error' => 'already_activated'], 409);
        }
        if ($status === 'limit') {
            return response()->json(['message' => 'Device limit reached for this account.', 'errors' => ['device' => ['Device limit reached for this account.']]], 422);
        }

        RateLimiter::clear($failKey);

        return response()->json(['activated' => true, 'name' => $data['device_name']]);
    }

    private function find(string $email): ?User
    {
        return User::whereRaw('lower(email) = ?', [Str::lower(trim($email))])->first();
    }

    private function dummyHash(): string
    {
        static $hash = null;

        return $hash ??= Hash::make(Str::random(40));
    }
}
