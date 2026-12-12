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

    /** @param array<string,string> $env */
    private function resolveDisk(array $env): array
    {
        $names = ['R2_KEY', 'R2_SECRET', 'R2_REGION', 'R2_BUCKET', 'R2_ENDPOINT', 'R2_PATH_STYLE', 'MEDIA_PATH_STYLE',
            'AWS_ACCESS_KEY_ID', 'AWS_SECRET_ACCESS_KEY', 'AWS_REGION', 'AWS_BUCKET', 'BUCKET_NAME', 'AWS_ENDPOINT_URL_S3', 'AWS_ENDPOINT'];
        $repo = \Illuminate\Support\Env::getRepository();
        foreach ($names as $n) {
            $repo->clear($n);
        }
        foreach ($env as $k => $v) {
            $repo->set($k, $v);
        }
        $cfg = require config_path('filesystems.php');
        foreach ($names as $n) {
            $repo->clear($n);
        }

        return $cfg['disks']['s3'];
    }

    public function test_marketplace_aws_variable_names_are_used_as_fallbacks(): void
    {
        $d = $this->resolveDisk([
            'AWS_ACCESS_KEY_ID' => 'ak', 'AWS_SECRET_ACCESS_KEY' => 'sk', 'AWS_REGION' => 'auto',
            'AWS_ENDPOINT_URL_S3' => 'https://t3.storage.example', 'BUCKET_NAME' => 'my-bucket',
        ]);
        $this->assertSame(['ak', 'sk', 'auto', 'my-bucket', 'https://t3.storage.example'], [$d['key'], $d['secret'], $d['region'], $d['bucket'], $d['endpoint']]);
        $this->assertTrue($d['use_path_style_endpoint']);
    }

    public function test_r2_names_win_over_aws_names_and_path_style_is_configurable(): void
    {
        $d = $this->resolveDisk([
            'R2_KEY' => 'r2k', 'AWS_ACCESS_KEY_ID' => 'awsk', 'R2_SECRET' => 'r2s', 'AWS_SECRET_ACCESS_KEY' => 'awss',
            'R2_ENDPOINT' => 'https://r2.example', 'AWS_ENDPOINT_URL_S3' => 'https://aws.example', 'AWS_ENDPOINT' => 'https://other.example',
            'R2_BUCKET' => 'b-r2', 'AWS_BUCKET' => 'b-aws', 'BUCKET_NAME' => 'b-name', 'MEDIA_PATH_STYLE' => 'false',
        ]);
        $this->assertSame(['r2k', 'r2s', 'https://r2.example', 'b-r2'], [$d['key'], $d['secret'], $d['endpoint'], $d['bucket']]);
        $this->assertFalse($d['use_path_style_endpoint']);
        $d2 = $this->resolveDisk(['AWS_BUCKET' => 'b-aws', 'BUCKET_NAME' => 'b-name', 'AWS_ENDPOINT' => 'https://other.example']);
        $this->assertSame(['b-aws', 'https://other.example', 'auto'], [$d2['bucket'], $d2['endpoint'], $d2['region']]);
    }
}
