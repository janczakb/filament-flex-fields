<?php

declare(strict_types=1);

namespace Bjanczak\FilamentFlexFields\Support\Media\Uploads;

use InvalidArgumentException;

/** A dedicated private local staging root, never a public storage directory. */
final readonly class LocalUploadOptions
{
    public function __construct(
        public string $root,
        public string $disk = 'local',
        public int $maxBytes = 268435456,
        public int $maxChunkBytes = 8388608,
        public int $expiresAfterSeconds = 86400,
        public int $verificationLeaseSeconds = 300,
    ) {
        if (! str_starts_with($root, '/') || str_contains($root, "\0") || $disk === ''
            || $maxBytes < 1 || $maxBytes >= PHP_INT_MAX || $maxChunkBytes < 1 || $maxChunkBytes > 268435456
            || $expiresAfterSeconds < 60 || $expiresAfterSeconds > 604800
            || $verificationLeaseSeconds < 30 || $verificationLeaseSeconds > 3600) {
            throw new InvalidArgumentException('Invalid private resumable upload limits.');
        }
    }

    /** Stable server configuration identity; changing roots never authorizes cleanup of the old root. */
    public function rootKey(): string
    {
        return hash('sha256', json_encode([$this->disk, rtrim($this->root, '/')], JSON_THROW_ON_ERROR));
    }
}
