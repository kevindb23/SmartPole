<?php

namespace Tests\Feature;

use App\Mail\VerifyEmailMail;
use App\Models\Device;
use App\Models\User;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;

class DeviceAccountApiTest extends FeatureTestCase
{
    private function pending(): Device
    {
        return $this->pendingDevice('654321');
    }

    private function post_(Device $d, string $path, array $body = [])
    {
        return $this->postJson('/api/device/account/'.$path, $body, $this->deviceHeaders($d));
    }

    private function reg(Device $d, string $email = 'new@example.com')
    {
        return $this->post_($d, 'register', ['name' => 'Nia', 'email' => $email, 'password' => 'secret-pass-1', 'password_confirmation' => 'secret-pass-1']);
    }

    private function code(): string
    {
        return Mail::sent(VerifyEmailMail::class)->last()->code;
    }

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        User::factory()->admin()->create(); // register is not "first user"
    }

    public function test_bad_or_missing_device_token_is_401_on_every_endpoint(): void
    {
        foreach (['register', 'verify', 'resend', 'login'] as $p) {
            $this->postJson('/api/device/account/'.$p, [])->assertStatus(401);
            $this->postJson('/api/device/account/'.$p, [], ['Authorization' => 'Bearer '.str_repeat('z', 40)])->assertStatus(401);
        }
    }

    public function test_register_returns_201_sends_mail_and_does_not_activate_the_device(): void
    {
        $d = $this->pending();
        $this->reg($d)->assertCreated()->assertExactJson([
            'email' => 'new@example.com', 'verification_required' => true, 'code_ttl_seconds' => 900, 'resend_after_seconds' => 60,
        ]);
        $u = User::where('email', 'new@example.com')->first();
        $this->assertSame(['owner', 'signup'], [$u->role, $u->source]);
        $this->assertSame(config('signage.signup_device_limit'), $u->device_limit);
        Mail::assertSent(VerifyEmailMail::class, 1);
        $d->refresh();
        $this->assertNull($d->account_id);
        $this->assertNull($d->activated_at);
    }

    public function test_register_validates_and_rejects_duplicates_case_insensitively(): void
    {
        $d = $this->pending();
        $this->post_($d, 'register', ['name' => '', 'email' => 'nope', 'password' => 'a', 'password_confirmation' => 'b'])
            ->assertStatus(422)->assertJsonValidationErrors(['name', 'email', 'password']);
        $this->reg($d, 'Dup@Example.com')->assertCreated();
        $this->reg($d, 'dup@example.com')->assertStatus(422)->assertJsonValidationErrors('email');
    }

    public function test_register_as_first_user_is_an_admin_and_needs_no_verification(): void
    {
        User::query()->delete();
        $this->reg($this->pending(), 'first@example.com')->assertCreated()->assertJson(['verification_required' => false]);
        $this->assertTrue(User::first()->isAdmin());
        Mail::assertNothingSent();
    }

    public function test_verify_success_and_error_shapes(): void
    {
        $d = $this->pending();
        $this->reg($d);
        $good = $this->code();
        $bad = $good === '000000' ? '111111' : '000000';

        $this->post_($d, 'verify', ['email' => 'new@example.com', 'code' => $bad])->assertStatus(422)->assertExactJson(['error' => 'invalid_code', 'attempts_left' => 4]);
        $this->post_($d, 'verify', ['email' => 'NEW@example.com', 'code' => $good])->assertOk()->assertExactJson(['verified' => true]);
        $this->assertTrue(User::where('email', 'new@example.com')->first()->hasVerifiedEmail());
    }

    public function test_verify_locks_after_five_wrong_codes_and_reports_expiry(): void
    {
        $d = $this->pending();
        $this->reg($d);
        $good = $this->code();
        $bad = $good === '000000' ? '111111' : '000000';
        foreach ([4, 3, 2, 1] as $left) {
            $this->post_($d, 'verify', ['email' => 'new@example.com', 'code' => $bad])->assertStatus(422)->assertJson(['attempts_left' => $left]);
        }
        $this->post_($d, 'verify', ['email' => 'new@example.com', 'code' => $bad])->assertStatus(423)->assertExactJson(['error' => 'too_many_attempts']);
        $this->post_($d, 'verify', ['email' => 'new@example.com', 'code' => $good])->assertStatus(422)->assertJson(['error' => 'invalid_code']);

        RateLimiter::clear('acct-resend-min:'.sha1('new@example.com'));
        $this->post_($d, 'resend', ['email' => 'new@example.com'])->assertOk();
        $fresh = $this->code();
        $this->travel(16)->minutes();
        $this->post_($d, 'verify', ['email' => 'new@example.com', 'code' => $fresh])->assertStatus(410)->assertExactJson(['error' => 'code_expired']);
    }

    public function test_verify_does_not_reveal_whether_an_email_exists(): void
    {
        $d = $this->pending();
        $unknown = $this->post_($d, 'verify', ['email' => 'ghost@example.com', 'code' => '123456']);
        $verifiedUser = User::factory()->create(['email' => 'real@example.com']);
        $verified = $this->post_($d, 'verify', ['email' => 'real@example.com', 'code' => '123456']);
        $unknown->assertStatus(422)->assertExactJson(['error' => 'invalid_code', 'attempts_left' => 0]);
        $verified->assertStatus(422)->assertExactJson(['error' => 'invalid_code', 'attempts_left' => 0]);
    }

    public function test_resend_is_identical_for_unknown_unverified_and_verified_and_sends_only_when_useful(): void
    {
        $d = $this->pending();
        User::factory()->create(['email' => 'verified@example.com']);
        User::factory()->unverified()->create(['email' => 'pending@example.com']);
        foreach (['ghost@example.com', 'verified@example.com', 'pending@example.com'] as $e) {
            $this->post_($d, 'resend', ['email' => $e])->assertOk()->assertExactJson(['resend_after_seconds' => 60]);
        }
        Mail::assertSent(VerifyEmailMail::class, 1);
        Mail::assertSent(VerifyEmailMail::class, fn ($m) => $m->hasTo('pending@example.com'));
    }

    public function test_resend_throttles_per_email_with_retry_after(): void
    {
        $d = $this->pending();
        $this->post_($d, 'resend', ['email' => 'ghost@example.com'])->assertOk();
        $r = $this->post_($d, 'resend', ['email' => 'ghost@example.com'])->assertStatus(429);
        $this->assertGreaterThan(0, (int) $r->headers->get('Retry-After'));
        // an existing address is throttled exactly the same way
        User::factory()->unverified()->create(['email' => 'p@example.com']);
        $this->post_($d, 'resend', ['email' => 'p@example.com'])->assertOk();
        $this->post_($d, 'resend', ['email' => 'p@example.com'])->assertStatus(429);
        // hourly cap of 5
        for ($i = 0; $i < 5; $i++) {
            $this->travel(61)->seconds();
            $this->post_($d, 'resend', ['email' => 'cap@example.com'])->assertOk();
        }
        $this->travel(61)->seconds();
        $this->post_($d, 'resend', ['email' => 'cap@example.com'])->assertStatus(429);
    }

    private function verifiedUser(array $attrs = []): User
    {
        return User::factory()->create(array_merge(['email' => 'who@example.com'], $attrs));
    }

    public function test_login_claims_this_device_into_the_users_account(): void
    {
        $u = $this->verifiedUser();
        $d = $this->pending();
        $this->post_($d, 'login', ['email' => 'WHO@example.com', 'password' => 'password', 'device_name' => 'Lobby TV'])
            ->assertOk()->assertExactJson(['activated' => true, 'name' => 'Lobby TV']);
        $d->refresh();
        $this->assertSame($u->id, $d->account_id);
        $this->assertSame('Lobby TV', $d->name);
        $this->assertNotNull($d->activated_at);
        $this->assertNull($d->duid_expires_at);
        $this->assertSame(Device::DEFAULT_SETTINGS, $d->settings);
        // the same token keeps working and is now an activated device
        $this->getJson('/api/device/status', $this->deviceHeaders($d))->assertOk();
    }

    public function test_login_through_register_verify_login_flow(): void
    {
        $d = $this->pending();
        $this->reg($d)->assertCreated();
        $this->post_($d, 'login', ['email' => 'new@example.com', 'password' => 'secret-pass-1', 'device_name' => 'TV'])
            ->assertStatus(403)->assertExactJson(['error' => 'email_not_verified']);
        $this->post_($d, 'verify', ['email' => 'new@example.com', 'code' => $this->code()])->assertOk();
        $this->post_($d, 'login', ['email' => 'new@example.com', 'password' => 'secret-pass-1', 'device_name' => 'TV'])->assertOk();
    }

    public function test_login_claims_into_the_admin_account_for_admin_created_members(): void
    {
        $admin = User::factory()->admin()->create();
        $m = User::factory()->virtualOf($admin, ['devices.manage'])->create(['email' => 'staff@example.com', 'source' => 'admin']);
        $d = $this->pending();
        $this->post_($d, 'login', ['email' => 'staff@example.com', 'password' => 'password', 'device_name' => 'TV'])->assertOk();
        $this->assertSame($admin->id, $d->fresh()->account_id);
    }

    public function test_login_requires_the_devices_manage_permission(): void
    {
        $o = $this->verifiedUser();
        User::factory()->virtualOf($o, ['devices.view'])->create(['email' => 'viewer@example.com']);
        $d = $this->pending();
        $this->post_($d, 'login', ['email' => 'viewer@example.com', 'password' => 'password', 'device_name' => 'TV'])
            ->assertStatus(422)->assertJsonPath('errors.email.0', 'These credentials do not match our records.');
        $this->assertNull($d->fresh()->activated_at);
    }

    public function test_wrong_unknown_and_suspended_logins_share_one_422_and_never_401(): void
    {
        $this->verifiedUser();
        $this->verifiedUser(['email' => 'sus@example.com', 'disabled_at' => now()]);
        $d = $this->pending();
        $bodies = [];
        foreach ([['who@example.com', 'wrong-pass'], ['ghost@example.com', 'password'], ['sus@example.com', 'password']] as [$e, $p]) {
            $r = $this->post_($d, 'login', ['email' => $e, 'password' => $p, 'device_name' => 'TV'])->assertStatus(422);
            $bodies[] = $r->getContent();
            $r->assertJsonPath('errors.email.0', 'These credentials do not match our records.');
        }
        $this->assertCount(1, array_unique($bodies));
        $this->assertNull($d->fresh()->activated_at);
    }

    public function test_device_limit_returns_422_on_the_device_key(): void
    {
        $o = $this->verifiedUser(['device_limit' => 1]);
        $this->device($o);
        $d = $this->pending();
        $this->post_($d, 'login', ['email' => 'who@example.com', 'password' => 'password', 'device_name' => 'TV'])
            ->assertStatus(422)->assertJsonPath('errors.device.0', 'Device limit reached for this account.');
        $this->assertNull($d->fresh()->activated_at);
    }

    public function test_already_activated_device_gets_409(): void
    {
        $o = $this->verifiedUser();
        $d = $this->device($o);
        $this->post_($d, 'login', ['email' => 'who@example.com', 'password' => 'password', 'device_name' => 'TV'])
            ->assertStatus(409)->assertExactJson(['error' => 'already_activated']);
    }

    public function test_login_cannot_claim_another_tenants_device_and_leaves_other_accounts_alone(): void
    {
        $a = $this->verifiedUser();
        $other = User::factory()->create();
        $theirs = $this->device($other, ['name' => 'Theirs']);
        $d = $this->pending();
        $this->post_($d, 'login', ['email' => 'who@example.com', 'password' => 'password', 'device_name' => 'Mine'])->assertOk();
        $this->assertSame($other->id, $theirs->fresh()->account_id);
        $this->assertSame('Theirs', $theirs->fresh()->name);
        $this->assertSame($a->id, $d->fresh()->account_id);
    }

    public function test_login_is_throttled_per_email_and_ip_after_five_failures(): void
    {
        $this->verifiedUser();
        $d = $this->pending();
        for ($i = 0; $i < 5; $i++) {
            $this->post_($d, 'login', ['email' => 'who@example.com', 'password' => 'bad-'.$i, 'device_name' => 'TV'])->assertStatus(422);
        }
        $r = $this->post_($d, 'login', ['email' => 'who@example.com', 'password' => 'password', 'device_name' => 'TV'])->assertStatus(429);
        $this->assertGreaterThan(0, (int) $r->headers->get('Retry-After'));
        $this->assertNull($d->fresh()->activated_at);
        // a different email is not affected
        $this->verifiedUser(['email' => 'other@example.com']);
        $this->post_($d, 'login', ['email' => 'other@example.com', 'password' => 'password', 'device_name' => 'TV'])->assertOk();
    }

    public function test_login_is_throttled_per_device_and_ip_per_minute(): void
    {
        $d = $this->pending();
        $codes = [];
        for ($i = 0; $i < 12; $i++) {
            $codes[] = $this->post_($d, 'login', ['email' => 'e'.$i.'@example.com', 'password' => 'x', 'device_name' => 'TV'])->getStatusCode();
        }
        $this->assertSame(429, end($codes));
        $this->assertSame(422, $codes[0]);
    }

    public function test_login_validates_input(): void
    {
        $d = $this->pending();
        $this->post_($d, 'login', [])->assertStatus(422)->assertJsonValidationErrors(['email', 'password', 'device_name']);
    }
}
