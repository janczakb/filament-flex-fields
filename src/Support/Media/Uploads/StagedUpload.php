<?php

declare(strict_types=1);

namespace Bjanczak\FilamentFlexFields\Support\Media\Uploads;

use Bjanczak\FilamentFlexFields\Support\Media\Data\MediaDescriptor;
use Bjanczak\FilamentFlexFields\Support\Media\Data\MediaFailure;
use Bjanczak\FilamentFlexFields\Support\Media\Sources\MediaSource;

/** Server-only source; attachment is not record acceptance or permanent persistence. */
final readonly class StagedUpload
{
    public function __construct(public string $sessionId, public MediaDescriptor $descriptor, private string $path) {}

    /** @return resource The caller owns and closes this stream. */
    public function open(): mixed
    {
        $stream = @fopen($this->path, 'rb');
        if (! is_resource($stream)) {
            throw new MediaFailure('upload_source_unavailable', 'Staged upload is unavailable.');
        }

        return $stream;
    }

    public function source(): MediaSource
    {
        return MediaSource::path($this->path, $this->descriptor->originalName);
    }
}
