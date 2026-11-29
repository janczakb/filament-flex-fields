<?php

declare(strict_types=1);

namespace Bjanczak\FilamentFlexFields\Support\Media\ImageEditing;

use Bjanczak\FilamentFlexFields\Support\Media\Data\MediaFailure;
use Bjanczak\FilamentFlexFields\Support\Media\Images\ImageLimits;
use Imagick;
use ImagickException;

final class ImageEditInput
{
    /** Read an already-authorized source without downloading a display URL.
     * @param  resource|false  $stream  Ownership is transferred; the stream is always closed.
     */
    public static function read(mixed $stream, string $name): ImageEditCandidate
    {
        if (! is_resource($stream)) {
            throw new MediaFailure('image_edit_source', 'The authorized image could not be read.');
        }
        try {
            $bytes = stream_get_contents($stream, ImageEditCandidate::MAX_BYTES + 1);
            if ($bytes === false) {
                throw new MediaFailure('image_edit_source', 'The authorized image could not be read.');
            }

            $size = strlen($bytes) <= ImageEditCandidate::MAX_BYTES ? @getimagesizefromstring($bytes) : false;
            if ($size !== false && $size[2] === IMAGETYPE_AVIF) {
                if ($size[1] < 1 || $size[0] > intdiv(ImageEditCandidate::MAX_PIXELS, $size[1])) {
                    throw new MediaFailure('image_edit_image', 'The source image exceeds the supported image bounds.');
                }
                ImageLimits::fromConfig()->check($size[0], $size[1], $size[0], $size[1]);

                return new ImageEditCandidate(pathinfo($name, PATHINFO_FILENAME).'.png', self::avifToPng($bytes));
            }

            return new ImageEditCandidate($name, $bytes);
        } finally {
            fclose($stream);
        }
    }

    private static function avifToPng(string $bytes): string
    {
        $temporary = tmpfile();
        if ($temporary === false) {
            throw new MediaFailure('image_edit_source', 'Unable to prepare the AVIF input.');
        }

        try {
            if (class_exists(Imagick::class) && Imagick::queryFormats('AVIF') !== []) {
                try {
                    $path = stream_get_meta_data($temporary)['uri'] ?? null;
                    if (is_string($path) && fwrite($temporary, $bytes) === strlen($bytes) && fflush($temporary)) {
                        $image = new Imagick;
                        $image->readImage('AVIF:'.$path.'[0]');
                        $image->setImageFormat('PNG');
                        $image->stripImage();

                        return $image->getImageBlob();
                    }
                } catch (ImagickException) {
                    // A registered format can still be unavailable on this installation.
                }
            }

            if (function_exists('imagecreatefromavif') && ($image = @imagecreatefromstring($bytes)) !== false) {
                imagealphablending($image, false);
                imagesavealpha($image, true);
                ftruncate($temporary, 0);
                rewind($temporary);
                if (imagepng($image, $temporary) && rewind($temporary)) {
                    $png = stream_get_contents($temporary, ImageEditCandidate::MAX_BYTES + 1);
                    if (is_string($png)) {
                        return $png;
                    }
                }
            }
        } finally {
            fclose($temporary);
        }

        throw new MediaFailure('image_edit_source', 'Unable to decode the AVIF input. Use PHP with AVIF support or upload a JPEG, PNG or WebP image.');
    }
}
