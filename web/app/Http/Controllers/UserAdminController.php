<?php

namespace App\Http\Controllers;

use App\Models\Device;
use App\Models\MediaFile;
use App\Models\User;
use App\Services\EmailVerification;
use App\Services\FileStorage;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Throwable;

/** Users module. Every route is behind the 'admin' middleware. */
class UserAdminController extends Controller
{
    public function index(Request $request)
    {
        $type = (string) $request->query('type', '');
        $verified = (string) $request->query('verified', '');
        $status = (string) $request->query('status', '');
        $q = trim((string) $request->query('q', ''));

        $query = User::query()->with('parent:id,name,email')->orderByDesc('id');
        if ($q !== '') {
            $like = '%'.str_replace('%', '', $q).'%';
            $query->where(fn ($w) => $w->whereLike('name', $like)->orWhereLike('email', $like)->orWhereLike('company', $like));
        }
        match ($type) {
            'admin' => $query->where('role', User::ROLE_ADMIN),
            'signup' => $query->where('role', '!=', User::ROLE_ADMIN)->where('source', User::SOURCE_SIGNUP),
            'admin_created' => $query->where('role', '!=', User::ROLE_ADMIN)->where('source', User::SOURCE_ADMIN),
            'team' => $query->where('role', '!=', User::ROLE_ADMIN)->where('source', User::SOURCE_TEAM),
            default => null,
        };
        if ($verified === 'yes') {
            $query->whereNotNull('email_verified_at');
        } elseif ($verified === 'no') {
            $query->whereNull('email_verified_at');
        }
        if ($status === 'active') {
            $query->whereNull('disabled_at');
        } elseif ($status === 'suspended') {
            $query->whereNotNull('disabled_at');
        }

        $users = $query->paginate(25)->withQueryString();

        $accountIds = $users->getCollection()->filter(fn ($u) => $u->parent_id === null)->pluck('id');
        $devices = Device::whereIn('account_id', $accountIds)->whereNotNull('activated_at')
            ->groupBy('account_id')->selectRaw('account_id, count(*) as c')->pluck('c', 'account_id');
        $storage = MediaFile::whereIn('account_id', $accountIds)
            ->groupBy('account_id')->selectRaw('account_id, sum(size) as s')->pluck('s', 'account_id');

        return view('users.index', [
            'users' => $users, 'devices' => $devices, 'storage' => $storage,
            'filters' => compact('q', 'type', 'verified', 'status'),
            'types' => User::TYPES,
        ]);
    }

    public function create()
    {
        return view('users.create', $this->formData());
    }

    public function store(Request $request)
    {
        $request->merge(['email' => Str::lower(trim((string) $request->input('email')))]);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'email:rfc', 'max:255', $this->uniqueEmail()],
            'kind' => ['required', Rule::in(['member', 'admin'])],
            'preset' => ['nullable', Rule::in(array_keys(config('signage.role_presets')))],
            'permissions' => ['nullable', 'array'],
            'permissions.*' => ['string', Rule::in(array_keys(User::PERMISSIONS))],
            'password' => ['nullable', 'string', 'min:8', 'max:255'],
        ]);

        $generated = null;
        $password = $data['password'] ?? null;
        if (! $password) {
            $password = $generated = $this->randomPassword();
        }

        $me = $request->user();
        $user = new User(['name' => $data['name'], 'email' => $data['email'], 'password' => $password, 'timezone' => $me->timezone]);
        if ($data['kind'] === 'admin') {
            $user->forceFill(['role' => User::ROLE_ADMIN, 'source' => User::SOURCE_ADMIN]);
        } else {
            $user->forceFill([
                'role' => User::ROLE_MEMBER, 'source' => User::SOURCE_ADMIN, 'parent_id' => $me->id,
                'company' => $me->company, 'permissions' => $this->resolvePermissions($data['preset'] ?? null, $data['permissions'] ?? []),
            ]);
        }
        $user->forceFill(['email_verified_at' => now()])->save();

        $redirect = redirect()->route('users.edit', $user->id)->with('status', 'User created and verified.');
        if ($generated !== null) {
            // Shown once on the next page. Kept encrypted in the session, never in plain text and never logged.
            $redirect->with('created_password', Crypt::encryptString($generated));
        }

        return $redirect;
    }

    public function edit(Request $request, int $user)
    {
        $target = User::with('parent:id,name,email')->findOrFail($user);
        $shown = null;
        if ($enc = session('created_password')) {
            try {
                $shown = Crypt::decryptString($enc);
            } catch (Throwable) {
                $shown = null;
            }
        }
        $account = $target->parent_id === null ? $target->id : $target->parent_id;

        return view('users.edit', $this->formData() + [
            'target' => $target, 'me' => $request->user(), 'shownPassword' => $shown,
            'devicesCount' => Device::where('account_id', $account)->whereNotNull('activated_at')->count(),
            'storageBytes' => (int) MediaFile::where('account_id', $account)->sum('size'),
            'selectedPerms' => $target->permissions ?? [],
        ]);
    }

    public function update(Request $request, int $user)
    {
        $target = User::findOrFail($user);
        $me = $request->user();
        $request->merge(['email' => Str::lower(trim((string) $request->input('email')))]);
        $rules = [
            'name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'email:rfc', 'max:255', $this->uniqueEmail($target->id)],
            'company' => ['nullable', 'string', 'max:120'],
            'password' => ['nullable', 'string', 'min:8', 'max:255'],
        ];
        if ($target->parent_id === null) {
            $rules['role'] = ['required', Rule::in([User::ROLE_ADMIN, User::ROLE_OWNER])];
        } else {
            $rules['preset'] = ['nullable', Rule::in(array_keys(config('signage.role_presets')))];
            $rules['permissions'] = ['nullable', 'array'];
            $rules['permissions.*'] = ['string', Rule::in(array_keys(User::PERMISSIONS))];
        }
        $data = $request->validate($rules);

        if ($target->parent_id === null && $data['role'] !== User::ROLE_ADMIN && $target->role === User::ROLE_ADMIN) {
            if ($target->id === $me->id) {
                return back()->withErrors(['role' => 'You cannot remove your own administrator role.']);
            }
            if (User::adminCount() <= 1) {
                return back()->withErrors(['role' => 'The last administrator cannot be demoted.']);
            }
        }

        $target->name = $data['name'];
        $target->email = $data['email'];
        $target->company = $data['company'] ?? null;
        if (! empty($data['password'])) {
            $target->password = $data['password'];
        }
        if ($target->parent_id === null) {
            $target->role = $data['role'];
        } else {
            $target->permissions = $this->resolvePermissions($data['preset'] ?? null, $data['permissions'] ?? []);
        }
        $target->save();

        return redirect()->route('users.edit', $target->id)->with('status', 'User saved.');
    }

    public function limits(Request $request, int $user)
    {
        $target = User::whereNull('parent_id')->findOrFail($user);
        $data = $request->validate([
            'device_limit' => ['required', 'integer', 'min:0', 'max:100000'],
            'quota_mb' => ['required', 'integer', 'min:0', 'max:10485760'],
        ]);
        $target->forceFill(['device_limit' => $data['device_limit'], 'quota_bytes' => $data['quota_mb'] * 1048576])->save();

        return redirect()->route('users.edit', $target->id)->with('status', 'Limits saved.');
    }

    public function verify(int $user)
    {
        $target = User::findOrFail($user);
        app(EmailVerification::class)->markVerified($target);

        return redirect()->route('users.edit', $target->id)->with('status', 'Email marked as verified.');
    }

    public function resend(int $user)
    {
        $target = User::findOrFail($user);
        if ($target->hasVerifiedEmail()) {
            return redirect()->route('users.edit', $target->id)->with('error', 'This email is already verified.');
        }
        $ok = $target->sendEmailVerificationNotification();

        return redirect()->route('users.edit', $target->id)->with($ok ? 'status' : 'error', $ok ? 'Verification email sent.' : 'The email could not be sent. Check the mail settings and the log.');
    }

    public function suspend(Request $request, int $user)
    {
        $target = User::findOrFail($user);
        if ($reason = $this->cannotSuspend($request->user(), $target)) {
            return back()->with('error', $reason);
        }
        $target->forceFill(['disabled_at' => now()])->save();
        $this->forgetSessions($target);

        return back()->with('status', $target->name.' is suspended.');
    }

    public function enable(int $user)
    {
        $target = User::findOrFail($user);
        $target->forceFill(['disabled_at' => null])->save();

        return back()->with('status', $target->name.' can sign in again.');
    }

    public function destroy(Request $request, int $user)
    {
        $target = User::findOrFail($user);
        if ($reason = $this->cannotDelete($request->user(), $target)) {
            return back()->with('error', $reason);
        }
        $name = $target->name;
        $this->purge($target);

        return redirect()->route('users.index')->with('status', $name.' was deleted.');
    }

    public function destroyMany(Request $request)
    {
        $ids = $this->ids($request);
        $done = 0;
        $skipped = [];
        foreach (User::whereIn('id', $ids)->orderBy('id')->get() as $target) {
            $target = User::find($target->id); // may already be gone through a cascade
            if (! $target) {
                continue;
            }
            if ($reason = $this->cannotDelete($request->user(), $target)) {
                $skipped[] = $target->name.': '.$reason;
                continue;
            }
            $this->purge($target);
            $done++;
        }

        return $this->bulkResult($done, 'deleted', $skipped);
    }

    public function suspendMany(Request $request)
    {
        $done = 0;
        $skipped = [];
        foreach (User::whereIn('id', $this->ids($request))->get() as $target) {
            if ($reason = $this->cannotSuspend($request->user(), $target)) {
                $skipped[] = $target->name.': '.$reason;
                continue;
            }
            $target->forceFill(['disabled_at' => now()])->save();
            $this->forgetSessions($target);
            $done++;
        }

        return $this->bulkResult($done, 'suspended', $skipped);
    }

    // ---- helpers ----

    private function ids(Request $request): array
    {
        return $request->validate(['ids' => ['required', 'array', 'min:1', 'max:200'], 'ids.*' => ['integer']])['ids'];
    }

    private function bulkResult(int $done, string $verb, array $skipped)
    {
        $r = redirect()->route('users.index')->with('status', $done.' user(s) '.$verb.'.');

        return $skipped ? $r->with('error', 'Skipped: '.implode('; ', $skipped)) : $r;
    }

    private function cannotDelete(User $me, User $target): ?string
    {
        if ($target->id === $me->id) {
            return 'You cannot delete yourself.';
        }
        if ($target->role === User::ROLE_ADMIN && $target->parent_id === null && User::adminCount() <= 1) {
            return 'The last administrator cannot be deleted.';
        }

        return null;
    }

    private function cannotSuspend(User $me, User $target): ?string
    {
        if ($target->id === $me->id) {
            return 'You cannot suspend yourself.';
        }
        if ($target->role === User::ROLE_ADMIN && $target->parent_id === null) {
            $otherActive = User::where('role', User::ROLE_ADMIN)->whereNull('parent_id')->whereNull('disabled_at')->where('id', '!=', $target->id)->exists();
            if (! $otherActive) {
                return 'The last active administrator cannot be suspended.';
            }
        }

        return null;
    }

    private function uniqueEmail(?int $ignore = null): \Closure
    {
        return function ($attribute, $value, $fail) use ($ignore) {
            $q = User::whereRaw('lower(email) = ?', [Str::lower($value)]);
            if ($ignore) {
                $q->where('id', '!=', $ignore);
            }
            if ($q->exists()) {
                $fail('The email has already been taken.');
            }
        };
    }

    /** Preset permissions plus any ticked boxes, in a stable order. */
    private function resolvePermissions(?string $preset, array $custom): array
    {
        $all = array_keys(User::PERMISSIONS);
        $perms = $custom;
        if ($preset) {
            $p = config('signage.role_presets.'.$preset.'.permissions');
            $perms = array_merge($perms, $p === 'all' ? $all : (array) $p);
        }

        return array_values(array_intersect($all, array_unique($perms)));
    }

    private function randomPassword(int $length = 16): string
    {
        $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789';
        $out = '';
        for ($i = 0; $i < $length; $i++) {
            $out .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        }

        return $out;
    }

    private function formData(): array
    {
        return ['presets' => config('signage.role_presets'), 'permissionLabels' => User::PERMISSIONS];
    }

    /** Ends the user's existing browser sessions (database driver only; other drivers rely on the active middleware). */
    private function forgetSessions(User $user): void
    {
        try {
            if (config('session.driver') === 'database') {
                DB::table(config('session.table', 'sessions'))->where('user_id', $user->id)->delete();
            }
        } catch (Throwable $e) {
            Log::warning('Could not clear sessions for user '.$user->id.': '.$e->getMessage());
        }
    }

    /** Deletes the user. For an account owner this also removes devices, data and the stored files. */
    private function purge(User $target): void
    {
        if ($target->parent_id !== null) {
            $target->delete();

            return;
        }
        $deviceIds = Device::where('account_id', $target->id)->pluck('id');
        $accountId = $target->id;
        DB::transaction(function () use ($target, $deviceIds) {
            Device::whereIn('id', $deviceIds)->delete();
            $target->delete(); // cascades files, playlists, apps, broadcasts, folders, team members
        });

        try {
            app(FileStorage::class)->disk()->deleteDirectory((string) $accountId);
            foreach ($deviceIds as $id) {
                Storage::disk('local')->deleteDirectory('device-files/'.$id);
            }
        } catch (Throwable $e) {
            Log::warning('Deleted user '.$accountId.' but could not remove all stored files: '.$e->getMessage());
        }
    }
}
