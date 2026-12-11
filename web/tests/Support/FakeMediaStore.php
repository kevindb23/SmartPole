<?php

namespace Tests\Support;

use App\Services\MediaStore;

/** Direct-mode store for tests: objects live on the faked media disk, presigned URLs are plain strings. */
class FakeMediaStore extends MediaStore
{
    public function presignPut(string $key, string $contentType, int $size, \DateTimeInterface $expires): array
    {
        return ['url' => 'https://r2.test/put/'.$key.'?exp='.$expires->getTimestamp(), 'headers' => ['Content-Type' => $contentType]];
    }

    public function presignGet(string $key, \DateTimeInterface $expires, ?string $filename = null, ?string $mime = null, bool $inline = false): string
    {
        return 'https://r2.test/get/'.$key.'?exp='.$expires->getTimestamp().'&disp='.($filename === null ? '' : ($inline ? 'inline' : 'attachment'));
    }
}
