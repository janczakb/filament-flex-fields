<?php

declare(strict_types=1);

namespace Bjanczak\FilamentFlexFields\Support\Media\Uploads\S3;

use Bjanczak\FilamentFlexFields\Support\Media\Uploads\UploadPart;
use DateTimeImmutable;

/** All addresses and upload IDs in this contract come from server-owned sessions. */
interface MultipartClient
{
    /** @param array<string, string> $metadata */
    public function create(string $bucket, string $key, array $metadata, bool $sha256): string;

    /** @return array{url:string,headers:array<string,string>} */
    public function signPart(string $bucket, string $key, string $uploadId, int $number, int $bytes, DateTimeImmutable $expiresAt, ?string $sha256): array;

    /** Null means the multipart upload no longer exists. */
    public function listParts(string $bucket, string $key, string $uploadId, int $marker): ?MultipartPage;

    /** @param list<UploadPart> $parts */
    public function complete(string $bucket, string $key, string $uploadId, array $parts): void;

    public function abort(string $bucket, string $key, string $uploadId): void;

    public function head(string $bucket, string $key): ?MultipartObject;
}
