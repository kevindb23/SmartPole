<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\Hash;

class ProfileTest extends FeatureTestCase
{
    public function test_profile_page_tabs_render_for_owner(): void
    {
        $o = $this->owner();
        foreach (['general', 'profile', 'users'] as $tab) {
            $this->actingAs($o)->get(route('profile', ['tab' => $tab]))->assertOk()->assertViewHas('tab', $tab);
        }
    }

    public function test_profile_view_variables(): void
    {
        $o = $this->owner();
        $this->mediaFile($o);
        $this->device($o);
        $r = $this->actingAs($o)->get(route('profile'));
        $r->assertViewHasAll(['tab', 'user', 'account', 'usage', 'permissions', 'timezones']);
        $usage = $r->viewData('usage');
        $this->assertSame(1, $usage['files_count']);
        $this->assertSame(1, $usage['devices_count']);
        $this->assertGreaterThan(0, $usage['files_bytes']);
    }

    public function test_update_profile(): void
    {
        $o = $this->owner();
        $this->actingAs($o)->put(route('profile.update'), [
            'name' => 'New Name', 'email' => $o->email, 'company' => 'Acme', 'timezone' => 'Europe/Berlin',
        ])->assertRedirect()->assertSessionHasNoErrors();
        $o->refresh();
        $this->assertSame('New Name', $o->name);
        $this->assertSame('Acme', $o->company);
        $this->assertSame('Europe/Berlin', $o->timezone);
    }

    public function test_update_profile_validates_email_unique_and_timezone(): void
    {
        $o = $this->owner();
        $other = $this->owner();
        $this->actingAs($o)->put(route('profile.update'), ['name' => 'A', 'email' => $other->email, 'timezone' => 'UTC'])
            ->assertSessionHasErrors('email');
        $this->actingAs($o)->put(route('profile.update'), ['name' => 'A', 'email' => $o->email, 'timezone' => 'Mars/Base'])
            ->assertSessionHasErrors('timezone');
    }

    public function test_password_change_requires_current_password(): void
    {
        $o = $this->owner();
        $this->actingAs($o)->put(route('profile.password'), [
            'current_password' => 'wrong', 'password' => 'brand-new-pass1', 'password_confirmation' => 'brand-new-pass1',
        ])->assertSessionHasErrors('current_password');
        $this->assertTrue(Hash::check('password', $o->fresh()->password));
    }

    public function test_password_change_succeeds_with_current_password(): void
    {
        $o = $this->owner();
        $this->actingAs($o)->put(route('profile.password'), [
            'current_password' => 'password', 'password' => 'brand-new-pass1', 'password_confirmation' => 'brand-new-pass1',
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertTrue(Hash::check('brand-new-pass1', $o->fresh()->password));
    }

    public function test_password_change_requires_confirmation(): void
    {
        $o = $this->owner();
        $this->actingAs($o)->put(route('profile.password'), [
            'current_password' => 'password', 'password' => 'brand-new-pass1', 'password_confirmation' => 'different',
        ])->assertSessionHasErrors('password');
    }

    public function test_owner_creates_virtual_user(): void
    {
        $o = $this->owner();
        $this->actingAs($o)->post(route('profile.users.store'), [
            'name' => 'Staff', 'email' => 'staff@example.com', 'password' => 'staff-pass-1', 'password_confirmation' => 'staff-pass-1',
            'permissions' => ['files.manage', 'devices.view'],
        ])->assertRedirect()->assertSessionHasNoErrors();
        $s = User::where('email', 'staff@example.com')->first();
        $this->assertNotNull($s);
        $this->assertSame($o->id, $s->parent_id);
        $this->assertEqualsCanonicalizing(['files.manage', 'devices.view'], $s->permissions);
    }

    public function test_virtual_user_rejects_unknown_permission_key(): void
    {
        $o = $this->owner();
        $this->actingAs($o)->post(route('profile.users.store'), [
            'name' => 'Staff', 'email' => 'staff@example.com', 'password' => 'staff-pass-1', 'password_confirmation' => 'staff-pass-1',
            'permissions' => ['root.everything'],
        ])->assertSessionHasErrors();
        $this->assertNull(User::where('email', 'staff@example.com')->first());
    }

    public function test_owner_updates_virtual_user(): void
    {
        $o = $this->owner();
        $s = $this->subUser($o, ['files.manage']);
        $this->actingAs($o)->put(route('profile.users.update', $s), [
            'name' => 'Renamed', 'email' => $s->email, 'permissions' => ['playlists.manage'],
        ])->assertRedirect()->assertSessionHasNoErrors();
        $s->refresh();
        $this->assertSame('Renamed', $s->name);
        $this->assertSame(['playlists.manage'], $s->permissions);
    }

    public function test_owner_deletes_virtual_user(): void
    {
        $o = $this->owner();
        $s = $this->subUser($o);
        $this->actingAs($o)->delete(route('profile.users.destroy', $s))->assertRedirect();
        $this->assertDatabaseMissing('users', ['id' => $s->id]);
        $this->assertDatabaseHas('users', ['id' => $o->id]);
    }

    public function test_sub_user_cannot_manage_virtual_users(): void
    {
        $o = $this->owner();
        $s = $this->subUser($o, array_keys(User::PERMISSIONS));
        $other = $this->subUser($o);
        $this->actingAs($s)->post(route('profile.users.store'), [
            'name' => 'X', 'email' => 'x@example.com', 'password' => 'xxxxxxxx1', 'password_confirmation' => 'xxxxxxxx1',
        ])->assertForbidden();
        $this->actingAs($s)->put(route('profile.users.update', $other), ['name' => 'Hack', 'email' => $other->email])->assertForbidden();
        $this->actingAs($s)->delete(route('profile.users.destroy', $other))->assertForbidden();
        $this->assertDatabaseHas('users', ['id' => $other->id]);
    }

    public function test_owner_cannot_touch_another_accounts_virtual_user(): void
    {
        $a = $this->owner();
        $b = $this->owner();
        $sb = $this->subUser($b);
        $this->actingAs($a)->put(route('profile.users.update', $sb), ['name' => 'Hack', 'email' => $sb->email])->assertNotFound();
        $this->actingAs($a)->delete(route('profile.users.destroy', $sb))->assertNotFound();
        $this->assertDatabaseHas('users', ['id' => $sb->id]);
    }

    public function test_sub_user_profile_has_no_users_tab(): void
    {
        $o = $this->owner();
        $s = $this->subUser($o);
        $r = $this->actingAs($s)->get(route('profile', ['tab' => 'users']));
        // either falls back to another tab or is refused, but never lists virtual users
        if ($r->status() === 200) {
            $this->assertNotSame('users', $r->viewData('tab'));
        } else {
            $this->assertContains($r->status(), [302, 403, 404]);
        }
    }

    public function test_sub_user_sees_owners_data(): void
    {
        $o = $this->owner();
        $s = $this->subUser($o, ['devices.view']);
        $this->playlist($o, 'loopback', ['name' => 'Owner list']);
        $this->device($o, ['name' => 'Owner TV']);
        $this->actingAs($s)->get(route('playlists.index', 'loopback'))->assertOk()->assertSee('Owner list');
        $this->actingAs($s)->get(route('devices.index'))->assertOk()->assertSee('Owner TV');
    }

    public function test_sub_user_without_permission_gets_403(): void
    {
        $o = $this->owner();
        $s = $this->subUser($o, ['files.manage']);
        $this->actingAs($s)->post(route('playlists.store', 'loopback'), ['name' => 'Nope'])->assertForbidden();
        $this->actingAs($s)->post(route('broadcasts.store'), ['name' => 'Nope', 'devices' => 'none'])->assertForbidden();
        $this->actingAs($s)->get(route('devices.index'))->assertForbidden();
        $this->actingAs($s)->post(route('apps.store'), ['name' => 'x', 'type' => 'clock'])->assertForbidden();
        $this->assertDatabaseCount('playlists', 0);
        $this->assertDatabaseCount('broadcasts', 0);
    }

    public function test_sub_user_with_permission_can_act_on_owners_account(): void
    {
        $o = $this->owner();
        $s = $this->subUser($o, ['playlists.manage']);
        $this->actingAs($s)->post(route('playlists.store', 'loopback'), ['name' => 'By staff'])->assertRedirect();
        $this->assertDatabaseHas('playlists', ['name' => 'By staff', 'account_id' => $o->id]);
    }

    public function test_sub_user_without_files_permission_cannot_upload(): void
    {
        $o = $this->owner();
        $s = $this->subUser($o, ['playlists.manage']);
        $this->actingAs($s)->postJson(route('files.upload'), ['file' => $this->upload('a.png', $this->pngBytes())])->assertForbidden();
    }

    public function test_dashboard_renders_counts(): void
    {
        $s = $this->scenario();
        $r = $this->actingAs($s['owner'])->get(route('dashboard'))->assertOk();
        $c = $r->viewData('counts');
        foreach (['devices_total', 'devices_online', 'devices_playing', 'broadcasts_total', 'broadcasts_playing', 'broadcasts_attention', 'disk_total', 'disk_used', 'disk_free'] as $k) {
            $this->assertArrayHasKey($k, $c);
        }
        $this->assertSame(2, $c['devices_total']);
        $this->assertSame(1, $c['broadcasts_total']);
    }
}
