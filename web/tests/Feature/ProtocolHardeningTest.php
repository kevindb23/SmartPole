<?php

namespace Tests\Feature;

use App\Models\Device;
use Illuminate\Support\Facades\RateLimiter;

class ProtocolHardeningTest extends FeatureTestCase
{
    private function playing(): array
    {
        $s = $this->scenario();
        $s['b']->update(['status' => 'playing', 'version' => 3]);

        return $s;
    }

    public function test_invalid_token_spraying_is_rate_limited_per_ip(): void
    {
        RateLimiter::clear('device-auth-fail:127.0.0.1');
        for ($i = 0; $i < 60; $i++) {
            $this->getJson('/api/device/status', ['Authorization' => 'Bearer '.str_repeat(chr(97 + $i % 26), 20).$i])->assertStatus(401);
        }
        $this->getJson('/api/device/status', ['Authorization' => 'Bearer '.str_repeat('z', 40)])->assertStatus(429)->assertHeader('Retry-After');
    }

    public function test_valid_device_still_works_while_its_ip_is_blocked_for_bad_tokens(): void
    {
        $d = $this->device($this->owner());
        for ($i = 0; $i < 61; $i++) {
            $this->getJson('/api/device/status', ['Authorization' => 'Bearer '.str_repeat('q', 25).$i])->status();
        }
        $this->getJson('/api/device/status', ['Authorization' => 'Bearer '.str_repeat('y', 40)])->assertStatus(429);
        $this->getJson('/api/device/status', $this->deviceHeaders($d))->assertOk();
    }

    public function test_valid_devices_are_not_penalised_by_failed_attempts_of_others_before_limit(): void
    {
        $d = $this->device($this->owner());
        $this->getJson('/api/device/status', ['Authorization' => 'Bearer nope-nope-nope-nope-nope'])->assertStatus(401);
        $this->getJson('/api/device/status', $this->deviceHeaders($d))->assertOk();
    }

    public function test_open_ended_range_at_or_after_eof_is_416(): void
    {
        $s = $this->playing();
        $total = strlen($this->mp4Bytes());
        foreach ([$total, $total + 500] as $start) {
            $r = $this->get('/api/device/media/'.$s['file']->uuid, $this->deviceHeaders($s['d1']) + ['Range' => "bytes=$start-"])->assertStatus(416);
            $this->assertSame("bytes */$total", $r->headers->get('Content-Range'));
        }
        // Last byte is still satisfiable.
        $this->get('/api/device/media/'.$s['file']->uuid, $this->deviceHeaders($s['d1']) + ['Range' => 'bytes='.($total - 1).'-'])->assertStatus(206);
    }

    public function test_if_range_with_stale_etag_returns_full_200_and_matching_returns_206(): void
    {
        $s = $this->playing();
        $url = '/api/device/media/'.$s['file']->uuid;
        $etag = $this->get($url, $this->deviceHeaders($s['d1']))->headers->get('ETag');
        $this->assertSame('"'.$s['file']->sha256.'"', $etag);
        $this->get($url, $this->deviceHeaders($s['d1']) + ['Range' => 'bytes=0-3', 'If-Range' => $etag])->assertStatus(206);
        $this->get($url, $this->deviceHeaders($s['d1']) + ['Range' => 'bytes=0-3', 'If-Range' => '"stale"'])->assertStatus(200);
    }

    public function test_heartbeat_rejects_out_of_range_numbers(): void
    {
        $d = $this->device($this->owner());
        $h = $this->deviceHeaders($d);
        $this->postJson('/api/device/heartbeat', ['applied_version' => 4294967296], $h)->assertStatus(422);
        $this->postJson('/api/device/heartbeat', ['storage_free_bytes' => -1], $h)->assertStatus(422);
        $this->postJson('/api/device/heartbeat', ['now_playing' => str_repeat('a', 256)], $h)->assertStatus(422);
        $this->postJson('/api/device/heartbeat', ['ip' => 'not-an-ip'], $h)->assertStatus(422);
    }

    public function test_device_supplied_fields_are_escaped_in_dashboard(): void
    {
        $o = $this->owner();
        $d = $this->device($o, ['name' => 'Lobby']);
        $this->postJson('/api/device/heartbeat', ['now_playing' => '<script>alert(1)</script>', 'app_version' => '<img src=x onerror=1>'], $this->deviceHeaders($d))->assertOk();
        foreach ([route('devices.index'), route('devices.show', $d)] as $url) {
            $html = $this->actingAs($o)->get($url)->assertOk()->getContent();
            $this->assertStringNotContainsString('<script>alert(1)</script>', $html);
            $this->assertStringNotContainsString('<img src=x', $html);
        }
    }

    public function test_activation_is_throttled_per_ip_across_accounts(): void
    {
        RateLimiter::clear('ip:127.0.0.1');
        $codes = 0;
        for ($i = 0; $i < 31; $i++) {
            $u = $this->owner();
            $status = $this->actingAs($u)->postJson(route('devices.activate'), ['duid' => sprintf('%06d', 100000 + $i), 'name' => 'x'])->status();
            $codes += $status === 429 ? 1 : 0;
        }
        $this->assertGreaterThanOrEqual(1, $codes);
    }

    public function test_activation_user_throttle_and_generic_error(): void
    {
        $u = $this->owner();
        $this->pendingDevice('654321');
        for ($i = 0; $i < 10; $i++) {
            $this->actingAs($u)->postJson(route('devices.activate'), ['duid' => '111111', 'name' => 'x'])->assertStatus(422)->assertJsonPath('message', 'Code not found or expired');
        }
        $this->actingAs($u)->postJson(route('devices.activate'), ['duid' => '654321', 'name' => 'x'])->assertStatus(429);
    }

    public function test_pairing_codes_are_six_digits_and_unique(): void
    {
        $codes = [];
        for ($i = 0; $i < 10; $i++) {
            $codes[] = $this->postJson('/api/device/register')->assertCreated()->json('duid');
        }
        foreach ($codes as $c) {
            $this->assertMatchesRegularExpression('/^[1-9][0-9]{5}$/', $c);
        }
        $this->assertCount(10, array_unique($codes));
    }

    public function test_token_is_stored_hashed_only(): void
    {
        $r = $this->postJson('/api/device/register')->assertCreated();
        $d = Device::where('duid', $r->json('duid'))->first();
        $this->assertSame(hash('sha256', $r->json('token')), $d->token_hash);
        $this->assertGreaterThanOrEqual(40, strlen($r->json('token')));
        $this->assertStringNotContainsString($r->json('token'), json_encode($d->toArray()));
    }

    public function test_security_headers_on_api_and_web(): void
    {
        $r = $this->postJson('/api/device/register');
        $this->assertSame('nosniff', $r->headers->get('X-Content-Type-Options'));
        $this->assertNull($r->headers->get('Strict-Transport-Security'));
        $secure = $this->get('https://localhost/login');
        $this->assertStringContainsString('max-age=', (string) $secure->headers->get('Strict-Transport-Security'));
        $this->assertSame('DENY', $secure->headers->get('X-Frame-Options'));
    }

    public function test_external_url_tracks_are_never_fetched_by_server(): void
    {
        \Illuminate\Support\Facades\Http::fake();
        $s = $this->playing();
        $this->getJson('/api/device/manifest', $this->deviceHeaders($s['d1']))->assertOk();
        \Illuminate\Support\Facades\Http::assertNothingSent();
    }
}
