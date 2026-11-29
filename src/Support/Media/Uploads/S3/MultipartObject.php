<?php

declare(strict_types=1);

namespace Bjanczak\FilamentFlexFields\Support\Media\Uploads\S3;

final readonly class MultipartObject
{
    /** @param array<string, string> $metadata */
    public function __construct(public int $bytes, public string $etag, public array $metadata, public ?string $versionId = null) {}
}
