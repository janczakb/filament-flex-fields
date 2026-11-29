<?php

declare(strict_types=1);

namespace Bjanczak\FilamentFlexFields\Support\Media\Uploads\Retention;

final readonly class LocalUploadRetentionReport
{
    /** @param list<array{id:string,reason:string}> $issues */
    public function __construct(
        public int $scanned,
        public int $expired,
        public int $deleted,
        public int $missing,
        public int $retry,
        public int $conflicts,
        public int $invalid,
        public array $issues = [],
    ) {}

    /** @return array<string,int|list<array{id:string,reason:string}>> */
    public function toArray(): array
    {
        return get_object_vars($this);
    }
}
