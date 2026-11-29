<?php

declare(strict_types=1);

use Bjanczak\FilamentFlexFields\Support\Media\Annotations\ImageAnnotationGeometry;
use Bjanczak\FilamentFlexFields\Support\Media\Annotations\ImageAnnotationProfile;
use Bjanczak\FilamentFlexFields\Support\Media\Data\MediaFailure;

it('round trips empty and populated notes with every configured marker', function (string $icon): void {
    $note = ['id' => 'note-1', 'tool' => 'note', 'color' => '#dc2626', 'stroke' => 2, 'points' => [[.5, .5]], 'noteIcon' => $icon, 'text' => ''];
    $geometry = new ImageAnnotationGeometry;
    $profile = new ImageAnnotationProfile;
    expect(json_decode($geometry->encode([$note], $profile), true)[0])->toMatchArray(['noteIcon' => $icon, 'text' => '']);
    $note['text'] = "Review the entrance.\nKeep this note.";
    expect(json_decode($geometry->encode([$note], $profile), true)[0]['text'])->toBe($note['text']);
})->with(ImageAnnotationProfile::NOTE_ICONS);

it('rejects unconfigured note icons and icons attached to other tools', function (): void {
    $geometry = new ImageAnnotationGeometry;
    $note = ['id' => 'note-1', 'tool' => 'note', 'color' => '#dc2626', 'stroke' => 2, 'points' => [[.5, .5]], 'noteIcon' => 'star', 'text' => ''];
    expect(fn () => $geometry->encode([$note], new ImageAnnotationProfile(noteIcons: ['comment'])))->toThrow(MediaFailure::class);
    $note['tool'] = 'pin';
    unset($note['text']);
    expect(fn () => $geometry->encode([$note], new ImageAnnotationProfile))->toThrow(MediaFailure::class);
});

it('keeps legacy notes compatible without making free text annotations empty', function (): void {
    $geometry = new ImageAnnotationGeometry;
    $note = ['id' => 'legacy', 'tool' => 'note', 'color' => '#dc2626', 'stroke' => 2, 'points' => [[.5, .5]], 'text' => ''];
    expect(json_decode($geometry->encode([$note], new ImageAnnotationProfile), true)[0]['text'])->toBe('');
    $note['tool'] = 'text';
    expect(fn () => $geometry->encode([$note], new ImageAnnotationProfile))->toThrow(MediaFailure::class);
});

it('validates per-instance note icon allowlists', function (): void {
    expect(fn () => new ImageAnnotationProfile(noteIcons: []))->toThrow(InvalidArgumentException::class)
        ->and(fn () => new ImageAnnotationProfile(noteIcons: ['comment', 'comment']))->toThrow(InvalidArgumentException::class)
        ->and((new ImageAnnotationProfile(noteIcons: ['star']))->noteIcons)->toBe(['star'])
        ->and((new ImageAnnotationProfile)->noteIcons)->toBe(ImageAnnotationProfile::NOTE_ICONS);
});

it('round trips configurable line endings without modifying the image layer structure', function (string $cap): void {
    $shape = ['id' => 'line-1', 'tool' => 'line', 'color' => '#dc2626', 'stroke' => 2, 'points' => [[.1, .2], [.8, .7]], 'startCap' => $cap, 'endCap' => $cap, 'fill' => '#2563eb', 'dash' => 'dashed'];
    $geometry = new ImageAnnotationGeometry;
    expect(json_decode($geometry->encode([$shape], new ImageAnnotationProfile), true)[0])
        ->toMatchArray(['startCap' => $cap, 'endCap' => $cap, 'fill' => '#2563eb', 'dash' => 'dashed']);
    if ($cap !== 'none') {
        expect(fn () => $geometry->encode([$shape], new ImageAnnotationProfile(lineEndings: ['none'])))->toThrow(MediaFailure::class);
    }
})->with(ImageAnnotationProfile::LINE_ENDINGS);

it('rejects line endings attached to unrelated tools', function (): void {
    $shape = ['id' => 'rectangle-1', 'tool' => 'rectangle', 'color' => '#dc2626', 'stroke' => 2, 'points' => [[.1, .2], [.8, .7]], 'startCap' => 'circle'];
    expect(fn () => (new ImageAnnotationGeometry)->encode([$shape], new ImageAnnotationProfile))->toThrow(MediaFailure::class)
        ->and(fn () => new ImageAnnotationProfile(lineEndings: ['none', 'unknown']))->toThrow(InvalidArgumentException::class);
});

it('accepts optional pin messages while preserving legacy numbered pins', function (): void {
    $geometry = new ImageAnnotationGeometry;
    $pin = ['id' => 'pin-1', 'tool' => 'pin', 'color' => '#dc2626', 'stroke' => 2, 'points' => [[.3, .4]]];
    expect(json_decode($geometry->encode([$pin], new ImageAnnotationProfile), true)[0])->not->toHaveKey('text');
    $pin['text'] = 'Inspect this numbered point.';
    expect(json_decode($geometry->encode([$pin], new ImageAnnotationProfile), true)[0]['text'])->toBe($pin['text']);
    $pin['text'] = str_repeat('x', 513);
    expect(fn () => $geometry->encode([$pin], new ImageAnnotationProfile))->toThrow(MediaFailure::class);
});

it('validates cloudy polygons and their bounded outline intensity', function (): void {
    $geometry = new ImageAnnotationGeometry;
    $cloud = ['id' => 'cloud-1', 'tool' => 'cloudy-polygon', 'color' => '#dc2626', 'stroke' => 2, 'points' => [[.1, .2], [.7, .2], [.4, .8]], 'cloudIntensity' => 2, 'fill' => 'none'];
    expect(json_decode($geometry->encode([$cloud], new ImageAnnotationProfile), true)[0])->toMatchArray(['tool' => 'cloudy-polygon', 'cloudIntensity' => 2]);
    $cloud['cloudIntensity'] = 4;
    expect(fn () => $geometry->encode([$cloud], new ImageAnnotationProfile))->toThrow(MediaFailure::class);
    $cloud['cloudIntensity'] = 1;
    $cloud['points'] = [[.1, .2], [.4, .5]];
    expect(fn () => $geometry->encode([$cloud], new ImageAnnotationProfile))->toThrow(MediaFailure::class);
});

it('stores PDF highlights as bounded line rectangles independently from ink', function (): void {
    $geometry = new ImageAnnotationGeometry;
    $shape = ['id' => 'highlight-1', 'tool' => 'text-highlight', 'color' => '#ca8a04', 'stroke' => 2, 'points' => [[0, 0], [1, 1]], 'rectangles' => [[.1, .1, .4, .05], [.1, .2, .2, .05]]];
    $result = json_decode($geometry->encode([$shape], new ImageAnnotationProfile), true)[0];
    expect($result['rectangles'])->toBe($shape['rectangles'])
        ->and($result['points'])->toBe([[.1, .1], [.5, .25]]);
    $shape['rectangles'] = [[.9, .1, .4, .05]];
    expect(fn () => $geometry->encode([$shape], new ImageAnnotationProfile))->toThrow(MediaFailure::class);
});

it('stores callout box and leader points while rejecting invalid drawing commands', function (): void {
    $geometry = new ImageAnnotationGeometry;
    $shape = ['id' => 'callout-1', 'tool' => 'callout', 'color' => '#dc2626', 'stroke' => 2, 'text' => 'Inspect this area', 'points' => [[.2, .2], [.6, .4], [.15, .3], [.1, .6]], 'fontSize' => 18, 'fill' => 'none'];
    expect(json_decode($geometry->encode([$shape], new ImageAnnotationProfile), true)[0]['points'])->toBe($shape['points']);
    $shape['points'] = array_slice($shape['points'], 0, 3);
    expect(fn () => $geometry->encode([$shape], new ImageAnnotationProfile))->toThrow(MediaFailure::class);
    $eraser = ['id' => 'eraser-1', 'tool' => 'eraser', 'color' => '#dc2626', 'stroke' => 2, 'points' => [[.1, .1], [.2, .2]]];
    expect(fn () => $geometry->encode([$eraser], new ImageAnnotationProfile))->toThrow(MediaFailure::class)
        ->and(fn () => new ImageAnnotationProfile(eraserMode: 'unknown'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => new ImageAnnotationProfile(eraserSize: 1000))->toThrow(InvalidArgumentException::class);
});

it('validates every supported ink blend and rejects configuration escapes', function (string $mode): void {
    $shape = ['id' => 'ink-1', 'tool' => 'highlight', 'color' => '#fff176', 'stroke' => 30, 'points' => [[.1, .2], [.8, .2]], 'blendMode' => $mode];
    $geometry = new ImageAnnotationGeometry;
    expect(json_decode($geometry->encode([$shape], new ImageAnnotationProfile), true)[0]['blendMode'])->toBe($mode);
    if ($mode !== 'normal') {
        expect(fn () => $geometry->encode([$shape], new ImageAnnotationProfile(blendModes: ['normal'])))->toThrow(MediaFailure::class);
    }
})->with(ImageAnnotationProfile::BLEND_MODES);

it('preserves anchored text markup and comments without modifying PDF content', function (string $markup): void {
    $shape = ['id' => 'markup-1', 'tool' => 'text-highlight', 'color' => '#fff176', 'stroke' => 2, 'points' => [[.1, .2], [.5, .3]], 'rectangles' => [[.1, .2, .4, .1]], 'markup' => $markup, 'blendMode' => 'multiply', 'text' => 'Review this phrase'];
    $result = json_decode((new ImageAnnotationGeometry)->encode([$shape], new ImageAnnotationProfile), true)[0];
    expect($result['markup'])->toBe($markup)->and($result['text'])->toBe('Review this phrase');
})->with(['highlight', 'strikeout', 'underline', 'squiggle', 'redaction']);

it('round trips text fill with configured colors and rejects unsupported values', function (): void {
    $geometry = new ImageAnnotationGeometry;
    $shape = ['id' => 'text-fill', 'tool' => 'text', 'color' => '#171717', 'stroke' => 2, 'points' => [[.1, .1], [.6, .3]], 'text' => 'Review', 'fill' => '#ffffff'];
    expect(json_decode($geometry->encode([$shape], new ImageAnnotationProfile), true)[0]['fill'])->toBe('#ffffff');
    $shape['fill'] = 'none';
    expect(json_decode($geometry->encode([$shape], new ImageAnnotationProfile), true)[0]['fill'])->toBe('none');
    $shape['fill'] = '#123456';
    expect(fn () => $geometry->encode([$shape], new ImageAnnotationProfile))->toThrow(MediaFailure::class);
    $shape['fill'] = '#ffffff';
    expect(fn () => $geometry->encode([$shape], new ImageAnnotationProfile(colors: ['#171717'])))->toThrow(MediaFailure::class);
});
