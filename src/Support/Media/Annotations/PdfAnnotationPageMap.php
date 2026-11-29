<?php

declare(strict_types=1);

namespace Bjanczak\FilamentFlexFields\Support\Media\Annotations;

use Bjanczak\FilamentFlexFields\Support\Media\Data\MediaFailure;

final class PdfAnnotationPageMap
{
    /** @return array<int, list<array{int, int}>> */
    public static function destinations(mixed $pages, int $sourcePages, int $limit): array
    {
        if ($sourcePages < 1 || $sourcePages > $limit || ! is_array($pages) || ! array_is_list($pages) || $pages === [] || count($pages) > $limit) {
            throw self::invalid();
        }
        $destinations = [];
        foreach ($pages as $position => $page) {
            if (! is_array($page) || ! is_int($rotation = $page['rotation'] ?? null) || $rotation < 0 || $rotation > 3) {
                throw self::invalid();
            }
            if (array_key_exists('index', $page)) {
                $index = $page['index'];
                if (! is_int($index) || $index < 0 || $index >= $sourcePages || count($page) !== 2) {
                    throw self::invalid();
                }
                $destinations[$index][] = [$position, $rotation];

                continue;
            }
            if (count($page) !== 3 || ! self::validSize($page['width'] ?? null) || ! self::validSize($page['height'] ?? null)) {
                throw self::invalid();
            }
        }

        return $destinations;
    }

    /**
     * @param  array<mixed>  $shapes
     * @param  array<int, list<array{int, int}>>  $destinations
     * @return list<array<string, mixed>>
     */
    public static function remap(array $shapes, array $destinations, int $sourcePages): array
    {
        $mapped = [];
        $bytes = 2;
        foreach ($shapes as $shape) {
            if (! is_array($shape) || ! is_string($shape['id'] ?? null) || ! is_array($shape['points'] ?? null)) {
                throw self::invalid();
            }
            $source = $shape['pageIndex'] ?? 0;
            if (! is_int($source) || $source < 0 || $source >= $sourcePages) {
                throw self::invalid();
            }
            foreach ($destinations[$source] ?? [] as $copy => [$page, $turns]) {
                $next = [...$shape, 'pageIndex' => $page];
                if ($copy !== 0) {
                    $next['id'] = hash('sha256', $shape['id'].':copy:'.$page);
                }
                if ($turns !== 0) {
                    $next['points'] = array_map(fn (mixed $point): array => self::rotatePoint($point, $turns), $shape['points']);
                    if (is_array($shape['rectangles'] ?? null)) {
                        $next['rectangles'] = array_map(fn (mixed $rect): array => self::rotateRectangle($rect, $turns), $shape['rectangles']);
                    }
                    if (in_array($shape['tool'] ?? null, ['rectangle', 'ellipse', 'text', 'callout', 'link', 'image', 'signature'], true)
                        && isset($next['points'][1])) {
                        [$a, $b] = $next['points'];
                        $next['points'][0] = [min($a[0], $b[0]), min($a[1], $b[1])];
                        $next['points'][1] = [max($a[0], $b[0]), max($a[1], $b[1])];
                    }
                }
                if (is_int($shape['targetPage'] ?? null)) {
                    $target = $destinations[$shape['targetPage']][0][0] ?? null;
                    if ($target === null) {
                        continue;
                    }
                    $next['targetPage'] = $target;
                }
                $bytes += strlen(json_encode($next, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)) + 1;
                if ($bytes > 1048576 || count($mapped) >= 2000) {
                    throw new MediaFailure('annotation_layer_limit', 'A remapped layer exceeds its storage limits.');
                }
                $mapped[] = $next;
            }
        }

        return $mapped;
    }

    private static function validSize(mixed $value): bool
    {
        return (is_int($value) || is_float($value)) && $value >= 1 && $value <= 14400;
    }

    /** @return array{float, float} */
    private static function rotatePoint(mixed $point, int $turns): array
    {
        if (! is_array($point) || count($point) !== 2 || ! is_numeric($point[0] ?? null) || ! is_numeric($point[1] ?? null)) {
            throw self::invalid();
        }
        [$x, $y] = [(float) $point[0], (float) $point[1]];

        return match ($turns) {
            1 => [round(1 - $y, 6), $x],
            2 => [round(1 - $x, 6), round(1 - $y, 6)],
            default => [$y, round(1 - $x, 6)],
        };
    }

    /** @return array{float, float, float, float} */
    private static function rotateRectangle(mixed $rect, int $turns): array
    {
        if (! is_array($rect) || count($rect) !== 4 || array_filter($rect, is_numeric(...)) !== $rect) {
            throw self::invalid();
        }
        [$x, $y, $w, $h] = array_map(floatval(...), $rect);
        $a = self::rotatePoint([$x, $y], $turns);
        $b = self::rotatePoint([$x + $w, $y + $h], $turns);

        return [min($a[0], $b[0]), min($a[1], $b[1]), round(abs($a[0] - $b[0]), 6), round(abs($a[1] - $b[1]), 6)];
    }

    private static function invalid(): MediaFailure
    {
        return new MediaFailure('annotation_page_map_invalid', 'The PDF page map is invalid.');
    }
}
