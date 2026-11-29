<?php

declare(strict_types=1);

namespace Bjanczak\FilamentFlexFields\Support\Media\Annotations;

use InvalidArgumentException;

final readonly class ImageAnnotationProfile
{
    public const TEXT_MARKUP_ACTIONS = ['highlight', 'strikeout', 'underline', 'squiggle', 'comment', 'redaction'];

    public const BLEND_MODES = ['normal', 'multiply', 'screen', 'overlay', 'darken', 'lighten', 'color-dodge', 'color-burn', 'hard-light', 'soft-light', 'difference', 'exclusion'];

    public const TOOLS = ['arrow', 'line', 'rectangle', 'ellipse', 'pen', 'highlight', 'text-highlight', 'eraser', 'text', 'callout', 'pin', 'note', 'stamp', 'image', 'link', 'signature', 'polygon', 'cloudy-polygon', 'polyline'];

    public const NOTE_ICONS = ['comment', 'pointer', 'arrow', 'check', 'circle', 'cross', 'insert', 'new-paragraph', 'note', 'paragraph', 'help', 'star', 'key'];

    public const LINE_ENDINGS = ['none', 'square', 'circle', 'diamond', 'open-arrow', 'closed-arrow', 'bar', 'reverse-open-arrow', 'reverse-closed-arrow', 'slash'];

    /**
     * @param  list<string>  $tools
     * @param  list<string>  $colors  Lowercase six-digit hex colors.
     * @param  list<string>  $noteIcons
     * @param  list<string>  $textMarkupActions
     * @param  list<string>  $blendModes
     * @param  list<string>  $lineEndings
     * @param  list<string>  $textFonts
     */
    public function __construct(
        public array $tools = self::TOOLS,
        public array $colors = ['#dc2626', '#ea580c', '#ca8a04', '#16a34a', '#2563eb', '#7c3aed', '#171717', '#ffffff', '#fff176'],
        public int $minStroke = 1,
        public int $maxStroke = 40,
        public int $maxShapes = 500,
        public int $maxPoints = 512,
        public int $maxTextBytes = 512,
        public int $maxLayerBytes = 262144,
        public bool $readOnly = false,
        public int $maxPages = 1,
        public ?ImageAnnotationToolbar $toolbar = null,
        public array $noteIcons = self::NOTE_ICONS,
        public array $lineEndings = self::LINE_ENDINGS,
        public array $textMarkupActions = self::TEXT_MARKUP_ACTIONS,
        public array $blendModes = self::BLEND_MODES,
        public string $eraserMode = 'point',
        public int $eraserSize = 24,
        public array $textFonts = ['Helvetica', 'Times New Roman', 'Courier New'],
    ) {
        if (! array_is_list($tools) || $tools === [] || count($tools) > count(self::TOOLS)
            || array_diff($tools, self::TOOLS) !== [] || count(array_unique($tools)) !== count($tools)
            || ! array_is_list($colors) || $colors === [] || count($colors) > 32
            || count(array_unique($colors)) !== count($colors)) {
            throw new InvalidArgumentException('Configure unique annotation tools and colors.');
        }
        if (! array_is_list($noteIcons) || $noteIcons === [] || count($noteIcons) > count(self::NOTE_ICONS)
            || array_diff($noteIcons, self::NOTE_ICONS) !== [] || count(array_unique($noteIcons)) !== count($noteIcons)) {
            throw new InvalidArgumentException('Configure unique supported note icons.');
        }
        if (! array_is_list($lineEndings) || $lineEndings === [] || count($lineEndings) > count(self::LINE_ENDINGS)
            || array_diff($lineEndings, self::LINE_ENDINGS) !== [] || count(array_unique($lineEndings)) !== count($lineEndings)) {
            throw new InvalidArgumentException('Configure unique supported line endings.');
        }
        foreach ($colors as $color) {
            if (! preg_match('/^#[0-9a-f]{6}$/D', $color)) {
                throw new InvalidArgumentException('Use lowercase six-digit hex annotation colors.');
            }
        }
        if (! array_is_list($textMarkupActions) || array_diff($textMarkupActions, self::TEXT_MARKUP_ACTIONS) !== [] || count(array_unique($textMarkupActions)) !== count($textMarkupActions)) {
            throw new InvalidArgumentException('Configure unique supported text markup actions.');
        }
        if (! array_is_list($blendModes) || $blendModes === [] || array_diff($blendModes, self::BLEND_MODES) !== [] || count(array_unique($blendModes)) !== count($blendModes)) {
            throw new InvalidArgumentException('Configure unique supported blend modes.');
        }
        if (! in_array($eraserMode, ['point', 'stroke'], true) || $eraserSize < 4 || $eraserSize > 128) {
            throw new InvalidArgumentException('Configure a bounded point or stroke eraser.');
        }
        if (! array_is_list($textFonts) || $textFonts === [] || count($textFonts) > 16 || count(array_unique($textFonts)) !== count($textFonts)) {
            throw new InvalidArgumentException('Configure unique text font families.');
        }
        foreach ($textFonts as $font) {
            if (! is_string($font) || ! preg_match('/^[A-Za-z0-9 -]{1,80}$/D', $font)) {
                throw new InvalidArgumentException('Use bounded plain text font families.');
            }
        }
        if ($maxPages < 1 || $maxPages > 10000 || $minStroke < 1 || $maxStroke < $minStroke || $maxStroke > 64
            || $maxShapes < 1 || $maxShapes > 2000 || $maxPoints < 2 || $maxPoints > 4096
            || $maxTextBytes < 1 || $maxTextBytes > 4096 || $maxLayerBytes < 1024 || $maxLayerBytes > 1048576) {
            throw new InvalidArgumentException('Annotation profile limits are out of range.');
        }
    }
}
