<?php

declare(strict_types=1);

namespace Bjanczak\FilamentFlexFields\Support\Media\Uploads\S3;

use Bjanczak\FilamentFlexFields\Support\Media\Uploads\UploadPart;

final readonly class MultipartPage
{
    /** @param list<UploadPart> $parts */
    public function __construct(public array $parts, public ?int $nextMarker = null) {}
}
