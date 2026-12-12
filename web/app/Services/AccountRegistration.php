<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Self-registration rules shared by the web form and the player API. */
class AccountRegistration
{
    public function normalize(Request $request): void
    {
        $request->merge(['email' => Str::lower(trim((string) $request->input('email')))]);
    }

    /** Validation rules for name, email, company and password. */
    public function rules(bool $withCompany = true): array
    {
        $rules = [
            'name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'email:rfc', 'max:255', function ($attribute, $value, $fail) {
                if (User::whereRaw('lower(email) = ?', [Str::lower($value)])->exists()) {
                    $fail('The email has already been taken.');
                }
            }],
            'password' => ['required', 'string', 'min:8', 'max:255', 'confirmed'],
        ];
        if ($withCompany) {
            $rules['company'] = ['nullable', 'string', 'max:120'];
        }

        return $rules;
    }

    /**
     * The very first account on a fresh install becomes the administrator and is verified at once, because mail may not be
     * configured yet. Everyone after that is a self-registered owner of a separate account who must verify the email.
     * Does not send the mail.
     */
    public function create(array $data): User
    {
        return DB::transaction(function () use ($data) {
            $first = ! User::query()->exists();
            $user = new User([
                'name' => $data['name'],
                'email' => $data['email'],
                'company' => $data['company'] ?? null,
                'password' => $data['password'],
                'timezone' => 'UTC',
            ]);
            if ($first) {
                $user->forceFill(['role' => User::ROLE_ADMIN, 'source' => User::SOURCE_ADMIN, 'email_verified_at' => now()]);
            } else {
                $user->forceFill([
                    'role' => User::ROLE_OWNER, 'source' => User::SOURCE_SIGNUP,
                    'device_limit' => (int) config('signage.signup_device_limit'),
                    'quota_bytes' => (int) config('signage.signup_quota_bytes'),
                ]);
            }
            $user->save();

            return $user;
        });
    }
}
