<?php

declare(strict_types=1);

namespace Bjanczak\FilamentFlexFields\Support\Media\Uploads;

use InvalidArgumentException;

final readonly class UploadChecksum
{
    public function __construct(public string $algorithm, public string $digest)
    {
        if (! in_array($algorithm, ['sha1', 'sha256'], true) || strlen($digest) !== ($algorithm === 'sha1' ? 20 : 32)) {
            throw new InvalidArgumentException('Invalid upload checksum.');
        }
    }

    public static function fromHeader(string $header): self
    {
        if (strlen($header) > 128) {
            throw new InvalidArgumentException('Upload checksum exceeds its header budget.');
        }
        $parts = explode(' ', $header, 2);
        $digest = base64_decode($parts[1] ?? '', true);
        if (count($parts) !== 2 || $digest === false || base64_encode($digest) !== $parts[1]) {
            throw new InvalidArgumentException('Invalid upload checksum header.');
        }

        return new self($parts[0], $digest);
    }
}
