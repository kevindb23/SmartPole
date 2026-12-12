<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\EmailVerification;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class VerificationController extends Controller
{
    public function __construct(private EmailVerification $verification)
    {
    }

    public function notice(Request $request)
    {
        $user = $request->user();
        if ($user->hasVerifiedEmail()) {
            return redirect()->route('dashboard');
        }

        return view('verification.notice', [
            'masked' => EmailVerification::maskEmail($user->email),
            'wait' => $this->verification->waitSeconds($user),
            'codeMinutes' => config('signage.verification.code_ttl_minutes'),
        ]);
    }

    public function submit(Request $request)
    {
        $user = $request->user();
        if ($user->hasVerifiedEmail()) {
            return redirect()->route('dashboard');
        }
        $data = $request->validate(['code' => ['required', 'regex:/^\s*\d{6}\s*$/']], ['code.regex' => 'Enter the 6 digit code from the email.']);

        $result = $this->verification->attempt($user, $data['code']);
        if ($result === EmailVerification::OK) {
            return redirect()->route('dashboard')->with('status', 'Your email is verified. Welcome.');
        }

        $message = match ($result) {
            EmailVerification::INVALID => 'That code is not correct. '.$this->verification->attemptsLeft($user->fresh()).' attempt(s) left.',
            EmailVerification::EXPIRED => 'That code has expired. Press Resend to get a new one.',
            EmailVerification::LOCKED => 'Too many wrong attempts. The code is no longer valid. Press Resend to get a new one.',
            default => 'There is no active code. Press Resend to get a new one.',
        };

        return redirect()->route('verification.notice')->withErrors(['code' => $message]);
    }

    public function resend(Request $request)
    {
        $user = $request->user();
        if ($user->hasVerifiedEmail()) {
            return redirect()->route('dashboard');
        }
        $wait = $this->verification->waitSeconds($user);
        if ($wait > 0) {
            return redirect()->route('verification.notice')->with('error', 'Please wait '.$wait.' seconds before asking for another email.');
        }

        return $user->sendEmailVerificationNotification()
            ? redirect()->route('verification.notice')->with('status', 'We sent a new code. Earlier codes no longer work.')
            : redirect()->route('verification.notice')->with('error', 'We could not send the email. Try again in a minute, or contact the administrator.');
    }

    /** Signed link from the email. Works without a session. */
    public function link(Request $request, int $id, string $hash)
    {
        $user = $request->hasValidSignature() ? User::find($id) : null;
        if (! $user || ! hash_equals(sha1($user->email), $hash)) {
            return response()->view('verification.link-error', ['reason' => 'invalid'], 403);
        }
        if ($user->hasVerifiedEmail()) {
            return response()->view('verification.link-error', ['reason' => 'used'], 200);
        }

        $this->verification->markVerified($user);

        if (Auth::check() && Auth::id() === $user->id) {
            return redirect()->route('dashboard')->with('status', 'Your email is verified. Welcome.');
        }

        return redirect()->route('login')->with('status', 'Your email is verified. You can sign in now.');
    }
}
