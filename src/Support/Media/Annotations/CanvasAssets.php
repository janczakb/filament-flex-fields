<?php

declare(strict_types=1);

namespace Bjanczak\FilamentFlexFields\Support\Media\Annotations;

use InvalidArgumentException;

/** Canvas resolves latest on demand, then keeps one release throughout the workspace. */
final class CanvasAssets
{
    public const SAMPLE_REVISION = '0.1.0';

    public const BASE_URL = 'https://cdn.jsdelivr.net/npm/@useflex/canvas@latest/dist/browser/';

    public static function baseUrl(): string
    {
        $url = config('filament-flex-fields.canvas.asset_base_url', self::BASE_URL);
        if (! is_string($url) || strlen($url) > 2048 || preg_match('~[\x00-\x20\x7f\\\\]~', $url)
            || (! str_starts_with($url, '/') && filter_var($url, FILTER_VALIDATE_URL) === false)
            || str_starts_with($url, '//') || str_contains($url, '?') || str_contains($url, '#')
            || (! str_starts_with($url, '/') && parse_url($url, PHP_URL_SCHEME) !== 'https')
            || parse_url($url, PHP_URL_USER) !== null || parse_url($url, PHP_URL_PASS) !== null) {
            throw new InvalidArgumentException('Canvas assets require an HTTPS or root-relative browser asset directory without credentials or a query.');
        }

        return rtrim($url, '/').'/';
    }

    public static function sampleUrl(string $name): string
    {
        if (! in_array($name, ['sample.jpg', 'sample.pdf'], true)) {
            throw new InvalidArgumentException('Unknown Canvas sample.');
        }

        return 'https://cdn.jsdelivr.net/npm/@useflex/canvas@'.self::SAMPLE_REVISION.'/dist/samples/'.$name;
    }
}
