<?php

declare(strict_types=1);

use Bjanczak\FilamentFlexFields\Support\Media\Annotations\CanvasAssets;
use Bjanczak\FilamentFlexFields\Support\Media\Annotations\ImageAnnotationGeometry;
use Bjanczak\FilamentFlexFields\Support\Media\Annotations\ImageAnnotationProfile;
use Bjanczak\FilamentFlexFields\Support\Media\Data\MediaFailure;

it('defaults to latest Canvas without using local SDK artifacts', function (): void {
    expect(CanvasAssets::baseUrl())->toBe('https://cdn.jsdelivr.net/npm/@useflex/canvas@latest/dist/browser/');
    config()->set('filament-flex-fields.canvas.asset_base_url', '/vendor/canvas/browser');
    expect(CanvasAssets::baseUrl())->toBe('/vendor/canvas/browser/');
});

it('rejects unsafe Canvas asset directories', function (mixed $url): void {
    config()->set('filament-flex-fields.canvas.asset_base_url', $url);
    expect(fn () => CanvasAssets::baseUrl())->toThrow(InvalidArgumentException::class);
})->with(['javascript:alert(1)', '//example.com/a/', 'http://example.com/a', 'https://user:pass@example.com/a/', 'https://example.com/?a=1', "https://example.com/\n", 42]);

it('round trips Canvas text styles through server validation', function (): void {
    $shape = ['id' => 'text-1', 'tool' => 'text', 'color' => '#171717', 'stroke' => 2,
        'points' => [[.1, .1], [.5, .3]], 'text' => 'Hello', 'fontFamily' => 'Times New Roman',
        'fontSize' => 18, 'underline' => true, 'verticalAlign' => 'center'];
    $geometry = new ImageAnnotationGeometry;
    expect(json_decode($geometry->encode([$shape], new ImageAnnotationProfile), true)[0])->toMatchArray($shape);
    expect(fn () => $geometry->encode([array_replace($shape, ['fontFamily' => 'Unknown'])], new ImageAnnotationProfile))
        ->toThrow(MediaFailure::class);
    $callout = array_replace($shape, ['tool' => 'callout', 'points' => [[.1, .1], [.5, .3], [.2, .4], [.1, .5]], 'strokeColor' => '#2563eb']);
    expect(json_decode($geometry->encode([$callout], new ImageAnnotationProfile), true)[0])->toMatchArray($callout);
    expect(fn () => $geometry->encode([array_replace($shape, ['strokeColor' => '#2563eb'])], new ImageAnnotationProfile))
        ->toThrow(MediaFailure::class);
});
