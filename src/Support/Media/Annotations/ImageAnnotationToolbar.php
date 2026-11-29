<?php

declare(strict_types=1);

namespace Bjanczak\FilamentFlexFields\Support\Media\Annotations;

use InvalidArgumentException;
use JsonSerializable;

final readonly class ImageAnnotationToolbar implements JsonSerializable
{
    public const ITEMS = ['pages', 'pager', 'viewMode', 'select', 'pan', 'zoom', 'zoomMode', 'search', 'edit-pages', 'annotations', 'print', 'download', 'undo', 'redo', 'delete'];

    public const PROPERTIES = ['color', 'fill', 'opacity', 'stroke', 'dash', 'fontSize', 'bold', 'italic', 'align', 'noteIcon', 'startCap', 'endCap', 'cloudIntensity', 'eraserSize', 'blendMode', 'overlayText', 'overlayColor', 'repeatOverlayText', 'fontFamily', 'underline', 'verticalAlign', 'strokeColor'];

    /**
     * @param  list<string>  $items
     * @param  list<string>|null  $tools
     * @param  list<string>|null  $properties
     */
    public function __construct(
        public int $compactBreakpoint = 1070,
        public int $narrowBreakpoint = 768,
        public bool $rememberTools = true,
        public array $items = self::ITEMS,
        public ?array $tools = null,
        public ?array $properties = null,
        public string $theme = 'auto',
    ) {
        if ($narrowBreakpoint < 240 || $compactBreakpoint <= $narrowBreakpoint || $compactBreakpoint > 4096) {
            throw new InvalidArgumentException('Toolbar breakpoints must be ordered within the supported range.');
        }
        self::validate($items, self::ITEMS);
        self::validate($tools ?? [], array_values(array_diff(ImageAnnotationProfile::TOOLS, ['stamp'])));
        self::validate($properties ?? [], self::PROPERTIES);
        if (! in_array($theme, ['auto', 'light', 'dark'], true)) {
            throw new InvalidArgumentException('Choose the auto, light or dark viewer theme.');
        }
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return [
            'compactBreakpoint' => $this->compactBreakpoint,
            'narrowBreakpoint' => $this->narrowBreakpoint,
            'rememberTools' => $this->rememberTools,
            ...($this->items !== self::ITEMS ? ['items' => $this->items] : []),
            ...($this->tools !== null ? ['tools' => $this->tools] : []),
            ...($this->properties !== null ? ['properties' => $this->properties] : []),
            ...($this->theme !== 'auto' ? ['theme' => $this->theme] : []),
        ];
    }

    /** @param list<string> $values
     * @param  list<string>  $available
     */
    private static function validate(array $values, array $available): void
    {
        if (! array_is_list($values) || array_diff($values, $available) !== [] || count(array_unique($values)) !== count($values)) {
            throw new InvalidArgumentException('Use unique, supported viewer controls.');
        }
    }
}
