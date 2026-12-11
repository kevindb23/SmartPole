<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    /** SIGNAGE_REGISTRATION: open (default) | first_user (only while there are no users) | closed. */
    public static function registrationOpen(): bool
    {
        return match (config('signage.registration')) {
            'closed' => false,
            // No database yet (first deploy before Neon is connected): still render the form; saving will fail loudly.
            'first_user' => rescue(fn () => ! User::query()->exists(), true, false),
            default => true,
        };
    }

    public function showLogin()
    {
        return view('auth.login', ['canRegister' => config('signage.registration') !== 'closed']); // no DB query on the login page
    }

    public function login(Request $request)
    {
        $data = $request->validate([
            'email' => ['required', 'email', 'max:255'],
            'password' => ['required', 'string', 'max:255'],
        ]);

        $key = 'login:'.Str::lower($data['email']).'|'.$request->ip();
        if (RateLimiter::tooManyAttempts($key, 5)) {
            throw ValidationException::withMessages([
                'email' => 'Too many attempts. Try again in '.RateLimiter::availableIn($key).' seconds.',
            ]);
        }

        if (! Auth::attempt($data, $request->boolean('remember'))) {
            RateLimiter::hit($key, 60);
            throw ValidationException::withMessages(['email' => 'These credentials do not match our records.']);
        }

        RateLimiter::clear($key);
        $request->session()->regenerate();

        return redirect()->intended(route('dashboard'));
    }

    public function showRegister()
    {
        abort_unless(self::registrationOpen(), 404);

        return view('auth.register');
    }

    public function register(Request $request)
    {
        abort_unless(self::registrationOpen(), 404);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'company' => ['nullable', 'string', 'max:120'],
            'password' => ['required', 'string', 'min:8', 'max:255', 'confirmed'],
        ]);

        // parent_id stays null: this is an owner account. Quota and limits come from column defaults.
        $user = User::create([
            'name' => $data['name'],
            'email' => $data['email'],
            'company' => $data['company'] ?? null,
            'password' => $data['password'],
            'timezone' => 'UTC',
        ]);

        Auth::login($user);
        $request->session()->regenerate();

        return redirect()->route('dashboard')->with('status', 'Welcome, '.$user->name.'.');
    }

    public function logout(Request $request)
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login');
    }
}
