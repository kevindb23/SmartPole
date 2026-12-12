<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

class MakeAdmin extends Command
{
    protected $signature = 'signage:make-admin {email : Email address of the administrator} {name? : Display name (for a new user)}
        {--password= : Password for a new user (visible in the process list, prefer --password-env)}
        {--password-env= : Name of an environment variable that holds the password}
        {--generate : Generate a random password and print it}';

    protected $description = 'Create an administrator, or promote an existing top-level user to administrator';

    public function handle(): int
    {
        $email = Str::lower(trim((string) $this->argument('email')));
        if (Validator::make(['e' => $email], ['e' => ['required', 'email:rfc', 'max:255']])->fails()) {
            $this->error('That is not a valid email address.');

            return self::FAILURE;
        }

        $user = User::whereRaw('lower(email) = ?', [$email])->first();
        if ($user) {
            if ($user->parent_id !== null) {
                $this->error('That user belongs to another account as a team member or staff user. Create a separate administrator instead.');

                return self::FAILURE;
            }
            $user->forceFill(['role' => User::ROLE_ADMIN, 'email_verified_at' => $user->email_verified_at ?? now(), 'disabled_at' => null])->save();
            $this->info('Promoted '.$user->email.' to administrator.');

            return self::SUCCESS;
        }

        $generated = false;
        if ($this->option('password-env')) {
            $var = (string) $this->option('password-env');
            $password = (string) (getenv($var) ?: ($_SERVER[$var] ?? $_ENV[$var] ?? ''));
            if ($password === '') {
                $this->error('The environment variable '.$var.' is empty or not set.');

                return self::FAILURE;
            }
        } elseif ($this->option('password') !== null && $this->option('password') !== '') {
            $password = (string) $this->option('password');
        } elseif ($this->option('generate') || ! $this->input->isInteractive()) {
            $password = $this->randomPassword();
            $generated = true;
        } else {
            $password = (string) $this->secret('Password (at least 8 characters)');
            if (mb_strlen($password) >= 8 && $password !== (string) $this->secret('Confirm password')) {
                $this->error('The passwords do not match.');

                return self::FAILURE;
            }
        }
        if (mb_strlen($password) < 8) {
            $this->error('The password must be at least 8 characters.');

            return self::FAILURE;
        }

        $user = new User([
            'name' => $this->argument('name') ?: Str::before($email, '@'),
            'email' => $email,
            'password' => $password,
            'timezone' => 'UTC',
        ]);
        $user->forceFill(['role' => User::ROLE_ADMIN, 'source' => User::SOURCE_ADMIN, 'email_verified_at' => now()])->save();
        $this->info('Created administrator '.$email.'.');
        if ($generated) {
            // Printed once to the console only. It is never written to a log or a file.
            $this->line('Generated password: '.$password);
            $this->line('Change it after the first sign-in (Profile, Change password).');
        }

        return self::SUCCESS;
    }

    private function randomPassword(int $length = 20): string
    {
        $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789';
        $out = '';
        for ($i = 0; $i < $length; $i++) {
            $out .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        }

        return $out;
    }
}
