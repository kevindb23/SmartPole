<?php

namespace Tests\Feature;

use App\Mail\VerifyEmailMail;
use App\Models\Device;
use App\Models\MediaFile;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;

class UsersModuleTest extends FeatureTestCase
{
    private function admin(): User
    {
        return User::factory()->admin()->create(['name' => 'Root Admin', 'email' => 'root@example.com']);
    }

    private function signup(array $attrs = []): User
    {
        return User::factory()->create(array_merge(['source' => 'signup', 'role' => 'owner', 'device_limit' => 3], $attrs));
    }

    public function test_only_admins_reach_the_users_module(): void
    {
        $owner = $this->signup();
        $sub = $this->subUser($owner, ['devices.view']);
        $adminTeam = User::factory()->virtualOf($this->admin())->create();
        foreach (['/users', '/users/create'] as $url) {
            $this->actingAs($owner)->get($url)->assertForbidden();
            $this->actingAs($sub)->get($url)->assertForbidden();
            $this->actingAs($adminTeam)->get($url)->assertForbidden();
        }
        $this->actingAs($owner)->post('/users', [])->assertForbidden();
        $this->actingAs($owner)->get('/dashboard')->assertDontSee('/users"', false);
        \Auth::logout();
        $this->get('/users')->assertRedirect('/login');
    }

    public function test_admin_sees_list_with_types_and_nav_item(): void
    {
        $a = $this->admin();
        $s = $this->signup(['name' => 'Sam Signup']);
        $t = $this->subUser($s);
        $c = User::factory()->virtualOf($a)->create(['name' => 'Cara Created', 'source' => 'admin']);
        $r = $this->actingAs($a)->get('/users')->assertOk();
        $r->assertSee('Administrator')->assertSee('Self-registered')->assertSee('Admin-created')->assertSee('Team member');
        $r->assertSee('Sam Signup')->assertSee('Cara Created');
        $this->actingAs($a)->get('/dashboard')->assertSee('>Users<', false);
    }

    public function test_search_and_filters(): void
    {
        $a = $this->admin();
        $s = $this->signup(['name' => 'Zed Needle', 'email' => 'zed@example.com']);
        $u = $this->signup(['name' => 'Una Unverified', 'email_verified_at' => null]);
        $d = $this->signup(['name' => 'Dan Disabled', 'disabled_at' => now()]);
        $t = User::factory()->virtualOf($s)->create(['name' => 'Tia Team']);
        $c = User::factory()->virtualOf($a)->create(['name' => 'Cal Created', 'source' => 'admin']);

        $this->actingAs($a)->get('/users?q=needle')->assertSee('Zed Needle')->assertDontSee('Una Unverified');
        $this->actingAs($a)->get('/users?verified=no')->assertSee('Una Unverified')->assertDontSee('Zed Needle');
        $this->actingAs($a)->get('/users?status=suspended')->assertSee('Dan Disabled')->assertDontSee('Zed Needle');
        $this->actingAs($a)->get('/users?type=team')->assertSee('Tia Team')->assertDontSee('Una Unverified')->assertDontSee('Cal Created');
        $this->actingAs($a)->get('/users?type=admin_created')->assertSee('Cal Created')->assertDontSee('Tia Team');
        $this->actingAs($a)->get('/users?type=admin')->assertSee('root@example.com')->assertDontSee('Zed Needle');
        $this->actingAs($a)->get('/users?type=signup')->assertSee('Zed Needle')->assertDontSee('root@example.com');
    }

    public function test_pagination(): void
    {
        $a = $this->admin();
        User::factory()->count(30)->create();
        $this->actingAs($a)->get('/users')->assertSee('Page 1 of 2');
        $this->actingAs($a)->get('/users?page=2')->assertSee('Page 2 of 2');
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('presets')]
    public function test_create_staff_user_with_each_preset(string $preset, array $expected): void
    {
        $a = $this->admin();
        $this->actingAs($a)->post('/users', [
            'name' => 'Staff', 'email' => 'Staff@Example.com', 'kind' => 'member', 'preset' => $preset, 'password' => 'initial-pass-1',
        ])->assertRedirect();
        $u = User::where('email', 'staff@example.com')->firstOrFail();
        $this->assertSame($a->id, $u->parent_id);
        $this->assertSame('member', $u->role);
        $this->assertSame('admin', $u->source);
        $this->assertTrue($u->hasVerifiedEmail());
        $this->assertEqualsCanonicalizing($expected, $u->permissions);
        $this->assertSame('Admin-created', $u->typeLabel());
    }

    public static function presets(): array
    {
        return [
            'viewer' => ['viewer', ['devices.view']],
            'operator' => ['operator', ['devices.view', 'devices.manage', 'playlists.manage', 'files.manage']],
            'manager' => ['manager', array_keys(User::PERMISSIONS)],
        ];
    }

    public function test_custom_permissions_are_added_to_a_preset_and_unknown_ones_are_rejected(): void
    {
        $a = $this->admin();
        $this->actingAs($a)->post('/users', [
            'name' => 'C', 'email' => 'c@example.com', 'kind' => 'member', 'preset' => 'viewer', 'permissions' => ['broadcasts.manage'], 'password' => 'initial-pass-1',
        ])->assertRedirect();
        $this->assertEqualsCanonicalizing(['devices.view', 'broadcasts.manage'], User::where('email', 'c@example.com')->first()->permissions);
        $this->actingAs($a)->post('/users', [
            'name' => 'D', 'email' => 'd@example.com', 'kind' => 'member', 'permissions' => ['users.everything'], 'password' => 'initial-pass-1',
        ])->assertSessionHasErrors('permissions.0');
    }

    public function test_generated_password_is_shown_once_and_not_stored_in_plain_text(): void
    {
        $a = $this->admin();
        $r = $this->actingAs($a)->post('/users', ['name' => 'G', 'email' => 'g@example.com', 'kind' => 'member', 'preset' => 'viewer']);
        $r->assertRedirect();
        $page = $this->actingAs($a)->get($r->headers->get('Location'))->assertOk()->assertSee('shown only once');
        $u = User::where('email', 'g@example.com')->first();
        preg_match('/class="pw-once">([^<]+)</', $page->getContent(), $m);
        $this->assertNotEmpty($m[1]);
        $this->assertTrue(\Hash::check(trim($m[1]), $u->password));
        $this->assertNotSame(trim($m[1]), $u->password);
        $this->actingAs($a)->get($r->headers->get('Location'))->assertDontSee('shown only once'); // gone on reload
    }

    public function test_admin_created_member_is_limited_by_permissions_on_protected_routes(): void
    {
        $a = $this->admin();
        $this->actingAs($a)->post('/users', ['name' => 'V', 'email' => 'v@example.com', 'kind' => 'member', 'preset' => 'viewer', 'password' => 'initial-pass-1']);
        $viewer = User::where('email', 'v@example.com')->first();
        $this->actingAs($viewer)->get('/devices')->assertOk();
        $this->actingAs($viewer)->post('/files/folders', ['name' => 'x'])->assertForbidden();
        $this->actingAs($viewer)->post('/devices/activate', ['duid' => '123456', 'name' => 'x'])->assertForbidden();
        $this->actingAs($viewer)->get('/users')->assertForbidden();
        // works inside the admin's account only
        $this->playlist($a, 'loopback', ['name' => 'Admin loop']);
        $this->actingAs($viewer)->get('/playlists/loopback')->assertSee('Admin loop');
    }

    public function test_self_registered_owner_cannot_see_admin_account_data_and_vice_versa(): void
    {
        $a = $this->admin();
        $o = $this->signup();
        $this->playlist($a, 'loopback', ['name' => 'Secret admin playlist']);
        $own = $this->playlist($o, 'loopback', ['name' => 'Owner playlist']);
        $this->actingAs($o)->get('/playlists/loopback')->assertSee('Owner playlist')->assertDontSee('Secret admin playlist');
        $adminPl = \App\Models\Playlist::where('name', 'Secret admin playlist')->first();
        $this->actingAs($o)->get(route('playlists.show', $adminPl))->assertNotFound();
        $this->actingAs($a)->get(route('playlists.show', $own))->assertNotFound();
    }

    public function test_signup_owner_cannot_use_admin_only_routes_but_can_add_team_members(): void
    {
        $o = $this->signup();
        $this->actingAs($o)->post(route('profile.users.store'), ['name' => 'Tm', 'email' => 'tm@example.com', 'password' => 'team-pass-123', 'permissions' => ['devices.view']])->assertRedirect();
        $tm = User::where('email', 'tm@example.com')->first();
        $this->assertSame(['member', 'team', $o->id], [$tm->role, $tm->source, $tm->parent_id]);
        $this->assertTrue($tm->hasVerifiedEmail());
        $this->actingAs($tm)->get('/users')->assertForbidden();
    }

    public function test_create_administrator(): void
    {
        $a = $this->admin();
        $this->actingAs($a)->post('/users', ['name' => 'A2', 'email' => 'a2@example.com', 'kind' => 'admin', 'password' => 'initial-pass-1'])->assertRedirect();
        $u = User::where('email', 'a2@example.com')->first();
        $this->assertTrue($u->isAdmin());
        $this->assertNull($u->parent_id);
        $this->actingAs($u)->get('/users')->assertOk();
    }

    public function test_cannot_delete_suspend_or_demote_self_or_last_admin(): void
    {
        $a = $this->admin();
        $this->actingAs($a)->delete(route('users.destroy', $a->id))->assertSessionHas('error');
        $this->actingAs($a)->post(route('users.suspend', $a->id))->assertSessionHas('error');
        $this->actingAs($a)->put(route('users.update', $a->id), ['name' => 'x', 'email' => 'root@example.com', 'role' => 'owner'])->assertSessionHasErrors('role');
        $this->assertTrue($a->fresh()->isAdmin());
        $this->assertNull($a->fresh()->disabled_at);

        // last admin protected from another admin? Only one exists, so make a second then try removing both
        $b = User::factory()->admin()->create();
        $this->actingAs($a)->put(route('users.update', $b->id), ['name' => 'b', 'email' => $b->email, 'role' => 'owner'])->assertRedirect();
        $this->assertFalse($b->fresh()->isAdmin());
        $this->actingAs($b->fresh())->get('/users')->assertForbidden();

        $c = User::factory()->admin()->create();
        $this->actingAs($c)->delete(route('users.destroy', $a->id))->assertRedirect(); // two admins: allowed
        $this->assertNull(User::find($a->id));
        $this->actingAs($c)->delete(route('users.destroy', $c->id))->assertSessionHas('error');
        $this->assertSame(1, User::adminCount());
    }

    public function test_last_admin_cannot_be_demoted_deleted_or_suspended_by_bulk_actions(): void
    {
        $a = $this->admin();
        $only = $a;
        $b = User::factory()->admin()->create();
        $this->actingAs($b)->put(route('users.update', $a->id), ['name' => 'r', 'email' => 'root@example.com', 'role' => 'owner'])->assertRedirect(); // allowed: b remains
        $this->actingAs($b->fresh())->put(route('users.update', $b->id), ['name' => 'b', 'email' => $b->email, 'role' => 'owner'])->assertSessionHasErrors('role');
        $this->actingAs($b->fresh())->delete(route('users.destroy-many'), ['ids' => [$b->id]]);
        $this->assertNotNull(User::find($b->id));
        $this->actingAs($b->fresh())->post(route('users.suspend-many'), ['ids' => [$b->id]]);
        $this->assertNull($b->fresh()->disabled_at);
    }

    public function test_suspend_and_enable_by_admin_blocks_login(): void
    {
        $a = $this->admin();
        $u = $this->signup(['email' => 'sus@example.com']);
        $this->actingAs($a)->post(route('users.suspend', $u->id))->assertSessionHas('status');
        $this->assertNotNull($u->fresh()->disabled_at);
        auth()->logout();
        $this->post(route('login.attempt'), ['email' => 'sus@example.com', 'password' => 'password'])->assertSessionHasErrors('email');
        $this->assertGuest();
        $this->actingAs($a)->post(route('users.enable', $u->id));
        $this->assertNull($u->fresh()->disabled_at);
        auth()->logout();
        $this->post(route('login.attempt'), ['email' => 'sus@example.com', 'password' => 'password'])->assertRedirect();
        $this->assertAuthenticatedAs($u);
    }

    public function test_members_of_a_suspended_owner_are_blocked_too(): void
    {
        $o = $this->signup();
        $m = $this->subUser($o, ['devices.view']);
        $o->forceFill(['disabled_at' => now()])->save();
        $this->actingAs($m->fresh())->get('/dashboard')->assertRedirect(route('login'));
    }

    public function test_bulk_suspend_and_delete_skip_self(): void
    {
        $a = $this->admin();
        $x = $this->signup();
        $y = $this->signup();
        $this->actingAs($a)->post(route('users.suspend-many'), ['ids' => [$x->id, $y->id, $a->id]])->assertSessionHas('error');
        $this->assertNotNull($x->fresh()->disabled_at);
        $this->assertNull($a->fresh()->disabled_at);
        $this->actingAs($a)->delete(route('users.destroy-many'), ['ids' => [$x->id, $a->id]])->assertSessionHas('status');
        $this->assertNull(User::find($x->id));
        $this->assertNotNull(User::find($a->id));
    }

    public function test_manual_verify_and_resend_by_admin(): void
    {
        Mail::fake();
        $a = $this->admin();
        $u = $this->signup(['email_verified_at' => null]);
        $this->actingAs($a)->post(route('users.resend', $u->id))->assertSessionHas('status');
        Mail::assertSent(VerifyEmailMail::class, fn ($m) => $m->hasTo($u->email));
        $this->actingAs($a)->post(route('users.verify', $u->id));
        $this->assertTrue($u->fresh()->hasVerifiedEmail());
        $this->actingAs($a)->post(route('users.resend', $u->id))->assertSessionHas('error');
    }

    public function test_admin_changes_limits_for_owner_accounts(): void
    {
        $a = $this->admin();
        $o = $this->signup();
        $this->actingAs($a)->put(route('users.limits', $o->id), ['device_limit' => 7, 'quota_mb' => 2048])->assertRedirect();
        $this->assertSame([7, 2048 * 1048576], [$o->fresh()->device_limit, $o->fresh()->quota_bytes]);
        $t = $this->subUser($o);
        $this->actingAs($a)->put(route('users.limits', $t->id), ['device_limit' => 7, 'quota_mb' => 1])->assertNotFound();
        $this->actingAs($o)->put(route('users.limits', $o->id), ['device_limit' => 99, 'quota_mb' => 1])->assertForbidden();
    }

    public function test_deleting_an_owner_cascades_and_removes_stored_files(): void
    {
        $a = $this->admin();
        $o = $this->signup();
        $team = $this->subUser($o);
        $s = $this->scenario($o);
        $path = $s['file']->path;
        Storage::disk('media')->assertExists($path);
        $other = $this->scenario($this->signup());
        $dev = $s['d1']->id;
        Storage::disk('local')->put('device-files/'.$dev.'/1', 'x');

        $this->actingAs($a)->delete(route('users.destroy', $o->id))->assertRedirect(route('users.index'));

        $this->assertNull(User::find($o->id));
        $this->assertNull(User::find($team->id));
        $this->assertSame(0, MediaFile::where('account_id', $o->id)->count());
        $this->assertSame(0, Device::where('account_id', $o->id)->count());
        $this->assertNull(Device::find($dev));
        $this->assertSame(0, DB::table('playlists')->where('account_id', $o->id)->count());
        Storage::disk('media')->assertMissing($path);
        Storage::disk('local')->assertMissing('device-files/'.$dev.'/1');
        Storage::disk('media')->assertExists($other['file']->path); // other tenants untouched
        $this->assertNotNull(Device::find($other['d1']->id));
    }

    public function test_make_admin_command_creates_and_promotes(): void
    {
        $this->artisan('signage:make-admin', ['email' => 'New@Example.com', 'name' => 'New Admin'])
            ->expectsQuestion('Password (at least 8 characters)', 'long-enough-pass')
            ->expectsQuestion('Confirm password', 'long-enough-pass')
            ->assertSuccessful();
        $u = User::where('email', 'new@example.com')->first();
        $this->assertTrue($u->isAdmin());
        $this->assertTrue($u->hasVerifiedEmail());
        $this->assertTrue(\Hash::check('long-enough-pass', $u->password));

        $o = $this->signup(['email' => 'o@example.com', 'email_verified_at' => null]);
        $this->artisan('signage:make-admin', ['email' => 'o@example.com'])->assertSuccessful();
        $this->assertTrue($o->fresh()->isAdmin());
        $this->assertTrue($o->fresh()->hasVerifiedEmail());

        $m = $this->subUser($o);
        $this->artisan('signage:make-admin', ['email' => $m->email])->assertFailed();
        $this->artisan('signage:make-admin', ['email' => 'bad'])->assertFailed();
        $this->artisan('signage:make-admin', ['email' => 'short@example.com'])
            ->expectsQuestion('Password (at least 8 characters)', 'short')->assertFailed();
    }

    public function test_migration_backfills_existing_accounts(): void
    {
        $file = 'database/migrations/2026_12_12_000001_add_roles_and_verification_to_users.php';
        Artisan::call('migrate:rollback', ['--path' => $file]);
        $this->assertFalse(\Schema::hasColumn('users', 'role'));
        $ins = fn ($email, $parent = null) => DB::table('users')->insertGetId([
            'name' => $email, 'email' => $email, 'password' => 'x', 'parent_id' => $parent, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $first = $ins('first@example.com');
        $second = $ins('second@example.com');
        $sub = $ins('sub@example.com', $first);
        Artisan::call('migrate', ['--path' => $file]);

        $r = fn ($id) => DB::table('users')->find($id);
        $this->assertSame(['admin', 'admin'], [$r($first)->role, $r($first)->source]);
        $this->assertSame(['owner', 'signup'], [$r($second)->role, $r($second)->source]);
        $this->assertSame(['member', 'team'], [$r($sub)->role, $r($sub)->source]);
        foreach ([$first, $second, $sub] as $id) {
            $this->assertNotNull($r($id)->email_verified_at);
        }
    }

    public function test_make_admin_runs_without_prompts(): void
    {
        // --password
        $this->artisan('signage:make-admin', ['email' => 'a1@example.com', 'name' => 'A One', '--password' => 'long-enough-1'])->assertExitCode(0);
        $a1 = User::where('email', 'a1@example.com')->first();
        $this->assertTrue($a1->isAdmin());
        $this->assertTrue(\Hash::check('long-enough-1', $a1->password));

        // --password-env
        putenv('TEST_ADMIN_PW=from-the-environment');
        $this->artisan('signage:make-admin', ['email' => 'a2@example.com', '--password-env' => 'TEST_ADMIN_PW'])->assertExitCode(0);
        $this->assertTrue(\Hash::check('from-the-environment', User::where('email', 'a2@example.com')->first()->password));
        putenv('TEST_ADMIN_PW');

        // missing or empty variable
        $this->artisan('signage:make-admin', ['email' => 'a3@example.com', '--password-env' => 'NO_SUCH_VARIABLE_XYZ'])->expectsOutputToContain('empty or not set')->assertExitCode(1);
        $this->assertNull(User::where('email', 'a3@example.com')->first());

        // too short
        $this->artisan('signage:make-admin', ['email' => 'a4@example.com', '--password' => 'short'])->assertExitCode(1);

        // --generate prints a random password once and it works
        \Illuminate\Support\Facades\Artisan::call('signage:make-admin', ['email' => 'a5@example.com', '--generate' => true]);
        $out = \Illuminate\Support\Facades\Artisan::output();
        $this->assertMatchesRegularExpression('/Generated password: (\S{20})/', $out);
        preg_match('/Generated password: (\S{20})/', $out, $m);
        $this->assertTrue(\Hash::check($m[1], User::where('email', 'a5@example.com')->first()->password));
        $log = is_file(storage_path('logs/laravel.log')) ? file_get_contents(storage_path('logs/laravel.log')) : '';
        $this->assertStringNotContainsString($m[1], $log);
    }
}
