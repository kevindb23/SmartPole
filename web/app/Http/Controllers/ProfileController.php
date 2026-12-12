<?php

namespace App\Http\Controllers;

use App\Models\Device;
use App\Models\MediaFile;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;

class ProfileController extends Controller
{
    public function show(Request $request)
    {
        $user = $request->user();
        $tab = $request->query('tab', 'general');
        $allowed = $user->isOwner() ? ['general', 'profile', 'users'] : ['general', 'profile'];
        if (! in_array($tab, $allowed, true)) {
            $tab = 'general';
        }
        $accountId = $user->accountId();

        return view('profile.show', [
            'tab' => $tab,
            'user' => $user,
            'account' => $user->account(),
            'usage' => [
                'files_bytes' => (int) MediaFile::where('account_id', $accountId)->sum('size'),
                'files_count' => MediaFile::where('account_id', $accountId)->count(),
                'devices_count' => Device::where('account_id', $accountId)->whereNotNull('activated_at')->count(),
            ],
            'virtualUsers' => $user->isOwner() ? User::where('parent_id', $user->id)->orderBy('name')->get() : collect(),
            'permissions' => User::PERMISSIONS,
            'timezones' => \DateTimeZone::listIdentifiers(),
        ]);
    }

    public function update(Request $request)
    {
        $user = $request->user();
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'email', 'max:255', Rule::unique('users', 'email')->ignore($user->id)],
            'company' => ['nullable', 'string', 'max:120'],
            'timezone' => ['required', Rule::in(\DateTimeZone::listIdentifiers())],
        ]);
        $user->update($data);

        return redirect()->route('profile', ['tab' => 'profile'])->with('status', 'Profile saved.');
    }

    public function password(Request $request)
    {
        $user = $request->user();
        $data = $request->validate([
            'current_password' => ['required', 'string'],
            'password' => ['required', 'string', 'min:8', 'max:255', 'confirmed', 'different:current_password'],
        ]);
        if (! Hash::check($data['current_password'], $user->password)) {
            return redirect()->route('profile', ['tab' => 'profile'])
                ->withErrors(['current_password' => 'The current password is incorrect.']);
        }
        $user->update(['password' => $data['password']]);
        $request->session()->regenerate();

        return redirect()->route('profile', ['tab' => 'profile'])->with('status', 'Password changed.');
    }

    public function storeUser(Request $request)
    {
        $owner = $this->owner($request);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'password' => ['required', 'string', 'min:8', 'max:255'],
            'permissions' => ['nullable', 'array'],
            'permissions.*' => ['string', Rule::in(array_keys(User::PERMISSIONS))],
        ]);

        // Team members are added by the account owner, who vouches for them: no email verification needed.
        $member = new User([
            'name' => $data['name'],
            'email' => $data['email'],
            'password' => $data['password'],
            'permissions' => array_values(array_unique($data['permissions'] ?? [])),
            'parent_id' => $owner->id,
            'timezone' => $owner->timezone,
            'company' => $owner->company,
        ]);
        $member->forceFill(['role' => User::ROLE_MEMBER, 'source' => User::SOURCE_TEAM, 'email_verified_at' => now()])->save();

        return redirect()->route('profile', ['tab' => 'users'])->with('status', 'User added.');
    }

    public function updateUser(Request $request, int $user)
    {
        $owner = $this->owner($request);
        $virtual = User::where('parent_id', $owner->id)->findOrFail($user);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'email', 'max:255', Rule::unique('users', 'email')->ignore($virtual->id)],
            'password' => ['nullable', 'string', 'min:8', 'max:255'],
            'permissions' => ['nullable', 'array'],
            'permissions.*' => ['string', Rule::in(array_keys(User::PERMISSIONS))],
        ]);

        $virtual->name = $data['name'];
        $virtual->email = $data['email'];
        $virtual->permissions = array_values(array_unique($data['permissions'] ?? []));
        if (! empty($data['password'])) {
            $virtual->password = $data['password'];
        }
        $virtual->save();

        return redirect()->route('profile', ['tab' => 'users'])->with('status', 'User updated.');
    }

    public function destroyUser(Request $request, int $user)
    {
        $owner = $this->owner($request);
        $virtual = User::where('parent_id', $owner->id)->findOrFail($user);
        $virtual->delete();

        return redirect()->route('profile', ['tab' => 'users'])->with('status', 'User removed.');
    }

    private function owner(Request $request): User
    {
        $user = $request->user();
        abort_unless($user->isOwner(), 403, 'Only the account owner can manage users.');

        return $user;
    }
}
