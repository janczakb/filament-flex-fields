<?php

declare(strict_types=1);

namespace Bjanczak\FilamentFlexFields\Support\Media\Uploads;

use InvalidArgumentException;

final readonly class UploadPart
{
    public function __construct(public int $number, public int $bytes, public string $etag, public ?string $checksum = null)
    {
        if ($number < 1 || $number > 10000 || $bytes < 1 || $bytes > 5368709120 || $etag === '' || strlen($etag) > 1024
            || preg_match('/[\x00-\x1f\x7f]/', $etag) || ($checksum !== null && strlen($checksum) > 512)) {
            throw new InvalidArgumentException('Invalid authoritative upload part.');
        }
    }
}
