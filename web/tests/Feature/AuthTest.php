<?php

namespace Tests\Feature;

use App\Models\User;

class AuthTest extends FeatureTestCase
{
    public function test_guest_is_redirected_to_login_from_every_page(): void
    {
        foreach (['/dashboard', '/files', '/playlists/loopback', '/playlists/advertising', '/apps', '/devices', '/broadcasts', '/profile'] as $url) {
            $this->get($url)->assertRedirect('/login');
        }
    }

    public function test_guest_json_endpoints_are_protected(): void
    {
        $this->postJson('/files/upload')->assertStatus(401);
        $this->getJson('/files/picker')->assertStatus(401);
        $this->getJson('/devices/poll')->assertStatus(401);
    }

    public function test_login_and_register_pages_render_for_guests(): void
    {
        $this->get('/login')->assertOk();
        $this->get('/register')->assertOk();
    }

    public function test_authenticated_user_is_redirected_away_from_login(): void
    {
        $this->actingAs($this->owner())->get('/login')->assertRedirect();
    }

    public function test_root_redirects_to_dashboard_for_authenticated_user(): void
    {
        $this->actingAs($this->owner())->get('/')->assertRedirect(route('dashboard'));
    }

    public function test_register_creates_owner_and_logs_in(): void
    {
        $r = $this->post(route('register.store'), [
            'name' => 'Ann Owner', 'email' => 'ann@example.com', 'company' => 'Ann Ltd',
            'password' => 'secret-pass-1', 'password_confirmation' => 'secret-pass-1',
        ]);
        $r->assertRedirect();
        $u = User::where('email', 'ann@example.com')->first();
        $this->assertNotNull($u);
        $this->assertNull($u->parent_id);
        $this->assertSame('Ann Ltd', $u->company);
        $this->assertNotSame('secret-pass-1', $u->password);
        $this->assertAuthenticatedAs($u);
        $this->get(route('dashboard'))->assertOk();
    }

    public function test_register_validates_input(): void
    {
        $this->post(route('register.store'), ['name' => '', 'email' => 'nope', 'password' => 'a', 'password_confirmation' => 'b'])
            ->assertSessionHasErrors(['name', 'email', 'password']);
        $this->assertGuest();
    }

    public function test_register_rejects_duplicate_email(): void
    {
        $this->owner(['email' => 'dup@example.com']);
        $this->post(route('register.store'), [
            'name' => 'X', 'email' => 'dup@example.com', 'password' => 'secret-pass-1', 'password_confirmation' => 'secret-pass-1',
        ])->assertSessionHasErrors('email');
        $this->assertSame(1, User::where('email', 'dup@example.com')->count());
    }

    public function test_login_with_valid_credentials(): void
    {
        $u = $this->owner(['email' => 'log@example.com']);
        $this->post(route('login.attempt'), ['email' => 'log@example.com', 'password' => 'password'])
            ->assertRedirect();
        $this->assertAuthenticatedAs($u);
    }

    public function test_login_with_wrong_password_fails(): void
    {
        $this->owner(['email' => 'log@example.com']);
        $this->post(route('login.attempt'), ['email' => 'log@example.com', 'password' => 'wrong'])
            ->assertSessionHasErrors();
        $this->assertGuest();
    }

    public function test_login_with_unknown_email_fails(): void
    {
        $this->post(route('login.attempt'), ['email' => 'ghost@example.com', 'password' => 'password'])->assertSessionHasErrors();
        $this->assertGuest();
    }

    public function test_sub_user_can_login(): void
    {
        $o = $this->owner();
        $s = $this->subUser($o, ['devices.view']);
        $this->post(route('login.attempt'), ['email' => $s->email, 'password' => 'password']);
        $this->assertAuthenticatedAs($s);
    }

    public function test_logout_ends_session(): void
    {
        $this->actingAs($this->owner());
        $this->post(route('logout'))->assertRedirect();
        $this->assertGuest();
        $this->get('/dashboard')->assertRedirect('/login');
    }
}
