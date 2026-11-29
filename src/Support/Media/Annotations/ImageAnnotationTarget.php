<?php

declare(strict_types=1);

namespace Bjanczak\FilamentFlexFields\Support\Media\Annotations;

use InvalidArgumentException;

/** Construct on the server after authorizing the record and resolving its current image revision. */
final readonly class ImageAnnotationTarget
{
    public string $key;

    public function __construct(private string $scope, private string $asset, string $revision)
    {
        foreach ([$scope, $asset, $revision] as $part) {
            if ($part === '' || strlen($part) > 512) {
                throw new InvalidArgumentException('An annotation target requires a bounded scope, asset and revision.');
            }
        }

        $this->key = hash('sha256', serialize([$scope, $asset, $revision]));
    }

    public function withRevision(string $revision): self
    {
        return new self($this->scope, $this->asset, $revision);
    }
}
