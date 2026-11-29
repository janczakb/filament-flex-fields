<?php

declare(strict_types=1);

namespace Bjanczak\FilamentFlexFields\Support\FileUpload\Avatar;

use InvalidArgumentException;

final readonly class DiskAvatarProvider implements AvatarProvider
{
    /** @param array<string, string|array{path: string, label?: string, preview?: string}> $files */
    public function __construct(private string $disk, private array $files)
    {
        if (count($files) > 10000) {
            throw new InvalidArgumentException('Use a paginated AvatarProvider for larger disk catalogues.');
        }
        foreach ($files as $id => $file) {
            new AvatarOption((string) $id, is_array($file) ? ($file['label'] ?? basename($file['path'])) : basename($file));
        }
    }

    public function page(?string $cursor, int $limit): AvatarPage
    {
        if ($cursor !== null && (! ctype_digit($cursor) || strlen($cursor) > 5)) {
            throw new InvalidArgumentException('Invalid disk collection cursor.');
        }
        $offset = (int) ($cursor ?? 0);
        $items = [];
        foreach (array_slice($this->files, $offset, $limit, preserve_keys: true) as $id => $file) {
            $items[] = new AvatarOption((string) $id, is_array($file) ? ($file['label'] ?? basename($file['path'])) : basename($file));
        }
        $next = $offset + count($items);

        return new AvatarPage($items, $next < count($this->files) ? (string) $next : null);
    }

    public function image(string $id): ?AvatarImage
    {
        $file = $this->files[$id] ?? null;
        if ($file === null) {
            return null;
        }

        return is_array($file)
            ? AvatarImage::disk($this->disk, $file['path'], $file['preview'] ?? null)
            : AvatarImage::disk($this->disk, $file);
    }
}
