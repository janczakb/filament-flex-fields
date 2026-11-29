<?php

declare(strict_types=1);

namespace Bjanczak\FilamentFlexFields\Support\Media\Annotations;

use Bjanczak\FilamentFlexFields\Support\Media\Data\MediaFailure;

final class ImageAnnotationGeometry
{
    /** @param array<mixed> $shapes */
    public function encode(array $shapes, ImageAnnotationProfile $profile): string
    {
        if (! array_is_list($shapes) || count($shapes) > $profile->maxShapes) {
            throw $this->invalid();
        }

        $encoded = [];
        $ids = [];
        $bytes = 2;
        foreach ($shapes as $shape) {
            $shape = $this->shape($shape, $profile);
            if (isset($ids[$shape['id']])) {
                throw $this->invalid();
            }
            $ids[$shape['id']] = true;
            $item = json_encode($shape, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
            $bytes += strlen($item) + (int) ($encoded !== []);
            if ($bytes > $profile->maxLayerBytes) {
                throw new MediaFailure('annotation_layer_limit', 'The annotation layer exceeds its configured size.');
            }
            $encoded[] = $item;
        }

        return '['.implode(',', $encoded).']';
    }

    /** @return array{id: string, tool: string, color: string, stroke: int, points: list<array{float, float}>, text?: string, noteIcon?: string, startCap?: string, endCap?: string, cloudIntensity?: int, rectangles?: list<array{float, float, float, float}>, blendMode?: string, markup?: string, overlayText?: string, overlayColor?: string, repeatOverlayText?: bool, opacity?: float, fill?: string, dash?: string, pageIndex?: int, fontSize?: int, bold?: bool, italic?: bool, align?: string, asset?: string, href?: string, targetPage?: int} */
    private function shape(mixed $shape, ImageAnnotationProfile $profile): array
    {
        if (! is_array($shape)
            || ! is_string($id = $shape['id'] ?? null) || ! preg_match('/^[a-zA-Z0-9_-]{1,64}$/D', $id)
            || ! is_string($tool = $shape['tool'] ?? null) || ! in_array($tool, $profile->tools, true)
            || ! is_string($color = $shape['color'] ?? null) || ! in_array($color, $profile->colors, true)
            || ! is_int($stroke = $shape['stroke'] ?? null) || $stroke < $profile->minStroke || $stroke > $profile->maxStroke
            || ! is_array($points = $shape['points'] ?? null) || ! array_is_list($points)) {
            throw $this->invalid();
        }

        if ($tool === 'eraser') {
            throw $this->invalid();
        }
        $minimum = $tool === 'callout' ? 4 : (in_array($tool, ['pin', 'text', 'note', 'stamp'], true) ? 1 : (in_array($tool, ['polygon', 'cloudy-polygon'], true) ? 3 : 2));
        $maximum = in_array($tool, ['pen', 'highlight', 'polygon', 'cloudy-polygon', 'polyline'], true) ? $profile->maxPoints : ($tool === 'text' ? 2 : $minimum);
        if (count($points) < $minimum || count($points) > $maximum || array_diff(array_keys($shape), ['asset', 'href', 'targetPage', 'id', 'tool', 'color', 'stroke', 'points', 'text', 'noteIcon', 'startCap', 'endCap', 'cloudIntensity', 'rectangles', 'blendMode', 'markup', 'overlayText', 'overlayColor', 'repeatOverlayText', 'opacity', 'fill', 'dash', 'pageIndex', 'fontSize', 'bold', 'italic', 'underline', 'align', 'fontFamily', 'verticalAlign', 'strokeColor']) !== []) {
            throw $this->invalid();
        }

        $normalized = [];
        foreach ($points as $point) {
            if (! is_array($point) || ! array_is_list($point) || count($point) !== 2) {
                throw $this->invalid();
            }
            $normalized[] = [$this->coordinate($point[0]), $this->coordinate($point[1])];
        }

        $result = ['id' => $id, 'tool' => $tool, 'color' => $color, 'stroke' => $stroke, 'points' => $normalized];
        if (array_key_exists('blendMode', $shape)) {
            if (! in_array($tool, ['pen', 'highlight', 'text-highlight'], true) || ! is_string($shape['blendMode']) || ! in_array($shape['blendMode'], $profile->blendModes, true)) {
                throw $this->invalid();
            }
            $result['blendMode'] = $shape['blendMode'];
        }
        if (array_key_exists('markup', $shape)) {
            if ($tool !== 'text-highlight' || ! in_array($shape['markup'], ['highlight', 'strikeout', 'underline', 'squiggle', 'redaction'], true)) {
                throw $this->invalid();
            }
            $result['markup'] = $shape['markup'];
        }
        $redaction = $tool === 'text-highlight' && ($shape['markup'] ?? null) === 'redaction';
        foreach (['overlayText', 'overlayColor', 'repeatOverlayText'] as $key) {
            if (! array_key_exists($key, $shape)) {
                continue;
            }
            if (! $redaction) {
                throw $this->invalid();
            }
            $value = $shape[$key];
            if ($key === 'overlayText') {
                if (! is_string($value) || strlen($value) > $profile->maxTextBytes || ! mb_check_encoding($value, 'UTF-8') || str_contains($value, "\0")) {
                    throw $this->invalid();
                }
                $result['overlayText'] = $value;
            } elseif ($key === 'overlayColor') {
                if (! is_string($value) || (! in_array($value, $profile->colors, true) && ! in_array($value, ['#000000', '#ffffff'], true))) {
                    throw $this->invalid();
                }
                $result['overlayColor'] = $value;
            } else {
                if (! is_bool($value)) {
                    throw $this->invalid();
                }
                $result['repeatOverlayText'] = $value;
            }
        }
        if ($tool === 'text-highlight') {
            $rectangles = $this->rectangles($shape['rectangles'] ?? null, $profile);
            $result['rectangles'] = $rectangles;
            $left = $top = 1.0;
            $right = $bottom = 0.0;
            foreach ($rectangles as [$x, $y, $width, $height]) {
                $left = min($left, $x);
                $top = min($top, $y);
                $right = max($right, $x + $width);
                $bottom = max($bottom, $y + $height);
            }
            $result['points'] = [[$left, $top], [min(1.0, $right), min(1.0, $bottom)]];
        } elseif (array_key_exists('rectangles', $shape)) {
            throw $this->invalid();
        }
        if (in_array($tool, ['text', 'callout', 'note', 'stamp'], true) || (in_array($tool, ['pin', 'text-highlight'], true) && array_key_exists('text', $shape))) {
            $label = $shape['text'] ?? null;
            if (! is_string($label) || strlen($label) > $profile->maxTextBytes || ! mb_check_encoding($label, 'UTF-8')
                || (! in_array($tool, ['note', 'pin', 'text-highlight'], true) && trim($label) === '') || str_contains($label, "\0")) {
                throw $this->invalid();
            }
            $result['text'] = $label;
        }

        if (in_array($tool, ['image', 'signature'], true)) {
            $asset = $shape['asset'] ?? null;
            if (! is_string($asset) || strlen($asset) > 196608 || ! preg_match('~^data:(image/(?:png|jpeg|webp));base64,([A-Za-z0-9+/]+={0,2})$~D', $asset, $match)) {
                throw $this->invalid();
            }
            $bytes = base64_decode($match[2], strict: true);
            $size = $bytes === false ? false : @getimagesizefromstring($bytes);
            if ($size === false || $size['mime'] !== $match[1] || $size[0] > 768 || $size[1] > 768) {
                throw $this->invalid();
            }
            $result['asset'] = $asset;
        } elseif (array_key_exists('asset', $shape)) {
            throw $this->invalid();
        }
        if ($tool === 'link') {
            $href = $shape['href'] ?? null;
            $page = $shape['targetPage'] ?? null;
            if (is_string($href) && ! array_key_exists('targetPage', $shape) && strlen($href) <= 2048 && ! preg_match('~[\x00-\x20\x7f\\\\]~', $href)
                && filter_var($href, FILTER_VALIDATE_URL) !== false && in_array(strtolower((string) parse_url($href, PHP_URL_SCHEME)), ['http', 'https'], true)
                && parse_url($href, PHP_URL_USER) === null && parse_url($href, PHP_URL_PASS) === null) {
                $result['href'] = $href;
            } elseif (! array_key_exists('href', $shape) && is_int($page) && $page >= 0 && $page < $profile->maxPages) {
                $result['targetPage'] = $page;
            } else {
                throw $this->invalid();
            }
        } elseif (array_key_exists('href', $shape) || array_key_exists('targetPage', $shape)) {
            throw $this->invalid();
        }

        if (array_key_exists('noteIcon', $shape)) {
            if ($tool !== 'note' || ! is_string($shape['noteIcon']) || ! in_array($shape['noteIcon'], $profile->noteIcons, true)) {
                throw $this->invalid();
            }
            $result['noteIcon'] = $shape['noteIcon'];
        }
        foreach (['startCap', 'endCap'] as $cap) {
            if (! array_key_exists($cap, $shape)) {
                continue;
            }
            if (! in_array($tool, ['line', 'arrow', 'polyline'], true) || ! is_string($shape[$cap]) || ! in_array($shape[$cap], $profile->lineEndings, true)) {
                throw $this->invalid();
            }
            $result[$cap] = $shape[$cap];
        }

        if (array_key_exists('pageIndex', $shape)) {
            if (! is_int($shape['pageIndex']) || $shape['pageIndex'] < 0 || $shape['pageIndex'] >= $profile->maxPages) {
                throw $this->invalid();
            }
            $result['pageIndex'] = $shape['pageIndex'];
        }
        if (array_key_exists('text', $shape) && ! in_array($tool, ['text', 'callout', 'note', 'stamp', 'pin', 'text-highlight'], true)) {
            throw $this->invalid();
        }
        if (array_key_exists('cloudIntensity', $shape)) {
            if ($tool !== 'cloudy-polygon' || ! is_int($shape['cloudIntensity']) || $shape['cloudIntensity'] < 1 || $shape['cloudIntensity'] > 3) {
                throw $this->invalid();
            }
            $result['cloudIntensity'] = $shape['cloudIntensity'];
        }
        if (array_key_exists('opacity', $shape)) {
            $result['opacity'] = $this->coordinate($shape['opacity']);
        }
        if (array_key_exists('fill', $shape)) {
            if ((! $redaction && ! in_array($tool, ['rectangle', 'ellipse', 'polygon', 'cloudy-polygon', 'line', 'arrow', 'polyline', 'callout', 'text', 'pen', 'highlight'], true)) || ! is_string($shape['fill'])
                || ($redaction ? ! in_array($shape['fill'], $profile->colors, true) && $shape['fill'] !== '#000000' : $shape['fill'] !== 'none' && ! in_array($shape['fill'], $profile->colors, true))) {
                throw $this->invalid();
            }
            $result['fill'] = $shape['fill'];
        }
        if (array_key_exists('dash', $shape)) {
            if (! in_array($tool, ['rectangle', 'ellipse', 'line', 'arrow', 'polygon', 'cloudy-polygon', 'polyline'], true) || ! in_array($shape['dash'], ['solid', 'dashed', 'dotted'], true)) {
                throw $this->invalid();
            }
            $result['dash'] = $shape['dash'];
        }

        foreach (['fontFamily', 'verticalAlign', 'strokeColor'] as $property) {
            if (! array_key_exists($property, $shape)) {
                continue;
            }
            if (! in_array($tool, ['text', 'callout'], true) || ! is_string($shape[$property])) {
                throw $this->invalid();
            }
            $valid = match ($property) {
                'fontFamily' => in_array($shape[$property], $profile->textFonts, true),
                'verticalAlign' => in_array($shape[$property], ['top', 'center', 'bottom'], true),
                'strokeColor' => $tool === 'callout' && in_array($shape[$property], $profile->colors, true),
            };
            if (! $valid) {
                throw $this->invalid();
            }
            $result[$property] = $shape[$property];
        }

        foreach (['fontSize', 'bold', 'italic', 'underline', 'align'] as $property) {
            if (! array_key_exists($property, $shape)) {
                continue;
            }
            if (! in_array($tool, ['text', 'callout', 'stamp'], true)) {
                throw $this->invalid();
            }
            $valid = match ($property) {
                'fontSize' => is_int($shape[$property]) && $shape[$property] >= 8 && $shape[$property] <= 96,
                'align' => in_array($shape[$property], ['left', 'center', 'right'], true),
                default => is_bool($shape[$property]),
            };
            if (! $valid) {
                throw $this->invalid();
            }
            $result[$property] = $shape[$property];
        }

        return $result;
    }

    /** @return list<array{float, float, float, float}> */
    private function rectangles(mixed $value, ImageAnnotationProfile $profile): array
    {
        if (! is_array($value) || ! array_is_list($value) || $value === [] || count($value) > $profile->maxPoints) {
            throw $this->invalid();
        }
        $result = [];
        foreach ($value as $rect) {
            if (! is_array($rect) || ! array_is_list($rect) || count($rect) !== 4) {
                throw $this->invalid();
            }
            $r = array_map(fn (mixed $number): float => $this->coordinate($number), $rect);
            if ($r[2] <= 0 || $r[3] <= 0 || $r[0] + $r[2] > 1.000001 || $r[1] + $r[3] > 1.000001) {
                throw $this->invalid();
            }
            $result[] = [$r[0], $r[1], $r[2], $r[3]];
        }

        return $result;
    }

    private function coordinate(mixed $value): float
    {
        if ((! is_int($value) && ! is_float($value)) || ! is_finite($value) || $value < 0 || $value > 1) {
            throw $this->invalid();
        }

        return round((float) $value, 6) + 0.0;
    }

    private function invalid(): MediaFailure
    {
        return new MediaFailure('annotation_geometry_invalid', 'The annotation geometry does not match the configured tools and limits.');
    }
}
