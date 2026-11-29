<?php

declare(strict_types=1);

namespace Bjanczak\FilamentFlexFields\Support\Media\Uploads\Retention;

/** Trusted maintenance snapshot, never an authorization credential or a public response. */
final readonly class LocalRetentionCandidate
{
    public function __construct(
        public string $id,
        public string $scopeKey,
        public string $disk,
        public string $path,
        public string $rootKey,
        public string $status,
        public int $revision,
    ) {}

    public function claimed(): self
    {
        return new self($this->id, $this->scopeKey, $this->disk, $this->path, $this->rootKey, 'expired', $this->revision + 1);
    }
}
