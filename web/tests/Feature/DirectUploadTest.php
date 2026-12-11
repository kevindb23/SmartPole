<?php

namespace Tests\Feature;

use App\Models\MediaFile;
use App\Services\MediaStore;
use Illuminate\Support\Facades\Storage;
use Tests\Support\FakeMediaStore;

/** Direct-to-storage (R2) mode, with the store faked: the "bucket" is the faked media disk. */
class DirectUploadTest extends FeatureTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['signage.direct_upload' => true]);
        $this->app->instance(MediaStore::class, new FakeMediaStore());
    }

    private function init($user, string $name, int $size, array $extra = [])
    {
        return $this->actingAs($user)->postJson(route('files.upload.init'), ['name' => $name, 'size' => $size] + $extra);
    }

    /** init + simulate the browser PUT. Returns [token, key]. */
    private function putObject($user, string $name, string $bytes, array $extra = []): array
    {
        $r = $this->init($user, $name, strlen($bytes), $extra)->assertOk()->assertJson(['direct' => true]);
        $key = $user->accountId().'/'.$this->uuidFromUrl($r->json('upload_url'), $user->accountId());
        Storage::disk('media')->put($key, $bytes);

        return [$r->json('token'), $key];
    }

    private function uuidFromUrl(string $url, int $account): string
    {
        preg_match('#/put/'.$account.'/([0-9a-f-]{36})\?#', $url, $m);

        return $m[1];
    }

    private function complete($user, string $token, array $extra = [])
    {
        return $this->actingAs($user)->postJson(route('files.upload.complete'), ['token' => $token] + $extra);
    }

    public function test_init_returns_presigned_put_and_creates_no_row(): void
    {
        $o = $this->owner();
        $r = $this->init($o, 'clip.mp4', 1000)->assertOk();
        $this->assertTrue($r->json('direct'));
        $this->assertStringStartsWith('https://r2.test/put/'.$o->id.'/', $r->json('upload_url'));
        $this->assertSame('video/mp4', $r->json('headers.Content-Type'));
        $this->assertNotEmpty($r->json('token'));
        $this->assertSame(0, MediaFile::count());
    }

    public function test_init_in_local_mode_says_not_direct(): void
    {
        config(['signage.direct_upload' => false]);
        $this->init($this->owner(), 'clip.mp4', 10)->assertOk()->assertExactJson(['direct' => false]);
    }

    public function test_init_rejects_bad_extension_size_folder_and_quota(): void
    {
        $o = $this->owner();
        $this->init($o, 'run.exe', 10)->assertStatus(422);
        $this->init($o, 'noext', 10)->assertStatus(422);
        $this->init($o, 'a.mp4', 0)->assertStatus(422);
        $this->init($o, 'a.mp4', config('signage.max_upload_kb') * 1024 + 1)->assertStatus(422);
        $this->init($o, 'a.mp4', 10, ['folder_id' => 999])->assertStatus(422);
        $o->forceFill(['quota_bytes' => 100])->save();
        $this->init($o, 'a.mp4', 101)->assertStatus(422);
        $this->init($o, 'a.mp4', 100)->assertOk();
    }

    public function test_init_rejects_other_accounts_folder(): void
    {
        $a = $this->owner();
        $b = $this->owner();
        $folder = \Database\Factories\FolderFactory::new()->create(['account_id' => $b->id]);
        $this->init($a, 'a.mp4', 10, ['folder_id' => $folder->id])->assertStatus(422);
    }

    public function test_upload_endpoints_need_files_manage(): void
    {
        $o = $this->owner();
        $viewer = $this->subUser($o, []);
        $this->init($viewer, 'a.mp4', 10)->assertForbidden();
        $this->complete($viewer, 'x')->assertForbidden();
        $this->subUser($o, ['files.manage']);
        $this->init($this->subUser($o, ['files.manage']), 'a.mp4', 10)->assertOk();
    }

    public function test_upload_endpoints_need_sign_in(): void
    {
        $this->postJson(route('files.upload.init'), [])->assertUnauthorized();
        $this->postJson(route('files.upload.complete'), [])->assertUnauthorized();
    }

    public function test_complete_creates_row_with_sha_mime_and_browser_duration(): void
    {
        $o = $this->owner();
        $bytes = $this->mp4Bytes();
        [$token, $key] = $this->putObject($o, 'My Clip.mp4', $bytes);
        $r = $this->complete($o, $token, ['duration_sec' => 11.2])->assertCreated();
        $this->assertSame('video', $r->json('kind'));
        $this->assertSame('video/mp4', $r->json('mime'));
        $this->assertSame(12, $r->json('duration_sec'));
        $f = MediaFile::firstOrFail();
        $this->assertSame($key, $f->path);
        $this->assertSame(strlen($bytes), (int) $f->size);
        $this->assertSame(hash('sha256', $bytes), $f->sha256);
        $this->assertSame($o->id, $f->account_id);
        Storage::disk('media')->assertExists($key);
    }

    public function test_complete_puts_file_in_folder_and_ignores_duration_for_images(): void
    {
        $o = $this->owner();
        $folder = \Database\Factories\FolderFactory::new()->create(['account_id' => $o->id]);
        [$token] = $this->putObject($o, 'p.png', $this->pngBytes(), ['folder_id' => $folder->id]);
        $r = $this->complete($o, $token, ['duration_sec' => 50])->assertCreated();
        $this->assertSame($folder->id, $r->json('folder_id'));
        $this->assertNull($r->json('duration_sec'));
    }

    public function test_complete_is_idempotent(): void
    {
        $o = $this->owner();
        [$token] = $this->putObject($o, 'a.mp4', $this->mp4Bytes());
        $this->complete($o, $token)->assertCreated();
        $this->complete($o, $token)->assertOk();
        $this->assertSame(1, MediaFile::count());
    }

    public function test_complete_rejects_tampered_and_garbage_tokens(): void
    {
        $o = $this->owner();
        [$token, $key] = $this->putObject($o, 'a.mp4', $this->mp4Bytes());
        $this->complete($o, substr($token, 0, -4).'AAAA')->assertStatus(422);
        $this->complete($o, 'garbage')->assertStatus(422);
        $this->assertSame(0, MediaFile::count());
    }

    public function test_token_is_bound_to_the_user_and_tenant(): void
    {
        $a = $this->owner();
        $b = $this->owner();
        [$token, $key] = $this->putObject($a, 'a.mp4', $this->mp4Bytes());
        $this->complete($b, $token)->assertStatus(422);
        $this->assertSame(0, MediaFile::count());
        Storage::disk('media')->assertExists($key); // the owner can still finish it
        $this->complete($a, $token)->assertCreated();
    }

    public function test_token_cannot_be_used_after_expiry_and_object_is_removed(): void
    {
        $o = $this->owner();
        [$token, $key] = $this->putObject($o, 'a.mp4', $this->mp4Bytes());
        $this->travel(config('signage.upload_url_ttl_minutes') + 10)->minutes();
        $this->complete($o, $token)->assertStatus(422);
        Storage::disk('media')->assertMissing($key);
        $this->assertSame(0, MediaFile::count());
    }

    public function test_wrong_size_is_rejected_and_object_deleted(): void
    {
        $o = $this->owner();
        $r = $this->init($o, 'a.mp4', 500)->assertOk();
        $key = $o->id.'/'.$this->uuidFromUrl($r->json('upload_url'), $o->id);
        Storage::disk('media')->put($key, $this->mp4Bytes()); // not 500 bytes
        $this->complete($o, $r->json('token'))->assertStatus(422);
        Storage::disk('media')->assertMissing($key);
        $this->assertSame(0, MediaFile::count());
    }

    public function test_content_mismatch_is_rejected_and_object_deleted(): void
    {
        $o = $this->owner();
        [$token, $key] = $this->putObject($o, 'fake.mp4', str_repeat('just some text. ', 20));
        $this->complete($o, $token)->assertStatus(422)->assertJsonFragment(['message' => 'The file content does not match its extension.']);
        Storage::disk('media')->assertMissing($key);
        $this->assertSame(0, MediaFile::count());
    }

    public function test_missing_object_is_rejected(): void
    {
        $o = $this->owner();
        $r = $this->init($o, 'a.mp4', 100)->assertOk();
        $this->complete($o, $r->json('token'))->assertStatus(422);
    }

    public function test_quota_is_enforced_at_complete_and_object_deleted(): void
    {
        $o = $this->owner();
        $bytes = $this->mp4Bytes();
        [$t1, $k1] = $this->putObject($o, 'a.mp4', $bytes);
        [$t2, $k2] = $this->putObject($o, 'b.mp4', $bytes);
        $o->forceFill(['quota_bytes' => strlen($bytes) + 5])->save();
        $this->complete($o, $t1)->assertCreated();
        $this->complete($o, $t2)->assertStatus(422);
        Storage::disk('media')->assertMissing($k2);
        Storage::disk('media')->assertExists($k1);
        $this->assertSame(1, MediaFile::count());
    }

    public function test_zip_needs_index_html(): void
    {
        $o = $this->owner();
        [$bad, $badKey] = $this->putObject($o, 'site.zip', $this->zipBytes(false));
        $this->complete($o, $bad)->assertStatus(422);
        Storage::disk('media')->assertMissing($badKey);
        [$good] = $this->putObject($o, 'site2.zip', $this->zipBytes(true));
        $this->complete($o, $good)->assertCreated()->assertJson(['kind' => 'web']);
    }

    public function test_large_zip_is_rejected_in_direct_mode(): void
    {
        config(['signage.zip_check_max_bytes' => 10]);
        $o = $this->owner();
        [$token, $key] = $this->putObject($o, 'site.zip', $this->zipBytes());
        $this->complete($o, $token)->assertStatus(422);
        Storage::disk('media')->assertMissing($key);
    }

    public function test_sha256_is_null_above_the_limit(): void
    {
        config(['signage.sha256_max_bytes' => 10]);
        $o = $this->owner();
        [$token] = $this->putObject($o, 'a.mp4', $this->mp4Bytes());
        $this->complete($o, $token)->assertCreated();
        $this->assertNull(MediaFile::first()->sha256);
    }

    public function test_dashboard_download_and_preview_redirect_to_presigned_urls(): void
    {
        $o = $this->owner();
        $f = $this->mediaFile($o, ['name' => 'intro.mp4', 'extension' => 'mp4', 'mime' => 'video/mp4']);
        $d = $this->actingAs($o)->get(route('files.download', $f))->assertRedirect();
        $this->assertStringStartsWith('https://r2.test/get/'.$f->path, $d->headers->get('Location'));
        $this->assertStringContainsString('disp=attachment', $d->headers->get('Location'));
        $p = $this->actingAs($o)->get(route('files.preview', $f))->assertRedirect();
        $this->assertStringContainsString('disp=inline', $p->headers->get('Location'));
        // another tenant gets 404, not a URL
        $this->actingAs($this->owner())->get(route('files.download', $f))->assertNotFound();
    }

    public function test_delete_removes_the_bucket_object(): void
    {
        $o = $this->owner();
        $f = $this->mediaFile($o);
        $this->actingAs($o)->delete(route('files.destroy-many'), ['ids' => [$f->id]])->assertRedirect();
        Storage::disk('media')->assertMissing($f->path);
        $this->assertSame(0, MediaFile::count());
    }

    public function test_device_media_keeps_auth_then_redirects(): void
    {
        $s = $this->scenario();
        $s['b']->update(['status' => 'playing', 'version' => 3]);
        $url = '/api/device/media/'.$s['file']->uuid;
        $this->get($url)->assertStatus(401);
        $r = $this->get($url, $this->deviceHeaders($s['d1']))->assertStatus(302);
        $this->assertStringStartsWith('https://r2.test/get/'.$s['file']->path, $r->headers->get('Location'));
        $this->assertStringContainsString('no-store', (string) $r->headers->get('Cache-Control'));
        // a file outside the manifest, and another tenant's device, are 404
        $other = $this->mediaFile($s['owner']);
        $this->get('/api/device/media/'.$other->uuid, $this->deviceHeaders($s['d1']))->assertNotFound();
        $stranger = $this->device($this->owner());
        $this->get($url, $this->deviceHeaders($stranger))->assertNotFound();
    }

    public function test_device_media_range_past_end_is_416(): void
    {
        $s = $this->scenario();
        $s['b']->update(['status' => 'playing', 'version' => 3]);
        $size = (int) $s['file']->size;
        $this->get('/api/device/media/'.$s['file']->uuid, $this->deviceHeaders($s['d1']) + ['Range' => 'bytes='.$size.'-'])->assertStatus(416);
        $this->get('/api/device/media/'.$s['file']->uuid, $this->deviceHeaders($s['d1']) + ['Range' => 'bytes=5-'])->assertStatus(302);
    }

    public function test_manifest_allows_null_sha256(): void
    {
        $s = $this->scenario();
        $s['b']->update(['status' => 'playing', 'version' => 3]);
        $s['file']->update(['sha256' => null]);
        $r = $this->getJson('/api/device/manifest', $this->deviceHeaders($s['d1']))->assertOk();
        $this->assertNull($r->json('files.0.sha256'));
        $this->assertSame(strlen($this->mp4Bytes()), $r->json('files.0.size'));
    }

    public function test_multipart_upload_is_refused_in_direct_mode(): void
    {
        $o = $this->owner();
        $this->actingAs($o)->postJson(route('files.upload'), ['file' => $this->upload('a.mp4', $this->mp4Bytes())])->assertStatus(422);
        $this->assertSame(0, MediaFile::count());
    }
}
