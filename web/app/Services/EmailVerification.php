<?php

namespace App\Services;

use App\Mail\VerifyEmailMail;
use App\Models\User;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Throwable;

/** Email verification by a 6 digit code and a signed link. The code is stored only as a keyed hash. */
class EmailVerification
{
    public const OK = 'ok';
    public const INVALID = 'invalid';
    public const EXPIRED = 'expired';
    public const LOCKED = 'locked';
    public const NONE = 'none';

    public function hashCode(User $user, string $code): string
    {
        return hash_hmac('sha256', $user->id.':'.$code, (string) config('app.key'));
    }

    /** Creates a new code (invalidating the previous one) and mails it. False when the mail could not be sent. */
    public function issue(User $user): bool
    {
        $cfg = config('signage.verification');
        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);

        $user->forceFill([
            'verification_code_hash' => $this->hashCode($user, $code),
            'verification_code_expires_at' => now()->addMinutes($cfg['code_ttl_minutes']),
            'verification_attempts' => 0,
            'verification_sent_at' => now(),
        ])->save();
        RateLimiter::hit($this->hourKey($user), 3600);

        try {
            Mail::to($user->email)->send(new VerifyEmailMail($user, $code, $this->link($user), $cfg['code_ttl_minutes'], $cfg['link_ttl_minutes']));

            return true;
        } catch (Throwable $e) {
            // Never log the code. The account stays usable: the user can press Resend once mail works.
            Log::error('Could not send the verification email for user '.$user->id.': '.$e->getMessage());

            return false;
        }
    }

    public function link(User $user): string
    {
        return URL::temporarySignedRoute('verification.verify', now()->addMinutes(config('signage.verification.link_ttl_minutes')), [
            'id' => $user->id,
            'hash' => sha1($user->email),
        ]);
    }

    /** Checks a submitted code. Marks the user verified on success. */
    public function attempt(User $user, string $code): string
    {
        $max = (int) config('signage.verification.max_attempts');
        if ($user->verification_code_hash === null) {
            return self::NONE;
        }
        if ($user->verification_code_expires_at === null || $user->verification_code_expires_at->isPast()) {
            return self::EXPIRED;
        }
        if ($user->verification_attempts >= $max) {
            $this->clear($user);

            return self::LOCKED;
        }

        if (hash_equals($user->verification_code_hash, $this->hashCode($user, trim($code)))) {
            $this->markVerified($user);

            return self::OK;
        }

        $user->forceFill(['verification_attempts' => $user->verification_attempts + 1])->save();
        if ($user->verification_attempts >= $max) {
            $this->clear($user);

            return self::LOCKED;
        }

        return self::INVALID;
    }

    public function attemptsLeft(User $user): int
    {
        return max(0, (int) config('signage.verification.max_attempts') - (int) $user->verification_attempts);
    }

    public function markVerified(User $user): void
    {
        $user->forceFill([
            'email_verified_at' => $user->email_verified_at ?? now(),
            'verification_code_hash' => null,
            'verification_code_expires_at' => null,
            'verification_attempts' => 0,
        ])->save();
    }

    public function clear(User $user): void
    {
        $user->forceFill(['verification_code_hash' => null, 'verification_code_expires_at' => null, 'verification_attempts' => 0])->save();
    }

    /** Seconds the user must still wait before asking for another mail, or 0. */
    public function waitSeconds(User $user): int
    {
        $cfg = config('signage.verification');
        if ($user->verification_sent_at) {
            $wait = $cfg['resend_seconds'] - (int) $user->verification_sent_at->diffInSeconds(now(), true);
            if ($wait > 0) {
                return $wait;
            }
        }
        if (RateLimiter::tooManyAttempts($this->hourKey($user), $cfg['resend_per_hour'])) {
            return RateLimiter::availableIn($this->hourKey($user));
        }

        return 0;
    }

    private function hourKey(User $user): string
    {
        return 'verify-mail-hour:'.$user->id;
    }

    public static function maskEmail(string $email): string
    {
        [$local, $domain] = array_pad(explode('@', $email, 2), 2, '');
        $keep = mb_substr($local, 0, 1);

        return $keep.str_repeat('*', max(2, mb_strlen($local) - 1)).'@'.$domain;
    }
}
