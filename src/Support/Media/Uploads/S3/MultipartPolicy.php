<?php

declare(strict_types=1);

namespace Bjanczak\FilamentFlexFields\Support\Media\Uploads\S3;

use Bjanczak\FilamentFlexFields\Support\Media\Data\MediaFailure;
use Bjanczak\FilamentFlexFields\Support\Media\Storage\MediaAddress;

/** Server configuration. Never hydrate this policy from an HTTP payload. */
final readonly class MultipartPolicy
{
    public function __construct(
        public string $bucket,
        public string $disk,
        public string $provider = 'aws',
        public string $prefix = 'flex-upload-sessions',
        public int $partBytes = 8388608,
        public int $maxBytes = 5368709120,
        public int $maxParts = 10000,
        public int $signatureSeconds = 300,
        public int $sessionSeconds = 86400,
        public int $batchSize = 32,
        public int $operationSeconds = 900,
        public bool $sha256Parts = false,
    ) {
        MediaAddress::path($prefix);
        if ($bucket === '' || strlen($bucket) > 255 || preg_match('/[\x00-\x20\/\\\\]/', $bucket)
            || $disk === '' || ! in_array($provider, ['aws', 'r2', 'minio'], true)
            || $partBytes < 5242880 || $partBytes > 5368709120
            || $maxBytes < 1 || $maxBytes > 5497558138880
            || $maxParts < 1 || $maxParts > 10000
            || $signatureSeconds < 30 || $signatureSeconds > 3600
            || $sessionSeconds < $signatureSeconds || $sessionSeconds > 604800
            || $batchSize < 1 || $batchSize > 100
            || $operationSeconds < 30 || $operationSeconds > 3600
            || ($sha256Parts && $provider !== 'aws')) {
            throw new MediaFailure('multipart_policy', 'Invalid S3 multipart policy.');
        }
    }

    public function partSize(int $bytes): int
    {
        if ($bytes < 1 || $bytes > $this->maxBytes) {
            throw new MediaFailure('upload_size', 'The upload exceeds its server limits.');
        }

        $size = max($this->partBytes, (int) ceil($bytes / $this->maxParts));
        if ($size > 5368709120) {
            throw new MediaFailure('upload_size', 'The upload exceeds multipart limits.');
        }

        return $size;
    }

    public function fingerprint(): string
    {
        return hash('sha256', serialize(get_object_vars($this)));
    }
}
