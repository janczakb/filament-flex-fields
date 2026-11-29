<?php

declare(strict_types=1);

use Bjanczak\FilamentFlexFields\Support\Media\Annotations\ImageAnnotationProfile;
use Bjanczak\FilamentFlexFields\Support\Media\Annotations\ImageAnnotationToolbar;

it('keeps annotation toolbar settings instance owned and serializes their actual browser contract', function (): void {
    $custom = new ImageAnnotationProfile(toolbar: new ImageAnnotationToolbar(1200, 640, false));
    $default = new ImageAnnotationProfile;
    $data = json_decode(json_encode(get_object_vars($custom), JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);

    expect($data['toolbar'])->toBe(['compactBreakpoint' => 1200, 'narrowBreakpoint' => 640, 'rememberTools' => false])
        ->and($default->toolbar)->toBeNull();
});

it('rejects toolbar breakpoints which cannot produce valid ordered layouts', function (int $compact, int $narrow): void {
    expect(fn () => new ImageAnnotationToolbar($compact, $narrow))->toThrow(InvalidArgumentException::class);
})->with([[768, 1070], [768, 768], [1070, 239], [4097, 768], [-1, 768]]);
