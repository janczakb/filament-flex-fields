<?php

declare(strict_types=1);

namespace Bjanczak\FilamentFlexFields\Support\FileUpload\Avatar;

use InvalidArgumentException;

final readonly class AvatarPage
{
    /** @param list<AvatarOption> $items */
    public function __construct(public array $items, public ?string $nextCursor = null)
    {
        if (! array_is_list($items) || count($items) > 48 || ($nextCursor !== null && ($nextCursor === '' || strlen($nextCursor) > 2048))) {
            throw new InvalidArgumentException('Avatar pages require at most 48 options and a bounded cursor.');
        }
        $ids = [];
        foreach ($items as $item) {
            if (! $item instanceof AvatarOption || isset($ids[$item->id])) {
                throw new InvalidArgumentException('Avatar options must have unique IDs within a page.');
            }
            $ids[$item->id] = true;
        }
    }
}
