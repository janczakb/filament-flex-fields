<?php

declare(strict_types=1);

namespace Bjanczak\FilamentFlexFields\Support\Media\Annotations;

use InvalidArgumentException;

/** A trusted image or PDF preview and the current user's authorized layer. */
final readonly class ImageAnnotationSource
{
    public function __construct(
        public ImageAnnotationTarget $target,
        public string $name,
        public string $url,
        public string $layer,
        public string $mediaType = 'image',
    ) {
        if (! in_array($mediaType, ['image', 'pdf'], true) || $name === '' || strlen($name) > 1024 || $layer === '' || strlen($layer) > 128
            || strlen($url) > 16384 || preg_match('~[\x00-\x20\x7f\\\\]~', $url)
            || ! preg_match('~^(?:https?://[^/]+|/(?!/))~i', $url)) {
            throw new InvalidArgumentException('Invalid annotation source.');
        }
    }
}
