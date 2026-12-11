<?php

namespace Tests\Feature;

use App\Services\MediaStore;
use Tests\TestCase;

/** Real S3 client, fake credentials, no network: checks the presigned URLs the browser and devices would get. */
class R2PresignTest extends TestCase
{
    private function store(): MediaStore
    {
        config([
            'signage.storage_disk' => 's3', 'signage.direct_upload' => true,
            'filesystems.disks.s3.key' => 'AKIATESTKEY', 'filesystems.disks.s3.secret' => 'testsecret',
            'filesystems.disks.s3.bucket' => 'signage-media',
            'filesystems.disks.s3.endpoint' => 'https://abc123.r2.cloudflarestorage.com',
        ]);
        app('filesystem')->forgetDisk('s3');

        return new MediaStore();
    }

    public function test_presigned_put_is_on_the_s3_endpoint_and_signs_host_only(): void
    {
        $r = $this->store()->presignPut('7/abc', 'video/mp4', 123, now()->addMinutes(60));
        $q = parse_url($r['url']);
        parse_str($q['query'], $params);
        $this->assertSame('abc123.r2.cloudflarestorage.com', $q['host']);
        $this->assertSame('/signage-media/7/abc', $q['path']); // path style
        $this->assertSame('AWS4-HMAC-SHA256', $params['X-Amz-Algorithm']);
        $this->assertEqualsWithDelta(3600, (int) $params['X-Amz-Expires'], 15);
        $this->assertStringContainsString('auto', $params['X-Amz-Credential']);
        // Only Host is signed: the browser PUT needs no particular headers (a Content-Type header is harmless).
        $this->assertSame('host', $params['X-Amz-SignedHeaders']);
        $this->assertFalse(collect($params)->keys()->contains(fn ($k) => str_contains(strtolower($k), 'checksum')), 'no default checksum params');
        $this->assertSame(['Content-Type' => 'video/mp4'], $r['headers']);
    }

    public function test_presigned_get_carries_download_headers(): void
    {
        $url = $this->store()->presignGet('7/abc', now()->addMinutes(30), 'My clip.mp4', 'video/mp4', true);
        parse_str(parse_url($url, PHP_URL_QUERY), $p);
        $this->assertEqualsWithDelta(1800, (int) $p['X-Amz-Expires'], 15);
        $this->assertStringStartsWith('inline; filename="My clip.mp4"', $p['response-content-disposition']);
        $this->assertSame('video/mp4', $p['response-content-type']);
    }

    public function test_s3_disk_is_configured_for_r2(): void
    {
        $c = config('filesystems.disks.s3');
        $this->assertSame('s3', $c['driver']);
        $this->assertSame('auto', $c['region']);
        $this->assertTrue($c['use_path_style_endpoint']);
        $this->assertTrue($c['throw']);
        $this->assertSame('when_required', $c['request_checksum_calculation']);
        $this->assertSame('when_required', $c['response_checksum_validation']);
    }
}
