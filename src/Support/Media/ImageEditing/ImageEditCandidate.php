<?php

declare(strict_types=1);

namespace Bjanczak\FilamentFlexFields\Support\Media\ImageEditing;

use Bjanczak\FilamentFlexFields\Support\Media\Data\MediaFailure;

/** A server-generated raster candidate. It never accepts an external URL. */
final readonly class ImageEditCandidate
{
    public const MAX_BYTES = 10 * 1024 * 1024;

    public const MAX_PIXELS = 16000000;

    public string $extension;

    public string $mime;

    public function __construct(public string $name, public string $bytes)
    {
        $size = strlen($bytes) <= self::MAX_BYTES ? @getimagesizefromstring($bytes) : false;
        if ($size === false || $size[0] < 1 || $size[1] < 1 || $size[0] > intdiv(self::MAX_PIXELS, $size[1])) {
            throw new MediaFailure('image_edit_image', 'The candidate exceeds the supported image bounds.');
        }

        $this->mime = $size['mime'];
        $this->extension = match ($this->mime) {
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            'image/webp' => 'webp',
            default => throw new MediaFailure('image_edit_image', 'The candidate must be JPEG, PNG or WebP.'),
        };
    }
}
