<?php

declare(strict_types=1);

use Bjanczak\FilamentFlexFields\Support\Media\Annotations\ImageAnnotationGeometry;
use Bjanczak\FilamentFlexFields\Support\Media\Annotations\ImageAnnotationProfile;
use Bjanczak\FilamentFlexFields\Support\Media\Data\MediaFailure;

function markedTextRedaction(): array
{
    return ['id' => 'redact-1', 'tool' => 'text-highlight', 'markup' => 'redaction', 'color' => '#dc2626', 'stroke' => 2, 'points' => [[.1, .1], [.5, .15]], 'rectangles' => [[.1, .1, .4, .05]], 'fill' => '#000000', 'overlayText' => 'POUFNE', 'overlayColor' => '#ffffff', 'repeatOverlayText' => true, 'text' => 'Remove the heading.'];
}

it('stores redaction settings and comments separately from the source PDF', function (): void {
    $mark = markedTextRedaction();
    $result = json_decode((new ImageAnnotationGeometry)->encode([$mark], new ImageAnnotationProfile), true)[0];
    unset($mark['points']);
    expect($result)->toMatchArray($mark)
        ->and($result['points'][1][1])->toEqualWithDelta(.15, .000001);
});

it('rejects invalid and non-redaction overlay settings', function (array $patch): void {
    expect(fn () => (new ImageAnnotationGeometry)->encode([array_replace(markedTextRedaction(), $patch)], new ImageAnnotationProfile))->toThrow(MediaFailure::class);
})->with([
    [['markup' => 'highlight']],
    [['overlayText' => str_repeat('x', 513)]],
    [['overlayText' => "hidden\0text"]],
    [['overlayColor' => '#123456']],
    [['repeatOverlayText' => 'true']],
    [['fill' => 'none']],
]);
