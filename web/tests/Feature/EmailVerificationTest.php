<?php

namespace Tests\Feature;

use App\Mail\VerifyEmailMail;
use App\Models\User;
use App\Services\EmailVerification;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;

class EmailVerificationTest extends FeatureTestCase
{
    private function register(string $email = 'ann@example.com'): User
    {
        $this->post(route('register.store'), [
            'name' => 'Ann', 'email' => $email, 'company' => 'Ann Ltd',
            'password' => 'secret-pass-1', 'password_confirmation' => 'secret-pass-1',
        ])->assertRedirect(route('verification.notice'));

        return User::where('email', strtolower($email))->firstOrFail();
    }

    private function lastMail(): VerifyEmailMail
    {
        return Mail::sent(VerifyEmailMail::class)->last();
    }

    private function newcomer(): User
    {
        User::factory()->admin()->create(); // so the next registration is not the first one

        return $this->register();
    }

    public function test_first_registered_user_is_a_verified_admin_and_gets_no_mail(): void
    {
        Mail::fake();
        $this->post(route('register.store'), ['name' => 'Root', 'email' => 'root@example.com', 'password' => 'secret-pass-1', 'password_confirmation' => 'secret-pass-1'])
            ->assertRedirect(route('dashboard'));
        $u = User::first();
        $this->assertSame('admin', $u->role);
        $this->assertTrue($u->hasVerifiedEmail());
        Mail::assertNothingSent();
    }

    public function test_later_registrations_are_unverified_owners_with_signup_limits_and_one_mail(): void
    {
        Mail::fake();
        $u = $this->newcomer();
        $this->assertSame('owner', $u->role);
        $this->assertSame('signup', $u->source);
        $this->assertNull($u->parent_id);
        $this->assertFalse($u->hasVerifiedEmail());
        $this->assertSame(config('signage.signup_device_limit'), $u->device_limit);
        $this->assertSame(config('signage.signup_quota_bytes'), $u->quota_bytes);
        $this->assertAuthenticatedAs($u);
        Mail::assertSent(VerifyEmailMail::class, 1);

        $m = $this->lastMail();
        $this->assertMatchesRegularExpression('/^\d{6}$/', $m->code);
        $this->assertTrue(URL::hasValidSignature(\Illuminate\Http\Request::create($m->link)));
        $this->assertNotSame($m->code, $u->verification_code_hash);
        $this->assertStringNotContainsString($m->code, (string) $u->verification_code_hash);
        $m->assertSeeInHtml($m->code);
        $m->assertSeeInText($m->code);
        $m->assertSeeInText('ignore');
    }

    public function test_unverified_user_is_kept_on_the_verify_page_and_json_gets_403(): void
    {
        Mail::fake();
        $u = $this->newcomer();
        foreach (['/dashboard', '/files', '/devices', '/profile', '/'] as $url) {
            $this->actingAs($u)->get($url)->assertRedirect(route('verification.notice'));
        }
        $this->actingAs($u)->getJson('/files/picker')->assertStatus(403);
        $this->actingAs($u)->getJson('/devices/poll')->assertStatus(403);
        $this->actingAs($u)->get(route('verification.notice'))->assertOk()->assertSee('@example.com')->assertSee('spam');
    }

    public function test_login_of_unverified_user_lands_on_verify_page(): void
    {
        Mail::fake();
        $u = User::factory()->unverified()->create(['email' => 'u@example.com']);
        $this->post(route('login.attempt'), ['email' => 'u@example.com', 'password' => 'password'])->assertRedirect(route('verification.notice'));
    }

    public function test_correct_code_verifies_and_clears_code_fields(): void
    {
        Mail::fake();
        $u = $this->newcomer();
        $this->post(route('verification.submit'), ['code' => $this->lastMail()->code])->assertRedirect(route('dashboard'));
        $u->refresh();
        $this->assertTrue($u->hasVerifiedEmail());
        $this->assertNull($u->verification_code_hash);
        $this->actingAs($u)->get('/dashboard')->assertOk();
    }

    public function test_wrong_codes_count_and_five_wrong_attempts_invalidate_the_code(): void
    {
        Mail::fake();
        $u = $this->newcomer();
        $good = $this->lastMail()->code;
        $bad = $good === '000000' ? '111111' : '000000';
        for ($i = 1; $i <= 4; $i++) {
            $this->post(route('verification.submit'), ['code' => $bad])->assertSessionHasErrors('code');
            $this->assertSame($i, $u->fresh()->verification_attempts);
        }
        $this->post(route('verification.submit'), ['code' => $bad]);
        $this->assertNull($u->fresh()->verification_code_hash);
        // even the right code no longer works
        $this->post(route('verification.submit'), ['code' => $good])->assertSessionHasErrors('code');
        $this->assertFalse($u->fresh()->hasVerifiedEmail());
    }

    public function test_expired_code_is_rejected(): void
    {
        Mail::fake();
        $u = $this->newcomer();
        $code = $this->lastMail()->code;
        $this->travel(16)->minutes();
        $this->post(route('verification.submit'), ['code' => $code])->assertSessionHasErrors('code');
        $this->assertFalse($u->fresh()->hasVerifiedEmail());
    }

    public function test_resend_is_throttled_and_replaces_the_old_code(): void
    {
        Mail::fake();
        $u = $this->newcomer();
        $first = $this->lastMail()->code;

        $this->post(route('verification.resend'))->assertSessionHas('error'); // too soon (60 s)
        Mail::assertSent(VerifyEmailMail::class, 1);

        $this->travel(61)->seconds();
        $this->post(route('verification.resend'))->assertSessionHas('status');
        Mail::assertSent(VerifyEmailMail::class, 2);
        $second = $this->lastMail()->code;
        $this->assertNotSame('', $second);
        if ($first !== $second) {
            $this->post(route('verification.submit'), ['code' => $first])->assertSessionHasErrors('code');
        }
        // hourly cap: registration counted as 1, three more sends reach 5, the next is refused
        foreach ([3, 4, 5] as $n) {
            $this->travel(61)->seconds();
            $this->post(route('verification.resend'))->assertSessionHas('status');
            Mail::assertSent(VerifyEmailMail::class, $n);
        }
        $this->travel(61)->seconds();
        $this->post(route('verification.resend'))->assertSessionHas('error');
        Mail::assertSent(VerifyEmailMail::class, 5);
    }

    public function test_link_verifies_without_a_session_and_is_harmless_twice(): void
    {
        Mail::fake();
        $u = $this->newcomer();
        $link = $this->lastMail()->link;
        auth()->logout();
        $this->flushSession();

        $this->get($link)->assertRedirect(route('login'));
        $this->assertTrue($u->fresh()->hasVerifiedEmail());
        $this->get($link)->assertOk()->assertSee('already verified');
        $this->assertTrue($u->fresh()->hasVerifiedEmail());
    }

    public function test_link_while_signed_in_goes_to_the_dashboard(): void
    {
        Mail::fake();
        $u = $this->newcomer();
        $this->get($this->lastMail()->link)->assertRedirect(route('dashboard'));
    }

    public function test_tampered_and_expired_links_are_rejected_with_a_friendly_page(): void
    {
        Mail::fake();
        $u = $this->newcomer();
        $link = $this->lastMail()->link;

        $this->get($link.'x')->assertStatus(403)->assertSee('does not work');
        $this->get(str_replace('/'.$u->id.'/', '/'.($u->id + 1).'/', $link))->assertStatus(403);
        $this->assertFalse($u->fresh()->hasVerifiedEmail());

        $this->travel(61)->minutes();
        $this->get($link)->assertStatus(403)->assertSee('Resend');
        $this->assertFalse($u->fresh()->hasVerifiedEmail());
    }

    public function test_mail_failure_does_not_break_registration(): void
    {
        config(['mail.default' => 'failing', 'mail.mailers.failing' => ['transport' => 'smtp', 'host' => '127.0.0.1', 'port' => 1, 'timeout' => 1]]);
        User::factory()->admin()->create();
        $this->post(route('register.store'), ['name' => 'Ann', 'email' => 'x@example.com', 'password' => 'secret-pass-1', 'password_confirmation' => 'secret-pass-1'])
            ->assertRedirect(route('verification.notice'))->assertSessionHas('error');
        $this->get(route('verification.notice'))->assertOk()->assertSee('Resend email');
    }

    public function test_email_must_be_unique_ignoring_case(): void
    {
        User::factory()->admin()->create(['email' => 'dup@example.com']);
        $this->post(route('register.store'), ['name' => 'Ann', 'email' => 'DUP@Example.com', 'password' => 'secret-pass-1', 'password_confirmation' => 'secret-pass-1'])
            ->assertSessionHasErrors('email');
    }

    public function test_suspended_user_cannot_sign_in_and_is_signed_out(): void
    {
        $u = User::factory()->create(['email' => 's@example.com', 'disabled_at' => now()]);
        $this->post(route('login.attempt'), ['email' => 's@example.com', 'password' => 'password'])->assertSessionHasErrors('email');
        $this->assertGuest();
        $ok = User::factory()->create();
        $this->actingAs($ok)->get('/dashboard')->assertOk();
        $ok->forceFill(['disabled_at' => now()])->save();
        $this->get('/dashboard')->assertRedirect(route('login'));
    }

    public function test_mask_email(): void
    {
        $this->assertSame('a***@example.com', EmailVerification::maskEmail('anna@example.com'));
    }
}
