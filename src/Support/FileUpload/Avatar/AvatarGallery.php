<?php

declare(strict_types=1);

namespace Bjanczak\FilamentFlexFields\Support\FileUpload\Avatar;

use Composer\InstalledVersions;
use DiceBear\Avatar;
use DiceBear\Style;
use InvalidArgumentException;

final readonly class AvatarGallery
{
    /**
     * @param  list<AvatarCollection>  $collections
     * @param  array<string, string>  $labels
     */
    public function __construct(
        public array $collections,
        public int $pageSize = 12,
        public int $tileSize = 128,
        public int $tileRadius = 16,
        public int $gap = 16,
        public int $modalWidth = 1100,
        public bool $fullScreen = true,
        public int $imageSize = 512,
        public int $previewMaxBytes = 524288,
        public int $maxCachedImages = 48,
        public int $maxItemsPerCollection = 240,
        public bool $cropOnSelect = false,
        public bool $confirmSelection = true,
        public bool $categoryNavigation = false,
        public bool $showAttribution = false,
        public string $imageFit = 'cover',
        public string $buttonIcon = 'hugeicons-image-02',
        public array $labels = [],
    ) {
        if (! array_is_list($collections) || count($collections) > 100 || $pageSize < 1 || $pageSize > 48 || $tileSize < 64 || $tileSize > 240 || $tileRadius < 0 || $tileRadius > 120 || $gap < 0 || $gap > 48 || $modalWidth < 320 || $modalWidth > 1800 || $imageSize < 64 || $imageSize > 2048 || $previewMaxBytes < 1024 || $previewMaxBytes > 2097152 || $maxCachedImages < 12 || $maxCachedImages > 240 || $maxItemsPerCollection < $pageSize || $maxItemsPerCollection > 10000 || ! in_array($imageFit, ['cover', 'contain'], true)) {
            throw new InvalidArgumentException('Avatar gallery layout, paging and image budgets are outside their supported ranges.');
        }
        $ids = [];
        foreach ($collections as $collection) {
            if (! $collection instanceof AvatarCollection || isset($ids[$collection->id])) {
                throw new InvalidArgumentException('Avatar collections must have unique IDs.');
            }
            $ids[$collection->id] = true;
        }
        foreach ($labels as $label) {
            if (! is_string($label) || mb_strlen($label) > 500) {
                throw new InvalidArgumentException('Avatar gallery labels must be bounded text.');
            }
        }
    }

    public static function defaults(bool $includeDiceBear = false): self
    {
        $collections = array_map(
            static fn (string $category): AvatarCollection => AvatarCollection::flexPack(category: $category),
            FlexAvatarProvider::CATEGORIES,
        );

        if ($includeDiceBear && class_exists(Avatar::class) && class_exists(Style::class) && InstalledVersions::isInstalled('dicebear/styles')) {
            array_push($collections, AvatarCollection::diceBear('critters'), AvatarCollection::diceBear('dylan'), AvatarCollection::diceBear('sprouts'));
        }

        return new self($collections);
    }

    public function collection(string $id): ?AvatarCollection
    {
        foreach ($this->collections as $collection) {
            if ($collection->id === $id) {
                return $collection;
            }
        }

        return null;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return ['collections' => array_map(static fn (AvatarCollection $collection): array => $collection->toArray(), $this->collections),
            'pageSize' => $this->pageSize, 'tileSize' => $this->tileSize, 'tileRadius' => $this->tileRadius, 'gap' => $this->gap,
            'modalWidth' => $this->modalWidth, 'fullScreen' => $this->fullScreen, 'imageSize' => $this->imageSize, 'previewMaxBytes' => $this->previewMaxBytes,
            'maxCachedImages' => $this->maxCachedImages, 'maxItemsPerCollection' => $this->maxItemsPerCollection,
            'cropOnSelect' => $this->cropOnSelect, 'confirmSelection' => $this->confirmSelection, 'categoryNavigation' => $this->categoryNavigation, 'showAttribution' => $this->showAttribution,
            'imageFit' => $this->imageFit, 'buttonIcon' => $this->buttonIcon, 'labels' => $this->labels];
    }
}
